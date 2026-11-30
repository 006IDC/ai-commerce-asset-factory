<?php

declare(strict_types=1);

namespace app\service;

use think\facade\Db;

trait ArchitectureClosureLegacyModels
{
    private function dropLegacyProviderPoolTables(string $driver): array
    {
        $changes = [];
        foreach ([
            'ai_provider_leases',
            'ai_provider_channel_models',
            'ai_provider_model_bindings',
            'ai_provider_accounts',
            'ai_provider_channels',
        ] as $table) {
            if (!$this->tableExists($driver, $table)) {
                continue;
            }
            Db::execute('DROP TABLE ' . $table);
            $changes[] = $table . '.removed';
        }
        return $changes;
    }

    private function dropLegacyProviderCallColumns(string $driver): array
    {
        $changes = [];
        foreach (['idx_ai_model_calls_provider', 'idx_ai_model_calls_channel'] as $index) {
            if (!$this->indexExists($driver, 'ai_model_calls', $index)) {
                continue;
            }
            Db::execute($driver === 'mysql'
                ? 'DROP INDEX ' . $index . ' ON ai_model_calls'
                : 'DROP INDEX ' . $index);
            $changes[] = 'ai_model_calls.' . $index . '_removed';
        }
        foreach ([
            'provider_account_id',
            'provider_binding_id',
            'provider_channel_id',
            'provider_channel_model_id',
        ] as $column) {
            if (!$this->columnExists($driver, 'ai_model_calls', $column)) {
                continue;
            }
            Db::execute('ALTER TABLE ai_model_calls DROP COLUMN ' . $column);
            $changes[] = 'ai_model_calls.' . $column . '_removed';
        }
        return $changes;
    }

    private function migrateModelCatalogToSub2Api(string $driver): array
    {
        $changes = [];
        $legacyRows = Db::name('ai_models')->where('gateway', '<>', 'sub2api')->order('id', 'asc')->select()->toArray();
        foreach ($legacyRows as $legacy) {
            $legacyId = (int) $legacy['id'];
            $modelId = trim((string) ($legacy['model_id'] ?? ''));
            $target = Db::name('ai_models')
                ->where('gateway', 'sub2api')
                ->where('model_id', $modelId)
                ->find();
            if (!$target) {
                Db::name('ai_models')->where('id', $legacyId)->update([
                    'gateway' => 'sub2api',
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
                $changes[] = 'ai_models.gateway_sub2api';
                continue;
            }

            $targetId = (int) $target['id'];
            Db::name('ai_capability_routes')->where('primary_model_id', $legacyId)->update(['primary_model_id' => $targetId]);
            Db::name('ai_capability_routes')->where('fallback_model_id', $legacyId)->update(['fallback_model_id' => $targetId]);
            Db::name('ai_model_prices')->where('ai_model_id', $legacyId)->update(['ai_model_id' => $targetId]);
            Db::name('ai_model_calls')->where('ai_model_id', $legacyId)->update(['ai_model_id' => $targetId]);
            if ($this->columnExists($driver, 'generation_jobs', 'resolved_ai_model_id')) {
                Db::name('generation_jobs')->where('resolved_ai_model_id', $legacyId)->update(['resolved_ai_model_id' => $targetId]);
            }
            if ($this->columnExists($driver, 'generation_jobs', 'requested_model_id')) {
                Db::name('generation_jobs')->where('requested_model_id', $legacyId)->update(['requested_model_id' => $targetId]);
            }
            foreach (Db::name('ai_capability_routes')->field('id,route_config_json')->select()->toArray() as $route) {
                $this->replaceStoredModelReference(
                    'ai_capability_routes',
                    (int) $route['id'],
                    'route_config_json',
                    (string) ($route['route_config_json'] ?? '{}'),
                    $legacyId,
                    $targetId
                );
            }
            if ($this->columnExists($driver, 'generation_jobs', 'route_snapshot_json')) {
                foreach (Db::name('generation_jobs')
                    ->field('id,route_snapshot_json')
                    ->whereNotNull('route_snapshot_json')
                    ->select()
                    ->toArray() as $job) {
                    $this->replaceStoredModelReference(
                        'generation_jobs',
                        (int) $job['id'],
                        'route_snapshot_json',
                        (string) ($job['route_snapshot_json'] ?? '{}'),
                        $legacyId,
                        $targetId
                    );
                }
            }
            Db::name('ai_models')->where('id', $legacyId)->delete();
            $changes[] = 'ai_models.gateway_duplicate_merged';
        }
        return array_values(array_unique($changes));
    }

    private function replaceStoredModelReference(
        string $table,
        int $id,
        string $column,
        string $encoded,
        int $legacyId,
        int $targetId
    ): void {
        $payload = json_decode($encoded, true);
        if (!is_array($payload)) {
            return;
        }
        $updated = $this->replaceModelReferenceValue($payload, $legacyId, $targetId);
        if ($updated === $payload) {
            return;
        }
        Db::name($table)->where('id', $id)->update([
            $column => json_encode($updated, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }

    private function replaceModelReferenceValue(mixed $value, int $legacyId, int $targetId, string $key = ''): mixed
    {
        $scalarKeys = [
            'requestedModelId',
            'resolvedModelId',
            'fallbackModelId',
            'default_model_id',
            'workflow_direct_model_id',
            'logical_model_id',
        ];
        $listKeys = ['poolModelIds', 'pool_model_ids'];
        if (in_array($key, $scalarKeys, true) && is_numeric($value) && (int) $value === $legacyId) {
            return $targetId;
        }
        if (in_array($key, $listKeys, true) && is_array($value)) {
            return array_map(
                static fn (mixed $item): mixed => is_numeric($item) && (int) $item === $legacyId ? $targetId : $item,
                $value
            );
        }
        if (!is_array($value)) {
            return $value;
        }
        foreach ($value as $childKey => $childValue) {
            $value[$childKey] = $this->replaceModelReferenceValue(
                $childValue,
                $legacyId,
                $targetId,
                is_string($childKey) ? $childKey : ''
            );
        }
        return $value;
    }
}
