<?php

declare(strict_types=1);

namespace app\service;

use think\facade\Db;

final class ArchitectureClosureMigration
{
    use ArchitectureClosureRetirement;
    use ArchitectureClosureLegacyModels;
    use ArchitectureClosureSchemaSql;

    public function apply(): array
    {
        $driver = (string) env('DB_DRIVER', 'sqlite');
        $changes = [];
        $onboardingTableExisted = $this->tableExists($driver, 'admin_onboarding_progress');
        array_push($changes, ...$this->retireRemovedFeatures($driver));
        if (Db::name('system_settings')->whereLike('setting_key', 'turnstile_%')->delete() > 0) {
            $changes[] = 'system_settings.turnstile_removed';
        }
        if (!$this->columnExists($driver, 'merchant_users', 'last_login_ip')) {
            $type = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(64)';
            Db::execute("ALTER TABLE merchant_users ADD COLUMN last_login_ip {$type} NULL");
            $changes[] = 'merchant_users.last_login_ip';
        }
        foreach (['preferred_generation_platform' => 40, 'preferred_generation_language' => 20] as $column => $length) {
            if (!$this->columnExists($driver, 'merchant_users', $column)) {
                $type = $driver === 'sqlite' ? 'TEXT' : "VARCHAR({$length})";
                Db::execute("ALTER TABLE merchant_users ADD COLUMN {$column} {$type} NULL");
                $changes[] = 'merchant_users.' . $column;
            }
        }
        if (!$this->columnExists($driver, 'skus', 'source_image_backup_path')) {
            Db::execute('ALTER TABLE skus ADD COLUMN source_image_backup_path TEXT NULL');
            $changes[] = 'skus.source_image_backup_path';
        }
        if (!$this->columnExists($driver, 'skus', 'reference_images_json')) {
            $type = $driver === 'mysql' ? 'LONGTEXT NULL' : "TEXT NOT NULL DEFAULT '[]'";
            Db::execute("ALTER TABLE skus ADD COLUMN reference_images_json {$type}");
            $changes[] = 'skus.reference_images_json';
        }
        if (!$this->columnExists($driver, 'skus', 'creative_brief')) {
            Db::execute('ALTER TABLE skus ADD COLUMN creative_brief TEXT NULL');
            $changes[] = 'skus.creative_brief';
        }
        $launchWorkspaceColumns = [
            'launch_targets_json' => $driver === 'mysql' ? 'LONGTEXT NULL' : "TEXT NOT NULL DEFAULT '{}'",
            'launch_direction' => 'TEXT NULL',
        ];
        foreach ($launchWorkspaceColumns as $column => $definition) {
            if (!$this->columnExists($driver, 'skus', $column)) {
                Db::execute("ALTER TABLE skus ADD COLUMN {$column} {$definition}");
                $changes[] = 'skus.' . $column;
            }
        }
        if (!$this->columnExists($driver, 'skus', 'product_description')) {
            Db::execute('ALTER TABLE skus ADD COLUMN product_description TEXT NULL');
            $changes[] = 'skus.product_description';
        }
        foreach (['preferred_image_ratio' => 20, 'preferred_image_model' => 160] as $column => $length) {
            if (!$this->columnExists($driver, 'skus', $column)) {
                $type = $driver === 'sqlite' ? 'TEXT' : "VARCHAR({$length})";
                Db::execute("ALTER TABLE skus ADD COLUMN {$column} {$type} NULL");
                $changes[] = 'skus.' . $column;
            }
        }
        $skuReportColumnsAdded = false;
        $legacyReportBackfillRequired = false;
        $skuReportColumns = [
            'search_terms' => $driver === 'mysql' ? 'LONGTEXT NULL' : "TEXT NOT NULL DEFAULT '[]'",
            'report_materials' => 'TEXT NULL',
            'report_appearance' => 'TEXT NULL',
            'report_target_audience' => 'TEXT NULL',
            'report_use_scenarios' => $driver === 'mysql' ? 'LONGTEXT NULL' : "TEXT NOT NULL DEFAULT '[]'",
            'report_core_functions' => $driver === 'mysql' ? 'LONGTEXT NULL' : "TEXT NOT NULL DEFAULT '[]'",
            'report_uncertain_points' => $driver === 'mysql' ? 'LONGTEXT NULL' : "TEXT NOT NULL DEFAULT '[]'",
            'report_prohibited_claims' => $driver === 'mysql' ? 'LONGTEXT NULL' : "TEXT NOT NULL DEFAULT '[]'",
            'report_brand_notes' => 'TEXT NULL',
            'foundation_source' => $driver === 'sqlite' ? "TEXT NULL" : "VARCHAR(30) NULL",
            'report_market_research_json' => 'TEXT NULL',
            'report_market_query' => 'TEXT NULL',
            'report_status' => $driver === 'sqlite' ? "TEXT NOT NULL DEFAULT 'draft'" : "VARCHAR(30) NOT NULL DEFAULT 'draft'",
            'report_source_project_id' => $driver === 'mysql' ? 'BIGINT UNSIGNED NULL' : ($driver === 'sqlite' ? 'INTEGER NULL' : 'BIGINT NULL'),
        ];
        foreach ($skuReportColumns as $column => $definition) {
            if (!$this->columnExists($driver, 'skus', $column)) {
                Db::execute("ALTER TABLE skus ADD COLUMN {$column} {$definition}");
                $changes[] = 'skus.' . $column;
                $skuReportColumnsAdded = true;
                if ($column !== 'foundation_source') {
                    $legacyReportBackfillRequired = true;
                }
            }
        }
        foreach (['report_market_updated_at', 'report_updated_at'] as $column) {
            if (!$this->columnExists($driver, 'skus', $column)) {
                $type = $driver === 'sqlite' ? 'TEXT' : ($driver === 'pgsql' ? 'TIMESTAMP' : 'DATETIME');
                Db::execute("ALTER TABLE skus ADD COLUMN {$column} {$type} NULL");
                $changes[] = 'skus.' . $column;
                $skuReportColumnsAdded = true;
            }
        }
        foreach ($this->detailPageTableSql($driver) as $sql) {
            Db::execute($sql);
        }
        $changes[] = 'detail_page_projects';
        $changes[] = 'detail_page_messages';
        if (!$this->columnExists($driver, 'detail_page_projects', 'sku_id')) {
            $type = $driver === 'mysql' ? 'BIGINT UNSIGNED' : ($driver === 'sqlite' ? 'INTEGER' : 'BIGINT');
            Db::execute("ALTER TABLE detail_page_projects ADD COLUMN sku_id {$type} NULL");
            $changes[] = 'detail_page_projects.sku_id';
        }
        if (!$this->indexExists($driver, 'detail_page_projects', 'idx_detail_projects_sku')) {
            Db::execute('CREATE INDEX idx_detail_projects_sku ON detail_page_projects(sku_id, id)');
            $changes[] = 'idx_detail_projects_sku';
        }
        foreach (['market_research_json', 'market_research_query'] as $column) {
            if (!$this->columnExists($driver, 'detail_page_projects', $column)) {
                Db::execute("ALTER TABLE detail_page_projects ADD COLUMN {$column} TEXT NULL");
                $changes[] = 'detail_page_projects.' . $column;
            }
        }
        if (!$this->columnExists($driver, 'detail_page_projects', 'market_research_updated_at')) {
            $type = $driver === 'sqlite' ? 'TEXT' : ($driver === 'pgsql' ? 'TIMESTAMP' : 'DATETIME');
            Db::execute("ALTER TABLE detail_page_projects ADD COLUMN market_research_updated_at {$type} NULL");
            $changes[] = 'detail_page_projects.market_research_updated_at';
        }
        foreach ($this->marketResearchTableSql($driver) as $sql) {
            Db::execute($sql);
        }
        $changes[] = 'market_research_cache';
        if ($legacyReportBackfillRequired) {
            $this->backfillSkuReports();
            $changes[] = 'skus.report_backfill';
        }
        if (!$this->columnExists($driver, 'assets', 'backup_file_url')) {
            Db::execute('ALTER TABLE assets ADD COLUMN backup_file_url TEXT NULL');
            $changes[] = 'assets.backup_file_url';
        }
        $assetMediaColumns = [
            'media_type' => $driver === 'sqlite' ? "TEXT NOT NULL DEFAULT 'image'" : "VARCHAR(20) NOT NULL DEFAULT 'image'",
            'mime_type' => $driver === 'sqlite' ? 'TEXT NULL' : 'VARCHAR(120) NULL',
            'duration_seconds' => 'INTEGER NULL',
            'poster_url' => 'TEXT NULL',
            'width' => 'INTEGER NULL',
            'height' => 'INTEGER NULL',
        ];
        foreach ($assetMediaColumns as $column => $definition) {
            if (!$this->columnExists($driver, 'assets', $column)) {
                Db::execute("ALTER TABLE assets ADD COLUMN {$column} {$definition}");
                $changes[] = 'assets.' . $column;
            }
        }
        foreach (['deleted_at', 'purged_at'] as $column) {
            if (!$this->columnExists($driver, 'assets', $column)) {
                $type = $driver === 'sqlite' ? 'TEXT' : ($driver === 'pgsql' ? 'TIMESTAMP' : 'DATETIME');
                Db::execute("ALTER TABLE assets ADD COLUMN {$column} {$type} NULL");
                $changes[] = 'assets.' . $column;
            }
        }
        Db::name('assets')->where('status', 'deleted')->whereNull('deleted_at')->update(['deleted_at' => Db::raw('updated_at')]);
        if (!$this->indexExists($driver, 'assets', 'idx_assets_trash_cleanup')) {
            Db::execute('CREATE INDEX idx_assets_trash_cleanup ON assets(status, deleted_at, id)');
            $changes[] = 'idx_assets_trash_cleanup';
        }
        if (!$this->columnExists($driver, 'generation_jobs', 'progress_current')) {
            Db::execute('ALTER TABLE generation_jobs ADD COLUMN progress_current INTEGER NOT NULL DEFAULT 0');
            $changes[] = 'generation_jobs.progress_current';
        }
        if (!$this->columnExists($driver, 'generation_jobs', 'output_kind')) {
            $type = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(20)';
            Db::execute("ALTER TABLE generation_jobs ADD COLUMN output_kind {$type} NOT NULL DEFAULT 'image'");
            $changes[] = 'generation_jobs.output_kind';
        }
        if (!$this->columnExists($driver, 'generation_jobs', 'progress_total')) {
            Db::execute('ALTER TABLE generation_jobs ADD COLUMN progress_total INTEGER NOT NULL DEFAULT 0');
            $changes[] = 'generation_jobs.progress_total';
        }
        if (!$this->columnExists($driver, 'generation_jobs', 'progress_stage')) {
            $stageType = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(40)';
            Db::execute("ALTER TABLE generation_jobs ADD COLUMN progress_stage {$stageType} NOT NULL DEFAULT 'queued'");
            $changes[] = 'generation_jobs.progress_stage';
        }
        if (!$this->columnExists($driver, 'generation_jobs', 'progress_message')) {
            Db::execute('ALTER TABLE generation_jobs ADD COLUMN progress_message TEXT NULL');
            $changes[] = 'generation_jobs.progress_message';
        }
        if (!$this->columnExists($driver, 'generation_jobs', 'detail_page_project_id')) {
            $type = $driver === 'mysql' ? 'BIGINT UNSIGNED' : ($driver === 'sqlite' ? 'INTEGER' : 'BIGINT');
            Db::execute("ALTER TABLE generation_jobs ADD COLUMN detail_page_project_id {$type} NULL");
            $changes[] = 'generation_jobs.detail_page_project_id';
        }
        if (!$this->columnExists($driver, 'generation_jobs', 'language')) {
            $type = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(20)';
            Db::execute("ALTER TABLE generation_jobs ADD COLUMN language {$type} NOT NULL DEFAULT 'zh-CN'");
            $changes[] = 'generation_jobs.language';
        }
        if (!$this->columnExists($driver, 'generation_jobs', 'merchant_hidden_at')) {
            $type = $driver === 'sqlite' ? 'TEXT' : ($driver === 'pgsql' ? 'TIMESTAMP' : 'DATETIME');
            Db::execute("ALTER TABLE generation_jobs ADD COLUMN merchant_hidden_at {$type} NULL");
            $changes[] = 'generation_jobs.merchant_hidden_at';
        }
        foreach (['bundle_no' => 80, 'bundle_part' => 20] as $column => $length) {
            if (!$this->columnExists($driver, 'generation_jobs', $column)) {
                $type = $driver === 'sqlite' ? 'TEXT' : "VARCHAR({$length})";
                Db::execute("ALTER TABLE generation_jobs ADD COLUMN {$column} {$type} NULL");
                $changes[] = 'generation_jobs.' . $column;
            }
        }
        if (!$this->columnExists($driver, 'generation_jobs', 'client_submission_id')) {
            $type = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(64)';
            Db::execute("ALTER TABLE generation_jobs ADD COLUMN client_submission_id {$type} NULL");
            $changes[] = 'generation_jobs.client_submission_id';
        }
        if (!$this->columnExists($driver, 'generation_jobs', 'submission_payload_hash')) {
            $type = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(64)';
            Db::execute("ALTER TABLE generation_jobs ADD COLUMN submission_payload_hash {$type} NULL");
            $changes[] = 'generation_jobs.submission_payload_hash';
        }
        if (!$this->columnExists($driver, 'generation_jobs', 'custom_material_requests')) {
            Db::execute('ALTER TABLE generation_jobs ADD COLUMN custom_material_requests TEXT NULL');
            $changes[] = 'generation_jobs.custom_material_requests';
        }
        foreach (['task_brief', 'task_context_json'] as $column) {
            if (!$this->columnExists($driver, 'generation_jobs', $column)) {
                Db::execute("ALTER TABLE generation_jobs ADD COLUMN {$column} TEXT NULL");
                $changes[] = 'generation_jobs.' . $column;
            }
        }
        $generationAiColumns = [
            'requested_model_id' => $driver === 'mysql' ? 'BIGINT UNSIGNED NULL' : ($driver === 'sqlite' ? 'INTEGER NULL' : 'BIGINT NULL'),
            'resolved_ai_model_id' => $driver === 'mysql' ? 'BIGINT UNSIGNED NULL' : ($driver === 'sqlite' ? 'INTEGER NULL' : 'BIGINT NULL'),
            'route_snapshot_json' => 'TEXT NULL',
            'pricing_snapshot_json' => 'TEXT NULL',
        ];
        foreach ($generationAiColumns as $column => $definition) {
            if (!$this->columnExists($driver, 'generation_jobs', $column)) {
                Db::execute("ALTER TABLE generation_jobs ADD COLUMN {$column} {$definition}");
                $changes[] = 'generation_jobs.' . $column;
            }
        }
        $generationSafetyColumns = [
            'submitted_by_user_id' => $driver === 'mysql' ? 'BIGINT UNSIGNED NULL' : ($driver === 'sqlite' ? 'INTEGER NULL' : 'BIGINT NULL'),
            'submitted_ip' => $driver === 'sqlite' ? 'TEXT NULL' : 'VARCHAR(64) NULL',
            'safety_status' => $driver === 'sqlite' ? "TEXT NOT NULL DEFAULT 'pending'" : "VARCHAR(30) NOT NULL DEFAULT 'pending'",
            'safety_attempts' => 'INTEGER NOT NULL DEFAULT 0',
            'safety_next_retry_at' => $driver === 'sqlite' ? 'TEXT NULL' : ($driver === 'pgsql' ? 'TIMESTAMP NULL' : 'DATETIME NULL'),
            'safety_checked_at' => $driver === 'sqlite' ? 'TEXT NULL' : ($driver === 'pgsql' ? 'TIMESTAMP NULL' : 'DATETIME NULL'),
        ];
        foreach ($generationSafetyColumns as $column => $definition) {
            if (!$this->columnExists($driver, 'generation_jobs', $column)) {
                Db::execute("ALTER TABLE generation_jobs ADD COLUMN {$column} {$definition}");
                $changes[] = 'generation_jobs.' . $column;
            }
        }
        if (!$this->indexExists($driver, 'generation_jobs', 'idx_generation_jobs_detail_project')) {
            Db::execute('CREATE INDEX idx_generation_jobs_detail_project ON generation_jobs(detail_page_project_id)');
            $changes[] = 'idx_generation_jobs_detail_project';
        }
        if (!$this->indexExists($driver, 'generation_jobs', 'idx_generation_jobs_bundle')) {
            Db::execute('CREATE INDEX idx_generation_jobs_bundle ON generation_jobs(bundle_no, bundle_part)');
            $changes[] = 'idx_generation_jobs_bundle';
        }
        if (!$this->indexExists($driver, 'generation_jobs', 'idx_generation_jobs_safety')) {
            Db::execute('CREATE INDEX idx_generation_jobs_safety ON generation_jobs(status, safety_status, safety_next_retry_at, id)');
            $changes[] = 'idx_generation_jobs_safety';
        }
        if (!$this->indexExists($driver, 'generation_jobs', 'uk_generation_jobs_submission')) {
            $duplicates = Db::name('generation_jobs')
                ->field('merchant_id,client_submission_id,COUNT(*) AS duplicate_count')
                ->whereNotNull('client_submission_id')
                ->where('client_submission_id', '<>', '')
                ->group('merchant_id,client_submission_id')
                ->having('COUNT(*) > 1')
                ->limit(1)
                ->select()
                ->toArray();
            if ($duplicates !== []) {
                throw new \RuntimeException('检测到重复的自由创作提交标识，已停止创建唯一索引；请先人工核对历史任务。');
            }
            Db::execute('CREATE UNIQUE INDEX uk_generation_jobs_submission ON generation_jobs(merchant_id, client_submission_id)');
            $changes[] = 'uk_generation_jobs_submission';
        }
        foreach ($this->generationItemTableSql($driver) as $sql) {
            Db::execute($sql);
        }
        $changes[] = 'generation_job_items';
        foreach ([
            'manual_retry_count' => 'INTEGER NOT NULL DEFAULT 0',
            'next_retry_at' => $driver === 'sqlite' ? 'TEXT NULL' : ($driver === 'pgsql' ? 'TIMESTAMP NULL' : 'DATETIME NULL'),
            'last_retry_reason' => 'TEXT NULL',
        ] as $column => $definition) {
            if (!$this->columnExists($driver, 'generation_job_items', $column)) {
                Db::execute("ALTER TABLE generation_job_items ADD COLUMN {$column} {$definition}");
                $changes[] = 'generation_job_items.' . $column;
            }
        }
        if (!$this->indexExists($driver, 'generation_job_items', 'idx_generation_items_retry')) {
            Db::execute('CREATE INDEX idx_generation_items_retry ON generation_job_items(status, next_retry_at, id)');
            $changes[] = 'idx_generation_items_retry';
        }
        if (!$this->columnExists($driver, 'assets', 'generation_item_id')) {
            $type = $driver === 'mysql' ? 'BIGINT UNSIGNED' : 'BIGINT';
            if ($driver === 'sqlite') {
                $type = 'INTEGER';
            }
            Db::execute("ALTER TABLE assets ADD COLUMN generation_item_id {$type} NULL");
            $changes[] = 'assets.generation_item_id';
        }
        if (!$this->indexExists($driver, 'assets', 'idx_assets_generation_item') && !$this->indexExists($driver, 'assets', 'uk_assets_generation_item')) {
            Db::execute('CREATE UNIQUE INDEX idx_assets_generation_item ON assets(generation_item_id)');
            $changes[] = 'idx_assets_generation_item';
        }
        foreach ($this->videoGenerationTableSql($driver) as $sql) {
            Db::execute($sql);
        }
        $changes[] = 'video_generation_requests';
        foreach ($this->migrationTableSql($driver) as $sql) {
            Db::execute($sql);
        }
        $changes[] = 'storage_migrations';
        foreach ($this->contentSafetyTableSql($driver) as $sql) {
            Db::execute($sql);
        }
        if (!$this->columnExists($driver, 'content_moderation_checks', 'cache_hit_count')) {
            Db::execute('ALTER TABLE content_moderation_checks ADD COLUMN cache_hit_count INTEGER NOT NULL DEFAULT 0');
            $changes[] = 'content_moderation_checks.cache_hit_count';
        }
        if (!$this->columnExists($driver, 'content_moderation_checks', 'last_cache_hit_at')) {
            $type = $driver === 'sqlite' ? 'TEXT' : ($driver === 'pgsql' ? 'TIMESTAMP' : 'DATETIME');
            Db::execute("ALTER TABLE content_moderation_checks ADD COLUMN last_cache_hit_at {$type} NULL");
            $changes[] = 'content_moderation_checks.last_cache_hit_at';
        }
        $changes[] = 'content_moderation_checks';
        $changes[] = 'content_violations';
        foreach ($this->loginThrottleTableSql($driver) as $sql) {
            Db::execute($sql);
        }
        $changes[] = 'login_throttle_events';
        foreach ($this->adminNavigationTableSql($driver) as $sql) {
            Db::execute($sql);
        }
        $changes[] = 'admin_navigation_preferences';
        foreach ($this->subscriptionTableSql($driver) as $sql) {
            Db::execute($sql);
        }
        $planTierAdded = false;
        if (!$this->columnExists($driver, 'subscription_plans', 'tier_level')) {
            Db::execute('ALTER TABLE subscription_plans ADD COLUMN tier_level INTEGER NOT NULL DEFAULT 1');
            $changes[] = 'subscription_plans.tier_level';
            $planTierAdded = true;
        }
        $subscriptionTierAdded = false;
        if (!$this->columnExists($driver, 'merchant_subscriptions', 'tier_level')) {
            Db::execute('ALTER TABLE merchant_subscriptions ADD COLUMN tier_level INTEGER NOT NULL DEFAULT 1');
            $changes[] = 'merchant_subscriptions.tier_level';
            $subscriptionTierAdded = true;
        }
        if ($planTierAdded) {
            Db::execute('UPDATE subscription_plans SET tier_level = CASE WHEN sort_order > 0 THEN sort_order ELSE 1 END');
        }
        if ($subscriptionTierAdded) {
            Db::execute('UPDATE merchant_subscriptions SET tier_level = COALESCE((SELECT tier_level FROM subscription_plans WHERE subscription_plans.id = merchant_subscriptions.plan_id), 1)');
        }
        $planColumns = [
            'audience_label' => $driver === 'sqlite' ? 'TEXT NULL' : 'VARCHAR(120) NULL',
            'sku_limit' => 'INTEGER NOT NULL DEFAULT 0',
            'batch_image_limit' => 'INTEGER NOT NULL DEFAULT 0',
            'concurrent_job_limit' => 'INTEGER NOT NULL DEFAULT 0',
        ];
        foreach ($planColumns as $column => $definition) {
            if (!$this->columnExists($driver, 'subscription_plans', $column)) {
                Db::execute("ALTER TABLE subscription_plans ADD COLUMN {$column} {$definition}");
                $changes[] = 'subscription_plans.' . $column;
            }
            if (!$this->columnExists($driver, 'merchant_subscriptions', $column)) {
                Db::execute("ALTER TABLE merchant_subscriptions ADD COLUMN {$column} {$definition}");
                $changes[] = 'merchant_subscriptions.' . $column;
            }
        }
        $changes[] = 'subscription_plans';
        $changes[] = 'merchant_subscriptions';
        foreach ($this->productFeedbackTableSql($driver) as $sql) {
            Db::execute($sql);
        }
        $changes[] = 'product_feedback';
        foreach ($this->promptTemplateTableSql($driver) as $sql) {
            Db::execute($sql);
        }
        if (!$this->columnExists($driver, 'prompt_templates', 'is_customized')) {
            $type = $driver === 'mysql' ? 'TINYINT' : ($driver === 'pgsql' ? 'SMALLINT' : 'INTEGER');
            Db::execute("ALTER TABLE prompt_templates ADD COLUMN is_customized {$type} NOT NULL DEFAULT 0");
            $changes[] = 'prompt_templates.is_customized';
        }
        $changes[] = 'prompt_templates';
        foreach ($this->imageToolResultTableSql($driver) as $sql) {
            Db::execute($sql);
        }
        $changes[] = 'image_tool_results';
        foreach ($this->assetBatchLabelTableSql($driver) as $sql) {
            Db::execute($sql);
        }
        $changes[] = 'asset_batch_labels';
        foreach ($this->canvasEditTableSql($driver) as $sql) {
            Db::execute($sql);
        }
        $changes[] = 'canvas_edits';
        foreach ($this->canvasWorkspaceTableSql($driver) as $sql) {
            Db::execute($sql);
        }
        $changes[] = 'canvas_workspaces';
        foreach (CreativeProjectSchema::statements($driver) as $sql) {
            Db::execute($sql);
        }
        $changes[] = 'creative_projects';
        $changes[] = 'creative_project_revisions';
        $changes[] = 'creative_project_assets';
        $changes[] = 'creative_project_runs';
        foreach ($this->workspaceProjectPreferenceTableSql($driver) as $sql) {
            Db::execute($sql);
        }
        $changes[] = 'workspace_project_preferences';
        foreach ($this->freeGenerationTableSql($driver) as $sql) {
            Db::execute($sql);
        }
        $changes[] = 'free_generation_jobs';
        if (!$this->columnExists($driver, 'free_generation_jobs', 'reference_images_json')) {
            $type = $driver === 'mysql' ? 'LONGTEXT NULL' : "TEXT NOT NULL DEFAULT '[]'";
            Db::execute("ALTER TABLE free_generation_jobs ADD COLUMN reference_images_json {$type}");
            $changes[] = 'free_generation_jobs.reference_images_json';
        }
        $freeGenerationColumns = [
            'prompt_template_id' => $driver === 'mysql' ? 'BIGINT UNSIGNED NULL' : ($driver === 'sqlite' ? 'INTEGER NULL' : 'BIGINT NULL'),
            'prompt_template_code' => $driver === 'sqlite' ? 'TEXT NULL' : 'VARCHAR(100) NULL',
            'prompt_template_name' => $driver === 'sqlite' ? 'TEXT NULL' : 'VARCHAR(160) NULL',
            'prompt_template_content' => $driver === 'mysql' ? 'LONGTEXT NULL' : 'TEXT NULL',
            'subject_text' => $driver === 'mysql' ? 'LONGTEXT NULL' : 'TEXT NULL',
            'user_addition' => $driver === 'mysql' ? 'LONGTEXT NULL' : 'TEXT NULL',
            'reference_count' => 'INTEGER NOT NULL DEFAULT 0',
            'reference_fingerprints_json' => $driver === 'mysql' ? 'LONGTEXT NULL' : "TEXT NOT NULL DEFAULT '[]'",
            'outbound_reference_sha256' => $driver === 'sqlite' ? 'TEXT NULL' : 'VARCHAR(64) NULL',
        ];
        foreach ($freeGenerationColumns as $column => $definition) {
            if (!$this->columnExists($driver, 'free_generation_jobs', $column)) {
                Db::execute("ALTER TABLE free_generation_jobs ADD COLUMN {$column} {$definition}");
                $changes[] = 'free_generation_jobs.' . $column;
            }
        }
        foreach ($this->aiCapabilityTableSql($driver) as $sql) {
            Db::execute($sql);
        }
        foreach ([
            'source_visible' => 'INTEGER NOT NULL DEFAULT 1',
            'source_last_seen_at' => $driver === 'sqlite' ? 'TEXT NULL' : ($driver === 'pgsql' ? 'TIMESTAMP NULL' : 'DATETIME NULL'),
            'lifecycle_status' => $driver === 'sqlite' ? "TEXT NOT NULL DEFAULT 'configured'" : "VARCHAR(30) NOT NULL DEFAULT 'configured'",
            'archived_at' => $driver === 'sqlite' ? 'TEXT NULL' : ($driver === 'pgsql' ? 'TIMESTAMP NULL' : 'DATETIME NULL'),
        ] as $column => $definition) {
            if (!$this->columnExists($driver, 'ai_models', $column)) {
                Db::execute("ALTER TABLE ai_models ADD COLUMN {$column} {$definition}");
                $changes[] = 'ai_models.' . $column;
            }
        }
        foreach (AiCapabilityCenterSchema::statements($driver) as $sql) {
            Db::execute($sql);
        }
        foreach ([
            'workflow_version_id' => $driver === 'sqlite' ? 'INTEGER NULL' : 'BIGINT NULL',
        ] as $column => $definition) {
            if (!$this->columnExists($driver, 'ai_capability_tests', $column)) {
                Db::execute("ALTER TABLE ai_capability_tests ADD COLUMN {$column} {$definition}");
                $changes[] = 'ai_capability_tests.' . $column;
            }
        }
        foreach ([
            'workflow_version_id' => $driver === 'sqlite' ? 'INTEGER NULL' : 'BIGINT NULL',
        ] as $column => $definition) {
            if (!$this->columnExists($driver, 'ai_business_compatibilities', $column)) {
                Db::execute("ALTER TABLE ai_business_compatibilities ADD COLUMN {$column} {$definition}");
                $changes[] = 'ai_business_compatibilities.' . $column;
            }
        }
        array_push($changes, ...$this->backfillAiCapabilityCenter());
        $changes[] = 'ai_models';
        if ($this->columnExists($driver, 'ai_models', 'catalog_active')) {
            if ($this->indexExists($driver, 'ai_models', 'idx_ai_models_enabled')) {
                Db::execute($driver === 'mysql'
                    ? 'DROP INDEX idx_ai_models_enabled ON ai_models'
                    : 'DROP INDEX idx_ai_models_enabled');
            }
            Db::execute('ALTER TABLE ai_models DROP COLUMN catalog_active');
            Db::execute($driver === 'mysql'
                ? 'CREATE INDEX idx_ai_models_enabled ON ai_models(enabled, sort_order, id)'
                : 'CREATE INDEX IF NOT EXISTS idx_ai_models_enabled ON ai_models(enabled, sort_order, id)');
            $changes[] = 'ai_models.catalog_active_removed';
        }
        $changes[] = 'ai_capability_routes';
        $changes[] = 'ai_model_prices';
        $changes[] = 'ai_model_calls';
        $changes[] = 'ai_model_sync_batches';
        $changes[] = 'ai_model_capabilities';
        $changes[] = 'ai_capability_tests';
        $changes[] = 'ai_business_compatibilities';
        $aiModelCallColumns = [
            'attempt_no' => 'INTEGER NULL',
            'route_role' => $driver === 'sqlite' ? 'TEXT NULL' : 'VARCHAR(30) NULL',
            'protocol' => $driver === 'sqlite' ? 'TEXT NULL' : 'VARCHAR(40) NULL',
            'http_status' => 'INTEGER NULL',
            'actual_cost' => $driver === 'mysql' ? 'DECIMAL(16,6) NULL' : ($driver === 'pgsql' ? 'NUMERIC(16,6) NULL' : 'NUMERIC NULL'),
            'started_at' => $driver === 'sqlite' ? 'TEXT NULL' : ($driver === 'pgsql' ? 'TIMESTAMP NULL' : 'DATETIME NULL'),
            'finished_at' => $driver === 'sqlite' ? 'TEXT NULL' : ($driver === 'pgsql' ? 'TIMESTAMP NULL' : 'DATETIME NULL'),
        ];
        foreach ($aiModelCallColumns as $column => $definition) {
            if (!$this->columnExists($driver, 'ai_model_calls', $column)) {
                Db::execute("ALTER TABLE ai_model_calls ADD COLUMN {$column} {$definition}");
                $changes[] = 'ai_model_calls.' . $column;
            }
        }
        array_push($changes, ...$this->migrateModelCatalogToSub2Api($driver));
        array_push($changes, ...$this->dropLegacyProviderCallColumns($driver));
        array_push($changes, ...$this->dropLegacyProviderPoolTables($driver));
        foreach ($this->mediaWorkflowTemplateTableSql($driver) as $sql) {
            Db::execute($sql);
        }
        $changes[] = 'media_workflow_templates';
        foreach (ProductQualitySchema::statements($driver) as $sql) {
            Db::execute($sql);
        }
        foreach ([
            'charged_credits' => 'INTEGER NULL',
            'consume_ledger_id' => $driver === 'mysql' ? 'BIGINT UNSIGNED NULL' : ($driver === 'sqlite' ? 'INTEGER NULL' : 'BIGINT NULL'),
            'technical_refund_ledger_id' => $driver === 'mysql' ? 'BIGINT UNSIGNED NULL' : ($driver === 'sqlite' ? 'INTEGER NULL' : 'BIGINT NULL'),
            'quality_refund_ledger_id' => $driver === 'mysql' ? 'BIGINT UNSIGNED NULL' : ($driver === 'sqlite' ? 'INTEGER NULL' : 'BIGINT NULL'),
            'stage_timestamps_json' => $driver === 'mysql' ? 'LONGTEXT NULL' : "TEXT NOT NULL DEFAULT '{}'",
        ] as $column => $definition) {
            if (!$this->columnExists($driver, 'generation_job_items', $column)) {
                Db::execute("ALTER TABLE generation_job_items ADD COLUMN {$column} {$definition}");
                $changes[] = 'generation_job_items.' . $column;
            }
        }
        if (!$this->columnExists($driver, 'credit_ledger', 'idempotency_key')) {
            $definition = $driver === 'sqlite' ? 'TEXT NULL' : 'VARCHAR(190) NULL';
            Db::execute("ALTER TABLE credit_ledger ADD COLUMN idempotency_key {$definition}");
            $changes[] = 'credit_ledger.idempotency_key';
        }
        if (!$this->indexExists($driver, 'credit_ledger', 'uk_credit_ledger_idempotency')) {
            Db::execute($driver === 'mysql'
                ? 'CREATE UNIQUE INDEX uk_credit_ledger_idempotency ON credit_ledger(idempotency_key)'
                : 'CREATE UNIQUE INDEX IF NOT EXISTS uk_credit_ledger_idempotency ON credit_ledger(idempotency_key)');
            $changes[] = 'uk_credit_ledger_idempotency';
        }
        $changes[] = 'creative_products';
        $changes[] = 'workflow_template_versions';
        $changes[] = 'generation_execution_attempts';
        $changes[] = 'generation_quality_appeals';
        foreach ($this->visionTaskTableSql($driver) as $sql) {
            Db::execute($sql);
        }
        foreach ([
            'progress_percent' => 'INTEGER NOT NULL DEFAULT 0',
            'progress_stage' => $driver === 'sqlite' ? "TEXT NOT NULL DEFAULT 'queued'" : "VARCHAR(40) NOT NULL DEFAULT 'queued'",
            'progress_message' => $driver === 'sqlite' ? "TEXT NULL" : "VARCHAR(255) NULL",
            'diagnostic_json' => $driver === 'mysql' ? 'LONGTEXT NULL' : "TEXT NOT NULL DEFAULT '{}'",
            'input_image_count' => 'INTEGER NOT NULL DEFAULT 1',
            'original_input_bytes' => $driver === 'sqlite' ? 'INTEGER NOT NULL DEFAULT 0' : 'BIGINT NOT NULL DEFAULT 0',
            'normalized_input_bytes' => $driver === 'sqlite' ? 'INTEGER NOT NULL DEFAULT 0' : 'BIGINT NOT NULL DEFAULT 0',
            'client_submission_id' => $driver === 'sqlite' ? 'TEXT NULL' : 'VARCHAR(96) NULL',
        ] as $column => $definition) {
            if (!$this->columnExists($driver, 'vision_tasks', $column)) {
                Db::execute("ALTER TABLE vision_tasks ADD COLUMN {$column} {$definition}");
                $changes[] = 'vision_tasks.' . $column;
            }
        }
        if (!$this->indexExists($driver, 'vision_tasks', 'uk_vision_tasks_submission')) {
            Db::execute('CREATE UNIQUE INDEX uk_vision_tasks_submission ON vision_tasks(merchant_id, client_submission_id)');
            $changes[] = 'uk_vision_tasks_submission';
        }
        $changes[] = 'vision_tasks';
        $changes[] = 'vision_result_cache';
        foreach ([
            'output_preset' => $driver === 'sqlite' ? "TEXT NOT NULL DEFAULT 'square_1_1'" : "VARCHAR(40) NOT NULL DEFAULT 'square_1_1'",
            'output_width' => 'INTEGER NOT NULL DEFAULT 1024',
            'output_height' => 'INTEGER NOT NULL DEFAULT 1024',
            'resize_mode' => $driver === 'sqlite' ? "TEXT NOT NULL DEFAULT 'extend'" : "VARCHAR(20) NOT NULL DEFAULT 'extend'",
            'operation' => $driver === 'sqlite' ? "TEXT NOT NULL DEFAULT 'ai_edit'" : "VARCHAR(20) NOT NULL DEFAULT 'ai_edit'",
        ] as $column => $definition) {
            if (!$this->columnExists($driver, 'canvas_edits', $column)) {
                Db::execute("ALTER TABLE canvas_edits ADD COLUMN {$column} {$definition}");
                $changes[] = 'canvas_edits.' . $column;
            }
        }

        foreach (AdminOnboardingSchema::statements($driver) as $sql) {
            Db::execute($sql);
        }
        $changes[] = 'admin_onboarding_progress';
        if (!$onboardingTableExisted) {
            $onboarding = new AdminOnboardingService();
            foreach (Db::name('admin_users')->column('id') as $adminId) {
                $onboarding->createCompleted((int) $adminId);
            }
            $changes[] = 'admin_onboarding_progress.existing_install_completed';
        }
        $legacyNavigationIds = [];
        foreach (Db::name('admin_navigation_preferences')->field('id,path')->select()->toArray() as $navigationRow) {
            $path = (string) ($navigationRow['path'] ?? '');
            if (str_starts_with($path, '/admin/ai-capabilities')
                || str_starts_with($path, '/admin/ai-models')
                || str_starts_with($path, '/admin/ai-assignments')
                || str_starts_with($path, '/admin/ai-compatibility')
                || str_starts_with($path, '/admin/prompts/products/')) {
                $legacyNavigationIds[] = (int) $navigationRow['id'];
            }
        }
        $legacyAdminNavigation = $legacyNavigationIds === []
            ? 0
            : Db::name('admin_navigation_preferences')->whereIn('id', $legacyNavigationIds)->delete();
        if ($legacyAdminNavigation > 0) {
            $changes[] = 'admin_navigation_preferences.legacy_ai_entries_removed';
        }

        array_push($changes, ...$this->retirePodCarouselFeature($driver));
        array_push($changes, ...$this->retireLegacyImageModels());
        $promptTemplates = new PromptTemplateService();
        $promptMigrations = new PromptTemplateMigrationService();
        if ($promptMigrations->flattenStructuredPromptTemplates() > 0) {
            $changes[] = 'prompt_templates.structured_templates_flattened';
        }
        if ($promptMigrations->restoreLegacyImageSafeAreaBoundary($promptTemplates) > 0) {
            $changes[] = 'prompt_templates.image_safe_area_restored';
        }
        if ($promptMigrations->retireFreeRuntimeProductRestriction() > 0) {
            $changes[] = 'prompt_templates.free_runtime_product_restriction_removed';
        }
        if ($promptMigrations->retireRemovedPromptRows() > 0) {
            $changes[] = 'prompt_templates.retired_internal_fragments_removed';
        }
        if ($promptMigrations->synchronizeBuiltIns($promptTemplates) > 0) {
            $changes[] = 'built_in_prompt_templates';
        }

        return array_values(array_unique($changes));
    }

