<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$read = static fn (string $path): string => (string) file_get_contents($root . '/' . $path);
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$routes = $read('route/app.php');
$controller = $read('app/controller/AdminCommerce.php');
$readModel = $read('app/service/commerce/CommerceWorkspaceReadModel.php');
$configuration = $read('app/service/commerce/CommercePlatformConfiguration.php');
$shell = $read('app/service/AdminShellService.php');
$view = $read('view/admin/commerce.php');

$assert(str_contains($routes, "Route::get('commerce', 'AdminCommerce/index');"), 'Admin commerce route is missing.');
$adminGroup = substr($routes, (int) strpos($routes, "Route::group('admin'"));
$assert(str_contains($adminGroup, ")->middleware('admin');"), 'Admin commerce route is not protected by the shared admin middleware.');
$assert(str_contains($shell, "'href' => '/admin/commerce'") && str_contains($shell, '抖店经营'), 'Admin navigation is missing the commerce control plane.');
$assert(str_contains($controller, 'CommerceWorkspaceReadModel')
    && str_contains($controller, "'pageTitle' => '抖店经营'"), 'Admin commerce controller does not use the shared read model.');
$assert(str_contains($readModel, 'adminDashboard()')
    && str_contains($readModel, 'configuration_items')
    && str_contains($readModel, 'publications_requiring_attention')
    && str_contains($readModel, "'expired'")
    && str_contains($readModel, "'permission_changed'"), 'Admin commerce read model is incomplete.');

foreach (['店铺连接', '数据同步', '选品运行', '上架与回读', '逐商品确认', '不会向抖店执行写入'] as $copy) {
    $assert(str_contains($view, $copy), "Admin commerce UI is missing business-facing copy: {$copy}");
}
$assert(str_contains($view, '预检可用，写入关闭')
    && str_contains($readModel, "configuration['preflight_ready']")
    && str_contains($readModel, '读取核对当前草稿，不执行上架'), 'Admin commerce UI conflates dynamic preflight with platform writes.');
$assert(str_contains($view, "'draft' => '草稿待预检'")
    && str_contains($view, "\$section['kind'] === 'publication'"), 'Admin publication status does not use publication-specific business copy.');
$assert(str_contains($view, 'admin-responsive-table'), 'Admin commerce tables do not use the responsive table owner.');
$assert(!str_contains($view, '<form') && !str_contains($view, 'button primary'), 'Read-only admin commerce page exposes a mutation action.');

foreach ([
    'DOUYIN_APP_SECRET', 'DOUYIN_APP_KEY', 'access_token_ciphertext', 'refresh_token_ciphertext',
    'token_fingerprint', 'idempotency_key', 'snapshot_set_hash',
] as $secretOrInternal) {
    $assert(!str_contains($view . $controller, $secretOrInternal), "Admin commerce UI exposes internal configuration: {$secretOrInternal}");
}
$assert(str_contains($configuration, "'app_secret_configured'")
    && !str_contains($readModel, 'access_token_ciphertext')
    && !str_contains($readModel, 'refresh_token_ciphertext'), 'Admin commerce status must expose booleans without selecting stored credentials.');

echo "commerce_admin_contracts: ok\n";
