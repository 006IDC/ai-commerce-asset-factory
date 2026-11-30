<?php

declare(strict_types=1);

namespace app\service\commerce;

use app\support\Web;
use DomainException;
use InvalidArgumentException;
use think\facade\Db;

final class CommerceSyncRepository
{
    public function queue(
        int $merchantId,
        int $connectionId,
        string $dataset,
        ?string $windowFrom,
        ?string $windowTo,
        string $idempotencyKey,
        ?string $availableAt = null,
    ): array {
        $dataset = trim($dataset);
        $idempotencyKey = trim($idempotencyKey);
        if ($merchantId <= 0 || $connectionId <= 0 || $dataset === '' || $idempotencyKey === '') {
            throw new InvalidArgumentException('同步任务参数不完整。');
        }
        $connection = Db::name('commerce_shop_connections')
            ->where('id', $connectionId)
            ->where('merchant_id', $merchantId)
            ->where('status', 'active')
            ->where('platform', 'douyin')
            ->find();
        if (!$connection) {
            throw new DomainException('只有当前商户的有效抖店连接可以创建官方同步任务。');
        }
        $existing = Db::name('commerce_sync_runs')->where('idempotency_key', $idempotencyKey)->find();
        if ($existing) {
            if ((int) $existing['merchant_id'] !== $merchantId
                || (int) $existing['connection_id'] !== $connectionId
                || (int) $existing['connection_epoch'] !== (int) $connection['connection_epoch']
                || (string) $existing['dataset'] !== $dataset
                || (string) ($existing['window_from'] ?? '') !== (string) ($windowFrom ?? '')
                || (string) ($existing['window_to'] ?? '') !== (string) ($windowTo ?? '')) {
                throw new DomainException('相同同步幂等键对应了不同载荷。');
            }
            return $existing;
        }

        $now = Web::now();
        $id = (int) Db::name('commerce_sync_runs')->insertGetId([
            'merchant_id' => $merchantId,
            'connection_id' => $connectionId,
            'connection_epoch' => (int) $connection['connection_epoch'],
            'dataset' => $dataset,
            'window_from' => $windowFrom,
            'window_to' => $windowTo,
            'idempotency_key' => $idempotencyKey,
            'status' => 'queued',
            'attempts' => 0,
            'record_count' => 0,
            'checkpoint_json' => '{}',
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
            $row = Db::name('commerce_sync_runs')->alias('r')
                ->join('commerce_shop_connections c', 'c.id = r.connection_id')
                ->where('r.status', 'queued')
                ->where('r.available_at', '<=', $now)
                ->where('c.status', 'active')
                ->where('c.platform', 'douyin')
                ->whereColumn('c.connection_epoch', 'r.connection_epoch')
                ->order('r.id', 'asc')
                ->field('r.*')
                ->lock(true)
                ->find();
            if (!$row) {
                return null;
            }
            $affected = Db::name('commerce_sync_runs')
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

            return Db::name('commerce_sync_runs')->where('id', (int) $row['id'])->find() ?: null;
        });
    }

    public function checkpoint(int $runId, array $checkpoint, int $recordCount, string $now): void
    {
        $affected = Db::name('commerce_sync_runs')
            ->where('id', $runId)
            ->where('status', 'running')
            ->update([
                'checkpoint_json' => CanonicalPayload::json($checkpoint),
                'record_count' => max(0, $recordCount),
                'heartbeat_at' => $now,
                'updated_at' => $now,
            ]);
        if ($affected !== 1) {
            throw new DomainException('同步任务不在可保存检查点的状态。');
        }
    }

    public function complete(int $runId, int $recordCount, string $now): void
    {
        Db::transaction(function () use ($runId, $recordCount, $now): void {
            $run = Db::name('commerce_sync_runs')->where('id', $runId)->where('status', 'running')->lock(true)->find();
            if (!$run) {
                throw new DomainException('同步任务不在可完成的状态。');
            }
            Db::name('commerce_sync_runs')->where('id', $runId)->update([
                'status' => 'completed',
                'record_count' => max(0, $recordCount),
                'heartbeat_at' => $now,
                'finished_at' => $now,
                'updated_at' => $now,
            ]);
            Db::name('commerce_shop_connections')
                ->where('id', (int) $run['connection_id'])
                ->where('merchant_id', (int) $run['merchant_id'])
                ->where('status', 'active')
                ->where('connection_epoch', (int) $run['connection_epoch'])
                ->update([
                    'last_synced_at' => $now,
                    'updated_at' => $now,
                ]);
        });
    }