    private function columnExists(string $driver, string $table, string $column): bool
    {
        if ($driver === 'sqlite') {
            foreach (Db::query('PRAGMA table_info(' . $table . ')') as $row) {
                if ((string) ($row['name'] ?? '') === $column) {
                    return true;
                }
            }
            return false;
        }
        if ($driver === 'pgsql') {
            return Db::query('SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ? LIMIT 1', [$table, $column]) !== [];
        }

        return Db::query('SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1', [$table, $column]) !== [];
    }

    private function indexExists(string $driver, string $table, string $index): bool
    {
        if ($driver === 'sqlite') {
            foreach (Db::query('PRAGMA index_list(' . $table . ')') as $row) {
                if ((string) ($row['name'] ?? '') === $index) {
                    return true;
                }
            }
            return false;
        }
        if ($driver === 'pgsql') {
            return Db::query('SELECT 1 FROM pg_indexes WHERE schemaname = current_schema() AND tablename = ? AND indexname = ? LIMIT 1', [$table, $index]) !== [];
        }

        return Db::query('SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? LIMIT 1', [$table, $index]) !== [];
    }

    private function tableExists(string $driver, string $table): bool
    {
        if ($driver === 'sqlite') {
            return Db::query(
                "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ? LIMIT 1",
                [$table]
            ) !== [];
        }
        if ($driver === 'pgsql') {
            return Db::query(
                'SELECT 1 FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ? LIMIT 1',
                [$table]
            ) !== [];
        }

        return Db::query(
            'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1',
            [$table]
        ) !== [];
    }

