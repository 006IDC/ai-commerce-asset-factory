<?php

declare(strict_types=1);

namespace app\service\commerce;

use app\contract\ListingPublisherInterface;
use DomainException;
use Throwable;

final class CommercePublicationProcessor
{
    public function __construct(
        private readonly CommercePublicationRepository $publications,
        private readonly CommerceConnectionRepository $connections,
        private readonly ListingPublisherInterface $publisher,
        private readonly CommerceAuditSanitizer $sanitizer,
    ) {
    }

    public function process(array $claimedPublication, string $now): array
    {
        if ((string) ($claimedPublication['status'] ?? '') !== 'submitting'
            || (int) ($claimedPublication['attempts'] ?? 0) <= 0
            || empty($claimedPublication['heartbeat_at'])) {
            throw new DomainException('发布处理器只接受已领取且带心跳的 L2 任务。');
        }
        $merchantId = (int) $claimedPublication['merchant_id'];
        $connectionId = (int) $claimedPublication['connection_id'];
        $publicationId = (int) $claimedPublication['id'];
        $listing = (array) ($claimedPublication['platform_payload'] ?? []);
        $listing += [
            'dossier_id' => (string) $claimedPublication['dossier_id'],
            'dossier_version' => (int) $claimedPublication['dossier_version'],
            'publish_mode' => (string) $claimedPublication['publish_mode'],
            'client_request_id' => (string) $claimedPublication['client_request_id'],
            'normalized_payload_hash' => (string) $claimedPublication['normalized_payload_hash'],
        ];

        try {
            $result = $this->publisher->publish($merchantId, $connectionId, $listing);
            $status = trim((string) ($result['status'] ?? ''));
            $requestId = trim((string) ($result['request_id'] ?? ''));
            $externalId = trim((string) ($result['external_listing_id'] ?? ''));
            if ($status === 'result_unknown') {
                return $this->publications->markResultUnknown(
                    $merchantId,
                    $publicationId,
                    $requestId !== '' ? $requestId : null,
                    '平台提交结果未知，必须先查询原请求终态。',
                    $now
                );
            }
            if (!in_array($status, ['submitted', 'reviewing', 'listed', 'rejected'], true)) {
                throw new DomainException('发布器返回了不受支持的状态。');
            }
            $submitted = $this->publications->markSubmitted(
                $merchantId,
                $publicationId,
                $requestId,
                $externalId !== '' ? $externalId : null,
                $now
            );
            if ($status === 'submitted') {
                return $submitted;
            }

            return $this->publications->reconcile(
                $merchantId,
                $publicationId,
                $status,
                $requestId !== '' ? $requestId : null,
                $externalId !== '' ? $externalId : null,
                ['source' => 'publish_response'],
                $now
            );
        } catch (CommercePlatformOperationException $exception) {
            $safeMessage = $this->safeMessage($exception);
            $this->applyAuthorizationFailure($merchantId, $connectionId, $exception, $safeMessage);
            try {
                if ($exception->resultUnknown()) {
                    $this->publications->markResultUnknown(
                        $merchantId,
                        $publicationId,
                        $exception->requestId(),
                        $safeMessage,
                        $now
                    );
                } else {
                    $this->publications->markSubmissionRejected(
                        $merchantId,
                        $publicationId,
                        $exception->errorCode(),
                        $safeMessage,
                        $exception->requestId(),
                        $now
                    );
                }
            } catch (Throwable) {
                // Preserve the adapter exception if another worker already finalized the row.
            }
            throw $exception;
        } catch (Throwable $exception) {
            $safe = $this->sanitizer->sanitize(['message' => $exception->getMessage()]);
            try {
                $this->publications->markResultUnknown(
                    $merchantId,
                    $publicationId,
                    null,
                    trim((string) ($safe['message'] ?? '')) ?: '发布调用中断，结果必须先回读。',
                    $now
                );
            } catch (Throwable) {
                // Preserve the original exception if another worker already finalized the row.
            }
            throw $exception;
        }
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
        if ($status !== null) {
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
    }

    private function safeMessage(Throwable $exception): string
    {
        $safe = $this->sanitizer->sanitize(['message' => $exception->getMessage()]);

        return trim((string) ($safe['message'] ?? '')) ?: '平台提交失败，请重新预检。';
    }
}