    public function defer(int $runId, array $checkpoint, int $recordCount, string $availableAt): void
    {
        Db::transaction(function () use ($runId, $checkpoint, $recordCount, $availableAt): void {
            $run = Db::name('commerce_sync_runs')->where('id', $runId)->where('status', 'running')->lock(true)->find();
            if (!$run) {
                throw new DomainException('同步任务不在可让出执行权的状态。');
            }
            Db::name('commerce_sync_runs')->where('id', $runId)->update([
                'status' => 'partial',
                'record_count' => max(0, $recordCount),
                'checkpoint_json' => CanonicalPayload::json($checkpoint),
                'heartbeat_at' => $availableAt,
                'updated_at' => $availableAt,
            ]);
            Db::name('commerce_sync_runs')->where('id', $runId)->where('status', 'partial')->update([
                'status' => 'queued',
                'available_at' => $availableAt,
                'started_at' => null,
                'heartbeat_at' => null,
                'finished_at' => null,
                'updated_at' => $availableAt,
            ]);
        });
    }

    public function fail(int $runId, string $errorCode, string $safeMessage, string $now): void
    {
        $errorCode = trim($errorCode);
        if ($errorCode === '') {
            throw new InvalidArgumentException('同步失败必须记录错误代码。');
        }
        $affected = Db::name('commerce_sync_runs')
            ->where('id', $runId)
            ->where('status', 'running')
            ->update([
                'status' => 'failed',
                'error_code' => substr($errorCode, 0, 60),
                'error_message' => substr(trim($safeMessage), 0, 2000),
                'heartbeat_at' => $now,
                'finished_at' => $now,
                'updated_at' => $now,
            ]);
        if ($affected !== 1) {
            throw new DomainException('同步任务不在可失败归约的状态。');
        }
    }

    public function recoverStale(string $staleBefore, string $availableAt): int
    {
        return Db::name('commerce_sync_runs')
            ->where('status', 'running')
            ->where(function ($query) use ($staleBefore): void {
                $query->whereNull('heartbeat_at')->whereOr('heartbeat_at', '<', $staleBefore);
            })
            ->update([
                'status' => 'queued',
                'available_at' => $availableAt,
                'started_at' => null,
                'heartbeat_at' => null,
                'finished_at' => null,
                'error_code' => 'worker_interrupted',
                'error_message' => '同步 Worker 中断，任务已从最近检查点重新排队。',
                'updated_at' => $availableAt,
            ]);
    }

    public function failObsoleteEpochs(string $now): int
    {
        $rows = Db::name('commerce_sync_runs')
            ->whereIn('status', ['queued', 'running'])
            ->order('id', 'asc')
            ->select()
            ->toArray();
        $failed = 0;
        foreach ($rows as $row) {
            $connection = Db::name('commerce_shop_connections')->where('id', (int) $row['connection_id'])->find();
            if ($connection
                && (string) $connection['status'] === 'active'
                && (int) $connection['connection_epoch'] === (int) $row['connection_epoch']) {
                continue;
            }
            $affected = Db::name('commerce_sync_runs')
                ->where('id', (int) $row['id'])
                ->where('status', (string) $row['status'])
                ->update([
                    'status' => 'failed',
                    'heartbeat_at' => null,
                    'finished_at' => $now,
                    'error_code' => 'authorization_changed',
                    'error_message' => '店铺授权已撤销、过期或换绑，本次旧授权同步已停止。',
                    'updated_at' => $now,
                ]);
            $failed += $affected === 1 ? 1 : 0;
        }

        return $failed;
    }

    public function run(int $merchantId, int $runId): array
    {
        $row = Db::name('commerce_sync_runs')->where('id', $runId)->where('merchant_id', $merchantId)->find();
        if (!$row) {
            throw new DomainException('同步任务不存在或不属于当前商户。');
        }

        return $row;
    }
}
