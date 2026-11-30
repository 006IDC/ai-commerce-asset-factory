<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$read = static fn (string $path): string => (string) file_get_contents($root . '/' . $path);
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$worker = $read('app/command/WorkGenerationJobs.php');
$console = $read('config/console.php');
$coordinator = $read('app/service/commerce/CommerceWorkerCoordinator.php');
$registry = $read('app/service/commerce/CommerceAdapterRegistry.php');
$snapshotProvider = $read('app/service/commerce/CommerceSnapshotSelectionProvider.php');
$configuration = $read('app/service/commerce/CommercePlatformConfiguration.php');

$assert(str_contains($worker, 'CommerceWorkerCoordinator')
    && str_contains($worker, '$commerce->maintain()')
    && str_contains($worker, '$commerce->processNext()'), 'Commerce queues are not owned by the existing Studio worker.');
$assert(substr_count($console, "'jobs:work'") === 1
    && !str_contains($console, 'commerce:work'), 'Commerce added a second worker command instead of sharing jobs:work.');
$assert(str_contains($coordinator, 'CommerceSyncProcessor')
    && str_contains($coordinator, 'CommerceSelectionProcessor')
    && str_contains($coordinator, 'CommercePublicationProcessor')
    && str_contains($coordinator, 'CommercePublicationReconciliationProcessor')
    && str_contains($coordinator, 'claimNextReconciliation')
    && str_contains($coordinator, "configuration['preflight_ready']")
    && str_contains($coordinator, "configuration['publishing_ready']"), 'Commerce worker does not separate readback from new platform writes.');
$assert(str_contains($coordinator, 'recoverStale')
    && str_contains($coordinator, 'failObsolete')
    && str_contains($coordinator, 'recoverStaleReconciliations')
    && str_contains($coordinator, 'invalidateObsoleteEpochs')
    && str_contains($coordinator, 'expireDueConnections'), 'Commerce restart recovery is incomplete.');
$assert(str_contains($coordinator, '20260830_001_commerce_foundation')
    && str_contains($coordinator, '20260830_002_commerce_listing_copy')
    && str_contains($coordinator, 'REQUIRED_MIGRATIONS'), 'Worker can start before the complete commerce migration set is registered.');

$assert(str_contains($registry, 'DouyinShopDataReader')
    && str_contains($registry, 'DouyinListingPublisher')
    && str_contains($registry, 'CommerceSnapshotSelectionProvider'), 'In-process commerce adapter allowlist is incomplete.');
$assert(!str_contains($registry, 'env(')
    && !str_contains($registry, 'getenv(')
    && !str_contains($registry, 'new $'), 'Commerce adapter class names can be selected from external input.');
$assert(!is_file($root . '/app/service/commerce/DouyinShopDataReader.php')
    && !is_file($root . '/app/service/commerce/DouyinListingPublisher.php'), 'Unverified real platform adapters entered the runtime tree.');
$assert(str_contains($configuration, "\$preflightReady = \$authorizationReady && \$adapterStatus['listing_publisher']")
    && str_contains($configuration, "'publishing_ready' => \$preflightReady && \$platformWritesEnabled"), 'Platform preflight and writes are not gated independently.');

$assert(str_contains($snapshotProvider, "record['selection_candidate']")
    && str_contains($snapshotProvider, "'snapshot_id' => (int) \$row['id']")
    && str_contains($snapshotProvider, "'supply_status' => 'needs_supply'"), 'Snapshot selection does not preserve the opportunity-to-supply boundary.');
$assert(!str_contains($snapshotProvider, 'random_')
    && !str_contains($snapshotProvider, 'estimated_sales')
    && !str_contains($snapshotProvider, 'explosive'), 'Snapshot selection fabricates signals or scores.');

echo "commerce_worker_contracts: ok\n";
