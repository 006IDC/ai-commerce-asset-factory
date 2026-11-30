<?php

declare(strict_types=1);

namespace app\service;

use app\support\Web;
use think\facade\Db;

/** Archives and removes product areas retired by the vertical-focus release. */
final class VerticalFocusMigration
{
    private const RETIRED_CAPABILITIES = ['product_vision', 'content_planner', 'video_i2v', 'video_t2v'];
    private const RETIRED_SETTINGS = [
        'deepseek_text_model',
        'ai_execution_mode',
        'ai_native_capabilities',
        'video_generation_credits_per_second',
        'video_worker_poll_interval_seconds',
        'video_worker_max_runtime_seconds',
        'comfyui_enabled',
        'comfyui_api_mode',
        'comfyui_base_url',
        'comfyui_base_urls',
        'comfyui_api_key',
        'comfyui_request_timeout_seconds',
        'comfyui_workflow_timeout_seconds',
        'canvas_edit_credits',
        'product_recognition_credits',
        'prompt_optimization_credits',
        'tavily_search_enabled',
        'tavily_api_key',
        'tavily_search_mode',
        'tavily_max_results',
        'tavily_cache_hours',
        'tavily_business_credits',
        'worker_vision_concurrency',
    ];

    /** @return list<string> */
    public function apply(): array
    {
        $driver = (string) env('DB_DRIVER', 'sqlite');
        $changes = [];
        $this->ensureArchiveTable($driver);

        Db::transaction(function () use ($driver, &$changes): void {
            $this->retirePromptTemplates($driver, $changes);
            $this->retireAiConfiguration($driver, $changes);

            if ($this->tableExists($driver, 'generation_jobs')
                && $this->columnExists($driver, 'generation_jobs', 'detail_page_project_id')) {
                Db::name('generation_jobs')->whereNotNull('detail_page_project_id')->update(['detail_page_project_id' => null]);
                $this->dropDetailPageReferenceColumn($driver);
            }
            if ($this->tableExists($driver, 'storage_migrations')) {
                foreach (Db::name('storage_migrations')->where('source_type', 'detail_project')->select()->toArray() as $row) {
                    $this->archiveRow('storage_migrations.detail_project', $row);
                }
                Db::name('storage_migrations')->where('source_type', 'detail_project')->delete();
            }

            $tables = [
                'generation_quality_appeal_events',
                'generation_quality_appeals',
                'creative_project_runs',
                'creative_project_assets',
                'creative_project_revisions',
                'creative_projects',
                'detail_page_messages',
                'detail_page_projects',
                'canvas_edits',
                'canvas_workspaces',
                'image_tool_results',
                'asset_batch_labels',
                'video_generation_requests',
                'vision_tasks',
                'vision_result_cache',
                'workspace_project_preferences',
                'creative_products',
                'workflow_release_events',
                'workflow_template_versions',
                'media_workflow_templates',
                'market_research_cache',
                'ai_business_compatibilities',
            ];
            foreach ($tables as $table) {
                if (!$this->tableExists($driver, $table)) {
                    continue;
                }
                foreach (Db::name($table)->select()->toArray() as $row) {
                    $this->archiveRow($table, $row);
                }
                Db::execute('DROP TABLE ' . $table);
                $changes[] = $table . '.archived_and_removed';
            }
        });

        return array_values(array_unique($changes));
    }

