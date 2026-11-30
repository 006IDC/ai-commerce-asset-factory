<?php

declare(strict_types=1);

namespace app\service;

use think\facade\Db;

trait ArchitectureClosureSchemaSql
{
    private function migrationTableSql(string $driver): array
    {
        if ($driver === 'mysql') {
            return [
                'CREATE TABLE IF NOT EXISTS storage_migrations (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, source_type VARCHAR(30) NOT NULL, source_id BIGINT UNSIGNED NOT NULL, merchant_id BIGINT UNSIGNED NOT NULL, source_url TEXT NOT NULL, target_url TEXT NULL, status VARCHAR(30) NOT NULL DEFAULT \'pending\', attempts INT NOT NULL DEFAULT 0, error_message TEXT NULL, completed_at DATETIME NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id), UNIQUE KEY uk_storage_migration_source (source_type, source_id), KEY idx_storage_migration_status (status, id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ];
        }
        if ($driver === 'pgsql') {
            return [
                'CREATE TABLE IF NOT EXISTS storage_migrations (id BIGSERIAL PRIMARY KEY, source_type VARCHAR(30) NOT NULL, source_id BIGINT NOT NULL, merchant_id BIGINT NOT NULL, source_url TEXT NOT NULL, target_url TEXT NULL, status VARCHAR(30) NOT NULL DEFAULT \'pending\', attempts INTEGER NOT NULL DEFAULT 0, error_message TEXT NULL, completed_at TIMESTAMP NULL, created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL, UNIQUE (source_type, source_id))',
                'CREATE INDEX IF NOT EXISTS idx_storage_migration_status ON storage_migrations(status, id)',
            ];
        }

        return [
            'CREATE TABLE IF NOT EXISTS storage_migrations (id INTEGER PRIMARY KEY AUTOINCREMENT, source_type TEXT NOT NULL, source_id INTEGER NOT NULL, merchant_id INTEGER NOT NULL, source_url TEXT NOT NULL, target_url TEXT NULL, status TEXT NOT NULL DEFAULT \'pending\', attempts INTEGER NOT NULL DEFAULT 0, error_message TEXT NULL, completed_at TEXT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE (source_type, source_id))',
            'CREATE INDEX IF NOT EXISTS idx_storage_migration_status ON storage_migrations(status, id)',
        ];
    }

    private function adminNavigationTableSql(string $driver): array
    {
        if ($driver === 'mysql') {
            return [
                'CREATE TABLE IF NOT EXISTS admin_navigation_preferences (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, admin_id BIGINT UNSIGNED NOT NULL, path VARCHAR(255) NOT NULL, title VARCHAR(160) NOT NULL, is_favorite TINYINT NOT NULL DEFAULT 0, last_visited_at DATETIME NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id), UNIQUE KEY uk_admin_navigation_path (admin_id, path), KEY idx_admin_navigation_recent (admin_id, last_visited_at), CONSTRAINT fk_admin_navigation_admin FOREIGN KEY (admin_id) REFERENCES admin_users (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ];
        }
        if ($driver === 'pgsql') {
            return [
                'CREATE TABLE IF NOT EXISTS admin_navigation_preferences (id BIGSERIAL PRIMARY KEY, admin_id BIGINT NOT NULL REFERENCES admin_users(id), path VARCHAR(255) NOT NULL, title VARCHAR(160) NOT NULL, is_favorite SMALLINT NOT NULL DEFAULT 0, last_visited_at TIMESTAMP NOT NULL, created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL, UNIQUE (admin_id, path))',
                'CREATE INDEX IF NOT EXISTS idx_admin_navigation_recent ON admin_navigation_preferences(admin_id, last_visited_at DESC)',
            ];
        }
        return [
            'CREATE TABLE IF NOT EXISTS admin_navigation_preferences (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_id INTEGER NOT NULL, path TEXT NOT NULL, title TEXT NOT NULL, is_favorite INTEGER NOT NULL DEFAULT 0, last_visited_at TEXT NOT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE (admin_id, path), FOREIGN KEY (admin_id) REFERENCES admin_users(id))',
            'CREATE INDEX IF NOT EXISTS idx_admin_navigation_recent ON admin_navigation_preferences(admin_id, last_visited_at)',
        ];
    }

    private function marketResearchTableSql(string $driver): array
    {
        if ($driver === 'mysql') {
            return [
                'CREATE TABLE IF NOT EXISTS market_research_cache (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, merchant_id BIGINT UNSIGNED NOT NULL, sku_id BIGINT UNSIGNED NULL, query_hash CHAR(64) NOT NULL, query_text TEXT NOT NULL, result_json LONGTEXT NOT NULL, source_count INT NOT NULL DEFAULT 0, provider_credits INT NOT NULL DEFAULT 0, expires_at DATETIME NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id), UNIQUE KEY uk_market_research_merchant_query (merchant_id, query_hash), KEY idx_market_research_expiry (expires_at), CONSTRAINT fk_market_research_merchant FOREIGN KEY (merchant_id) REFERENCES merchants (id), CONSTRAINT fk_market_research_sku FOREIGN KEY (sku_id) REFERENCES skus (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ];
        }
        if ($driver === 'pgsql') {
            return [
                'CREATE TABLE IF NOT EXISTS market_research_cache (id BIGSERIAL PRIMARY KEY, merchant_id BIGINT NOT NULL REFERENCES merchants(id), sku_id BIGINT NULL REFERENCES skus(id), query_hash CHAR(64) NOT NULL, query_text TEXT NOT NULL, result_json TEXT NOT NULL, source_count INTEGER NOT NULL DEFAULT 0, provider_credits INTEGER NOT NULL DEFAULT 0, expires_at TIMESTAMP NOT NULL, created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL, UNIQUE (merchant_id, query_hash))',
                'CREATE INDEX IF NOT EXISTS idx_market_research_expiry ON market_research_cache(expires_at)',
            ];
        }
        return [
            'CREATE TABLE IF NOT EXISTS market_research_cache (id INTEGER PRIMARY KEY AUTOINCREMENT, merchant_id INTEGER NOT NULL, sku_id INTEGER NULL, query_hash TEXT NOT NULL, query_text TEXT NOT NULL, result_json TEXT NOT NULL, source_count INTEGER NOT NULL DEFAULT 0, provider_credits INTEGER NOT NULL DEFAULT 0, expires_at TEXT NOT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE (merchant_id, query_hash), FOREIGN KEY (merchant_id) REFERENCES merchants(id), FOREIGN KEY (sku_id) REFERENCES skus(id))',
            'CREATE INDEX IF NOT EXISTS idx_market_research_expiry ON market_research_cache(expires_at)',
        ];
    }

    private function detailPageTableSql(string $driver): array
    {
        if ($driver === 'mysql') {
            return [
                "CREATE TABLE IF NOT EXISTS detail_page_projects (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, merchant_id BIGINT UNSIGNED NOT NULL, created_by_user_id BIGINT UNSIGNED NULL, sku_id BIGINT UNSIGNED NULL, product_name VARCHAR(160) NOT NULL, category VARCHAR(100) NOT NULL, materials TEXT NULL, appearance TEXT NULL, target_audience TEXT NULL, use_scenarios LONGTEXT NOT NULL, selling_points LONGTEXT NOT NULL, core_functions LONGTEXT NOT NULL, uncertain_points LONGTEXT NOT NULL, prohibited_claims LONGTEXT NOT NULL, product_description LONGTEXT NULL, brand_notes TEXT NULL, creative_brief TEXT NULL, screen_plan LONGTEXT NOT NULL, source_image_url TEXT NOT NULL, source_image_backup_url TEXT NULL, platform VARCHAR(40) NOT NULL, language VARCHAR(20) NOT NULL DEFAULT 'zh-CN', status VARCHAR(30) NOT NULL DEFAULT 'draft', created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id), KEY idx_detail_projects_merchant (merchant_id, id), KEY idx_detail_projects_sku (sku_id, id), CONSTRAINT fk_detail_projects_merchant FOREIGN KEY (merchant_id) REFERENCES merchants (id), CONSTRAINT fk_detail_projects_user FOREIGN KEY (created_by_user_id) REFERENCES merchant_users (id), CONSTRAINT fk_detail_projects_sku FOREIGN KEY (sku_id) REFERENCES skus (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
                "CREATE TABLE IF NOT EXISTS detail_page_messages (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, project_id BIGINT UNSIGNED NOT NULL, merchant_id BIGINT UNSIGNED NOT NULL, role VARCHAR(20) NOT NULL, content LONGTEXT NOT NULL, request_id VARCHAR(190) NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id), KEY idx_detail_messages_project (project_id, id), CONSTRAINT fk_detail_messages_project FOREIGN KEY (project_id) REFERENCES detail_page_projects (id), CONSTRAINT fk_detail_messages_merchant FOREIGN KEY (merchant_id) REFERENCES merchants (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            ];
        }
        if ($driver === 'pgsql') {
            return [
                "CREATE TABLE IF NOT EXISTS detail_page_projects (id BIGSERIAL PRIMARY KEY, merchant_id BIGINT NOT NULL REFERENCES merchants(id), created_by_user_id BIGINT NULL REFERENCES merchant_users(id), sku_id BIGINT NULL REFERENCES skus(id), product_name VARCHAR(160) NOT NULL, category VARCHAR(100) NOT NULL, materials TEXT NULL, appearance TEXT NULL, target_audience TEXT NULL, use_scenarios JSONB NOT NULL DEFAULT '[]'::jsonb, selling_points JSONB NOT NULL DEFAULT '[]'::jsonb, core_functions JSONB NOT NULL DEFAULT '[]'::jsonb, uncertain_points JSONB NOT NULL DEFAULT '[]'::jsonb, prohibited_claims JSONB NOT NULL DEFAULT '[]'::jsonb, product_description TEXT NULL, brand_notes TEXT NULL, creative_brief TEXT NULL, screen_plan JSONB NOT NULL DEFAULT '[]'::jsonb, source_image_url TEXT NOT NULL, source_image_backup_url TEXT NULL, platform VARCHAR(40) NOT NULL, language VARCHAR(20) NOT NULL DEFAULT 'zh-CN', status VARCHAR(30) NOT NULL DEFAULT 'draft', created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL)",
                'CREATE INDEX IF NOT EXISTS idx_detail_projects_merchant ON detail_page_projects(merchant_id, id)',
                "CREATE TABLE IF NOT EXISTS detail_page_messages (id BIGSERIAL PRIMARY KEY, project_id BIGINT NOT NULL REFERENCES detail_page_projects(id), merchant_id BIGINT NOT NULL REFERENCES merchants(id), role VARCHAR(20) NOT NULL, content TEXT NOT NULL, request_id VARCHAR(190) NULL, created_at TIMESTAMP NOT NULL)",
                'CREATE INDEX IF NOT EXISTS idx_detail_messages_project ON detail_page_messages(project_id, id)',
            ];
        }
        return [
            "CREATE TABLE IF NOT EXISTS detail_page_projects (id INTEGER PRIMARY KEY AUTOINCREMENT, merchant_id INTEGER NOT NULL, created_by_user_id INTEGER NULL, sku_id INTEGER NULL, product_name TEXT NOT NULL, category TEXT NOT NULL, materials TEXT NULL, appearance TEXT NULL, target_audience TEXT NULL, use_scenarios TEXT NOT NULL DEFAULT '[]', selling_points TEXT NOT NULL DEFAULT '[]', core_functions TEXT NOT NULL DEFAULT '[]', uncertain_points TEXT NOT NULL DEFAULT '[]', prohibited_claims TEXT NOT NULL DEFAULT '[]', product_description TEXT NULL, brand_notes TEXT NULL, creative_brief TEXT NULL, screen_plan TEXT NOT NULL DEFAULT '[]', source_image_url TEXT NOT NULL, source_image_backup_url TEXT NULL, platform TEXT NOT NULL, language TEXT NOT NULL DEFAULT 'zh-CN', status TEXT NOT NULL DEFAULT 'draft', created_at TEXT NOT NULL, updated_at TEXT NOT NULL, FOREIGN KEY (merchant_id) REFERENCES merchants(id), FOREIGN KEY (created_by_user_id) REFERENCES merchant_users(id), FOREIGN KEY (sku_id) REFERENCES skus(id))",
            'CREATE INDEX IF NOT EXISTS idx_detail_projects_merchant ON detail_page_projects(merchant_id, id)',
            "CREATE TABLE IF NOT EXISTS detail_page_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL, merchant_id INTEGER NOT NULL, role TEXT NOT NULL, content TEXT NOT NULL, request_id TEXT NULL, created_at TEXT NOT NULL, FOREIGN KEY (project_id) REFERENCES detail_page_projects(id), FOREIGN KEY (merchant_id) REFERENCES merchants(id))",
            'CREATE INDEX IF NOT EXISTS idx_detail_messages_project ON detail_page_messages(project_id, id)',
        ];
    }

    private function generationItemTableSql(string $driver): array
    {
        if ($driver === 'mysql') {
            return [
                "CREATE TABLE IF NOT EXISTS generation_job_items (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, job_id BIGINT UNSIGNED NOT NULL, merchant_id BIGINT UNSIGNED NOT NULL, position INT NOT NULL, asset_type VARCHAR(60) NOT NULL, occurrence INT NOT NULL DEFAULT 1, type_total INT NOT NULL DEFAULT 1, estimated_credits INT NOT NULL DEFAULT 0, status VARCHAR(30) NOT NULL DEFAULT 'queued', attempts INT NOT NULL DEFAULT 0, manual_retry_count INT NOT NULL DEFAULT 0, next_retry_at DATETIME NULL, last_retry_reason TEXT NULL, worker_slot INT NULL, reservation_ledger_id BIGINT UNSIGNED NULL, asset_id BIGINT UNSIGNED NULL, request_id VARCHAR(190) NULL, error_message TEXT NULL, stage_timestamps_json LONGTEXT NULL, started_at DATETIME NULL, completed_at DATETIME NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id), UNIQUE KEY uk_generation_items_position (job_id, position), KEY idx_generation_items_queue (status, id), KEY idx_generation_items_retry (status, next_retry_at, id), KEY idx_generation_items_job (job_id, status, id), KEY idx_generation_items_merchant (merchant_id, status, id), CONSTRAINT fk_generation_items_job FOREIGN KEY (job_id) REFERENCES generation_jobs (id), CONSTRAINT fk_generation_items_merchant FOREIGN KEY (merchant_id) REFERENCES merchants (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            ];
        }
        if ($driver === 'pgsql') {
            return [
                "CREATE TABLE IF NOT EXISTS generation_job_items (id BIGSERIAL PRIMARY KEY, job_id BIGINT NOT NULL REFERENCES generation_jobs(id), merchant_id BIGINT NOT NULL REFERENCES merchants(id), position INTEGER NOT NULL, asset_type VARCHAR(60) NOT NULL, occurrence INTEGER NOT NULL DEFAULT 1, type_total INTEGER NOT NULL DEFAULT 1, estimated_credits INTEGER NOT NULL DEFAULT 0, status VARCHAR(30) NOT NULL DEFAULT 'queued', attempts INTEGER NOT NULL DEFAULT 0, manual_retry_count INTEGER NOT NULL DEFAULT 0, next_retry_at TIMESTAMP NULL, last_retry_reason TEXT NULL, worker_slot INTEGER NULL, reservation_ledger_id BIGINT NULL, asset_id BIGINT NULL, request_id VARCHAR(190) NULL, error_message TEXT NULL, stage_timestamps_json TEXT NOT NULL DEFAULT '{}', started_at TIMESTAMP NULL, completed_at TIMESTAMP NULL, created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL, UNIQUE (job_id, position))",
                'CREATE INDEX IF NOT EXISTS idx_generation_items_queue ON generation_job_items(status, id)',
                'CREATE INDEX IF NOT EXISTS idx_generation_items_job ON generation_job_items(job_id, status, id)',
                'CREATE INDEX IF NOT EXISTS idx_generation_items_merchant ON generation_job_items(merchant_id, status, id)',
            ];
        }

        return [
            "CREATE TABLE IF NOT EXISTS generation_job_items (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id INTEGER NOT NULL, merchant_id INTEGER NOT NULL, position INTEGER NOT NULL, asset_type TEXT NOT NULL, occurrence INTEGER NOT NULL DEFAULT 1, type_total INTEGER NOT NULL DEFAULT 1, estimated_credits INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'queued', attempts INTEGER NOT NULL DEFAULT 0, manual_retry_count INTEGER NOT NULL DEFAULT 0, next_retry_at TEXT NULL, last_retry_reason TEXT NULL, worker_slot INTEGER NULL, reservation_ledger_id INTEGER NULL, asset_id INTEGER NULL, request_id TEXT NULL, error_message TEXT NULL, stage_timestamps_json TEXT NOT NULL DEFAULT '{}', started_at TEXT NULL, completed_at TEXT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE (job_id, position), FOREIGN KEY (job_id) REFERENCES generation_jobs(id), FOREIGN KEY (merchant_id) REFERENCES merchants(id))",
            'CREATE INDEX IF NOT EXISTS idx_generation_items_queue ON generation_job_items(status, id)',
            'CREATE INDEX IF NOT EXISTS idx_generation_items_job ON generation_job_items(job_id, status, id)',
            'CREATE INDEX IF NOT EXISTS idx_generation_items_merchant ON generation_job_items(merchant_id, status, id)',
        ];
    }

    private function contentSafetyTableSql(string $driver): array
    {
        if ($driver === 'mysql') {
            return [
                'CREATE TABLE IF NOT EXISTS content_moderation_checks (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, merchant_id BIGINT UNSIGNED NULL, user_id BIGINT UNSIGNED NULL, content_type VARCHAR(20) NOT NULL, content_hash VARCHAR(64) NOT NULL, source VARCHAR(80) NOT NULL, status VARCHAR(20) NOT NULL, categories TEXT NOT NULL, reason TEXT NULL, model VARCHAR(120) NULL, request_id VARCHAR(190) NULL, cache_hit_count INT NOT NULL DEFAULT 0, last_cache_hit_at DATETIME NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id), KEY idx_moderation_checks_hash (content_hash, status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                'CREATE TABLE IF NOT EXISTS content_violations (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, merchant_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NULL, content_type VARCHAR(20) NOT NULL, content_hash VARCHAR(64) NOT NULL, source VARCHAR(80) NOT NULL, categories TEXT NOT NULL, reason TEXT NULL, content_excerpt TEXT NULL, penalty_credits INT NOT NULL DEFAULT 0, warning_email_status VARCHAR(20) NOT NULL DEFAULT \'pending\', warning_error TEXT NULL, ip_address VARCHAR(64) NOT NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id), UNIQUE KEY uk_content_violation_unique (merchant_id, content_type, content_hash), KEY idx_content_violations_created (created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ];
        }
        if ($driver === 'pgsql') {
            return [
                'CREATE TABLE IF NOT EXISTS content_moderation_checks (id BIGSERIAL PRIMARY KEY, merchant_id BIGINT NULL, user_id BIGINT NULL, content_type VARCHAR(20) NOT NULL, content_hash VARCHAR(64) NOT NULL, source VARCHAR(80) NOT NULL, status VARCHAR(20) NOT NULL, categories TEXT NOT NULL, reason TEXT NULL, model VARCHAR(120) NULL, request_id VARCHAR(190) NULL, cache_hit_count INTEGER NOT NULL DEFAULT 0, last_cache_hit_at TIMESTAMP NULL, created_at TIMESTAMP NOT NULL)',
                'CREATE INDEX IF NOT EXISTS idx_moderation_checks_hash ON content_moderation_checks(content_hash, status)',
                'CREATE TABLE IF NOT EXISTS content_violations (id BIGSERIAL PRIMARY KEY, merchant_id BIGINT NOT NULL, user_id BIGINT NULL, content_type VARCHAR(20) NOT NULL, content_hash VARCHAR(64) NOT NULL, source VARCHAR(80) NOT NULL, categories TEXT NOT NULL, reason TEXT NULL, content_excerpt TEXT NULL, penalty_credits INTEGER NOT NULL DEFAULT 0, warning_email_status VARCHAR(20) NOT NULL DEFAULT \'pending\', warning_error TEXT NULL, ip_address VARCHAR(64) NOT NULL, created_at TIMESTAMP NOT NULL, UNIQUE (merchant_id, content_type, content_hash))',
                'CREATE INDEX IF NOT EXISTS idx_content_violations_created ON content_violations(created_at)',
            ];
        }

        return [
            'CREATE TABLE IF NOT EXISTS content_moderation_checks (id INTEGER PRIMARY KEY AUTOINCREMENT, merchant_id INTEGER NULL, user_id INTEGER NULL, content_type TEXT NOT NULL, content_hash TEXT NOT NULL, source TEXT NOT NULL, status TEXT NOT NULL, categories TEXT NOT NULL, reason TEXT NULL, model TEXT NULL, request_id TEXT NULL, cache_hit_count INTEGER NOT NULL DEFAULT 0, last_cache_hit_at TEXT NULL, created_at TEXT NOT NULL)',
            'CREATE INDEX IF NOT EXISTS idx_moderation_checks_hash ON content_moderation_checks(content_hash, status)',
            'CREATE TABLE IF NOT EXISTS content_violations (id INTEGER PRIMARY KEY AUTOINCREMENT, merchant_id INTEGER NOT NULL, user_id INTEGER NULL, content_type TEXT NOT NULL, content_hash TEXT NOT NULL, source TEXT NOT NULL, categories TEXT NOT NULL, reason TEXT NULL, content_excerpt TEXT NULL, penalty_credits INTEGER NOT NULL DEFAULT 0, warning_email_status TEXT NOT NULL DEFAULT \'pending\', warning_error TEXT NULL, ip_address TEXT NOT NULL, created_at TEXT NOT NULL, UNIQUE (merchant_id, content_type, content_hash))',
            'CREATE INDEX IF NOT EXISTS idx_content_violations_created ON content_violations(created_at)',
        ];
    }

    private function loginThrottleTableSql(string $driver): array
    {
        if ($driver === 'mysql') {
            return [
                'CREATE TABLE IF NOT EXISTS login_throttle_events (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, scope VARCHAR(30) NOT NULL, key_type VARCHAR(20) NOT NULL, key_hash CHAR(64) NOT NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id), KEY idx_login_throttle_lookup (scope, key_type, key_hash, created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ];
        }
        if ($driver === 'pgsql') {
            return [
                'CREATE TABLE IF NOT EXISTS login_throttle_events (id BIGSERIAL PRIMARY KEY, scope VARCHAR(30) NOT NULL, key_type VARCHAR(20) NOT NULL, key_hash CHAR(64) NOT NULL, created_at TIMESTAMP NOT NULL)',
                'CREATE INDEX IF NOT EXISTS idx_login_throttle_lookup ON login_throttle_events(scope, key_type, key_hash, created_at)',
            ];
        }

        return [
            'CREATE TABLE IF NOT EXISTS login_throttle_events (id INTEGER PRIMARY KEY AUTOINCREMENT, scope TEXT NOT NULL, key_type TEXT NOT NULL, key_hash TEXT NOT NULL, created_at TEXT NOT NULL)',
            'CREATE INDEX IF NOT EXISTS idx_login_throttle_lookup ON login_throttle_events(scope, key_type, key_hash, created_at)',
        ];
    }

    private function subscriptionTableSql(string $driver): array
    {
        if ($driver === 'mysql') {
            return [
                'CREATE TABLE IF NOT EXISTS subscription_plans (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, code VARCHAR(40) NOT NULL, name VARCHAR(120) NOT NULL, description TEXT NULL, duration_days INT NOT NULL, price_credits INT NOT NULL DEFAULT 0, generation_unlimited TINYINT NOT NULL DEFAULT 0, recognition_unlimited TINYINT NOT NULL DEFAULT 0, daily_generation_limit INT NOT NULL DEFAULT 0, status VARCHAR(30) NOT NULL DEFAULT \'active\', sort_order INT NOT NULL DEFAULT 0, created_by_admin_id BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id), UNIQUE KEY uk_subscription_plans_code (code), KEY idx_subscription_plans_status (status, sort_order), CONSTRAINT fk_subscription_plans_admin FOREIGN KEY (created_by_admin_id) REFERENCES admin_users (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                'CREATE TABLE IF NOT EXISTS merchant_subscriptions (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, merchant_id BIGINT UNSIGNED NOT NULL, plan_id BIGINT UNSIGNED NOT NULL, plan_code VARCHAR(40) NOT NULL, plan_name VARCHAR(120) NOT NULL, price_credits INT NOT NULL, starts_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, status VARCHAR(30) NOT NULL DEFAULT \'active\', generation_unlimited TINYINT NOT NULL DEFAULT 0, recognition_unlimited TINYINT NOT NULL DEFAULT 0, daily_generation_limit INT NOT NULL DEFAULT 0, purchased_at DATETIME NOT NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id), KEY idx_merchant_subscriptions_active (merchant_id, status, expires_at), CONSTRAINT fk_merchant_subscriptions_merchant FOREIGN KEY (merchant_id) REFERENCES merchants (id), CONSTRAINT fk_merchant_subscriptions_plan FOREIGN KEY (plan_id) REFERENCES subscription_plans (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ];
        }
        if ($driver === 'pgsql') {
            return [
                'CREATE TABLE IF NOT EXISTS subscription_plans (id BIGSERIAL PRIMARY KEY, code VARCHAR(40) NOT NULL UNIQUE, name VARCHAR(120) NOT NULL, description TEXT NULL, duration_days INTEGER NOT NULL, price_credits INTEGER NOT NULL DEFAULT 0, generation_unlimited SMALLINT NOT NULL DEFAULT 0, recognition_unlimited SMALLINT NOT NULL DEFAULT 0, daily_generation_limit INTEGER NOT NULL DEFAULT 0, status VARCHAR(30) NOT NULL DEFAULT \'active\', sort_order INTEGER NOT NULL DEFAULT 0, created_by_admin_id BIGINT NULL REFERENCES admin_users(id), created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL)',
                'CREATE TABLE IF NOT EXISTS merchant_subscriptions (id BIGSERIAL PRIMARY KEY, merchant_id BIGINT NOT NULL REFERENCES merchants(id), plan_id BIGINT NOT NULL REFERENCES subscription_plans(id), plan_code VARCHAR(40) NOT NULL, plan_name VARCHAR(120) NOT NULL, price_credits INTEGER NOT NULL, starts_at TIMESTAMP NOT NULL, expires_at TIMESTAMP NOT NULL, status VARCHAR(30) NOT NULL DEFAULT \'active\', generation_unlimited SMALLINT NOT NULL DEFAULT 0, recognition_unlimited SMALLINT NOT NULL DEFAULT 0, daily_generation_limit INTEGER NOT NULL DEFAULT 0, purchased_at TIMESTAMP NOT NULL, created_at TIMESTAMP NOT NULL)',
                'CREATE INDEX IF NOT EXISTS idx_merchant_subscriptions_active ON merchant_subscriptions(merchant_id, status, expires_at)',
            ];
        }

        return [
            'CREATE TABLE IF NOT EXISTS subscription_plans (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL UNIQUE, name TEXT NOT NULL, description TEXT NULL, duration_days INTEGER NOT NULL, price_credits INTEGER NOT NULL DEFAULT 0, generation_unlimited INTEGER NOT NULL DEFAULT 0, recognition_unlimited INTEGER NOT NULL DEFAULT 0, daily_generation_limit INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT \'active\', sort_order INTEGER NOT NULL DEFAULT 0, created_by_admin_id INTEGER NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)',
            'CREATE TABLE IF NOT EXISTS merchant_subscriptions (id INTEGER PRIMARY KEY AUTOINCREMENT, merchant_id INTEGER NOT NULL, plan_id INTEGER NOT NULL, plan_code TEXT NOT NULL, plan_name TEXT NOT NULL, price_credits INTEGER NOT NULL, starts_at TEXT NOT NULL, expires_at TEXT NOT NULL, status TEXT NOT NULL DEFAULT \'active\', generation_unlimited INTEGER NOT NULL DEFAULT 0, recognition_unlimited INTEGER NOT NULL DEFAULT 0, daily_generation_limit INTEGER NOT NULL DEFAULT 0, purchased_at TEXT NOT NULL, created_at TEXT NOT NULL)',
            'CREATE INDEX IF NOT EXISTS idx_merchant_subscriptions_active ON merchant_subscriptions(merchant_id, status, expires_at)',
        ];
    }

    private function promptTemplateTableSql(string $driver): array
    {
        if ($driver === 'mysql') {
            return [
                'CREATE TABLE IF NOT EXISTS prompt_templates (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, code VARCHAR(100) NOT NULL, name VARCHAR(160) NOT NULL, scene VARCHAR(40) NOT NULL, platform VARCHAR(40) NOT NULL DEFAULT \'*\', asset_type VARCHAR(60) NOT NULL DEFAULT \'*\', content LONGTEXT NOT NULL, status VARCHAR(20) NOT NULL DEFAULT \'active\', is_default TINYINT NOT NULL DEFAULT 0, is_system TINYINT NOT NULL DEFAULT 0, is_customized TINYINT NOT NULL DEFAULT 0, created_by_admin_id BIGINT UNSIGNED NULL, updated_by_admin_id BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id), UNIQUE KEY uk_prompt_templates_code (code), KEY idx_prompt_templates_resolve (scene, platform, asset_type, status, is_default)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ];
        }
        if ($driver === 'pgsql') {
            return [
                'CREATE TABLE IF NOT EXISTS prompt_templates (id BIGSERIAL PRIMARY KEY, code VARCHAR(100) NOT NULL UNIQUE, name VARCHAR(160) NOT NULL, scene VARCHAR(40) NOT NULL, platform VARCHAR(40) NOT NULL DEFAULT \'*\', asset_type VARCHAR(60) NOT NULL DEFAULT \'*\', content TEXT NOT NULL, status VARCHAR(20) NOT NULL DEFAULT \'active\', is_default SMALLINT NOT NULL DEFAULT 0, is_system SMALLINT NOT NULL DEFAULT 0, is_customized SMALLINT NOT NULL DEFAULT 0, created_by_admin_id BIGINT NULL, updated_by_admin_id BIGINT NULL, created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL)',
                'CREATE INDEX IF NOT EXISTS idx_prompt_templates_resolve ON prompt_templates(scene, platform, asset_type, status, is_default)',
            ];
        }

        return [
            'CREATE TABLE IF NOT EXISTS prompt_templates (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL UNIQUE, name TEXT NOT NULL, scene TEXT NOT NULL, platform TEXT NOT NULL DEFAULT \'*\', asset_type TEXT NOT NULL DEFAULT \'*\', content TEXT NOT NULL, status TEXT NOT NULL DEFAULT \'active\', is_default INTEGER NOT NULL DEFAULT 0, is_system INTEGER NOT NULL DEFAULT 0, is_customized INTEGER NOT NULL DEFAULT 0, created_by_admin_id INTEGER NULL, updated_by_admin_id INTEGER NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)',
            'CREATE INDEX IF NOT EXISTS idx_prompt_templates_resolve ON prompt_templates(scene, platform, asset_type, status, is_default)',
        ];
    }

    private function productFeedbackTableSql(string $driver): array
    {
        if ($driver === 'mysql') {
            return [
                'CREATE TABLE IF NOT EXISTS product_feedback (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, merchant_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL, module VARCHAR(40) NOT NULL, rating INT NOT NULL, issue_type VARCHAR(40) NOT NULL, improvement_type VARCHAR(40) NOT NULL, desired_improvement LONGTEXT NOT NULL, usage_context LONGTEXT NULL, related_reference VARCHAR(190) NULL, allow_contact TINYINT NOT NULL DEFAULT 0, status VARCHAR(20) NOT NULL DEFAULT \'new\', priority VARCHAR(20) NOT NULL DEFAULT \'normal\', admin_note LONGTEXT NULL, handled_by_admin_id BIGINT UNSIGNED NULL, handled_at DATETIME NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id), KEY idx_product_feedback_status (status, priority, id), KEY idx_product_feedback_merchant (merchant_id, id), KEY idx_product_feedback_improvement (improvement_type, id), CONSTRAINT fk_product_feedback_merchant FOREIGN KEY (merchant_id) REFERENCES merchants (id), CONSTRAINT fk_product_feedback_user FOREIGN KEY (user_id) REFERENCES merchant_users (id), CONSTRAINT fk_product_feedback_admin FOREIGN KEY (handled_by_admin_id) REFERENCES admin_users (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ];
        }
        if ($driver === 'pgsql') {
            return [
                'CREATE TABLE IF NOT EXISTS product_feedback (id BIGSERIAL PRIMARY KEY, merchant_id BIGINT NOT NULL REFERENCES merchants(id), user_id BIGINT NOT NULL REFERENCES merchant_users(id), module VARCHAR(40) NOT NULL, rating INTEGER NOT NULL, issue_type VARCHAR(40) NOT NULL, improvement_type VARCHAR(40) NOT NULL, desired_improvement TEXT NOT NULL, usage_context TEXT NULL, related_reference VARCHAR(190) NULL, allow_contact SMALLINT NOT NULL DEFAULT 0, status VARCHAR(20) NOT NULL DEFAULT \'new\', priority VARCHAR(20) NOT NULL DEFAULT \'normal\', admin_note TEXT NULL, handled_by_admin_id BIGINT NULL REFERENCES admin_users(id), handled_at TIMESTAMP NULL, created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL)',
                'CREATE INDEX IF NOT EXISTS idx_product_feedback_status ON product_feedback(status, priority, id)',
                'CREATE INDEX IF NOT EXISTS idx_product_feedback_merchant ON product_feedback(merchant_id, id)',
                'CREATE INDEX IF NOT EXISTS idx_product_feedback_improvement ON product_feedback(improvement_type, id)',
            ];
        }

        return [
            'CREATE TABLE IF NOT EXISTS product_feedback (id INTEGER PRIMARY KEY AUTOINCREMENT, merchant_id INTEGER NOT NULL, user_id INTEGER NOT NULL, module TEXT NOT NULL, rating INTEGER NOT NULL, issue_type TEXT NOT NULL, improvement_type TEXT NOT NULL, desired_improvement TEXT NOT NULL, usage_context TEXT NULL, related_reference TEXT NULL, allow_contact INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT \'new\', priority TEXT NOT NULL DEFAULT \'normal\', admin_note TEXT NULL, handled_by_admin_id INTEGER NULL, handled_at TEXT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, FOREIGN KEY (merchant_id) REFERENCES merchants(id), FOREIGN KEY (user_id) REFERENCES merchant_users(id), FOREIGN KEY (handled_by_admin_id) REFERENCES admin_users(id))',
            'CREATE INDEX IF NOT EXISTS idx_product_feedback_status ON product_feedback(status, priority, id)',
            'CREATE INDEX IF NOT EXISTS idx_product_feedback_merchant ON product_feedback(merchant_id, id)',
            'CREATE INDEX IF NOT EXISTS idx_product_feedback_improvement ON product_feedback(improvement_type, id)',
        ];
    }

    private function imageToolResultTableSql(string $driver): array
    {
        if ($driver === 'mysql') {
            return [
                'CREATE TABLE IF NOT EXISTS image_tool_results (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, merchant_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL, asset_id BIGINT UNSIGNED NOT NULL, result_type VARCHAR(40) NOT NULL, content LONGTEXT NOT NULL, model VARCHAR(160) NULL, request_id VARCHAR(190) NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id), KEY idx_image_tool_results_merchant (merchant_id, result_type, id), KEY idx_image_tool_results_asset (asset_id, id), CONSTRAINT fk_image_tool_results_merchant FOREIGN KEY (merchant_id) REFERENCES merchants (id), CONSTRAINT fk_image_tool_results_user FOREIGN KEY (user_id) REFERENCES merchant_users (id), CONSTRAINT fk_image_tool_results_asset FOREIGN KEY (asset_id) REFERENCES assets (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ];
        }
        if ($driver === 'pgsql') {
            return [
                'CREATE TABLE IF NOT EXISTS image_tool_results (id BIGSERIAL PRIMARY KEY, merchant_id BIGINT NOT NULL REFERENCES merchants(id), user_id BIGINT NOT NULL REFERENCES merchant_users(id), asset_id BIGINT NOT NULL REFERENCES assets(id), result_type VARCHAR(40) NOT NULL, content TEXT NOT NULL, model VARCHAR(160) NULL, request_id VARCHAR(190) NULL, created_at TIMESTAMP NOT NULL)',
                'CREATE INDEX IF NOT EXISTS idx_image_tool_results_merchant ON image_tool_results(merchant_id, result_type, id DESC)',
                'CREATE INDEX IF NOT EXISTS idx_image_tool_results_asset ON image_tool_results(asset_id, id DESC)',
            ];
        }

        return [
            'CREATE TABLE IF NOT EXISTS image_tool_results (id INTEGER PRIMARY KEY AUTOINCREMENT, merchant_id INTEGER NOT NULL, user_id INTEGER NOT NULL, asset_id INTEGER NOT NULL, result_type TEXT NOT NULL, content TEXT NOT NULL, model TEXT NULL, request_id TEXT NULL, created_at TEXT NOT NULL, FOREIGN KEY (merchant_id) REFERENCES merchants(id), FOREIGN KEY (user_id) REFERENCES merchant_users(id), FOREIGN KEY (asset_id) REFERENCES assets(id))',
            'CREATE INDEX IF NOT EXISTS idx_image_tool_results_merchant ON image_tool_results(merchant_id, result_type, id DESC)',
            'CREATE INDEX IF NOT EXISTS idx_image_tool_results_asset ON image_tool_results(asset_id, id DESC)',
        ];
    }

    private function assetBatchLabelTableSql(string $driver): array
    {
        if ($driver === 'mysql') {
            return [
                'CREATE TABLE IF NOT EXISTS asset_batch_labels (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, merchant_id BIGINT UNSIGNED NOT NULL, batch_key VARCHAR(190) NOT NULL, label VARCHAR(120) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id), UNIQUE KEY uk_asset_batch_labels_key (merchant_id, batch_key), CONSTRAINT fk_asset_batch_labels_merchant FOREIGN KEY (merchant_id) REFERENCES merchants (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ];
        }
        if ($driver === 'pgsql') {
            return [
                'CREATE TABLE IF NOT EXISTS asset_batch_labels (id BIGSERIAL PRIMARY KEY, merchant_id BIGINT NOT NULL REFERENCES merchants(id), batch_key VARCHAR(190) NOT NULL, label VARCHAR(120) NOT NULL, created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL, UNIQUE (merchant_id, batch_key))',
            ];
        }
        return [
            'CREATE TABLE IF NOT EXISTS asset_batch_labels (id INTEGER PRIMARY KEY AUTOINCREMENT, merchant_id INTEGER NOT NULL, batch_key TEXT NOT NULL, label TEXT NOT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE (merchant_id, batch_key), FOREIGN KEY (merchant_id) REFERENCES merchants(id))',
        ];
    }

    private function canvasEditTableSql(string $driver): array
    {
        if ($driver === 'mysql') {
            return [
                'CREATE TABLE IF NOT EXISTS canvas_edits (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, job_id BIGINT UNSIGNED NOT NULL, source_asset_id BIGINT UNSIGNED NOT NULL, mode VARCHAR(20) NOT NULL DEFAULT \'global\', preset VARCHAR(40) NOT NULL DEFAULT \'custom\', instruction LONGTEXT NOT NULL, mask_file TEXT NULL, output_preset VARCHAR(40) NOT NULL DEFAULT \'square_1_1\', output_width INT NOT NULL DEFAULT 1024, output_height INT NOT NULL DEFAULT 1024, resize_mode VARCHAR(20) NOT NULL DEFAULT \'extend\', operation VARCHAR(20) NOT NULL DEFAULT \'ai_edit\', created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id), UNIQUE KEY uk_canvas_edits_job (job_id), KEY idx_canvas_edits_source (source_asset_id), CONSTRAINT fk_canvas_edits_job FOREIGN KEY (job_id) REFERENCES generation_jobs (id), CONSTRAINT fk_canvas_edits_source FOREIGN KEY (source_asset_id) REFERENCES assets (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ];
        }
        if ($driver === 'pgsql') {
            return [
                'CREATE TABLE IF NOT EXISTS canvas_edits (id BIGSERIAL PRIMARY KEY, job_id BIGINT NOT NULL UNIQUE REFERENCES generation_jobs(id), source_asset_id BIGINT NOT NULL REFERENCES assets(id), mode VARCHAR(20) NOT NULL DEFAULT \'global\', preset VARCHAR(40) NOT NULL DEFAULT \'custom\', instruction TEXT NOT NULL, mask_file TEXT NULL, output_preset VARCHAR(40) NOT NULL DEFAULT \'square_1_1\', output_width INTEGER NOT NULL DEFAULT 1024, output_height INTEGER NOT NULL DEFAULT 1024, resize_mode VARCHAR(20) NOT NULL DEFAULT \'extend\', operation VARCHAR(20) NOT NULL DEFAULT \'ai_edit\', created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL)',
                'CREATE INDEX IF NOT EXISTS idx_canvas_edits_source ON canvas_edits(source_asset_id)',
            ];
        }

        return [
            'CREATE TABLE IF NOT EXISTS canvas_edits (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id INTEGER NOT NULL UNIQUE, source_asset_id INTEGER NOT NULL, mode TEXT NOT NULL DEFAULT \'global\', preset TEXT NOT NULL DEFAULT \'custom\', instruction TEXT NOT NULL, mask_file TEXT NULL, output_preset TEXT NOT NULL DEFAULT \'square_1_1\', output_width INTEGER NOT NULL DEFAULT 1024, output_height INTEGER NOT NULL DEFAULT 1024, resize_mode TEXT NOT NULL DEFAULT \'extend\', operation TEXT NOT NULL DEFAULT \'ai_edit\', created_at TEXT NOT NULL, updated_at TEXT NOT NULL, FOREIGN KEY (job_id) REFERENCES generation_jobs(id), FOREIGN KEY (source_asset_id) REFERENCES assets(id))',
            'CREATE INDEX IF NOT EXISTS idx_canvas_edits_source ON canvas_edits(source_asset_id)',
        ];
    }

    private function canvasWorkspaceTableSql(string $driver): array
    {
        if ($driver === 'mysql') {
            return [
                'CREATE TABLE IF NOT EXISTS canvas_workspaces (merchant_id BIGINT UNSIGNED NOT NULL, graph_json LONGTEXT NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (merchant_id), CONSTRAINT fk_canvas_workspaces_merchant FOREIGN KEY (merchant_id) REFERENCES merchants (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ];
        }
        if ($driver === 'pgsql') {
            return [
                'CREATE TABLE IF NOT EXISTS canvas_workspaces (merchant_id BIGINT PRIMARY KEY REFERENCES merchants(id), graph_json TEXT NOT NULL, updated_at TIMESTAMP NOT NULL)',
            ];
        }

        return [
            'CREATE TABLE IF NOT EXISTS canvas_workspaces (merchant_id INTEGER PRIMARY KEY, graph_json TEXT NOT NULL, updated_at TEXT NOT NULL, FOREIGN KEY (merchant_id) REFERENCES merchants(id))',
        ];
    }

    private function workspaceProjectPreferenceTableSql(string $driver): array
    {
        if ($driver === 'mysql') {
            return [
                'CREATE TABLE IF NOT EXISTS workspace_project_preferences (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, merchant_id BIGINT UNSIGNED NOT NULL, project_type VARCHAR(20) NOT NULL, project_id BIGINT UNSIGNED NOT NULL, custom_name VARCHAR(120) NULL, pinned TINYINT NOT NULL DEFAULT 0, hidden TINYINT NOT NULL DEFAULT 0, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id), UNIQUE KEY uk_workspace_project_preference (merchant_id, project_type, project_id), KEY idx_workspace_project_sidebar (merchant_id, hidden, pinned, updated_at), CONSTRAINT fk_workspace_project_merchant FOREIGN KEY (merchant_id) REFERENCES merchants (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ];
        }
        if ($driver === 'pgsql') {
            return [
                'CREATE TABLE IF NOT EXISTS workspace_project_preferences (id BIGSERIAL PRIMARY KEY, merchant_id BIGINT NOT NULL REFERENCES merchants(id), project_type VARCHAR(20) NOT NULL, project_id BIGINT NOT NULL, custom_name VARCHAR(120) NULL, pinned SMALLINT NOT NULL DEFAULT 0, hidden SMALLINT NOT NULL DEFAULT 0, created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL, UNIQUE (merchant_id, project_type, project_id))',
                'CREATE INDEX IF NOT EXISTS idx_workspace_project_sidebar ON workspace_project_preferences(merchant_id, hidden, pinned, updated_at)',
            ];
        }

        return [
            'CREATE TABLE IF NOT EXISTS workspace_project_preferences (id INTEGER PRIMARY KEY AUTOINCREMENT, merchant_id INTEGER NOT NULL, project_type TEXT NOT NULL, project_id INTEGER NOT NULL, custom_name TEXT NULL, pinned INTEGER NOT NULL DEFAULT 0, hidden INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE (merchant_id, project_type, project_id), FOREIGN KEY (merchant_id) REFERENCES merchants(id))',
            'CREATE INDEX IF NOT EXISTS idx_workspace_project_sidebar ON workspace_project_preferences(merchant_id, hidden, pinned, updated_at)',
        ];
    }

    private function freeGenerationTableSql(string $driver): array
    {
        if ($driver === 'mysql') {
            return [
                'CREATE TABLE IF NOT EXISTS free_generation_jobs (job_id BIGINT UNSIGNED NOT NULL, prompt LONGTEXT NOT NULL, prompt_template_id BIGINT UNSIGNED NULL, prompt_template_code VARCHAR(100) NULL, prompt_template_name VARCHAR(160) NULL, prompt_template_content LONGTEXT NULL, subject_text LONGTEXT NULL, user_addition LONGTEXT NULL, reference_image_url TEXT NULL, reference_image_backup_url TEXT NULL, reference_images_json LONGTEXT NULL, reference_count INT NOT NULL DEFAULT 0, reference_fingerprints_json LONGTEXT NULL, outbound_reference_sha256 VARCHAR(64) NULL, output_preset VARCHAR(40) NOT NULL DEFAULT \'square_1_1\', output_width INT NOT NULL DEFAULT 1024, output_height INT NOT NULL DEFAULT 1024, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (job_id), CONSTRAINT fk_free_generation_job FOREIGN KEY (job_id) REFERENCES generation_jobs (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ];
        }
        if ($driver === 'pgsql') {
            return [
                'CREATE TABLE IF NOT EXISTS free_generation_jobs (job_id BIGINT PRIMARY KEY REFERENCES generation_jobs(id), prompt TEXT NOT NULL, prompt_template_id BIGINT NULL, prompt_template_code VARCHAR(100) NULL, prompt_template_name VARCHAR(160) NULL, prompt_template_content TEXT NULL, subject_text TEXT NULL, user_addition TEXT NULL, reference_image_url TEXT NULL, reference_image_backup_url TEXT NULL, reference_images_json TEXT NOT NULL DEFAULT \'[]\', reference_count INTEGER NOT NULL DEFAULT 0, reference_fingerprints_json TEXT NOT NULL DEFAULT \'[]\', outbound_reference_sha256 VARCHAR(64) NULL, output_preset VARCHAR(40) NOT NULL DEFAULT \'square_1_1\', output_width INTEGER NOT NULL DEFAULT 1024, output_height INTEGER NOT NULL DEFAULT 1024, created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL)',
            ];
        }

        return [
            'CREATE TABLE IF NOT EXISTS free_generation_jobs (job_id INTEGER PRIMARY KEY, prompt TEXT NOT NULL, prompt_template_id INTEGER NULL, prompt_template_code TEXT NULL, prompt_template_name TEXT NULL, prompt_template_content TEXT NULL, subject_text TEXT NULL, user_addition TEXT NULL, reference_image_url TEXT NULL, reference_image_backup_url TEXT NULL, reference_images_json TEXT NOT NULL DEFAULT \'[]\', reference_count INTEGER NOT NULL DEFAULT 0, reference_fingerprints_json TEXT NOT NULL DEFAULT \'[]\', outbound_reference_sha256 TEXT NULL, output_preset TEXT NOT NULL DEFAULT \'square_1_1\', output_width INTEGER NOT NULL DEFAULT 1024, output_height INTEGER NOT NULL DEFAULT 1024, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, FOREIGN KEY (job_id) REFERENCES generation_jobs(id))',
        ];
    }

    private function videoGenerationTableSql(string $driver): array
    {
        if ($driver === 'mysql') {
            return [
                "CREATE TABLE IF NOT EXISTS video_generation_requests (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, job_id BIGINT UNSIGNED NOT NULL, merchant_id BIGINT UNSIGNED NOT NULL, sku_id BIGINT UNSIGNED NULL, source_asset_id BIGINT UNSIGNED NULL, reference_image_url TEXT NULL, reference_image_backup_url TEXT NULL, prompt LONGTEXT NOT NULL, motion_preset VARCHAR(40) NOT NULL DEFAULT 'product_showcase', ratio VARCHAR(10) NOT NULL DEFAULT '9:16', resolution VARCHAR(20) NOT NULL DEFAULT '720p', duration_seconds INT NOT NULL DEFAULT 5, generate_audio TINYINT NOT NULL DEFAULT 0, provider_request_id VARCHAR(190) NULL, provider_status VARCHAR(40) NOT NULL DEFAULT 'queued', provider_progress INT NOT NULL DEFAULT 0, submit_attempts INT NOT NULL DEFAULT 0, poll_attempts INT NOT NULL DEFAULT 0, next_poll_at DATETIME NULL, last_polled_at DATETIME NULL, video_url TEXT NULL, last_frame_url TEXT NULL, request_payload_json LONGTEXT NULL, result_payload_json LONGTEXT NULL, reservation_ledger_id BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id), UNIQUE KEY uk_video_requests_job (job_id), KEY idx_video_requests_queue (provider_status, next_poll_at, id), KEY idx_video_requests_merchant (merchant_id, id), CONSTRAINT fk_video_requests_job FOREIGN KEY (job_id) REFERENCES generation_jobs (id), CONSTRAINT fk_video_requests_merchant FOREIGN KEY (merchant_id) REFERENCES merchants (id), CONSTRAINT fk_video_requests_sku FOREIGN KEY (sku_id) REFERENCES skus (id), CONSTRAINT fk_video_requests_source_asset FOREIGN KEY (source_asset_id) REFERENCES assets (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            ];
        }
        if ($driver === 'pgsql') {
            return [
                "CREATE TABLE IF NOT EXISTS video_generation_requests (id BIGSERIAL PRIMARY KEY, job_id BIGINT NOT NULL UNIQUE REFERENCES generation_jobs(id), merchant_id BIGINT NOT NULL REFERENCES merchants(id), sku_id BIGINT NULL REFERENCES skus(id), source_asset_id BIGINT NULL REFERENCES assets(id), reference_image_url TEXT NULL, reference_image_backup_url TEXT NULL, prompt TEXT NOT NULL, motion_preset VARCHAR(40) NOT NULL DEFAULT 'product_showcase', ratio VARCHAR(10) NOT NULL DEFAULT '9:16', resolution VARCHAR(20) NOT NULL DEFAULT '720p', duration_seconds INTEGER NOT NULL DEFAULT 5, generate_audio SMALLINT NOT NULL DEFAULT 0, provider_request_id VARCHAR(190) NULL, provider_status VARCHAR(40) NOT NULL DEFAULT 'queued', provider_progress INTEGER NOT NULL DEFAULT 0, submit_attempts INTEGER NOT NULL DEFAULT 0, poll_attempts INTEGER NOT NULL DEFAULT 0, next_poll_at TIMESTAMP NULL, last_polled_at TIMESTAMP NULL, video_url TEXT NULL, last_frame_url TEXT NULL, request_payload_json TEXT NULL, result_payload_json TEXT NULL, reservation_ledger_id BIGINT NULL, created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL)",
                'CREATE INDEX IF NOT EXISTS idx_video_requests_queue ON video_generation_requests(provider_status, next_poll_at, id)',
                'CREATE INDEX IF NOT EXISTS idx_video_requests_merchant ON video_generation_requests(merchant_id, id)',
            ];
        }

        return [
            "CREATE TABLE IF NOT EXISTS video_generation_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id INTEGER NOT NULL UNIQUE, merchant_id INTEGER NOT NULL, sku_id INTEGER NULL, source_asset_id INTEGER NULL, reference_image_url TEXT NULL, reference_image_backup_url TEXT NULL, prompt TEXT NOT NULL, motion_preset TEXT NOT NULL DEFAULT 'product_showcase', ratio TEXT NOT NULL DEFAULT '9:16', resolution TEXT NOT NULL DEFAULT '720p', duration_seconds INTEGER NOT NULL DEFAULT 5, generate_audio INTEGER NOT NULL DEFAULT 0, provider_request_id TEXT NULL, provider_status TEXT NOT NULL DEFAULT 'queued', provider_progress INTEGER NOT NULL DEFAULT 0, submit_attempts INTEGER NOT NULL DEFAULT 0, poll_attempts INTEGER NOT NULL DEFAULT 0, next_poll_at TEXT NULL, last_polled_at TEXT NULL, video_url TEXT NULL, last_frame_url TEXT NULL, request_payload_json TEXT NULL, result_payload_json TEXT NULL, reservation_ledger_id INTEGER NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, FOREIGN KEY (job_id) REFERENCES generation_jobs(id), FOREIGN KEY (merchant_id) REFERENCES merchants(id), FOREIGN KEY (sku_id) REFERENCES skus(id), FOREIGN KEY (source_asset_id) REFERENCES assets(id))",
            'CREATE INDEX IF NOT EXISTS idx_video_requests_queue ON video_generation_requests(provider_status, next_poll_at, id)',
            'CREATE INDEX IF NOT EXISTS idx_video_requests_merchant ON video_generation_requests(merchant_id, id)',
        ];
    }

    private function aiCapabilityTableSql(string $driver): array
    {
        if ($driver === 'mysql') {
            return [
                "CREATE TABLE IF NOT EXISTS ai_models (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, gateway VARCHAR(30) NOT NULL DEFAULT 'sub2api', model_id VARCHAR(190) NOT NULL, display_name VARCHAR(160) NOT NULL, provider VARCHAR(80) NULL, protocol VARCHAR(40) NOT NULL DEFAULT 'chat', capabilities_json LONGTEXT NOT NULL, input_modalities_json LONGTEXT NOT NULL, output_modalities_json LONGTEXT NOT NULL, limits_json LONGTEXT NOT NULL, adapter_config_json LONGTEXT NOT NULL, catalog_payload_json LONGTEXT NULL, user_selectable TINYINT NOT NULL DEFAULT 0, enabled TINYINT NOT NULL DEFAULT 1, sort_order INT NOT NULL DEFAULT 0, health_status VARCHAR(30) NOT NULL DEFAULT 'unknown', last_error TEXT NULL, last_tested_at DATETIME NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id), UNIQUE KEY uk_ai_models_gateway_id (gateway, model_id), KEY idx_ai_models_enabled (enabled, sort_order, id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
                "CREATE TABLE IF NOT EXISTS ai_capability_routes (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, capability_code VARCHAR(60) NOT NULL, primary_model_id BIGINT UNSIGNED NULL, fallback_model_id BIGINT UNSIGNED NULL, routing_strategy VARCHAR(30) NOT NULL DEFAULT 'primary_fallback', route_config_json LONGTEXT NOT NULL, enabled TINYINT NOT NULL DEFAULT 1, updated_by_admin_id BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id), UNIQUE KEY uk_ai_routes_capability (capability_code)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
                "CREATE TABLE IF NOT EXISTS ai_model_prices (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, ai_model_id BIGINT UNSIGNED NOT NULL, capability_code VARCHAR(60) NOT NULL, unit_type VARCHAR(30) NOT NULL DEFAULT 'request', unit_value DECIMAL(14,4) NOT NULL DEFAULT 1, credits INT NOT NULL DEFAULT 0, config_json LONGTEXT NOT NULL, enabled TINYINT NOT NULL DEFAULT 1, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id), KEY idx_ai_model_prices_lookup (ai_model_id, capability_code, enabled)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
                "CREATE TABLE IF NOT EXISTS ai_model_calls (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, merchant_id BIGINT UNSIGNED NULL, job_id BIGINT UNSIGNED NULL, capability_code VARCHAR(60) NOT NULL, ai_model_id BIGINT UNSIGNED NULL, request_id VARCHAR(190) NULL, status VARCHAR(30) NOT NULL, attempt_no INT NULL, route_role VARCHAR(30) NULL, protocol VARCHAR(40) NULL, http_status INT NULL, duration_ms INT NULL, input_units DECIMAL(16,4) NULL, output_units DECIMAL(16,4) NULL, estimated_cost DECIMAL(16,6) NULL, actual_cost DECIMAL(16,6) NULL, error_code VARCHAR(80) NULL, error_message TEXT NULL, prompt_hash CHAR(64) NULL, started_at DATETIME NULL, finished_at DATETIME NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id), KEY idx_ai_model_calls_capability (capability_code, created_at), KEY idx_ai_model_calls_model (ai_model_id, status, created_at), KEY idx_ai_model_calls_job (job_id, id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            ];
        }
        if ($driver === 'pgsql') {
            return [
                "CREATE TABLE IF NOT EXISTS ai_models (id BIGSERIAL PRIMARY KEY, gateway VARCHAR(30) NOT NULL DEFAULT 'sub2api', model_id VARCHAR(190) NOT NULL, display_name VARCHAR(160) NOT NULL, provider VARCHAR(80) NULL, protocol VARCHAR(40) NOT NULL DEFAULT 'chat', capabilities_json TEXT NOT NULL DEFAULT '[]', input_modalities_json TEXT NOT NULL DEFAULT '[]', output_modalities_json TEXT NOT NULL DEFAULT '[]', limits_json TEXT NOT NULL DEFAULT '{}', adapter_config_json TEXT NOT NULL DEFAULT '{}', catalog_payload_json TEXT NULL, user_selectable SMALLINT NOT NULL DEFAULT 0, enabled SMALLINT NOT NULL DEFAULT 1, sort_order INTEGER NOT NULL DEFAULT 0, health_status VARCHAR(30) NOT NULL DEFAULT 'unknown', last_error TEXT NULL, last_tested_at TIMESTAMP NULL, created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL, UNIQUE (gateway, model_id))",
                'CREATE INDEX IF NOT EXISTS idx_ai_models_enabled ON ai_models(enabled, sort_order, id)',
                "CREATE TABLE IF NOT EXISTS ai_capability_routes (id BIGSERIAL PRIMARY KEY, capability_code VARCHAR(60) NOT NULL UNIQUE, primary_model_id BIGINT NULL, fallback_model_id BIGINT NULL, routing_strategy VARCHAR(30) NOT NULL DEFAULT 'primary_fallback', route_config_json TEXT NOT NULL DEFAULT '{}', enabled SMALLINT NOT NULL DEFAULT 1, updated_by_admin_id BIGINT NULL, created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL)",
                "CREATE TABLE IF NOT EXISTS ai_model_prices (id BIGSERIAL PRIMARY KEY, ai_model_id BIGINT NOT NULL, capability_code VARCHAR(60) NOT NULL, unit_type VARCHAR(30) NOT NULL DEFAULT 'request', unit_value NUMERIC(14,4) NOT NULL DEFAULT 1, credits INTEGER NOT NULL DEFAULT 0, config_json TEXT NOT NULL DEFAULT '{}', enabled SMALLINT NOT NULL DEFAULT 1, created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL)",
                'CREATE INDEX IF NOT EXISTS idx_ai_model_prices_lookup ON ai_model_prices(ai_model_id, capability_code, enabled)',
                'CREATE TABLE IF NOT EXISTS ai_model_calls (id BIGSERIAL PRIMARY KEY, merchant_id BIGINT NULL, job_id BIGINT NULL, capability_code VARCHAR(60) NOT NULL, ai_model_id BIGINT NULL, request_id VARCHAR(190) NULL, status VARCHAR(30) NOT NULL, attempt_no INTEGER NULL, route_role VARCHAR(30) NULL, protocol VARCHAR(40) NULL, http_status INTEGER NULL, duration_ms INTEGER NULL, input_units NUMERIC(16,4) NULL, output_units NUMERIC(16,4) NULL, estimated_cost NUMERIC(16,6) NULL, actual_cost NUMERIC(16,6) NULL, error_code VARCHAR(80) NULL, error_message TEXT NULL, prompt_hash CHAR(64) NULL, started_at TIMESTAMP NULL, finished_at TIMESTAMP NULL, created_at TIMESTAMP NOT NULL)',
                'CREATE INDEX IF NOT EXISTS idx_ai_model_calls_capability ON ai_model_calls(capability_code, created_at)',
                'CREATE INDEX IF NOT EXISTS idx_ai_model_calls_model ON ai_model_calls(ai_model_id, status, created_at)',
                'CREATE INDEX IF NOT EXISTS idx_ai_model_calls_job ON ai_model_calls(job_id, id)',
            ];
        }

        return [
            "CREATE TABLE IF NOT EXISTS ai_models (id INTEGER PRIMARY KEY AUTOINCREMENT, gateway TEXT NOT NULL DEFAULT 'sub2api', model_id TEXT NOT NULL, display_name TEXT NOT NULL, provider TEXT NULL, protocol TEXT NOT NULL DEFAULT 'chat', capabilities_json TEXT NOT NULL DEFAULT '[]', input_modalities_json TEXT NOT NULL DEFAULT '[]', output_modalities_json TEXT NOT NULL DEFAULT '[]', limits_json TEXT NOT NULL DEFAULT '{}', adapter_config_json TEXT NOT NULL DEFAULT '{}', catalog_payload_json TEXT NULL, user_selectable INTEGER NOT NULL DEFAULT 0, enabled INTEGER NOT NULL DEFAULT 1, sort_order INTEGER NOT NULL DEFAULT 0, health_status TEXT NOT NULL DEFAULT 'unknown', last_error TEXT NULL, last_tested_at TEXT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE (gateway, model_id))",
            'CREATE INDEX IF NOT EXISTS idx_ai_models_enabled ON ai_models(enabled, sort_order, id)',
            "CREATE TABLE IF NOT EXISTS ai_capability_routes (id INTEGER PRIMARY KEY AUTOINCREMENT, capability_code TEXT NOT NULL UNIQUE, primary_model_id INTEGER NULL, fallback_model_id INTEGER NULL, routing_strategy TEXT NOT NULL DEFAULT 'primary_fallback', route_config_json TEXT NOT NULL DEFAULT '{}', enabled INTEGER NOT NULL DEFAULT 1, updated_by_admin_id INTEGER NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS ai_model_prices (id INTEGER PRIMARY KEY AUTOINCREMENT, ai_model_id INTEGER NOT NULL, capability_code TEXT NOT NULL, unit_type TEXT NOT NULL DEFAULT 'request', unit_value NUMERIC NOT NULL DEFAULT 1, credits INTEGER NOT NULL DEFAULT 0, config_json TEXT NOT NULL DEFAULT '{}', enabled INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)",
            'CREATE INDEX IF NOT EXISTS idx_ai_model_prices_lookup ON ai_model_prices(ai_model_id, capability_code, enabled)',
            'CREATE TABLE IF NOT EXISTS ai_model_calls (id INTEGER PRIMARY KEY AUTOINCREMENT, merchant_id INTEGER NULL, job_id INTEGER NULL, capability_code TEXT NOT NULL, ai_model_id INTEGER NULL, request_id TEXT NULL, status TEXT NOT NULL, attempt_no INTEGER NULL, route_role TEXT NULL, protocol TEXT NULL, http_status INTEGER NULL, duration_ms INTEGER NULL, input_units NUMERIC NULL, output_units NUMERIC NULL, estimated_cost NUMERIC NULL, actual_cost NUMERIC NULL, error_code TEXT NULL, error_message TEXT NULL, prompt_hash TEXT NULL, started_at TEXT NULL, finished_at TEXT NULL, created_at TEXT NOT NULL)',
            'CREATE INDEX IF NOT EXISTS idx_ai_model_calls_capability ON ai_model_calls(capability_code, created_at)',
            'CREATE INDEX IF NOT EXISTS idx_ai_model_calls_model ON ai_model_calls(ai_model_id, status, created_at)',
            'CREATE INDEX IF NOT EXISTS idx_ai_model_calls_job ON ai_model_calls(job_id, id)',
        ];
    }

    private function mediaWorkflowTemplateTableSql(string $driver): array
    {
        if ($driver === 'mysql') {
            return [
                "CREATE TABLE IF NOT EXISTS media_workflow_templates (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, code VARCHAR(80) NOT NULL, name VARCHAR(120) NOT NULL, engine VARCHAR(30) NOT NULL DEFAULT 'comfyui', media_type VARCHAR(20) NOT NULL DEFAULT 'video', version INT NOT NULL DEFAULT 1, workflow_json LONGTEXT NOT NULL, input_map_json LONGTEXT NOT NULL, output_map_json LONGTEXT NOT NULL, workflow_hash CHAR(64) NOT NULL, enabled TINYINT NOT NULL DEFAULT 0, last_test_status VARCHAR(30) NOT NULL DEFAULT 'untested', last_test_error TEXT NULL, last_tested_at DATETIME NULL, updated_by_admin_id BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id), UNIQUE KEY uk_media_workflow_code (code), KEY idx_media_workflow_enabled (enabled, media_type, code)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            ];
        }
        if ($driver === 'pgsql') {
            return [
                "CREATE TABLE IF NOT EXISTS media_workflow_templates (id BIGSERIAL PRIMARY KEY, code VARCHAR(80) NOT NULL UNIQUE, name VARCHAR(120) NOT NULL, engine VARCHAR(30) NOT NULL DEFAULT 'comfyui', media_type VARCHAR(20) NOT NULL DEFAULT 'video', version INTEGER NOT NULL DEFAULT 1, workflow_json TEXT NOT NULL, input_map_json TEXT NOT NULL DEFAULT '{}', output_map_json TEXT NOT NULL DEFAULT '{}', workflow_hash CHAR(64) NOT NULL, enabled SMALLINT NOT NULL DEFAULT 0, last_test_status VARCHAR(30) NOT NULL DEFAULT 'untested', last_test_error TEXT NULL, last_tested_at TIMESTAMP NULL, updated_by_admin_id BIGINT NULL, created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL)",
                'CREATE INDEX IF NOT EXISTS idx_media_workflow_enabled ON media_workflow_templates(enabled, media_type, code)',
            ];
        }

        return [
            "CREATE TABLE IF NOT EXISTS media_workflow_templates (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL UNIQUE, name TEXT NOT NULL, engine TEXT NOT NULL DEFAULT 'comfyui', media_type TEXT NOT NULL DEFAULT 'video', version INTEGER NOT NULL DEFAULT 1, workflow_json TEXT NOT NULL, input_map_json TEXT NOT NULL DEFAULT '{}', output_map_json TEXT NOT NULL DEFAULT '{}', workflow_hash TEXT NOT NULL, enabled INTEGER NOT NULL DEFAULT 0, last_test_status TEXT NOT NULL DEFAULT 'untested', last_test_error TEXT NULL, last_tested_at TEXT NULL, updated_by_admin_id INTEGER NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)",
            'CREATE INDEX IF NOT EXISTS idx_media_workflow_enabled ON media_workflow_templates(enabled, media_type, code)',
        ];
    }

    private function visionTaskTableSql(string $driver): array
    {
        if ($driver === 'mysql') {
            return [
                "CREATE TABLE IF NOT EXISTS vision_tasks (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, task_no VARCHAR(60) NOT NULL, merchant_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NULL, sku_id BIGINT UNSIGNED NULL, task_type VARCHAR(40) NOT NULL DEFAULT 'product_profile', priority INT NOT NULL DEFAULT 50, status VARCHAR(30) NOT NULL DEFAULT 'queued', progress_percent INT NOT NULL DEFAULT 0, progress_stage VARCHAR(40) NOT NULL DEFAULT 'queued', progress_message VARCHAR(255) NULL, image_url TEXT NOT NULL, image_backup_url TEXT NULL, temporary_input TINYINT NOT NULL DEFAULT 0, image_hash CHAR(64) NOT NULL, request_hash CHAR(64) NOT NULL, context_json LONGTEXT NOT NULL, result_json LONGTEXT NULL, diagnostic_json LONGTEXT NULL, model VARCHAR(190) NULL, fallback_model VARCHAR(190) NULL, pricing_snapshot_json LONGTEXT NOT NULL, credits INT NOT NULL DEFAULT 0, ledger_id BIGINT UNSIGNED NULL, billing_reference VARCHAR(100) NULL, request_id VARCHAR(190) NULL, attempts INT NOT NULL DEFAULT 0, next_retry_at DATETIME NULL, worker_slot INT NULL, error_message TEXT NULL, started_at DATETIME NULL, completed_at DATETIME NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id), UNIQUE KEY uk_vision_tasks_no (task_no), KEY idx_vision_tasks_queue (status, priority, next_retry_at, id), KEY idx_vision_tasks_merchant (merchant_id, id), KEY idx_vision_tasks_request (request_hash, status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
                "CREATE TABLE IF NOT EXISTS vision_result_cache (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, request_hash CHAR(64) NOT NULL, capability_code VARCHAR(60) NOT NULL, image_hash CHAR(64) NOT NULL, model VARCHAR(190) NOT NULL, result_json LONGTEXT NOT NULL, request_id VARCHAR(190) NULL, hit_count INT NOT NULL DEFAULT 0, expires_at DATETIME NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id), UNIQUE KEY uk_vision_cache_request (request_hash), KEY idx_vision_cache_expiry (expires_at), KEY idx_vision_cache_image (image_hash, capability_code)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            ];
        }
        if ($driver === 'pgsql') {
            return [
                "CREATE TABLE IF NOT EXISTS vision_tasks (id BIGSERIAL PRIMARY KEY, task_no VARCHAR(60) NOT NULL UNIQUE, merchant_id BIGINT NOT NULL, user_id BIGINT NULL, sku_id BIGINT NULL, task_type VARCHAR(40) NOT NULL DEFAULT 'product_profile', priority INTEGER NOT NULL DEFAULT 50, status VARCHAR(30) NOT NULL DEFAULT 'queued', progress_percent INTEGER NOT NULL DEFAULT 0, progress_stage VARCHAR(40) NOT NULL DEFAULT 'queued', progress_message VARCHAR(255) NULL, image_url TEXT NOT NULL, image_backup_url TEXT NULL, temporary_input SMALLINT NOT NULL DEFAULT 0, image_hash CHAR(64) NOT NULL, request_hash CHAR(64) NOT NULL, context_json TEXT NOT NULL DEFAULT '{}', result_json TEXT NULL, diagnostic_json TEXT NOT NULL DEFAULT '{}', model VARCHAR(190) NULL, fallback_model VARCHAR(190) NULL, pricing_snapshot_json TEXT NOT NULL DEFAULT '{}', credits INTEGER NOT NULL DEFAULT 0, ledger_id BIGINT NULL, billing_reference VARCHAR(100) NULL, request_id VARCHAR(190) NULL, attempts INTEGER NOT NULL DEFAULT 0, next_retry_at TIMESTAMP NULL, worker_slot INTEGER NULL, error_message TEXT NULL, started_at TIMESTAMP NULL, completed_at TIMESTAMP NULL, created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL)",
                'CREATE INDEX IF NOT EXISTS idx_vision_tasks_queue ON vision_tasks(status, priority, next_retry_at, id)',
                'CREATE INDEX IF NOT EXISTS idx_vision_tasks_merchant ON vision_tasks(merchant_id, id)',
                'CREATE INDEX IF NOT EXISTS idx_vision_tasks_request ON vision_tasks(request_hash, status)',
                "CREATE TABLE IF NOT EXISTS vision_result_cache (id BIGSERIAL PRIMARY KEY, request_hash CHAR(64) NOT NULL UNIQUE, capability_code VARCHAR(60) NOT NULL, image_hash CHAR(64) NOT NULL, model VARCHAR(190) NOT NULL, result_json TEXT NOT NULL DEFAULT '{}', request_id VARCHAR(190) NULL, hit_count INTEGER NOT NULL DEFAULT 0, expires_at TIMESTAMP NOT NULL, created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL)",
                'CREATE INDEX IF NOT EXISTS idx_vision_cache_expiry ON vision_result_cache(expires_at)',
                'CREATE INDEX IF NOT EXISTS idx_vision_cache_image ON vision_result_cache(image_hash, capability_code)',
            ];
        }

        return [
            "CREATE TABLE IF NOT EXISTS vision_tasks (id INTEGER PRIMARY KEY AUTOINCREMENT, task_no TEXT NOT NULL UNIQUE, merchant_id INTEGER NOT NULL, user_id INTEGER NULL, sku_id INTEGER NULL, task_type TEXT NOT NULL DEFAULT 'product_profile', priority INTEGER NOT NULL DEFAULT 50, status TEXT NOT NULL DEFAULT 'queued', progress_percent INTEGER NOT NULL DEFAULT 0, progress_stage TEXT NOT NULL DEFAULT 'queued', progress_message TEXT NULL, image_url TEXT NOT NULL, image_backup_url TEXT NULL, temporary_input INTEGER NOT NULL DEFAULT 0, image_hash TEXT NOT NULL, request_hash TEXT NOT NULL, context_json TEXT NOT NULL DEFAULT '{}', result_json TEXT NULL, diagnostic_json TEXT NOT NULL DEFAULT '{}', model TEXT NULL, fallback_model TEXT NULL, pricing_snapshot_json TEXT NOT NULL DEFAULT '{}', credits INTEGER NOT NULL DEFAULT 0, ledger_id INTEGER NULL, billing_reference TEXT NULL, request_id TEXT NULL, attempts INTEGER NOT NULL DEFAULT 0, next_retry_at TEXT NULL, worker_slot INTEGER NULL, error_message TEXT NULL, started_at TEXT NULL, completed_at TEXT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)",
            'CREATE INDEX IF NOT EXISTS idx_vision_tasks_queue ON vision_tasks(status, priority, next_retry_at, id)',
            'CREATE INDEX IF NOT EXISTS idx_vision_tasks_merchant ON vision_tasks(merchant_id, id)',
            'CREATE INDEX IF NOT EXISTS idx_vision_tasks_request ON vision_tasks(request_hash, status)',
            "CREATE TABLE IF NOT EXISTS vision_result_cache (id INTEGER PRIMARY KEY AUTOINCREMENT, request_hash TEXT NOT NULL UNIQUE, capability_code TEXT NOT NULL, image_hash TEXT NOT NULL, model TEXT NOT NULL, result_json TEXT NOT NULL DEFAULT '{}', request_id TEXT NULL, hit_count INTEGER NOT NULL DEFAULT 0, expires_at TEXT NOT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)",
            'CREATE INDEX IF NOT EXISTS idx_vision_cache_expiry ON vision_result_cache(expires_at)',
            'CREATE INDEX IF NOT EXISTS idx_vision_cache_image ON vision_result_cache(image_hash, capability_code)',
        ];
    }
}
