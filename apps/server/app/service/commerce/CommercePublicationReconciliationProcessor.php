<?php

declare(strict_types=1);

namespace app\service\commerce;

use app\contract\ListingPublisherInterface;
use DomainException;
use Throwable;

final class CommercePublicationReconciliationProcessor
{
    private const PENDING_DELAY_SECONDS = 60;
    private const ERROR_DELAY_SECONDS = 300;

    public function __construct(
        private readonly CommercePublicationRepository $publications,
        private readonly CommerceConnectionRepository $connections,
        private readonly CommerceStateMachine $states,
        private readonly ListingPublisherInterface $publisher,
        private readonly CommerceAuditSanitizer $sanitizer,
    ) {
    }

    public function process(array $claimedPublication, string $now): array
    {
        $currentStatus = (string) ($claimedPublication['status'] ?? '');
        if (!in_array($currentStatus, ['result_unknown', 'submitted', 'reviewing'], true)
            || empty($claimedPublication['heartbeat_at'])) {
            throw new DomainException('平台回读处理器只接受已领取且带心跳的发布记录。');
        }
        $merchantId = (int) $claimedPublication['merchant_id'];
        $connectionId = (int) $claimedPublication['connection_id'];
        $publicationId = (int) $claimedPublication['id'];
        $reference = [
            'client_request_id' => (string) $claimedPublication['client_request_id'],
            'idempotency_key' => (string) $claimedPublication['idempotency_key'],
        ];
        $externalListingId = trim((string) ($claimedPublication['external_listing_id'] ?? ''));
        $platformRequestId = trim((string) ($claimedPublication['platform_request_id'] ?? ''));
        if ($externalListingId !== '') {
            $reference['external_listing_id'] = $externalListingId;
        }
        if ($platformRequestId !== '') {
            $reference['platform_request_id'] = $platformRequestId;
        }

        try {
            $result = $this->publisher->status($merchantId, $connectionId, $reference);
            $status = trim((string) ($result['status'] ?? ''));
            if (!in_array($status, [
                'not_found', 'result_unknown', 'submitted', 'reviewing', 'listed', 'rejected', 'offline',
            ], true)) {
                throw new DomainException('平台回读返回了不受支持的状态。');
            }
            $returnedExternalId = trim((string) ($result['external_listing_id'] ?? ''));
            $returnedRequestId = trim((string) ($result['request_id'] ?? ''));
            if ($externalListingId !== ''
                && $returnedExternalId !== ''
                && !hash_equals($externalListingId, $returnedExternalId)) {
                throw new DomainException('平台回读返回了其他商品标识，已拒绝写入。');
            }
            if ($platformRequestId !== ''
                && $returnedRequestId !== ''
                && !hash_equals($platformRequestId, $returnedRequestId)) {
                throw new DomainException('平台回读返回了其他请求标识，已拒绝写入。');
            }
            $resolvedExternalId = $returnedExternalId !== '' ? $returnedExternalId : $externalListingId;
            $resolvedRequestId = $returnedRequestId !== '' ? $returnedRequestId : $platformRequestId;
            if (in_array($status, ['not_found', 'result_unknown'], true) || $status === $currentStatus) {
                return $this->defer(
                    $merchantId,
                    $publicationId,
                    $now,
                    self::PENDING_DELAY_SECONDS,
                    [
                        'source' => 'official_status_readback',
                        'platform_status' => $status,
                        'message' => trim((string) ($result['message'] ?? '')),
                    ]
                );
            }
            if (!$this->states->canTransition('publication', $currentStatus, $status)) {
                return $this->defer(
                    $merchantId,
                    $publicationId,
                    $now,
                    self::PENDING_DELAY_SECONDS,
                    [
                        'source' => 'official_status_readback',
                        'platform_status' => $status,
                        'error_code' => 'out_of_order_status_ignored',
                    ]
                );
            }

            return $this->publications->reconcile(
                $merchantId,
                $publicationId,
                $status,
                $resolvedRequestId !== '' ? $resolvedRequestId : null,
                $resolvedExternalId !== '' ? $resolvedExternalId : null,
                [
                    'source' => 'official_status_readback',
                    'message' => trim((string) ($result['message'] ?? '')),
                ],
                $now,
                in_array($status, ['submitted', 'reviewing'], true)
                    ? $this->after($now, self::PENDING_DELAY_SECONDS)
                    : null
            );
        } catch (CommercePlatformOperationException $exception) {
            $safeMessage = $this->safeMessage($exception, '平台状态暂时无法回读。');
            $this->applyAuthorizationFailure($merchantId, $connectionId, $exception, $safeMessage);
            try {
                $this->defer($merchantId, $publicationId, $now, self::ERROR_DELAY_SECONDS, [
                    'source' => 'official_status_readback',
                    'error_code' => $exception->errorCode(),
                    'message' => $safeMessage,
                ]);
            } catch (Throwable) {
                // Preserve the platform exception if another worker finalized the row.
            }
            throw $exception;
        } catch (Throwable $exception) {
            $safeMessage = $this->safeMessage($exception, '平台状态暂时无法回读。');
            try {
                $this->defer($merchantId, $publicationId, $now, self::ERROR_DELAY_SECONDS, [
                    'source' => 'official_status_readback',
                    'error_code' => 'upstream_unavailable',
                    'message' => $safeMessage,
                ]);
            } catch (Throwable) {
                // Preserve the original exception if another worker finalized the row.
            }
            throw $exception;
        }
    }

    private function defer(
        int $merchantId,
        int $publicationId,
        string $now,
        int $delaySeconds,
        array $details,
    ): array {
        return $this->publications->deferReconciliation(
            $merchantId,
            $publicationId,
            $this->after($now, $delaySeconds),
            $details,
            $now
        );
    }

    private function after(string $now, int $seconds): string
    {
        $timestamp = strtotime($now);

        return date('Y-m-d H:i:s', ($timestamp === false ? time() : $timestamp) + $seconds);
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
