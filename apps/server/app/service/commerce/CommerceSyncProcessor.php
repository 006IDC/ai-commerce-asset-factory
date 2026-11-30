<?php

declare(strict_types=1);

namespace app\service\commerce;

use app\contract\ShopDataReaderInterface;
use DomainException;
use Throwable;

final class CommerceSyncProcessor
{
    public function __construct(
        private readonly CommerceSyncRepository $runs,
        private readonly CommerceEvidenceRepository $evidence,
        private readonly CommerceConnectionRepository $connections,
        private readonly ShopDataReaderInterface $reader,
        private readonly CommerceAuditSanitizer $sanitizer,
    ) {
    }

    /** @return array{status:string,record_count:int,pages:int} */
    public function process(array $claimedRun, int $maxPages = 20): array
    {
        $runId = (int) ($claimedRun['id'] ?? 0);
        $merchantId = (int) ($claimedRun['merchant_id'] ?? 0);
        $connectionId = (int) ($claimedRun['connection_id'] ?? 0);
        $dataset = trim((string) ($claimedRun['dataset'] ?? ''));
        if ($runId <= 0 || $merchantId <= 0 || $connectionId <= 0 || $dataset === ''
            || (string) ($claimedRun['status'] ?? '') !== 'running') {
            throw new DomainException('同步处理器只接受已领取的有效任务。');
        }
        $maxPages = max(1, min(100, $maxPages));
        $checkpoint = json_decode((string) ($claimedRun['checkpoint_json'] ?? '{}'), true);
        $checkpoint = is_array($checkpoint) ? $checkpoint : [];
        $recordCount = max(0, (int) ($claimedRun['record_count'] ?? 0));
        $pages = 0;

        try {
            while ($pages < $maxPages) {
                $page = $this->reader->readPage(
                    $merchantId,
                    $connectionId,
                    $dataset,
                    [
                        'from' => $claimedRun['window_from'] ?? null,
                        'to' => $claimedRun['window_to'] ?? null,
                    ],
                    $checkpoint
                );
                if (!is_array($page['records'] ?? null)
                    || !is_array($page['next_checkpoint'] ?? null)
                    || !is_bool($page['complete'] ?? null)) {
                    throw new DomainException('同步读取器返回了不完整的分页合同。');
                }
                foreach ($page['records'] as $record) {
                    if (!is_array($record)) {
                        throw new DomainException('同步读取器返回了无效记录。');
                    }
                    $this->evidence->storeSnapshot(
                        $merchantId,
                        $connectionId,
                        $runId,
                        $dataset,
                        (string) ($record['source_record_id'] ?? ''),
                        (string) ($record['collected_at'] ?? ''),
                        is_array($record['record'] ?? null) ? $record['record'] : [],
                        is_array($record['provenance'] ?? null) ? $record['provenance'] : []
                    );
                    $recordCount++;
                }
                $pages++;
                $checkpoint = $page['next_checkpoint'];
                $now = date('Y-m-d H:i:s');
                $this->runs->checkpoint($runId, $checkpoint, $recordCount, $now);
                if ($page['complete']) {
                    $this->runs->complete($runId, $recordCount, $now);

                    return ['status' => 'completed', 'record_count' => $recordCount, 'pages' => $pages];
                }
            }

            $this->runs->defer($runId, $checkpoint, $recordCount, date('Y-m-d H:i:s'));

            return ['status' => 'queued', 'record_count' => $recordCount, 'pages' => $pages];
        } catch (CommercePlatformOperationException $exception) {
            $safeMessage = $this->safeMessage($exception);
            $this->applyAuthorizationFailure($merchantId, $connectionId, $exception, $safeMessage);
            try {
                $this->runs->fail(
                    $runId,
                    $exception->errorCode(),
                    $safeMessage,
                    date('Y-m-d H:i:s')
                );
            } catch (Throwable) {
                // Preserve the adapter exception if another worker already finalized the row.
            }
            throw $exception;
        } catch (Throwable $exception) {
            $safe = $this->sanitizer->sanitize(['message' => $exception->getMessage()]);
            try {
                $this->runs->fail(
                    $runId,
                    'provider_failure',
                    trim((string) ($safe['message'] ?? '同步读取失败。')) ?: '同步读取失败。',
                    date('Y-m-d H:i:s')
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

        return trim((string) ($safe['message'] ?? '')) ?: '平台读取失败，请稍后处理。';
    }
}
