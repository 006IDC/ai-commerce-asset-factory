<?php

declare(strict_types=1);

namespace app\service\commerce;

use app\contract\SelectionProviderInterface;
use DomainException;
use InvalidArgumentException;
use think\facade\Db;

/**
 * Reads only pre-normalized selection candidates from immutable Studio
 * snapshots. External adapters own normalization; this provider never derives
 * rankings, metrics or product facts from unrelated fields.
 */
final class CommerceSnapshotSelectionProvider implements SelectionProviderInterface
{
    public function search(int $merchantId, int $connectionId, array $criteria): array
    {
        $snapshotIds = array_values(array_unique(array_map('intval', (array) ($criteria['snapshot_ids'] ?? []))));
        if ($merchantId <= 0 || $connectionId <= 0 || $snapshotIds === [] || min($snapshotIds) <= 0) {
            throw new InvalidArgumentException('选品快照边界不完整。');
        }
        $categories = array_values(array_filter(array_map(
            static fn (mixed $value): string => trim((string) $value),
            (array) ($criteria['categories'] ?? [])
        )));
        $window = (array) ($criteria['scheduled_window'] ?? []);
        foreach (['from', 'to', 'timezone'] as $field) {
            if (trim((string) ($window[$field] ?? '')) === '') {
                throw new InvalidArgumentException('选品运行缺少已冻结的时间窗。');
            }
        }
        $offset = $this->offset($criteria['cursor'] ?? null);
        $pageSize = max(1, min(50, (int) ($criteria['page_size'] ?? 20)));

        $rows = Db::name('commerce_data_snapshots')
            ->where('merchant_id', $merchantId)
            ->where('connection_id', $connectionId)
            ->whereIn('id', $snapshotIds)
            ->order('id', 'asc')
            ->select()
            ->toArray();
        if (count($rows) !== count($snapshotIds)) {
            throw new DomainException('选品快照存在跨商户、跨店铺或已删除记录。');
        }

        $items = [];
        foreach ($rows as $row) {
            $record = json_decode((string) ($row['record_json'] ?? '{}'), true);
            $candidate = is_array($record) && is_array($record['selection_candidate'] ?? null)
                ? $record['selection_candidate']
                : null;
            if ($candidate === null) {
                continue;
            }
            $category = trim((string) ($candidate['category_ref'] ?? ''));
            if ($categories !== [] && !in_array($category, $categories, true)) {
                continue;
            }
            foreach (['title', 'category_ref', 'methodology', 'source_type'] as $field) {
                if (trim((string) ($candidate[$field] ?? '')) === '') {
                    throw new DomainException("已授权数据中的选品候选缺少 {$field}。");
                }
            }
            foreach (['metrics', 'evidence', 'features', 'gates'] as $field) {
                if (!is_array($candidate[$field] ?? null)) {
                    throw new DomainException("已授权数据中的选品候选缺少 {$field}。");
                }
            }
            $items[] = [
                'snapshot_id' => (int) $row['id'],
                'source' => [
                    'type' => trim((string) $candidate['source_type']),
                    'dataset' => (string) $row['dataset'],
                    'record_id' => (string) $row['source_record_id'],
                ],
                'collected_at' => (string) $row['collected_at'],
                'metric_window' => [
                    'from' => (string) $window['from'],
                    'to' => (string) $window['to'],
                    'timezone' => (string) $window['timezone'],
                ],
                'methodology' => trim((string) $candidate['methodology']),
                'title' => trim((string) $candidate['title']),
                'category_ref' => $category,
                'metrics' => $candidate['metrics'],
                'evidence' => array_values($candidate['evidence']),
                'supply_status' => 'needs_supply',
                'features' => $candidate['features'],
                'gates' => $candidate['gates'],
            ];
        }

        $page = array_slice($items, $offset, $pageSize);
        $nextOffset = $offset + count($page);

        return [
            'items' => $page,
            'next_cursor' => $nextOffset < count($items) ? (string) $nextOffset : null,
        ];
    }

    public function detail(int $merchantId, int $connectionId, string $externalProductId): array
    {
        throw new DomainException('候选详情必须从已记录的选品运行和不可变快照读取。');
    }

    private function offset(mixed $cursor): int
    {
        if ($cursor === null || $cursor === '') {
            return 0;
        }
        if ((!is_int($cursor) && !ctype_digit((string) $cursor)) || (int) $cursor < 0) {
            throw new InvalidArgumentException('选品分页游标无效。');
        }

        return (int) $cursor;
    }
}
