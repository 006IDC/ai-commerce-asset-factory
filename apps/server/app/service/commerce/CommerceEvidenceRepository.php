<?php

declare(strict_types=1);

namespace app\service\commerce;

use app\support\Web;
use DomainException;
use InvalidArgumentException;
use think\facade\Db;

final class CommerceEvidenceRepository
{
    public function __construct(
        private readonly CommerceEvidenceGuard $guard,
        private readonly CommerceStateMachine $states,
    ) {
    }

    public function storeSnapshot(
        int $merchantId,
        int $connectionId,
        int $syncRunId,
        string $dataset,
        string $sourceRecordId,
        string $collectedAt,
        array $record,
        array $provenance,
    ): array {
        $dataset = $this->required($dataset, 'dataset');
        $sourceRecordId = $this->required($sourceRecordId, 'source_record_id');
        $collectedAt = $this->required($collectedAt, 'collected_at');
        if ($record === [] || $provenance === []) {
            throw new InvalidArgumentException('数据快照必须包含原始记录和来源证明。');
        }
        $run = Db::name('commerce_sync_runs')
            ->where('id', $syncRunId)
            ->where('merchant_id', $merchantId)
            ->where('connection_id', $connectionId)
            ->find();
        if (!$run || (string) $run['dataset'] !== $dataset || (string) $run['status'] !== 'running') {
            throw new DomainException('只有当前商户正在执行的同数据集同步任务可以写入快照。');
        }

        $recordHash = CanonicalPayload::hash($record);
        $snapshotKey = CanonicalPayload::hash([
            'merchant_id' => $merchantId,
            'connection_id' => $connectionId,
            'sync_run_id' => $syncRunId,
            'dataset' => $dataset,
            'source_record_id' => $sourceRecordId,
            'collected_at' => $collectedAt,
        ]);
        $existing = Db::name('commerce_data_snapshots')->where('snapshot_key', $snapshotKey)->find();
        if ($existing) {
            if ((int) $existing['merchant_id'] !== $merchantId
                || (int) $existing['connection_id'] !== $connectionId
                || (int) $existing['sync_run_id'] !== $syncRunId
                || !hash_equals((string) $existing['record_hash'], $recordHash)
                || !hash_equals((string) $existing['provenance_json'], CanonicalPayload::json($provenance))) {
                throw new DomainException('相同快照键对应了不同数据，已拒绝覆盖原始证据。');
            }

            return $this->snapshot($merchantId, (int) $existing['id']);
        }

        $id = (int) Db::name('commerce_data_snapshots')->insertGetId([
            'merchant_id' => $merchantId,
            'connection_id' => $connectionId,
            'sync_run_id' => $syncRunId,
            'snapshot_key' => $snapshotKey,
            'dataset' => $dataset,
            'source_record_id' => $sourceRecordId,
            'record_hash' => $recordHash,
            'collected_at' => $collectedAt,
            'record_json' => CanonicalPayload::json($record),
            'provenance_json' => CanonicalPayload::json($provenance),
            'created_at' => Web::now(),
        ]);

        return $this->snapshot($merchantId, $id);
    }

