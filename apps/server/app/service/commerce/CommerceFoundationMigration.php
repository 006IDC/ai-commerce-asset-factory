<?php

declare(strict_types=1);

namespace app\service\commerce;

use think\facade\Db;

final class CommerceFoundationMigration
{
    public function __construct(private readonly CommerceFoundationSchemaSql $schema)
    {
    }

    /** @return list<string> */
    public function apply(): array
    {
        $driver = (string) env('DB_DRIVER', 'sqlite');
        foreach ($this->schema->statements($driver) as $statement) {
            Db::execute($statement);
        }

        return [
            'commerce_shop_connections',
            'commerce_authorization_sessions',
            'commerce_sync_runs',
            'commerce_data_snapshots',
            'commerce_selection_plans',
            'commerce_selection_runs',
            'commerce_selection_candidates',
            'commerce_supply_items',
            'commerce_product_dossiers',
            'commerce_listing_publications',
            'commerce_publication_events',
        ];
    }

    public function checksumMaterial(string $driver): string
    {
        return implode("\n-- commerce-statement --\n", $this->schema->statements($driver));
    }
}