    private function retirePromptTemplates(string $driver, array &$changes): void
    {
        if (!$this->tableExists($driver, 'prompt_templates')) {
            return;
        }
        $catalog = new PromptTemplateCatalog();
        $definitions = $catalog->builtInDefinitions();
        $activeCodes = array_column($definitions, 'code');
        foreach (Db::name('prompt_templates')->select()->toArray() as $row) {
            if (!in_array((string) ($row['code'] ?? ''), $activeCodes, true)) {
                $this->archiveRow('prompt_templates', $row);
                Db::name('prompt_templates')->where('id', (int) $row['id'])->delete();
            }
        }
        foreach ($definitions as $definition) {
            $existing = Db::name('prompt_templates')->where('code', (string) $definition['code'])->find();
            $now = Web::now();
            if ($existing) {
                $update = [
                    'name' => $definition['name'],
                    'scene' => $definition['scene'],
                    'platform' => $definition['platform'],
                    'asset_type' => $definition['asset_type'],
                    'status' => 'active',
                    'is_default' => 1,
                    'is_system' => 1,
                    'updated_at' => $now,
                ];
                if ((int) ($existing['is_customized'] ?? 0) !== 1) {
                    $update['content'] = $definition['content'];
                }
                Db::name('prompt_templates')->where('id', (int) $existing['id'])->update($update);
                continue;
            }
            Db::name('prompt_templates')->insert($definition + [
                'is_customized' => 0,
                'created_by_admin_id' => null,
                'updated_by_admin_id' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        $changes[] = 'prompt_templates.vertical_set_only';
    }

    private function retireAiConfiguration(string $driver, array &$changes): void
    {
        if ($this->tableExists($driver, 'system_settings')) {
            $removed = Db::name('system_settings')->whereIn('setting_key', self::RETIRED_SETTINGS)->delete();
            if ($removed > 0) {
                $changes[] = 'system_settings.retired_removed';
            }
        }
        foreach (['ai_capability_routes', 'ai_model_capabilities', 'ai_model_prices'] as $table) {
            if (!$this->tableExists($driver, $table)) {
                continue;
            }
            foreach (Db::name($table)->whereIn('capability_code', self::RETIRED_CAPABILITIES)->select()->toArray() as $row) {
                $this->archiveRow($table, $row);
            }
            Db::name($table)->whereIn('capability_code', self::RETIRED_CAPABILITIES)->delete();
        }
        if ($this->tableExists($driver, 'ai_capability_routes')) {
            foreach (Db::name('ai_capability_routes')->select()->toArray() as $route) {
                $config = json_decode((string) ($route['route_config_json'] ?? '{}'), true);
                $config = is_array($config) ? $config : [];
                $primaryId = max(0, (int) ($route['primary_model_id'] ?? 0));
                if ($primaryId <= 0) {
                    $primaryId = max(0, (int) ($config['default_model_id'] ?? 0));
                }
                Db::name('ai_capability_routes')->where('id', (int) $route['id'])->update([
                    'primary_model_id' => $primaryId > 0 ? $primaryId : null,
                    'fallback_model_id' => null,
                    'routing_strategy' => 'primary_only',
                    'route_config_json' => json_encode([
                        'failure_mode' => 'manual_retry',
                        'fallback' => 'none',
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'updated_at' => Web::now(),
                ]);
            }
        }
        if ($this->tableExists($driver, 'ai_models')) {
            foreach (Db::name('ai_models')->select()->toArray() as $model) {
                $capabilities = json_decode((string) ($model['capabilities_json'] ?? '[]'), true);
                $capabilities = is_array($capabilities) ? array_values(array_intersect(array_map('strval', $capabilities), AiCapability::codes())) : [];
                Db::name('ai_models')->where('id', (int) $model['id'])->update([
                    'capabilities_json' => json_encode($capabilities, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'enabled' => $capabilities === [] ? 0 : (int) ($model['enabled'] ?? 0),
                    'user_selectable' => 0,
                    'updated_at' => Web::now(),
                ]);
            }
        }
        $changes[] = 'ai_capabilities.vertical_set_only';
    }

    private function archiveRow(string $table, array $row): void
    {
        $sourceKey = (string) ($row['id'] ?? $row['code'] ?? $row['setting_key'] ?? hash('sha256', json_encode($row)));
        if (Db::name('retired_feature_archive')->where('source_table', $table)->where('source_key', $sourceKey)->count() > 0) {
            return;
        }
        Db::name('retired_feature_archive')->insert([
            'source_table' => $table,
            'source_key' => $sourceKey,
            'row_json' => json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            'archived_at' => Web::now(),
        ]);
    }

    private function ensureArchiveTable(string $driver): void
    {
        $sql = match ($driver) {
            'mysql' => 'CREATE TABLE IF NOT EXISTS retired_feature_archive (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, source_table VARCHAR(120) NOT NULL, source_key VARCHAR(190) NOT NULL, row_json LONGTEXT NOT NULL, archived_at DATETIME NOT NULL, UNIQUE KEY uk_retired_archive_source (source_table, source_key)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'pgsql' => 'CREATE TABLE IF NOT EXISTS retired_feature_archive (id BIGSERIAL PRIMARY KEY, source_table VARCHAR(120) NOT NULL, source_key VARCHAR(190) NOT NULL, row_json TEXT NOT NULL, archived_at TIMESTAMP NOT NULL, UNIQUE (source_table, source_key))',
            default => 'CREATE TABLE IF NOT EXISTS retired_feature_archive (id INTEGER PRIMARY KEY AUTOINCREMENT, source_table TEXT NOT NULL, source_key TEXT NOT NULL, row_json TEXT NOT NULL, archived_at TEXT NOT NULL, UNIQUE (source_table, source_key))',
        };
        Db::execute($sql);
    }

    private function tableExists(string $driver, string $table): bool
    {
        return match ($driver) {
            'mysql' => (int) (Db::query('SELECT COUNT(*) AS total FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$table])[0]['total'] ?? 0) > 0,
            'pgsql' => (int) (Db::query('SELECT COUNT(*) AS total FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ?', [$table])[0]['total'] ?? 0) > 0,
            default => (int) (Db::query("SELECT COUNT(*) AS total FROM sqlite_master WHERE type='table' AND name=?", [$table])[0]['total'] ?? 0) > 0,
        };
    }

    private function columnExists(string $driver, string $table, string $column): bool
    {
        return match ($driver) {
            'mysql' => (int) (Db::query('SELECT COUNT(*) AS total FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?', [$table, $column])[0]['total'] ?? 0) > 0,
            'pgsql' => (int) (Db::query('SELECT COUNT(*) AS total FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?', [$table, $column])[0]['total'] ?? 0) > 0,
            default => count(array_filter(Db::query("PRAGMA table_info('{$table}')"), static fn (array $row): bool => (string) ($row['name'] ?? '') === $column)) > 0,
        };
    }

    private function dropDetailPageReferenceColumn(string $driver): void
    {
        if ($driver === 'pgsql') {
            Db::execute('ALTER TABLE generation_jobs DROP COLUMN IF EXISTS detail_page_project_id');
            return;
        }
        if ($driver === 'mysql') {
            $constraints = Db::query(
                'SELECT constraint_name FROM information_schema.key_column_usage WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? AND referenced_table_name IS NOT NULL',
                ['generation_jobs', 'detail_page_project_id']
            );
            foreach ($constraints as $constraint) {
                $name = (string) ($constraint['constraint_name'] ?? '');
                if (preg_match('/^[A-Za-z0-9_]+$/', $name) === 1) {
                    Db::execute('ALTER TABLE generation_jobs DROP FOREIGN KEY ' . $name);
                }
            }
            Db::execute('ALTER TABLE generation_jobs DROP COLUMN detail_page_project_id');
        }
        // SQLite keeps the nullable historical column because rebuilding the
        // whole jobs table would be riskier than retaining one inert field.
    }
}