    public function recordCandidate(
        int $merchantId,
        ?int $connectionId,
        ?int $snapshotId,
        array $candidate,
        array $score = [],
        ?int $selectionRunId = null,
    ): array {
        $errors = $this->guard->candidateErrors($candidate);
        if ($errors !== []) {
            throw new InvalidArgumentException('选品候选证据不完整：' . implode(', ', $errors));
        }
        if ($snapshotId !== null) {
            $snapshot = $this->ownedSnapshot($merchantId, $snapshotId);
            if ($connectionId === null || (int) $snapshot['connection_id'] !== $connectionId) {
                throw new DomainException('选品候选引用的数据快照与店铺连接不一致。');
            }
            if ((string) $snapshot['dataset'] !== (string) $candidate['source']['dataset']
                || (string) $snapshot['source_record_id'] !== (string) $candidate['source']['record_id']) {
                throw new DomainException('选品候选来源与原始数据快照不一致。');
            }
        } elseif ((string) $candidate['source']['type'] === 'official_api') {
            throw new DomainException('官方接口候选必须关联不可变数据快照。');
        }
        if ($connectionId !== null) {
            $connection = Db::name('commerce_shop_connections')
                ->where('id', $connectionId)
                ->where('merchant_id', $merchantId)
                ->find();
            if (!$connection) {
                throw new DomainException('选品候选引用的店铺连接不存在或不属于当前商户。');
            }
        }
        if ($selectionRunId !== null) {
            if ($snapshotId === null || $connectionId === null) {
                throw new DomainException('选品运行产生的候选必须关联计划批准的数据快照和店铺连接。');
            }
            $run = Db::name('commerce_selection_runs')->alias('r')
                ->join('commerce_selection_plans p', 'p.id = r.plan_id')
                ->where('r.id', $selectionRunId)
                ->where('r.merchant_id', $merchantId)
                ->where('r.status', 'running')
                ->field('r.*,p.connection_id,p.connection_epoch')
                ->find();
            if (!$run || (int) $run['connection_id'] !== $connectionId) {
                throw new DomainException('选品候选不能写入跨商户、跨店铺或非运行中的选品任务。');
            }
            $checkpoint = json_decode((string) ($run['checkpoint_json'] ?? '{}'), true);
            $approvedSnapshots = is_array($checkpoint) && is_array($checkpoint['snapshot_ids'] ?? null)
                ? array_map('intval', $checkpoint['snapshot_ids'])
                : [];
            if (!in_array($snapshotId, $approvedSnapshots, true)) {
                throw new DomainException('选品候选引用了计划运行未批准的数据快照。');
            }
        }

        $candidateKey = CanonicalPayload::hash([
            'merchant_id' => $merchantId,
            'selection_run_id' => $selectionRunId,
            'source' => $candidate['source'],
            'category_ref' => $candidate['category_ref'],
            'metric_window' => $candidate['metric_window'],
        ]);
        $stored = [
            'merchant_id' => $merchantId,
            'connection_id' => $connectionId,
            'snapshot_id' => $snapshotId,
            'selection_run_id' => $selectionRunId,
            'candidate_key' => $candidateKey,
            'source_type' => trim((string) $candidate['source']['type']),
            'dataset' => trim((string) $candidate['source']['dataset']),
            'source_record_id' => trim((string) $candidate['source']['record_id']),
            'title' => trim((string) $candidate['title']),
            'category_ref' => trim((string) $candidate['category_ref']),
            'collected_at' => trim((string) $candidate['collected_at']),
            'metric_from' => trim((string) $candidate['metric_window']['from']),
            'metric_to' => trim((string) $candidate['metric_window']['to']),
            'metric_timezone' => trim((string) $candidate['metric_window']['timezone']),
            'methodology' => trim((string) $candidate['methodology']),
            'metrics_json' => CanonicalPayload::json($candidate['metrics']),
            'evidence_json' => CanonicalPayload::json($candidate['evidence']),
            'score_json' => CanonicalPayload::json($score),
            'matched_supply_item_id' => null,
            'supply_status' => ($score['eligible'] ?? true) === false ? 'not_applicable' : 'needs_supply',
            'status' => ($score['eligible'] ?? true) === false ? 'rejected' : 'needs_supply',
        ];
        $existing = Db::name('commerce_selection_candidates')->where('candidate_key', $candidateKey)->find();
        if ($existing) {
            foreach (array_diff_key($stored, ['status' => true, 'supply_status' => true, 'matched_supply_item_id' => true]) as $field => $value) {
                if ((string) ($existing[$field] ?? '') !== (string) ($value ?? '')) {
                    throw new DomainException('相同选品候选键对应了不同证据，已拒绝覆盖。');
                }
            }

            return $this->candidate($merchantId, (int) $existing['id']);
        }

        $this->states->assertTransition('candidate', 'discovered', (string) $stored['status']);
        $now = Web::now();
        $id = (int) Db::name('commerce_selection_candidates')->insertGetId($stored + [
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->candidate($merchantId, $id);
    }

    public function matchSupply(int $merchantId, int $candidateId, int $supplyItemId): array
    {
        return Db::transaction(function () use ($merchantId, $candidateId, $supplyItemId): array {
            $candidate = $this->ownedCandidate($merchantId, $candidateId, true);
            $supply = Db::name('commerce_supply_items')
                ->where('id', $supplyItemId)
                ->where('merchant_id', $merchantId)
                ->where('status', 'active')
                ->whereIn('qualification_status', ['verified', 'not_required'])
                ->find();
            if (!$supply) {
                throw new DomainException('只有资质已核对或已确认无需额外资质的有效货源版本可以匹配。');
            }
            if ((string) $candidate['category_ref'] !== (string) $supply['category_ref']) {
                throw new DomainException('选品候选与货源类目不一致。');
            }
            $this->states->assertTransition('candidate', (string) $candidate['status'], 'supply_matched');
            Db::name('commerce_selection_candidates')->where('id', $candidateId)->update([
                'status' => 'supply_matched',
                'supply_status' => 'supply_matched',
                'matched_supply_item_id' => $supplyItemId,
                'updated_at' => Web::now(),
            ]);

            return $this->candidate($merchantId, $candidateId);
        });
    }

    public function candidate(int $merchantId, int $candidateId): array
    {
        return $this->decodeCandidate($this->ownedCandidate($merchantId, $candidateId));
    }

    /** @return list<array> */
    public function candidates(int $merchantId, ?string $status = null, int $limit = 100): array
    {
        $query = Db::name('commerce_selection_candidates')->where('merchant_id', $merchantId);
        $status = trim((string) $status);
        if ($status !== '') {
            $query->where('status', $status);
        }
        $rows = $query->order('id', 'desc')->limit(max(1, min(200, $limit)))->select()->toArray();

        return array_map(fn (array $row): array => $this->decodeCandidate($row), $rows);
    }

    public function snapshot(int $merchantId, int $snapshotId): array
    {
        $row = $this->ownedSnapshot($merchantId, $snapshotId);
        $row['record'] = $this->decode((string) $row['record_json'], []);
        $row['provenance'] = $this->decode((string) $row['provenance_json'], []);
        unset($row['record_json'], $row['provenance_json']);

        return $row;
    }

    private function ownedSnapshot(int $merchantId, int $snapshotId): array
    {
        $row = Db::name('commerce_data_snapshots')
            ->where('id', $snapshotId)
            ->where('merchant_id', $merchantId)
            ->find();
        if (!$row) {
            throw new DomainException('数据快照不存在或不属于当前商户。');
        }

        return $row;
    }

    private function ownedCandidate(int $merchantId, int $candidateId, bool $lock = false): array
    {
        $query = Db::name('commerce_selection_candidates')
            ->where('id', $candidateId)
            ->where('merchant_id', $merchantId);
        if ($lock) {
            $query->lock(true);
        }
        $row = $query->find();
        if (!$row) {
            throw new DomainException('选品候选不存在或不属于当前商户。');
        }

        return $row;
    }

    private function decodeCandidate(array $row): array
    {
        foreach (['metrics', 'evidence', 'score'] as $field) {
            $row[$field] = $this->decode((string) $row[$field . '_json'], []);
            unset($row[$field . '_json']);
        }
        $row['source'] = [
            'type' => $row['source_type'],
            'dataset' => $row['dataset'],
            'record_id' => $row['source_record_id'],
        ];
        $row['metric_window'] = [
            'from' => $row['metric_from'],
            'to' => $row['metric_to'],
            'timezone' => $row['metric_timezone'],
        ];

        return $row;
    }

    private function decode(string $json, array $fallback): array
    {
        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : $fallback;
    }

    private function required(string $value, string $field): string
    {
        $value = trim($value);
        if ($value === '') {
            throw new InvalidArgumentException("{$field} 不能为空。");
        }

        return $value;
    }
}
