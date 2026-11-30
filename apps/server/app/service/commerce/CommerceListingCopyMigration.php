<?php

declare(strict_types=1);

namespace app\service\commerce;

use app\service\PromptTemplateMigrationService;
use app\service\PromptTemplateService;
use think\facade\Db;

final class CommerceListingCopyMigration
{
    public function __construct(
        private readonly PromptTemplateMigrationService $promptMigration,
        private readonly PromptTemplateService $prompts,
    ) {
    }

    /** @return list<string> */
    public function apply(): array
    {
        $driver = (string) env('DB_DRIVER', 'sqlite');
        $changes = [];
        foreach ($this->columns($driver) as $column => $definition) {
            if ($this->columnExists('commerce_product_dossiers', $column, $driver)) {
                continue;
            }
            Db::execute("ALTER TABLE commerce_product_dossiers ADD COLUMN {$column} {$definition}");
            $changes[] = 'commerce_product_dossiers.' . $column;
        }
        if (!$this->indexExists('idx_commerce_dossiers_copy', $driver)) {
            Db::execute('CREATE INDEX idx_commerce_dossiers_copy ON commerce_product_dossiers(merchant_id, copy_status, id)');
            $changes[] = 'idx_commerce_dossiers_copy';
        }
        if ($this->promptMigration->synchronizeBuiltIns($this->prompts) > 0) {
            $changes[] = 'prompt_templates.builtin.system.listing_copy';
        }

        return $changes;
    }

    public function checksumMaterial(string $driver): string
    {
        return CanonicalPayload::json([
            'columns' => $this->columns($driver),
            'index' => 'merchant_id,copy_status,id',
            'prompt_code' => 'builtin.system.listing_copy',
        ]);
    }

    /** @return array<string,string> */
    private function columns(string $driver): array
    {
        $varchar30 = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(30)';
        $varchar120 = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(120)';
        $varchar190 = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(190)';
        $hash = $driver === 'sqlite' ? 'TEXT' : 'CHAR(64)';
        $integer = $driver === 'mysql' ? 'INT' : 'INTEGER';
        $bigInteger = $driver === 'mysql' ? 'BIGINT UNSIGNED' : ($driver === 'pgsql' ? 'BIGINT' : 'INTEGER');
        $timestamp = $driver === 'mysql' ? 'DATETIME' : ($driver === 'pgsql' ? 'TIMESTAMP' : 'TEXT');
        $jsonText = $driver === 'mysql' ? 'LONGTEXT' : 'TEXT';

        return [
            'copy_status' => "{$varchar30} NOT NULL DEFAULT 'not_started'",
            'copy_version' => "{$integer} NOT NULL DEFAULT 0",
            'copy_payload_json' => "{$jsonText} NULL",
            'copy_provenance_json' => "{$jsonText} NULL",
            'copy_source_hash' => "{$hash} NULL",
            'copy_model' => "{$varchar190} NULL",
            'copy_prompt_code' => "{$varchar120} NULL",
            'copy_prompt_hash' => "{$hash} NULL",
            'copy_request_id' => "{$varchar190} NULL",
            'copy_error_message' => 'TEXT NULL',
            'copy_updated_by_user_id' => "{$bigInteger} NULL",
            'copy_generated_at' => "{$timestamp} NULL",
            'copy_confirmed_at' => "{$timestamp} NULL",
        ];
    }

    private function columnExists(string $table, string $column, string $driver): bool
    {
        return match ($driver) {
            'mysql' => (int) (Db::query(
                'SELECT COUNT(*) AS total FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
                [$table, $column]
            )[0]['total'] ?? 0) > 0,
            'pgsql' => (int) (Db::query(
                'SELECT COUNT(*) AS total FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?',
                [$table, $column]
            )[0]['total'] ?? 0) > 0,
            default => count(array_filter(
                Db::query("PRAGMA table_info('{$table}')"),
                static fn (array $row): bool => (string) ($row['name'] ?? '') === $column
            )) > 0,
        };
    }

    private function indexExists(string $index, string $driver): bool
    {
        return match ($driver) {
            'mysql' => (int) (Db::query(
                'SELECT COUNT(*) AS total FROM information_schema.statistics WHERE table_schema = DATABASE() AND index_name = ?',
                [$index]
            )[0]['total'] ?? 0) > 0,
            'pgsql' => (int) (Db::query(
                'SELECT COUNT(*) AS total FROM pg_indexes WHERE schemaname = current_schema() AND indexname = ?',
                [$index]
            )[0]['total'] ?? 0) > 0,
            default => (int) (Db::query(
                "SELECT COUNT(*) AS total FROM sqlite_master WHERE type='index' AND name=?",
                [$index]
            )[0]['total'] ?? 0) > 0,
        };
    }
}
