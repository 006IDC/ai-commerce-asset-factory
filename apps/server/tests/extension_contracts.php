<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$contract = (string) file_get_contents(dirname($root, 2) . '/docs/EXTENSION_CONTRACTS.md');
$route = (string) file_get_contents($root . '/route/app.php');
$schemas = implode("\n", array_map(
    static fn (string $file): string => (string) file_get_contents($root . '/database/' . $file),
    ['schema.mysql.sql', 'schema.pgsql.sql', 'schema.sqlite.sql']
));
$merchantHeader = (string) file_get_contents($root . '/view/partials/merchant_header.php');
$selectionContract = (string) file_get_contents($root . '/app/contract/SelectionProviderInterface.php');
$publisherContract = (string) file_get_contents($root . '/app/contract/ListingPublisherInterface.php');
$architecture = (string) file_get_contents(dirname($root, 2) . '/docs/ARCHITECTURE.md');
$routeOwnership = (string) file_get_contents(dirname($root, 2) . '/docs/ROUTE_OWNERSHIP.md');

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

foreach (['shop_connection', 'shop_data_sync', 'selection_provider', 'supply_matcher', 'product_import', 'listing_publisher', 'asset_exporter', 'webhook_subscriber'] as $extensionPoint) {
    $assert(str_contains($contract, $extensionPoint), "Commerce contract misses {$extensionPoint}.");
}
foreach (['SelectionCandidate', 'ProductDossierDraft', 'ListingDraft', 'pendingConfirmation', 'provenance', 'collectedAt', 'result_unknown'] as $boundary) {
    $assert(str_contains($contract, $boundary), "Commerce contract misses {$boundary}.");
}
foreach (['一个 ThinkPHP 代码库和发行包', '同一数据库和 Worker', '进程内 Service/Repository/Queue', '不得获取 Sub2API 上游账号', '每店授权令牌'] as $internalBoundary) {
    $assert(str_contains($contract, $internalBoundary), "Studio internal commerce boundary misses {$internalBoundary}.");
}
foreach (['Studio 登录', '官方店铺授权', '合法供给匹配', '用户确认商品硬事实', '平台动态预检', '用户确认当前草稿版本', '幂等提交', '失败补偿'] as $publishingStep) {
    $assert(str_contains($contract, $publishingStep), "Douyin listing contract misses {$publishingStep}.");
}
foreach (['needs_supply', 'supply_matched', 'needs_confirmation', 'preflight_failed', 'ready_to_confirm', 'submitting', 'reviewing', 'listed', 'result_unknown'] as $state) {
    $assert(str_contains($contract, $state), "Commerce state contract misses {$state}.");
}
foreach (['仅 HTTPS', 'DNS Rebinding', '私网', '重定向', 'Content-Type', '响应字节上限'] as $urlGuard) {
    $assert(str_contains($contract, $urlGuard), "Product-import URL guard misses {$urlGuard}.");
}
foreach (['plugin_manifests', 'installed_plugins', 'shop_connections', 'shop_sync_jobs', 'selection_results', 'supply_matches', 'product_dossiers', 'listing_publications'] as $futureTable) {
    $assert(!str_contains($schemas, 'CREATE TABLE ' . $futureTable), "Future table was created without a real consumer: {$futureTable}.");
}
foreach ([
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
] as $internalTable) {
    $assert(str_contains($contract, $internalTable), "Commerce contract does not document {$internalTable}.");
    foreach (['schema.mysql.sql', 'schema.pgsql.sql', 'schema.sqlite.sql'] as $schemaFile) {
        $schema = (string) file_get_contents($root . '/database/' . $schemaFile);
        $assert(
            str_contains($schema, 'CREATE TABLE IF NOT EXISTS ' . $internalTable),
            "Studio commerce table {$internalTable} is missing from {$schemaFile}."
        );
    }
}
foreach (['plugin-market', 'selection-provider', 'douyin-publish'] as $futureRoute) {
    $assert(!str_contains($route, $futureRoute), "Future route exists without a real consumer: {$futureRoute}.");
}
$assert(
    substr_count($selectionContract, 'int $merchantId, int $connectionId') === 2,
    'Selection provider contract does not carry an explicit tenant and shop boundary on every read.'
);
$assert(
    substr_count($publisherContract, 'int $merchantId, int $connectionId') === 3,
    'Listing publisher contract does not carry an explicit tenant and shop boundary on every operation.'
);
$assert(!str_contains($merchantHeader, '插件市场'), 'Merchant navigation exposes an empty plugin marketplace.');

$repositoryReadme = (string) file_get_contents(dirname($root, 2) . '/README.md');
$developmentGuide = (string) file_get_contents(dirname($root, 2) . '/docs/DEVELOPMENT_GUIDE.md');
foreach ([$repositoryReadme, $developmentGuide] as $authoritativeDocument) {
    $assert(!str_contains($authoritativeDocument, '采用隔离 Sidecar'), 'Authoritative docs still prescribe a Sidecar for Studio commerce.');
    $assert(!str_contains($authoritativeDocument, '画布 AI 编辑需要本机 ComfyUI'), 'Authoritative docs still expose retired ComfyUI as a current dependency.');
}
$assert(str_contains($architecture, '11 张运行表')
    && str_contains($architecture, '商家七页')
    && str_contains($architecture, '真实店铺读取器或商品发布器'), 'Architecture baseline does not describe the current fail-closed Studio foundation.');
$assert(str_contains($architecture, '20260830_001_commerce_foundation')
    && str_contains($architecture, '20260830_002_commerce_listing_copy'), 'Architecture baseline does not own both commerce migrations.');
$assert(!str_contains($architecture, 'Phase 0 未完成前只有编译期合同')
    && !str_contains($architecture, '下一代运行表尚未冻结'), 'Architecture baseline regressed to the pre-foundation state.');
foreach (['/workspace/commerce/*', 'MerchantCommerce', 'commerce-workbench.css', 'commerce-workbench.js'] as $routeOwner) {
    $assert(str_contains($routeOwnership, $routeOwner), "Route ownership misses {$routeOwner}.");
}
$assert(str_contains($routeOwnership, '真实店铺读取器和发布器类当前必须缺席'), 'Route ownership permits unverified platform adapters.');

echo "Studio commerce boundary contracts completed successfully.\n";