    private function backfillSkuReports(): void
    {
        foreach (Db::name('skus')->field('id,merchant_id')->select()->toArray() as $sku) {
            $project = Db::name('detail_page_projects')
                ->where('merchant_id', (int) $sku['merchant_id'])
                ->where('sku_id', (int) $sku['id'])
                ->order('id', 'desc')
                ->find();
            if (!$project) {
                continue;
            }
            Db::name('skus')->where('id', (int) $sku['id'])->update([
                'search_terms' => json_encode(array_values(array_unique(array_filter([(string) ($project['product_name'] ?? ''), (string) ($project['category'] ?? '')]))), JSON_UNESCAPED_UNICODE),
                'report_materials' => $project['materials'] ?? null,
                'report_appearance' => $project['appearance'] ?? null,
                'report_target_audience' => $project['target_audience'] ?? null,
                'report_use_scenarios' => (string) ($project['use_scenarios'] ?? '[]'),
                'report_core_functions' => (string) ($project['core_functions'] ?? '[]'),
                'report_uncertain_points' => (string) ($project['uncertain_points'] ?? '[]'),
                'report_prohibited_claims' => (string) ($project['prohibited_claims'] ?? '[]'),
                'report_brand_notes' => $project['brand_notes'] ?? null,
                'report_market_research_json' => $project['market_research_json'] ?? null,
                'report_market_query' => $project['market_research_query'] ?? null,
                'report_market_updated_at' => $project['market_research_updated_at'] ?? null,
                'report_status' => 'ready',
                'report_source_project_id' => (int) $project['id'],
                'report_updated_at' => $project['updated_at'] ?? null,
            ]);
        }
    }

}
