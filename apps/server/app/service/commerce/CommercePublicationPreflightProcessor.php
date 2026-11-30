<?php

declare(strict_types=1);

namespace app\service\commerce;

use app\contract\ListingPublisherInterface;
use DomainException;
use Throwable;

final class CommercePublicationPreflightProcessor
{
    public function __construct(
        private readonly CommercePublicationRepository $publications,
        private readonly CommerceConnectionRepository $connections,
        private readonly ListingPublisherInterface $publisher,
        private readonly CommerceAuditSanitizer $sanitizer,
    ) {
    }

    public function process(int $merchantId, int $publicationId): array
    {
        $publication = $this->publications->publicationForPreflight($merchantId, $publicationId);
        $connectionId = (int) $publication['connection_id'];
        $listing = array_replace((array) ($publication['platform_payload'] ?? []), [
            'shop_connection_id' => (string) $connectionId,
            'dossier_id' => (string) $publication['dossier_id'],
            'dossier_version' => (int) $publication['dossier_version'],
            'publish_mode' => (string) $publication['publish_mode'],
            'client_request_id' => (string) $publication['client_request_id'],
            'normalized_payload_hash' => (string) $publication['normalized_payload_hash'],
        ]);

        try {
            $result = $this->publisher->preflight($merchantId, $connectionId, $listing);
            $status = trim((string) ($result['status'] ?? ''));
            $returnedHash = trim((string) ($result['normalized_payload_hash'] ?? ''));
            $errors = $this->validatedErrors($result['errors'] ?? null);
            if (!in_array($status, ['passed', 'failed'], true)) {
                throw new DomainException('平台预检返回了不受支持的状态。');
            }
            if ($returnedHash === ''
                || !hash_equals((string) $publication['normalized_payload_hash'], $returnedHash)) {
                return $this->publications->recordPreflight($merchantId, $publicationId, false, [
                    'status' => 'failed',
                    'error_code' => 'preflight_payload_changed',
                    'message' => '平台预检返回的草稿摘要与当前版本不一致，未开放确认。',
                    'errors' => [[
                        'code' => 'preflight_payload_changed',
                        'message' => '请刷新草稿并使用当前商品资料重新预检。',
                    ]],
                ]);
            }
            if ($status === 'passed' && $errors !== []) {
                throw new DomainException('平台预检同时返回通过和错误，已拒绝开放确认。');
            }

            return $this->publications->recordPreflight($merchantId, $publicationId, $status === 'passed', [
                'status' => $status,
                'normalized_payload_hash' => $returnedHash,
                'errors' => $errors,
                'message' => trim((string) ($result['message'] ?? '')),
            ]);
        } catch (CommercePlatformOperationException $exception) {
            $safeMessage = $this->safeMessage($exception, '平台预检失败，请检查店铺授权。');
            try {
                $this->publications->recordPreflight($merchantId, $publicationId, false, [
                    'status' => 'failed',
                    'error_code' => $exception->errorCode(),
                    'message' => $safeMessage,
                    'errors' => [[
                        'code' => $exception->errorCode(),
                        'message' => $safeMessage,
                    ]],
                ]);
            } catch (Throwable) {
                // Preserve the platform failure if the draft changed concurrently.
            }
            $this->applyAuthorizationFailure($merchantId, $connectionId, $exception, $safeMessage);
            throw $exception;
        } catch (Throwable $exception) {
            $safeMessage = $this->safeMessage($exception, '平台预检暂未完成，请稍后重试。');
            try {
                $this->publications->recordPreflight($merchantId, $publicationId, false, [
                    'status' => 'failed',
                    'error_code' => 'upstream_unavailable',
                    'message' => $safeMessage,
                    'errors' => [[
                        'code' => 'upstream_unavailable',
                        'message' => $safeMessage,
                    ]],
                ]);
            } catch (Throwable) {
                // Preserve the original exception if the draft changed concurrently.
            }
            throw $exception;
        }
    }

    /** @return list<array{code:string,field?:string,message:string}> */
    private function validatedErrors(mixed $errors): array
    {
        if (!is_array($errors) || !array_is_list($errors)) {
            throw new DomainException('平台预检错误列表格式无效。');
        }
        $validated = [];
        foreach ($errors as $error) {
            if (!is_array($error)) {
                throw new DomainException('平台预检错误项格式无效。');
            }
            $code = trim((string) ($error['code'] ?? ''));
            $message = trim((string) ($error['message'] ?? ''));
            if ($code === ''
                || strlen($code) > 60
                || preg_match('/\A[a-z0-9][a-z0-9_.:-]*\z/', $code) !== 1
                || $message === '') {
                throw new DomainException('平台预检错误项缺少安全错误码或说明。');
            }
            $item = ['code' => $code, 'message' => $message];
            $field = trim((string) ($error['field'] ?? ''));
            if ($field !== '') {
                $item['field'] = $field;
            }
            $validated[] = $item;
        }

        return $validated;
    }

    private function applyAuthorizationFailure(
        int $merchantId,
        int $connectionId,
        CommercePlatformOperationException $exception,
        string $safeMessage,
    ): void {
        $status = match ($exception->errorCode()) {
            'authorization_expired' => 'expired',
            'permission_denied' => 'permission_changed',
            default => null,
        };
        if ($status === null) {
            return;
        }
        try {
            $this->connections->markAuthorizationIssue(
                $merchantId,
                $connectionId,
                $status,
                $exception->errorCode(),
                $safeMessage
            );
        } catch (Throwable) {
            // A concurrent revoke or reauthorization must not hide the original platform failure.
        }
    }

    private function safeMessage(Throwable $exception, string $fallback): string
    {
        $safe = $this->sanitizer->sanitize(['message' => $exception->getMessage()]);

        return trim((string) ($safe['message'] ?? '')) ?: $fallback;
    }
}
