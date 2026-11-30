<?php

declare(strict_types=1);

namespace app\service\commerce;

final class CommerceFoundationSchemaSql
{
    /** @return list<string> */
    public function statements(string $driver): array
    {
        return match ($driver) {
            'mysql' => $this->mysql(),
            'pgsql' => $this->pgsql(),
            default => $this->sqlite(),
        };
    }

    /** @return list<string> */
    private function mysql(): array
    {
        return [
            <<<'SQL'
CREATE TABLE IF NOT EXISTS commerce_shop_connections (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    merchant_id BIGINT UNSIGNED NOT NULL,
    connection_ref VARCHAR(64) NOT NULL,
    platform VARCHAR(30) NOT NULL DEFAULT 'douyin',
    external_shop_id VARCHAR(190) NULL,
    shop_name VARCHAR(160) NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'auth_pending',
    scopes_json LONGTEXT NOT NULL,
    access_token_ciphertext LONGTEXT NULL,
    refresh_token_ciphertext LONGTEXT NULL,
    token_fingerprint CHAR(64) NULL,
    connection_epoch INT NOT NULL DEFAULT 0,
    expires_at DATETIME NULL,
    last_synced_at DATETIME NULL,
    last_error_code VARCHAR(60) NULL,
    last_error_message TEXT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uk_commerce_connection_ref (connection_ref),
    UNIQUE KEY uk_commerce_shop_identity (merchant_id, platform, external_shop_id),
    KEY idx_commerce_connections_merchant (merchant_id, status, id),
    CONSTRAINT fk_commerce_connections_merchant FOREIGN KEY (merchant_id) REFERENCES merchants (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS commerce_authorization_sessions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    merchant_id BIGINT UNSIGNED NOT NULL,
    merchant_user_id BIGINT UNSIGNED NOT NULL,
    connection_id BIGINT UNSIGNED NOT NULL,
    state_hash CHAR(64) NOT NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'pending',
    expires_at DATETIME NOT NULL,
    consumed_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uk_commerce_authorization_state (state_hash),
    KEY idx_commerce_authorization_pending (merchant_id, merchant_user_id, status, expires_at),
    CONSTRAINT fk_commerce_authorization_merchant FOREIGN KEY (merchant_id) REFERENCES merchants (id),
    CONSTRAINT fk_commerce_authorization_user FOREIGN KEY (merchant_user_id) REFERENCES merchant_users (id),
    CONSTRAINT fk_commerce_authorization_connection FOREIGN KEY (connection_id) REFERENCES commerce_shop_connections (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS commerce_sync_runs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    merchant_id BIGINT UNSIGNED NOT NULL,
    connection_id BIGINT UNSIGNED NOT NULL,
    connection_epoch INT NOT NULL,
    dataset VARCHAR(80) NOT NULL,
    window_from DATETIME NULL,
    window_to DATETIME NULL,
    idempotency_key VARCHAR(120) NOT NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'queued',
    attempts INT NOT NULL DEFAULT 0,
    record_count INT NOT NULL DEFAULT 0,
    checkpoint_json LONGTEXT NOT NULL,
    error_code VARCHAR(60) NULL,
    error_message TEXT NULL,
    available_at DATETIME NOT NULL,
    started_at DATETIME NULL,
    heartbeat_at DATETIME NULL,
    finished_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uk_commerce_sync_idempotency (idempotency_key),
    KEY idx_commerce_sync_claim (status, available_at, id),
    KEY idx_commerce_sync_merchant (merchant_id, dataset, id),
    CONSTRAINT fk_commerce_sync_merchant FOREIGN KEY (merchant_id) REFERENCES merchants (id),
    CONSTRAINT fk_commerce_sync_connection FOREIGN KEY (connection_id) REFERENCES commerce_shop_connections (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS commerce_data_snapshots (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    merchant_id BIGINT UNSIGNED NOT NULL,
    connection_id BIGINT UNSIGNED NOT NULL,
    sync_run_id BIGINT UNSIGNED NOT NULL,
    snapshot_key CHAR(64) NOT NULL,
    dataset VARCHAR(80) NOT NULL,
    source_record_id VARCHAR(190) NOT NULL,
    record_hash CHAR(64) NOT NULL,
    collected_at DATETIME NOT NULL,
    record_json LONGTEXT NOT NULL,
    provenance_json LONGTEXT NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uk_commerce_snapshot_key (snapshot_key),
    KEY idx_commerce_snapshots_merchant (merchant_id, dataset, collected_at),
    CONSTRAINT fk_commerce_snapshots_merchant FOREIGN KEY (merchant_id) REFERENCES merchants (id),
    CONSTRAINT fk_commerce_snapshots_connection FOREIGN KEY (connection_id) REFERENCES commerce_shop_connections (id),
    CONSTRAINT fk_commerce_snapshots_run FOREIGN KEY (sync_run_id) REFERENCES commerce_sync_runs (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS commerce_selection_plans (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    merchant_id BIGINT UNSIGNED NOT NULL,
    connection_id BIGINT UNSIGNED NULL,
    connection_epoch INT NULL,
    plan_ref VARCHAR(64) NOT NULL,
    version INT NOT NULL,
    name VARCHAR(160) NOT NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'draft',
    category_refs_json LONGTEXT NOT NULL,
    data_sources_json LONGTEXT NOT NULL,
    scoring_policy_json LONGTEXT NOT NULL,
    daily_candidate_limit INT NOT NULL DEFAULT 10,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uk_commerce_selection_plan_version (merchant_id, plan_ref, version),
    KEY idx_commerce_selection_plans (merchant_id, status, id),
    CONSTRAINT fk_commerce_selection_plan_merchant FOREIGN KEY (merchant_id) REFERENCES merchants (id),
    CONSTRAINT fk_commerce_selection_plan_connection FOREIGN KEY (connection_id) REFERENCES commerce_shop_connections (id),
    CONSTRAINT fk_commerce_selection_plan_user FOREIGN KEY (created_by_user_id) REFERENCES merchant_users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS commerce_selection_runs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    merchant_id BIGINT UNSIGNED NOT NULL,
    plan_id BIGINT UNSIGNED NOT NULL,
    plan_version INT NOT NULL,
    idempotency_key VARCHAR(120) NOT NULL,
    snapshot_set_hash CHAR(64) NOT NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'queued',
    attempts INT NOT NULL DEFAULT 0,
    candidate_count INT NOT NULL DEFAULT 0,
    checkpoint_json LONGTEXT NOT NULL,
    error_code VARCHAR(60) NULL,
    error_message TEXT NULL,
    available_at DATETIME NOT NULL,
    started_at DATETIME NULL,
    heartbeat_at DATETIME NULL,
    finished_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uk_commerce_selection_run_idempotency (idempotency_key),
    KEY idx_commerce_selection_run_claim (status, available_at, id),
    KEY idx_commerce_selection_run_merchant (merchant_id, status, id),
    CONSTRAINT fk_commerce_selection_run_merchant FOREIGN KEY (merchant_id) REFERENCES merchants (id),
    CONSTRAINT fk_commerce_selection_run_plan FOREIGN KEY (plan_id) REFERENCES commerce_selection_plans (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS commerce_selection_candidates (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    merchant_id BIGINT UNSIGNED NOT NULL,
    connection_id BIGINT UNSIGNED NULL,
    snapshot_id BIGINT UNSIGNED NULL,
    selection_run_id BIGINT UNSIGNED NULL,
    candidate_key CHAR(64) NOT NULL,
    source_type VARCHAR(40) NOT NULL,
    dataset VARCHAR(80) NOT NULL,
    source_record_id VARCHAR(190) NOT NULL,
    title VARCHAR(240) NOT NULL,
    category_ref VARCHAR(190) NOT NULL,
    collected_at DATETIME NOT NULL,
    metric_from DATETIME NOT NULL,
    metric_to DATETIME NOT NULL,
    metric_timezone VARCHAR(60) NOT NULL,
    methodology LONGTEXT NOT NULL,
    metrics_json LONGTEXT NOT NULL,
    evidence_json LONGTEXT NOT NULL,
    score_json LONGTEXT NOT NULL,
    matched_supply_item_id BIGINT UNSIGNED NULL,
    supply_status VARCHAR(30) NOT NULL DEFAULT 'needs_supply',
    status VARCHAR(30) NOT NULL DEFAULT 'discovered',
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uk_commerce_candidate_key (candidate_key),
    KEY idx_commerce_candidates_merchant (merchant_id, status, id),
    KEY idx_commerce_candidates_category (merchant_id, category_ref, id),
    CONSTRAINT fk_commerce_candidates_merchant FOREIGN KEY (merchant_id) REFERENCES merchants (id),
    CONSTRAINT fk_commerce_candidates_connection FOREIGN KEY (connection_id) REFERENCES commerce_shop_connections (id),
    CONSTRAINT fk_commerce_candidates_snapshot FOREIGN KEY (snapshot_id) REFERENCES commerce_data_snapshots (id),
    CONSTRAINT fk_commerce_candidates_run FOREIGN KEY (selection_run_id) REFERENCES commerce_selection_runs (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS commerce_supply_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    merchant_id BIGINT UNSIGNED NOT NULL,
    supply_ref VARCHAR(190) NOT NULL,
    supply_version VARCHAR(120) NOT NULL,
    source_type VARCHAR(40) NOT NULL,
    title VARCHAR(240) NOT NULL,
    category_ref VARCHAR(190) NOT NULL,
    skus_json LONGTEXT NOT NULL,
    facts_json LONGTEXT NOT NULL,
    images_json LONGTEXT NOT NULL,
    qualification_status VARCHAR(30) NOT NULL,
    qualifications_json LONGTEXT NOT NULL,
    fulfillment_json LONGTEXT NOT NULL,
    provenance_json LONGTEXT NOT NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'active',
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uk_commerce_supply_version (merchant_id, supply_ref, supply_version),
    KEY idx_commerce_supply_merchant (merchant_id, status, id),
    CONSTRAINT fk_commerce_supply_merchant FOREIGN KEY (merchant_id) REFERENCES merchants (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS commerce_product_dossiers (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    merchant_id BIGINT UNSIGNED NOT NULL,
    candidate_id BIGINT UNSIGNED NOT NULL,
    supply_item_id BIGINT UNSIGNED NOT NULL,
    version INT NOT NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'draft',
    title VARCHAR(240) NOT NULL,
    category_ref VARCHAR(190) NOT NULL,
    skus_json LONGTEXT NOT NULL,
    facts_json LONGTEXT NOT NULL,
    images_json LONGTEXT NOT NULL,
    qualification_status VARCHAR(30) NOT NULL,
    qualifications_json LONGTEXT NOT NULL,
    fulfillment_json LONGTEXT NOT NULL,
    provenance_json LONGTEXT NOT NULL,
    pending_confirmation_json LONGTEXT NOT NULL,
    confirmed_by_user_id BIGINT UNSIGNED NULL,
    confirmed_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uk_commerce_dossier_version (merchant_id, candidate_id, version),
    KEY idx_commerce_dossiers_merchant (merchant_id, status, id),
    CONSTRAINT fk_commerce_dossiers_merchant FOREIGN KEY (merchant_id) REFERENCES merchants (id),
    CONSTRAINT fk_commerce_dossiers_candidate FOREIGN KEY (candidate_id) REFERENCES commerce_selection_candidates (id),
    CONSTRAINT fk_commerce_dossiers_supply FOREIGN KEY (supply_item_id) REFERENCES commerce_supply_items (id),
    CONSTRAINT fk_commerce_dossiers_user FOREIGN KEY (confirmed_by_user_id) REFERENCES merchant_users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS commerce_listing_publications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    merchant_id BIGINT UNSIGNED NOT NULL,
    connection_id BIGINT UNSIGNED NOT NULL,
    connection_epoch INT NOT NULL,
    dossier_id BIGINT UNSIGNED NOT NULL,
    dossier_version INT NOT NULL,
    publish_mode VARCHAR(20) NOT NULL DEFAULT 'draft',
    automation_level VARCHAR(10) NOT NULL DEFAULT 'L2',
    status VARCHAR(30) NOT NULL DEFAULT 'draft',
    normalized_payload_hash CHAR(64) NOT NULL,
    client_request_id VARCHAR(120) NOT NULL,
    idempotency_key VARCHAR(120) NOT NULL,
    preflight_json LONGTEXT NOT NULL,
    confirmation_json LONGTEXT NOT NULL,
    platform_payload_json LONGTEXT NOT NULL,
    platform_request_id VARCHAR(190) NULL,
    external_listing_id VARCHAR(190) NULL,
    attempts INT NOT NULL DEFAULT 0,
    available_at DATETIME NOT NULL,
    heartbeat_at DATETIME NULL,
    last_error_code VARCHAR(60) NULL,
    last_error_message TEXT NULL,
    submitted_at DATETIME NULL,
    reconciled_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uk_commerce_publication_idempotency (idempotency_key),
    UNIQUE KEY uk_commerce_publication_client (merchant_id, connection_id, client_request_id),
    KEY idx_commerce_publication_claim (status, available_at, id),
    KEY idx_commerce_publication_merchant (merchant_id, status, id),
    CONSTRAINT fk_commerce_publication_merchant FOREIGN KEY (merchant_id) REFERENCES merchants (id),
    CONSTRAINT fk_commerce_publication_connection FOREIGN KEY (connection_id) REFERENCES commerce_shop_connections (id),
    CONSTRAINT fk_commerce_publication_dossier FOREIGN KEY (dossier_id) REFERENCES commerce_product_dossiers (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS commerce_publication_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    merchant_id BIGINT UNSIGNED NOT NULL,
    publication_id BIGINT UNSIGNED NOT NULL,
    event_key CHAR(64) NOT NULL,
    event_type VARCHAR(60) NOT NULL,
    from_status VARCHAR(30) NULL,
    to_status VARCHAR(30) NOT NULL,
    platform_request_id VARCHAR(190) NULL,
    details_json LONGTEXT NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uk_commerce_publication_event (event_key),
    KEY idx_commerce_publication_events (publication_id, id),
    CONSTRAINT fk_commerce_publication_events_merchant FOREIGN KEY (merchant_id) REFERENCES merchants (id),
    CONSTRAINT fk_commerce_publication_events_publication FOREIGN KEY (publication_id) REFERENCES commerce_listing_publications (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
        ];
    }

    /** @return list<string> */
    private function pgsql(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS commerce_shop_connections (id BIGSERIAL PRIMARY KEY, merchant_id BIGINT NOT NULL REFERENCES merchants(id), connection_ref VARCHAR(64) NOT NULL UNIQUE, platform VARCHAR(30) NOT NULL DEFAULT 'douyin', external_shop_id VARCHAR(190) NULL, shop_name VARCHAR(160) NULL, status VARCHAR(30) NOT NULL DEFAULT 'auth_pending', scopes_json TEXT NOT NULL DEFAULT '[]', access_token_ciphertext TEXT NULL, refresh_token_ciphertext TEXT NULL, token_fingerprint CHAR(64) NULL, connection_epoch INTEGER NOT NULL DEFAULT 0, expires_at TIMESTAMP NULL, last_synced_at TIMESTAMP NULL, last_error_code VARCHAR(60) NULL, last_error_message TEXT NULL, created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL, UNIQUE (merchant_id, platform, external_shop_id))",
            'CREATE INDEX IF NOT EXISTS idx_commerce_connections_merchant ON commerce_shop_connections(merchant_id, status, id)',
            "CREATE TABLE IF NOT EXISTS commerce_authorization_sessions (id BIGSERIAL PRIMARY KEY, merchant_id BIGINT NOT NULL REFERENCES merchants(id), merchant_user_id BIGINT NOT NULL REFERENCES merchant_users(id), connection_id BIGINT NOT NULL REFERENCES commerce_shop_connections(id), state_hash CHAR(64) NOT NULL UNIQUE, status VARCHAR(30) NOT NULL DEFAULT 'pending', expires_at TIMESTAMP NOT NULL, consumed_at TIMESTAMP NULL, created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL)",
            'CREATE INDEX IF NOT EXISTS idx_commerce_authorization_pending ON commerce_authorization_sessions(merchant_id, merchant_user_id, status, expires_at)',
            "CREATE TABLE IF NOT EXISTS commerce_sync_runs (id BIGSERIAL PRIMARY KEY, merchant_id BIGINT NOT NULL REFERENCES merchants(id), connection_id BIGINT NOT NULL REFERENCES commerce_shop_connections(id), connection_epoch INTEGER NOT NULL, dataset VARCHAR(80) NOT NULL, window_from TIMESTAMP NULL, window_to TIMESTAMP NULL, idempotency_key VARCHAR(120) NOT NULL UNIQUE, status VARCHAR(30) NOT NULL DEFAULT 'queued', attempts INTEGER NOT NULL DEFAULT 0, record_count INTEGER NOT NULL DEFAULT 0, checkpoint_json TEXT NOT NULL DEFAULT '{}', error_code VARCHAR(60) NULL, error_message TEXT NULL, available_at TIMESTAMP NOT NULL, started_at TIMESTAMP NULL, heartbeat_at TIMESTAMP NULL, finished_at TIMESTAMP NULL, created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL)",
            'CREATE INDEX IF NOT EXISTS idx_commerce_sync_claim ON commerce_sync_runs(status, available_at, id)',
            'CREATE INDEX IF NOT EXISTS idx_commerce_sync_merchant ON commerce_sync_runs(merchant_id, dataset, id)',
            'CREATE TABLE IF NOT EXISTS commerce_data_snapshots (id BIGSERIAL PRIMARY KEY, merchant_id BIGINT NOT NULL REFERENCES merchants(id), connection_id BIGINT NOT NULL REFERENCES commerce_shop_connections(id), sync_run_id BIGINT NOT NULL REFERENCES commerce_sync_runs(id), snapshot_key CHAR(64) NOT NULL UNIQUE, dataset VARCHAR(80) NOT NULL, source_record_id VARCHAR(190) NOT NULL, record_hash CHAR(64) NOT NULL, collected_at TIMESTAMP NOT NULL, record_json TEXT NOT NULL, provenance_json TEXT NOT NULL, created_at TIMESTAMP NOT NULL)',
            'CREATE INDEX IF NOT EXISTS idx_commerce_snapshots_merchant ON commerce_data_snapshots(merchant_id, dataset, collected_at DESC)',
            "CREATE TABLE IF NOT EXISTS commerce_selection_plans (id BIGSERIAL PRIMARY KEY, merchant_id BIGINT NOT NULL REFERENCES merchants(id), connection_id BIGINT NULL REFERENCES commerce_shop_connections(id), connection_epoch INTEGER NULL, plan_ref VARCHAR(64) NOT NULL, version INTEGER NOT NULL, name VARCHAR(160) NOT NULL, status VARCHAR(30) NOT NULL DEFAULT 'draft', category_refs_json TEXT NOT NULL DEFAULT '[]', data_sources_json TEXT NOT NULL DEFAULT '[]', scoring_policy_json TEXT NOT NULL DEFAULT '{}', daily_candidate_limit INTEGER NOT NULL DEFAULT 10, created_by_user_id BIGINT NOT NULL REFERENCES merchant_users(id), created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL, UNIQUE (merchant_id, plan_ref, version))",
            'CREATE INDEX IF NOT EXISTS idx_commerce_selection_plans ON commerce_selection_plans(merchant_id, status, id)',
            "CREATE TABLE IF NOT EXISTS commerce_selection_runs (id BIGSERIAL PRIMARY KEY, merchant_id BIGINT NOT NULL REFERENCES merchants(id), plan_id BIGINT NOT NULL REFERENCES commerce_selection_plans(id), plan_version INTEGER NOT NULL, idempotency_key VARCHAR(120) NOT NULL UNIQUE, snapshot_set_hash CHAR(64) NOT NULL, status VARCHAR(30) NOT NULL DEFAULT 'queued', attempts INTEGER NOT NULL DEFAULT 0, candidate_count INTEGER NOT NULL DEFAULT 0, checkpoint_json TEXT NOT NULL DEFAULT '{}', error_code VARCHAR(60) NULL, error_message TEXT NULL, available_at TIMESTAMP NOT NULL, started_at TIMESTAMP NULL, heartbeat_at TIMESTAMP NULL, finished_at TIMESTAMP NULL, created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL)",
            'CREATE INDEX IF NOT EXISTS idx_commerce_selection_run_claim ON commerce_selection_runs(status, available_at, id)',
            'CREATE INDEX IF NOT EXISTS idx_commerce_selection_run_merchant ON commerce_selection_runs(merchant_id, status, id)',
            "CREATE TABLE IF NOT EXISTS commerce_selection_candidates (id BIGSERIAL PRIMARY KEY, merchant_id BIGINT NOT NULL REFERENCES merchants(id), connection_id BIGINT NULL REFERENCES commerce_shop_connections(id), snapshot_id BIGINT NULL REFERENCES commerce_data_snapshots(id), selection_run_id BIGINT NULL REFERENCES commerce_selection_runs(id), candidate_key CHAR(64) NOT NULL UNIQUE, source_type VARCHAR(40) NOT NULL, dataset VARCHAR(80) NOT NULL, source_record_id VARCHAR(190) NOT NULL, title VARCHAR(240) NOT NULL, category_ref VARCHAR(190) NOT NULL, collected_at TIMESTAMP NOT NULL, metric_from TIMESTAMP NOT NULL, metric_to TIMESTAMP NOT NULL, metric_timezone VARCHAR(60) NOT NULL, methodology TEXT NOT NULL, metrics_json TEXT NOT NULL, evidence_json TEXT NOT NULL, score_json TEXT NOT NULL DEFAULT '{}', matched_supply_item_id BIGINT NULL, supply_status VARCHAR(30) NOT NULL DEFAULT 'needs_supply', status VARCHAR(30) NOT NULL DEFAULT 'discovered', created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL)",
            'CREATE INDEX IF NOT EXISTS idx_commerce_candidates_merchant ON commerce_selection_candidates(merchant_id, status, id)',
            'CREATE INDEX IF NOT EXISTS idx_commerce_candidates_category ON commerce_selection_candidates(merchant_id, category_ref, id)',
            "CREATE TABLE IF NOT EXISTS commerce_supply_items (id BIGSERIAL PRIMARY KEY, merchant_id BIGINT NOT NULL REFERENCES merchants(id), supply_ref VARCHAR(190) NOT NULL, supply_version VARCHAR(120) NOT NULL, source_type VARCHAR(40) NOT NULL, title VARCHAR(240) NOT NULL, category_ref VARCHAR(190) NOT NULL, skus_json TEXT NOT NULL, facts_json TEXT NOT NULL, images_json TEXT NOT NULL, qualification_status VARCHAR(30) NOT NULL, qualifications_json TEXT NOT NULL, fulfillment_json TEXT NOT NULL, provenance_json TEXT NOT NULL, status VARCHAR(30) NOT NULL DEFAULT 'active', created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL, UNIQUE (merchant_id, supply_ref, supply_version))",
            'CREATE INDEX IF NOT EXISTS idx_commerce_supply_merchant ON commerce_supply_items(merchant_id, status, id)',
            "CREATE TABLE IF NOT EXISTS commerce_product_dossiers (id BIGSERIAL PRIMARY KEY, merchant_id BIGINT NOT NULL REFERENCES merchants(id), candidate_id BIGINT NOT NULL REFERENCES commerce_selection_candidates(id), supply_item_id BIGINT NOT NULL REFERENCES commerce_supply_items(id), version INTEGER NOT NULL, status VARCHAR(30) NOT NULL DEFAULT 'draft', title VARCHAR(240) NOT NULL, category_ref VARCHAR(190) NOT NULL, skus_json TEXT NOT NULL, facts_json TEXT NOT NULL, images_json TEXT NOT NULL, qualification_status VARCHAR(30) NOT NULL, qualifications_json TEXT NOT NULL, fulfillment_json TEXT NOT NULL, provenance_json TEXT NOT NULL, pending_confirmation_json TEXT NOT NULL DEFAULT '[]', confirmed_by_user_id BIGINT NULL REFERENCES merchant_users(id), confirmed_at TIMESTAMP NULL, created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL, UNIQUE (merchant_id, candidate_id, version))",
            'CREATE INDEX IF NOT EXISTS idx_commerce_dossiers_merchant ON commerce_product_dossiers(merchant_id, status, id)',
            "CREATE TABLE IF NOT EXISTS commerce_listing_publications (id BIGSERIAL PRIMARY KEY, merchant_id BIGINT NOT NULL REFERENCES merchants(id), connection_id BIGINT NOT NULL REFERENCES commerce_shop_connections(id), connection_epoch INTEGER NOT NULL, dossier_id BIGINT NOT NULL REFERENCES commerce_product_dossiers(id), dossier_version INTEGER NOT NULL, publish_mode VARCHAR(20) NOT NULL DEFAULT 'draft', automation_level VARCHAR(10) NOT NULL DEFAULT 'L2', status VARCHAR(30) NOT NULL DEFAULT 'draft', normalized_payload_hash CHAR(64) NOT NULL, client_request_id VARCHAR(120) NOT NULL, idempotency_key VARCHAR(120) NOT NULL UNIQUE, preflight_json TEXT NOT NULL DEFAULT '{}', confirmation_json TEXT NOT NULL DEFAULT '{}', platform_payload_json TEXT NOT NULL DEFAULT '{}', platform_request_id VARCHAR(190) NULL, external_listing_id VARCHAR(190) NULL, attempts INTEGER NOT NULL DEFAULT 0, available_at TIMESTAMP NOT NULL, heartbeat_at TIMESTAMP NULL, last_error_code VARCHAR(60) NULL, last_error_message TEXT NULL, submitted_at TIMESTAMP NULL, reconciled_at TIMESTAMP NULL, created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL, UNIQUE (merchant_id, connection_id, client_request_id))",
            'CREATE INDEX IF NOT EXISTS idx_commerce_publication_claim ON commerce_listing_publications(status, available_at, id)',
            'CREATE INDEX IF NOT EXISTS idx_commerce_publication_merchant ON commerce_listing_publications(merchant_id, status, id)',
            'CREATE TABLE IF NOT EXISTS commerce_publication_events (id BIGSERIAL PRIMARY KEY, merchant_id BIGINT NOT NULL REFERENCES merchants(id), publication_id BIGINT NOT NULL REFERENCES commerce_listing_publications(id), event_key CHAR(64) NOT NULL UNIQUE, event_type VARCHAR(60) NOT NULL, from_status VARCHAR(30) NULL, to_status VARCHAR(30) NOT NULL, platform_request_id VARCHAR(190) NULL, details_json TEXT NOT NULL, created_at TIMESTAMP NOT NULL)',
            'CREATE INDEX IF NOT EXISTS idx_commerce_publication_events ON commerce_publication_events(publication_id, id)',
        ];
    }

    /** @return list<string> */
    private function sqlite(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS commerce_shop_connections (id INTEGER PRIMARY KEY AUTOINCREMENT, merchant_id INTEGER NOT NULL, connection_ref TEXT NOT NULL UNIQUE, platform TEXT NOT NULL DEFAULT 'douyin', external_shop_id TEXT NULL, shop_name TEXT NULL, status TEXT NOT NULL DEFAULT 'auth_pending', scopes_json TEXT NOT NULL DEFAULT '[]', access_token_ciphertext TEXT NULL, refresh_token_ciphertext TEXT NULL, token_fingerprint TEXT NULL, connection_epoch INTEGER NOT NULL DEFAULT 0, expires_at TEXT NULL, last_synced_at TEXT NULL, last_error_code TEXT NULL, last_error_message TEXT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE (merchant_id, platform, external_shop_id), FOREIGN KEY (merchant_id) REFERENCES merchants(id))",
            'CREATE INDEX IF NOT EXISTS idx_commerce_connections_merchant ON commerce_shop_connections(merchant_id, status, id)',
            "CREATE TABLE IF NOT EXISTS commerce_authorization_sessions (id INTEGER PRIMARY KEY AUTOINCREMENT, merchant_id INTEGER NOT NULL, merchant_user_id INTEGER NOT NULL, connection_id INTEGER NOT NULL, state_hash TEXT NOT NULL UNIQUE, status TEXT NOT NULL DEFAULT 'pending', expires_at TEXT NOT NULL, consumed_at TEXT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, FOREIGN KEY (merchant_id) REFERENCES merchants(id), FOREIGN KEY (merchant_user_id) REFERENCES merchant_users(id), FOREIGN KEY (connection_id) REFERENCES commerce_shop_connections(id))",
            'CREATE INDEX IF NOT EXISTS idx_commerce_authorization_pending ON commerce_authorization_sessions(merchant_id, merchant_user_id, status, expires_at)',
            "CREATE TABLE IF NOT EXISTS commerce_sync_runs (id INTEGER PRIMARY KEY AUTOINCREMENT, merchant_id INTEGER NOT NULL, connection_id INTEGER NOT NULL, connection_epoch INTEGER NOT NULL, dataset TEXT NOT NULL, window_from TEXT NULL, window_to TEXT NULL, idempotency_key TEXT NOT NULL UNIQUE, status TEXT NOT NULL DEFAULT 'queued', attempts INTEGER NOT NULL DEFAULT 0, record_count INTEGER NOT NULL DEFAULT 0, checkpoint_json TEXT NOT NULL DEFAULT '{}', error_code TEXT NULL, error_message TEXT NULL, available_at TEXT NOT NULL, started_at TEXT NULL, heartbeat_at TEXT NULL, finished_at TEXT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, FOREIGN KEY (merchant_id) REFERENCES merchants(id), FOREIGN KEY (connection_id) REFERENCES commerce_shop_connections(id))",
            'CREATE INDEX IF NOT EXISTS idx_commerce_sync_claim ON commerce_sync_runs(status, available_at, id)',
            'CREATE INDEX IF NOT EXISTS idx_commerce_sync_merchant ON commerce_sync_runs(merchant_id, dataset, id)',
            'CREATE TABLE IF NOT EXISTS commerce_data_snapshots (id INTEGER PRIMARY KEY AUTOINCREMENT, merchant_id INTEGER NOT NULL, connection_id INTEGER NOT NULL, sync_run_id INTEGER NOT NULL, snapshot_key TEXT NOT NULL UNIQUE, dataset TEXT NOT NULL, source_record_id TEXT NOT NULL, record_hash TEXT NOT NULL, collected_at TEXT NOT NULL, record_json TEXT NOT NULL, provenance_json TEXT NOT NULL, created_at TEXT NOT NULL, FOREIGN KEY (merchant_id) REFERENCES merchants(id), FOREIGN KEY (connection_id) REFERENCES commerce_shop_connections(id), FOREIGN KEY (sync_run_id) REFERENCES commerce_sync_runs(id))',
            'CREATE INDEX IF NOT EXISTS idx_commerce_snapshots_merchant ON commerce_data_snapshots(merchant_id, dataset, collected_at)',
            "CREATE TABLE IF NOT EXISTS commerce_selection_plans (id INTEGER PRIMARY KEY AUTOINCREMENT, merchant_id INTEGER NOT NULL, connection_id INTEGER NULL, connection_epoch INTEGER NULL, plan_ref TEXT NOT NULL, version INTEGER NOT NULL, name TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'draft', category_refs_json TEXT NOT NULL DEFAULT '[]', data_sources_json TEXT NOT NULL DEFAULT '[]', scoring_policy_json TEXT NOT NULL DEFAULT '{}', daily_candidate_limit INTEGER NOT NULL DEFAULT 10, created_by_user_id INTEGER NOT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE (merchant_id, plan_ref, version), FOREIGN KEY (merchant_id) REFERENCES merchants(id), FOREIGN KEY (connection_id) REFERENCES commerce_shop_connections(id), FOREIGN KEY (created_by_user_id) REFERENCES merchant_users(id))",
            'CREATE INDEX IF NOT EXISTS idx_commerce_selection_plans ON commerce_selection_plans(merchant_id, status, id)',
            "CREATE TABLE IF NOT EXISTS commerce_selection_runs (id INTEGER PRIMARY KEY AUTOINCREMENT, merchant_id INTEGER NOT NULL, plan_id INTEGER NOT NULL, plan_version INTEGER NOT NULL, idempotency_key TEXT NOT NULL UNIQUE, snapshot_set_hash TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'queued', attempts INTEGER NOT NULL DEFAULT 0, candidate_count INTEGER NOT NULL DEFAULT 0, checkpoint_json TEXT NOT NULL DEFAULT '{}', error_code TEXT NULL, error_message TEXT NULL, available_at TEXT NOT NULL, started_at TEXT NULL, heartbeat_at TEXT NULL, finished_at TEXT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, FOREIGN KEY (merchant_id) REFERENCES merchants(id), FOREIGN KEY (plan_id) REFERENCES commerce_selection_plans(id))",
            'CREATE INDEX IF NOT EXISTS idx_commerce_selection_run_claim ON commerce_selection_runs(status, available_at, id)',
            'CREATE INDEX IF NOT EXISTS idx_commerce_selection_run_merchant ON commerce_selection_runs(merchant_id, status, id)',
            "CREATE TABLE IF NOT EXISTS commerce_selection_candidates (id INTEGER PRIMARY KEY AUTOINCREMENT, merchant_id INTEGER NOT NULL, connection_id INTEGER NULL, snapshot_id INTEGER NULL, selection_run_id INTEGER NULL, candidate_key TEXT NOT NULL UNIQUE, source_type TEXT NOT NULL, dataset TEXT NOT NULL, source_record_id TEXT NOT NULL, title TEXT NOT NULL, category_ref TEXT NOT NULL, collected_at TEXT NOT NULL, metric_from TEXT NOT NULL, metric_to TEXT NOT NULL, metric_timezone TEXT NOT NULL, methodology TEXT NOT NULL, metrics_json TEXT NOT NULL, evidence_json TEXT NOT NULL, score_json TEXT NOT NULL DEFAULT '{}', matched_supply_item_id INTEGER NULL, supply_status TEXT NOT NULL DEFAULT 'needs_supply', status TEXT NOT NULL DEFAULT 'discovered', created_at TEXT NOT NULL, updated_at TEXT NOT NULL, FOREIGN KEY (merchant_id) REFERENCES merchants(id), FOREIGN KEY (connection_id) REFERENCES commerce_shop_connections(id), FOREIGN KEY (snapshot_id) REFERENCES commerce_data_snapshots(id), FOREIGN KEY (selection_run_id) REFERENCES commerce_selection_runs(id))",
            'CREATE INDEX IF NOT EXISTS idx_commerce_candidates_merchant ON commerce_selection_candidates(merchant_id, status, id)',
            'CREATE INDEX IF NOT EXISTS idx_commerce_candidates_category ON commerce_selection_candidates(merchant_id, category_ref, id)',
            "CREATE TABLE IF NOT EXISTS commerce_supply_items (id INTEGER PRIMARY KEY AUTOINCREMENT, merchant_id INTEGER NOT NULL, supply_ref TEXT NOT NULL, supply_version TEXT NOT NULL, source_type TEXT NOT NULL, title TEXT NOT NULL, category_ref TEXT NOT NULL, skus_json TEXT NOT NULL, facts_json TEXT NOT NULL, images_json TEXT NOT NULL, qualification_status TEXT NOT NULL, qualifications_json TEXT NOT NULL, fulfillment_json TEXT NOT NULL, provenance_json TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'active', created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE (merchant_id, supply_ref, supply_version), FOREIGN KEY (merchant_id) REFERENCES merchants(id))",
            'CREATE INDEX IF NOT EXISTS idx_commerce_supply_merchant ON commerce_supply_items(merchant_id, status, id)',
            "CREATE TABLE IF NOT EXISTS commerce_product_dossiers (id INTEGER PRIMARY KEY AUTOINCREMENT, merchant_id INTEGER NOT NULL, candidate_id INTEGER NOT NULL, supply_item_id INTEGER NOT NULL, version INTEGER NOT NULL, status TEXT NOT NULL DEFAULT 'draft', title TEXT NOT NULL, category_ref TEXT NOT NULL, skus_json TEXT NOT NULL, facts_json TEXT NOT NULL, images_json TEXT NOT NULL, qualification_status TEXT NOT NULL, qualifications_json TEXT NOT NULL, fulfillment_json TEXT NOT NULL, provenance_json TEXT NOT NULL, pending_confirmation_json TEXT NOT NULL DEFAULT '[]', confirmed_by_user_id INTEGER NULL, confirmed_at TEXT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE (merchant_id, candidate_id, version), FOREIGN KEY (merchant_id) REFERENCES merchants(id), FOREIGN KEY (candidate_id) REFERENCES commerce_selection_candidates(id), FOREIGN KEY (supply_item_id) REFERENCES commerce_supply_items(id), FOREIGN KEY (confirmed_by_user_id) REFERENCES merchant_users(id))",
            'CREATE INDEX IF NOT EXISTS idx_commerce_dossiers_merchant ON commerce_product_dossiers(merchant_id, status, id)',
            "CREATE TABLE IF NOT EXISTS commerce_listing_publications (id INTEGER PRIMARY KEY AUTOINCREMENT, merchant_id INTEGER NOT NULL, connection_id INTEGER NOT NULL, connection_epoch INTEGER NOT NULL, dossier_id INTEGER NOT NULL, dossier_version INTEGER NOT NULL, publish_mode TEXT NOT NULL DEFAULT 'draft', automation_level TEXT NOT NULL DEFAULT 'L2', status TEXT NOT NULL DEFAULT 'draft', normalized_payload_hash TEXT NOT NULL, client_request_id TEXT NOT NULL, idempotency_key TEXT NOT NULL UNIQUE, preflight_json TEXT NOT NULL DEFAULT '{}', confirmation_json TEXT NOT NULL DEFAULT '{}', platform_payload_json TEXT NOT NULL DEFAULT '{}', platform_request_id TEXT NULL, external_listing_id TEXT NULL, attempts INTEGER NOT NULL DEFAULT 0, available_at TEXT NOT NULL, heartbeat_at TEXT NULL, last_error_code TEXT NULL, last_error_message TEXT NULL, submitted_at TEXT NULL, reconciled_at TEXT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE (merchant_id, connection_id, client_request_id), FOREIGN KEY (merchant_id) REFERENCES merchants(id), FOREIGN KEY (connection_id) REFERENCES commerce_shop_connections(id), FOREIGN KEY (dossier_id) REFERENCES commerce_product_dossiers(id))",
            'CREATE INDEX IF NOT EXISTS idx_commerce_publication_claim ON commerce_listing_publications(status, available_at, id)',
            'CREATE INDEX IF NOT EXISTS idx_commerce_publication_merchant ON commerce_listing_publications(merchant_id, status, id)',
            'CREATE TABLE IF NOT EXISTS commerce_publication_events (id INTEGER PRIMARY KEY AUTOINCREMENT, merchant_id INTEGER NOT NULL, publication_id INTEGER NOT NULL, event_key TEXT NOT NULL UNIQUE, event_type TEXT NOT NULL, from_status TEXT NULL, to_status TEXT NOT NULL, platform_request_id TEXT NULL, details_json TEXT NOT NULL, created_at TEXT NOT NULL, FOREIGN KEY (merchant_id) REFERENCES merchants(id), FOREIGN KEY (publication_id) REFERENCES commerce_listing_publications(id))',
            'CREATE INDEX IF NOT EXISTS idx_commerce_publication_events ON commerce_publication_events(publication_id, id)',
        ];
    }
}
