<?php

declare(strict_types=1);

namespace app\service;

use app\service\commerce\CommerceFoundationMigration;
use app\service\commerce\CommerceListingCopyMigration;
use think\facade\Db;

final class SchemaUpgrade
{
    private const ARCHITECTURE_CLOSURE_MIGRATION = '20260822_06321_architecture_closure';
    private const VERTICAL_FOCUS_MIGRATION = '20260828_001_vertical_focus';
    private const COMMERCE_FOUNDATION_MIGRATION = '20260830_001_commerce_foundation';
    private const COMMERCE_LISTING_COPY_MIGRATION = '20260830_002_commerce_listing_copy';

    public function __construct(
        private readonly ArchitectureClosureMigration $architectureClosure,
        private readonly VerticalFocusMigration $verticalFocus,
        private readonly CommerceFoundationMigration $commerceFoundation,
        private readonly CommerceListingCopyMigration $commerceListingCopy,
    ) {
    }

    public function run(): array
    {
        $driver = (string) env('DB_DRIVER', 'sqlite');
        $this->ensureMigrationRegistry($driver);
        $changes = [];
        $migrations = [
            self::ARCHITECTURE_CLOSURE_MIGRATION => [ArchitectureClosureMigration::class, fn (): array => $this->architectureClosure->apply(), null],
            self::VERTICAL_FOCUS_MIGRATION => [VerticalFocusMigration::class, fn (): array => $this->verticalFocus->apply(), null],
            self::COMMERCE_FOUNDATION_MIGRATION => [
                CommerceFoundationMigration::class,
                fn (): array => $this->commerceFoundation->apply(),
                $this->commerceFoundation->checksumMaterial($driver),
            ],
            self::COMMERCE_LISTING_COPY_MIGRATION => [
                CommerceListingCopyMigration::class,
                fn (): array => $this->commerceListingCopy->apply(),
                $this->commerceListingCopy->checksumMaterial($driver),
            ],
        ];
        foreach ($migrations as $version => [$class, $apply, $checksumMaterial]) {
            $checksum = hash('sha256', $version . ':' . $class . ($checksumMaterial === null ? '' : ':' . $checksumMaterial));
            $applied = Db::name('schema_migrations')->where('version', $version)->find();
            if ($applied) {
                if (!hash_equals($checksum, (string) ($applied['checksum'] ?? ''))) {
                    throw new \RuntimeException('数据库迁移登记与当前代码不一致，请先核对发行包。');
                }
                continue;
            }
            array_push($changes, ...$apply());
            Db::execute(
                'INSERT INTO schema_migrations (version, checksum, applied_at) VALUES (?, ?, ?)',
                [$version, $checksum, date('Y-m-d H:i:s')]
            );
            $changes[] = 'schema_migrations.' . $version;
        }

        return array_values(array_unique($changes));
    }

    private function ensureMigrationRegistry(string $driver): void
    {
        $sql = match ($driver) {
            'mysql' => 'CREATE TABLE IF NOT EXISTS schema_migrations (version VARCHAR(120) NOT NULL, checksum CHAR(64) NOT NULL, applied_at DATETIME NOT NULL, PRIMARY KEY (version)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'pgsql' => 'CREATE TABLE IF NOT EXISTS schema_migrations (version VARCHAR(120) PRIMARY KEY, checksum CHAR(64) NOT NULL, applied_at TIMESTAMP NOT NULL)',
            default => 'CREATE TABLE IF NOT EXISTS schema_migrations (version TEXT PRIMARY KEY, checksum TEXT NOT NULL, applied_at TEXT NOT NULL)',
        };
        Db::execute($sql);
    }
}
