<?php

declare(strict_types=1);

namespace app\service\commerce;

use app\support\Web;
use DomainException;
use InvalidArgumentException;
use think\facade\Db;

final class CommerceSelectionRunRepository
{
    public function __construct(
        private readonly CommerceIdempotency $idempotency,
        private readonly CommerceStateMachine $states,
    ) {
    }

    public function queue(
        int $merchantId,
        int $planId,
        array $snapshotIds,
        array $scheduledWindow,
        ?string $availableAt = null,
    ): array {
        if ($merchantId <= 0 || $planId <= 0) {
            throw new InvalidArgumentException('选品运行必须绑定有效商户和计划。');
        }
        $snapshotIds = $this->snapshotIds($snapshotIds);
        $scheduledWindow = $this->scheduledWindow($scheduledWindow);
        $plan = Db::name('commerce_selection_plans')
            ->where('id', $planId)
            ->where('merchant_id', $merchantId)
            ->where('status', 'active')
            ->find();
        if (!$plan) {
            throw new DomainException('只有当前商户的活动选品计划可以创建运行。');
        }
        $connectionId = (int) ($plan['connection_id'] ?? 0);
        $connectionEpoch = (int) ($plan['connection_epoch'] ?? 0);
        $connectionActive = Db::name('commerce_shop_connections')
            ->where('id', $connectionId)
            ->where('merchant_id', $merchantId)
            ->where('status', 'active')
            ->where('connection_epoch', $connectionEpoch)
            ->count() === 1;
        if (!$connectionActive) {
            throw new DomainException('店铺授权已经变化，不能继续使用旧计划创建选品运行。');
        }

        $allowedDatasets = json_decode((string) ($plan['data_sources_json'] ?? '[]'), true);
        $allowedDatasets = is_array($allowedDatasets) ? array_values($allowedDatasets) : [];
        $snapshots = Db::name('commerce_data_snapshots')->alias('s')
            ->join('commerce_sync_runs r', 'r.id = s.sync_run_id')
            ->where('s.merchant_id', $merchantId)
            ->whereIn('s.id', $snapshotIds)
            ->field('s.id,s.connection_id,s.dataset,s.record_hash,r.status AS sync_status,r.connection_epoch AS sync_connection_epoch')
            ->select()
            ->toArray();
        if (count($snapshots) !== count($snapshotIds)) {
            throw new DomainException('选品运行包含不存在或跨商户的数据快照。');
        }
        $snapshotSet = [];
        foreach ($snapshots as $snapshot) {
            if ((int) $snapshot['connection_id'] !== $connectionId
                || (int) $snapshot['sync_connection_epoch'] !== $connectionEpoch
                || (string) $snapshot['sync_status'] !== 'completed') {
                throw new DomainException('选品运行只能使用当前授权下已完成同步的不可变快照。');
            }
            if (!in_array((string) $snapshot['dataset'], $allowedDatasets, true)) {
                throw new DomainException('数据快照不属于选品计划批准的数据源。');
            }
            $snapshotSet[] = [
                'id' => (int) $snapshot['id'],
                'dataset' => (string) $snapshot['dataset'],
                'record_hash' => (string) $snapshot['record_hash'],
            ];
        }
        usort($snapshotSet, static fn (array $left, array $right): int => $left['id'] <=> $right['id']);
        $snapshotSetHash = CanonicalPayload::hash($snapshotSet);
        $idempotencyKey = $this->idempotency->selectionRunKey(
            $merchantId,
            $planId,
            (int) $plan['version'],
            $connectionEpoch,
            $snapshotSetHash,
            $scheduledWindow
        );
        $checkpoint = [
            'snapshot_ids' => $snapshotIds,
            'scheduled_window' => $scheduledWindow,
            'provider_cursor' => null,
            'processed_items' => 0,
            'rejected_items' => 0,
        ];
        $existing = Db::name('commerce_selection_runs')->where('idempotency_key', $idempotencyKey)->find();
        if ($existing) {
            if ((int) $existing['merchant_id'] !== $merchantId
                || (int) $existing['plan_id'] !== $planId
                || (int) $existing['plan_version'] !== (int) $plan['version']
                || !hash_equals((string) $existing['snapshot_set_hash'], $snapshotSetHash)) {
                throw new DomainException('相同选品幂等键对应了不同运行载荷。');
            }
            $storedCheckpoint = json_decode((string) $existing['checkpoint_json'], true);
            if (!is_array($storedCheckpoint)
                || CanonicalPayload::json($storedCheckpoint['snapshot_ids'] ?? []) !== CanonicalPayload::json($snapshotIds)
                || CanonicalPayload::json($storedCheckpoint['scheduled_window'] ?? []) !== CanonicalPayload::json($scheduledWindow)) {
                throw new DomainException('相同选品运行的快照或时间窗已经发生变化。');
            }

            return $this->run($merchantId, (int) $existing['id']);
        }

        $now = Web::now();
        $id = (int) Db::name('commerce_selection_runs')->insertGetId([
            'merchant_id' => $merchantId,
            'plan_id' => $planId,
            'plan_version' => (int) $plan['version'],
            'idempotency_key' => $idempotencyKey,
            'snapshot_set_hash' => $snapshotSetHash,
            'status' => 'queued',
            'attempts' => 0,
            'candidate_count' => 0,
            'checkpoint_json' => CanonicalPayload::json($checkpoint),
            'error_code' => null,
            'error_message' => null,
            'available_at' => $availableAt ?? $now,
            'started_at' => null,
            'heartbeat_at' => null,
            'finished_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->run($merchantId, $id);
    }

    public function claimNext(string $now): ?array
    {
        return Db::transaction(function () use ($now): ?array {
            $row = Db::name('commerce_selection_runs')->alias('r')
                ->join('commerce_selection_plans p', 'p.id = r.plan_id')
                ->join('commerce_shop_connections c', 'c.id = p.connection_id')
                ->where('r.status', 'queued')
                ->where('r.available_at', '<=', $now)
                ->where('p.status', 'active')
                ->whereColumn('p.version', 'r.plan_version')
                ->where('c.status', 'active')
                ->whereColumn('c.connection_epoch', 'p.connection_epoch')
                ->order('r.id', 'asc')
                ->field('r.*')
                ->lock(true)
                ->find();
            if (!$row) {
                return null;
            }
            $this->states->assertTransition('selection_run', (string) $row['status'], 'running');
            $affected = Db::name('commerce_selection_runs')
                ->where('id', (int) $row['id'])
                ->where('status', 'queued')
                ->update([
                    'status' => 'running',
                    'attempts' => (int) $row['attempts'] + 1,
                    'started_at' => $row['started_at'] ?: $now,
                    'heartbeat_at' => $now,
                    'error_code' => null,
                    'error_message' => null,
                    'updated_at' => $now,
                ]);
            if ($affected !== 1) {
                return null;
            }

            return Db::name('commerce_selection_runs')->where('id', (int) $row['id'])->find() ?: null;
        });
    }

    public function checkpoint(int $runId, array $checkpoint, int $candidateCount, string $now): void
    {
        $affected = Db::name('commerce_selection_runs')
            ->where('id', $runId)
            ->where('status', 'running')
            ->update([
                'checkpoint_json' => CanonicalPayload::json($checkpoint),
                'candidate_count' => max(0, $candidateCount),
                'heartbeat_at' => $now,
                'updated_at' => $now,
            ]);
        if ($affected !== 1) {
            throw new DomainException('选品运行不在可保存检查点的状态。');
        }
    }

    public function completeForReview(int $runId, int $candidateCount, string $now): void
    {
        $run = Db::name('commerce_selection_runs')->where('id', $runId)->where('status', 'running')->find();
        if (!$run) {
            throw new DomainException('选品运行不在可完成评分的状态。');
        }
        $this->states->assertTransition('selection_run', 'running', 'review_required');
        Db::name('commerce_selection_runs')->where('id', $runId)->where('status', 'running')->update([
            'status' => 'review_required',
            'candidate_count' => max(0, $candidateCount),
            'heartbeat_at' => $now,
            'finished_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function defer(
        int $runId,
        array $checkpoint,
        int $candidateCount,
        string $availableAt,
    ): void {
        $run = Db::name('commerce_selection_runs')->where('id', $runId)->where('status', 'running')->find();
        if (!$run) {
            throw new DomainException('选品运行不在可让出执行权的状态。');
        }
        $this->states->assertTransition('selection_run', 'running', 'queued');
        $affected = Db::name('commerce_selection_runs')->where('id', $runId)->where('status', 'running')->update([
            'status' => 'queued',
            'candidate_count' => max(0, $candidateCount),
            'checkpoint_json' => CanonicalPayload::json($checkpoint),
            'available_at' => $availableAt,
            'started_at' => null,
            'heartbeat_at' => null,
            'finished_at' => null,
            'updated_at' => $availableAt,
        ]);
        if ($affected !== 1) {
            throw new DomainException('选品运行让出执行权时状态已经变化。');
        }
    }

    public function completeReview(int $merchantId, int $runId, string $now): array
    {
        $run = $this->owned($merchantId, $runId);
        $this->states->assertTransition('selection_run', (string) $run['status'], 'completed');
        Db::name('commerce_selection_runs')->where('id', $runId)->where('status', 'review_required')->update([
            'status' => 'completed',
            'updated_at' => $now,
        ]);

        return $this->run($merchantId, $runId);
    }

    public function fail(int $runId, string $errorCode, string $safeMessage, string $now): void
    {
        $errorCode = trim($errorCode);
        if ($errorCode === '') {
            throw new InvalidArgumentException('选品失败必须记录错误代码。');
        }
        $run = Db::name('commerce_selection_runs')->where('id', $runId)->find();
        if (!$run || !in_array((string) $run['status'], ['queued', 'running', 'review_required'], true)) {
            throw new DomainException('选品运行不在可失败归约的状态。');
        }
        $this->states->assertTransition('selection_run', (string) $run['status'], 'failed');
        Db::name('commerce_selection_runs')->where('id', $runId)->where('status', (string) $run['status'])->update([
            'status' => 'failed',
            'error_code' => substr($errorCode, 0, 60),
            'error_message' => substr(trim($safeMessage), 0, 2000),
            'heartbeat_at' => null,
            'finished_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function recoverStale(string $staleBefore, string $availableAt): int
    {
        return Db::transaction(function () use ($staleBefore, $availableAt): int {
            $rows = Db::name('commerce_selection_runs')
                ->where('status', 'running')
                ->where(function ($query) use ($staleBefore): void {
                    $query->whereNull('heartbeat_at')->whereOr('heartbeat_at', '<', $staleBefore);
                })
                ->order('id', 'asc')
                ->lock(true)
                ->select()
                ->toArray();
            $recovered = 0;
            foreach ($rows as $row) {
                $this->states->assertTransition('selection_run', 'running', 'queued');
                $affected = Db::name('commerce_selection_runs')
                    ->where('id', (int) $row['id'])
                    ->where('status', 'running')
                    ->update([
                        'status' => 'queued',
                        'available_at' => $availableAt,
                        'started_at' => null,
                        'heartbeat_at' => null,
                        'finished_at' => null,
                        'error_code' => 'worker_interrupted',
                        'error_message' => '选品 Worker 中断，任务已从最近检查点重新排队。',
                        'updated_at' => $availableAt,
                    ]);
                $recovered += $affected === 1 ? 1 : 0;
            }

            return $recovered;
        });
    }

    public function failObsolete(string $now): int
    {
        $rows = Db::name('commerce_selection_runs')
            ->whereIn('status', ['queued', 'running', 'review_required'])
            ->order('id', 'asc')
            ->select()
            ->toArray();
        $failed = 0;
        foreach ($rows as $row) {
            $plan = Db::name('commerce_selection_plans')->where('id', (int) $row['plan_id'])->find();
            $connection = $plan
                ? Db::name('commerce_shop_connections')->where('id', (int) $plan['connection_id'])->find()
                : null;
            if ($plan
                && (string) $plan['status'] === 'active'
                && (int) $plan['version'] === (int) $row['plan_version']
                && $connection
                && (string) $connection['status'] === 'active'
                && (int) $connection['connection_epoch'] === (int) $plan['connection_epoch']) {
                continue;
            }
            $this->fail(
                (int) $row['id'],
                'plan_or_authorization_changed',
                '选品计划已暂停、替换，或店铺授权已经变化，本次运行已停止。',
                $now
            );
            $failed++;
        }

        return $failed;
    }

    public function run(int $merchantId, int $runId): array
    {
        $row = $this->owned($merchantId, $runId);
        $checkpoint = json_decode((string) ($row['checkpoint_json'] ?? '{}'), true);
        $row['checkpoint'] = is_array($checkpoint) ? $checkpoint : [];
        unset($row['checkpoint_json']);

        return $row;
    }

    /** @return list<array> */
    public function runs(int $merchantId, int $limit = 100): array
    {
        $rows = Db::name('commerce_selection_runs')
            ->where('merchant_id', $merchantId)
            ->order('id', 'desc')
            ->limit(max(1, min(200, $limit)))
            ->select()
            ->toArray();
        foreach ($rows as &$row) {
            $checkpoint = json_decode((string) ($row['checkpoint_json'] ?? '{}'), true);
            $row['checkpoint'] = is_array($checkpoint) ? $checkpoint : [];
            unset($row['checkpoint_json']);
        }
        unset($row);

        return $rows;
    }

    private function owned(int $merchantId, int $runId): array
    {
        $row = Db::name('commerce_selection_runs')
            ->where('id', $runId)
            ->where('merchant_id', $merchantId)
            ->find();
        if (!$row) {
            throw new DomainException('选品运行不存在或不属于当前商户。');
        }

        return $row;
    }

    /** @return list<int> */
    private function snapshotIds(array $snapshotIds): array
    {
        $normalized = [];
        foreach ($snapshotIds as $snapshotId) {
            if (!is_int($snapshotId) && !ctype_digit((string) $snapshotId)) {
                throw new InvalidArgumentException('选品运行的数据快照标识无效。');
            }
            $snapshotId = (int) $snapshotId;
            if ($snapshotId <= 0) {
                throw new InvalidArgumentException('选品运行的数据快照标识无效。');
            }
            $normalized[] = $snapshotId;
        }
        $normalized = array_values(array_unique($normalized));
        sort($normalized, SORT_NUMERIC);
        if ($normalized === []) {
            throw new InvalidArgumentException('选品运行至少需要一个不可变数据快照。');
        }

        return $normalized;
    }

    /** @return array{from:string,to:string,timezone:string} */
    private function scheduledWindow(array $window): array
    {
        $from = trim((string) ($window['from'] ?? ''));
        $to = trim((string) ($window['to'] ?? ''));
        $timezone = trim((string) ($window['timezone'] ?? ''));
        $fromTimestamp = $from === '' ? false : strtotime($from);
        $toTimestamp = $to === '' ? false : strtotime($to);
        if ($fromTimestamp === false || $toTimestamp === false || $timezone === '' || $fromTimestamp > $toTimestamp) {
            throw new InvalidArgumentException('选品运行时间窗无效。');
        }

        return ['from' => $from, 'to' => $to, 'timezone' => $timezone];
    }
}
