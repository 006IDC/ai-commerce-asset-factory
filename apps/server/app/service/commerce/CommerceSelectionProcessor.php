<?php

declare(strict_types=1);

namespace app\service\commerce;

use app\contract\SelectionProviderInterface;
use DomainException;
use Throwable;

final class CommerceSelectionProcessor
{
    public function __construct(
        private readonly CommerceSelectionRunRepository $runs,
        private readonly CommerceSelectionPlanRepository $plans,
        private readonly CommerceEvidenceRepository $evidence,
        private readonly CommerceSelectionScorer $scorer,
        private readonly SelectionProviderInterface $provider,
        private readonly CommerceAuditSanitizer $sanitizer,
    ) {
    }

    /** @return array{status:string,candidate_count:int,rejected_count:int,pages:int} */
    public function process(array $claimedRun, int $maxPages = 20): array
    {
        $runId = (int) ($claimedRun['id'] ?? 0);
        $merchantId = (int) ($claimedRun['merchant_id'] ?? 0);
        $planId = (int) ($claimedRun['plan_id'] ?? 0);
        if ($runId <= 0 || $merchantId <= 0 || $planId <= 0
            || (string) ($claimedRun['status'] ?? '') !== 'running') {
            throw new DomainException('选品处理器只接受已领取的有效运行。');
        }
        $maxPages = max(1, min(100, $maxPages));
        $plan = $this->plans->plan($merchantId, $planId);
        if ((string) $plan['status'] !== 'active'
            || (int) $plan['version'] !== (int) $claimedRun['plan_version']) {
            throw new DomainException('选品运行引用的计划已经暂停或替换。');
        }
        $connectionId = (int) ($plan['connection_id'] ?? 0);
        if ($connectionId <= 0) {
            throw new DomainException('选品计划没有有效店铺连接。');
        }

        $checkpoint = json_decode((string) ($claimedRun['checkpoint_json'] ?? '{}'), true);
        $checkpoint = is_array($checkpoint) ? $checkpoint : [];
        $snapshotIds = is_array($checkpoint['snapshot_ids'] ?? null)
            ? array_values(array_map('intval', $checkpoint['snapshot_ids']))
            : [];
        $scheduledWindow = is_array($checkpoint['scheduled_window'] ?? null)
            ? $checkpoint['scheduled_window']
            : [];
        if ($snapshotIds === [] || $scheduledWindow === []) {
            throw new DomainException('选品运行丢失了不可变快照或调度时间窗。');
        }
        $cursor = isset($checkpoint['provider_cursor']) && $checkpoint['provider_cursor'] !== ''
            ? (string) $checkpoint['provider_cursor']
            : null;
        $candidateCount = max(0, (int) ($claimedRun['candidate_count'] ?? 0));
        $rejectedCount = max(0, (int) ($checkpoint['rejected_items'] ?? 0));
        $processedItems = max(0, (int) ($checkpoint['processed_items'] ?? 0));
        $limit = max(1, (int) $plan['daily_candidate_limit']);
        $pages = 0;

        try {
            while ($pages < $maxPages && $candidateCount < $limit) {
                $page = $this->provider->search($merchantId, $connectionId, [
                    'categories' => $plan['category_refs'],
                    'data_sources' => $plan['data_sources'],
                    'snapshot_ids' => $snapshotIds,
                    'scheduled_window' => $scheduledWindow,
                    'cursor' => $cursor,
                    'page_size' => min(50, $limit - $candidateCount),
                ]);
                if (!is_array($page['items'] ?? null)
                    || !array_key_exists('next_cursor', $page)
                    || ($page['next_cursor'] !== null && !is_string($page['next_cursor']))) {
                    throw new DomainException('选品数据源返回了不完整的分页合同。');
                }
                $nextCursor = $page['next_cursor'] === null || trim($page['next_cursor']) === ''
                    ? null
                    : trim($page['next_cursor']);
                if ($nextCursor !== null && $nextCursor === $cursor) {
                    throw new DomainException('选品数据源返回了重复游标，已停止循环。');
                }

                foreach ($page['items'] as $item) {
                    if ($candidateCount >= $limit) {
                        break;
                    }
                    if (!is_array($item)
                        || !is_array($item['features'] ?? null)
                        || !is_array($item['gates'] ?? null)) {
                        throw new DomainException('选品数据源返回了无效候选。');
                    }
                    $score = $this->scorer->score($item['features'], $item['gates'], $plan['scoring_policy']);
                    $this->evidence->recordCandidate(
                        $merchantId,
                        $connectionId,
                        (int) ($item['snapshot_id'] ?? 0),
                        $item,
                        $score,
                        $runId
                    );
                    $candidateCount++;
                    $processedItems++;
                    if (!$score['eligible']) {
                        $rejectedCount++;
                    }
                }
                $pages++;
                $cursor = $nextCursor;
                $checkpoint['provider_cursor'] = $cursor;
                $checkpoint['processed_items'] = $processedItems;
                $checkpoint['rejected_items'] = $rejectedCount;
                $now = date('Y-m-d H:i:s');
                $this->runs->checkpoint($runId, $checkpoint, $candidateCount, $now);
                if ($cursor === null || $candidateCount >= $limit) {
                    $this->runs->completeForReview($runId, $candidateCount, $now);

                    return [
                        'status' => 'review_required',
                        'candidate_count' => $candidateCount,
                        'rejected_count' => $rejectedCount,
                        'pages' => $pages,
                    ];
                }
            }

            $this->runs->defer($runId, $checkpoint, $candidateCount, date('Y-m-d H:i:s'));

            return [
                'status' => 'queued',
                'candidate_count' => $candidateCount,
                'rejected_count' => $rejectedCount,
                'pages' => $pages,
            ];
        } catch (Throwable $exception) {
            $safe = $this->sanitizer->sanitize(['message' => $exception->getMessage()]);
            try {
                $this->runs->fail(
                    $runId,
                    'provider_failure',
                    trim((string) ($safe['message'] ?? '选品数据处理失败。')) ?: '选品数据处理失败。',
                    date('Y-m-d H:i:s')
                );
            } catch (Throwable) {
                // Preserve the original exception if another worker already finalized the run.
            }
            throw $exception;
        }
    }
}
