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
$header = $read('view/partials/merchant_header.php');
$footer = $read('view/partials/merchant_footer.php');
$confirmDialog = $read('view/partials/commerce_confirm_dialog.php');
$css = $read('public/static/commerce-workbench.css');
$runtime = $read('public/static/commerce-workbench.js');
$controller = $read('app/controller/MerchantCommerce.php');
$generation = $read('app/controller/MerchantGeneration.php');
$views = [];
foreach ([
    'commerce_dashboard', 'commerce_connections', 'commerce_plans', 'commerce_candidates',
    'commerce_supplies', 'commerce_dossiers', 'commerce_listings',
] as $view) {
    $views[$view] = $read('view/merchant/' . $view . '.php');
}
$allViews = implode("\n", $views);

foreach ([
    'commerce/connections', 'commerce/connections/selection-template', 'commerce/connections/import-selection-data',
    'commerce/plans', 'commerce/candidates', 'commerce/supplies',
    'commerce/dossiers', 'commerce/dossiers/:id/generate-copy', 'commerce/dossiers/:id/copy',
    'commerce/listings', 'commerce/listings/:id/preflight', 'generate/from-dossier/:id',
] as $route) {
    $assert(str_contains($routes, $route), "Commerce merchant route is missing: {$route}");
}
$assert(substr_count($routes, "middleware('csrf')") >= 20, 'Commerce writes are not protected by the shared CSRF middleware.');
$assert(str_contains($header, 'commerce-workbench.css') && str_contains($header, 'commerce-workbench.js'), 'Commerce pages do not load their scoped UI owners.');
$mobileLinks = (static function () use ($root): string {
    $currentPath = '/workspace/free-create';
    $merchantFailedJobCount = 0;
    ob_start();
    require $root . '/view/partials/merchant_footer.php';
    return (string) ob_get_clean();
})();
preg_match_all('~href="([^"]+)"~', $mobileLinks, $mobileDestinations);
$assert($mobileDestinations[1] === ['/workspace', '/workspace/generate', '/workspace/free-create', '/workspace/jobs', '/workspace/commerce/overview'], 'Mobile navigation cannot reach all creation modes, works and retained commerce.');
$assert(str_contains($mobileLinks, 'href="/workspace/free-create" aria-current="page"'), 'Mobile navigation does not identify the current creation mode.');
foreach (['经营总览', '店铺连接', '选品计划', '候选机会', '合法货源', '商品资料', '上架工作台', '商品套图', '自由创作'] as $label) {
    $assert(str_contains($header, $label), "Merchant navigation is missing {$label}.");
}

foreach (['1023px', '767px', '390px', '360px'] as $width) {
    $assert(str_contains($css, $width), "Commerce UI does not explicitly cover {$width}.");
}
$assert(str_contains($css, 'min-width: 0') && str_contains($css, 'minmax(0, 1fr)'), 'Commerce layout lacks overflow containment.');
$assert(!str_contains($css, 'object-fit: cover') && str_contains($css, 'object-fit: contain'), 'Commerce product images can be cropped.');
$assert(str_contains($css, 'min-height: 44px'), 'Commerce controls lost the minimum touch target.');
$assert(str_contains($css, '.commerce-disclosure > summary::marker')
    && str_contains($css, '.commerce-disclosure > summary::-webkit-details-marker'), 'Commerce disclosures can render duplicate arrows.');
$assert(str_contains($runtime, 'data-add-category')
    && str_contains($runtime, 'data-remove-category')
    && str_contains($runtime, 'data-confirm-action'), 'Commerce dynamic controls or confirmation owner is incomplete.');
$assert(!str_contains($runtime, 'window.confirm(')
    && str_contains($runtime, 'showModal()')
    && str_contains($runtime, "event.key === 'Escape'")
    && str_contains($runtime, 'form.requestSubmit(submitter)'), 'Commerce confirmation does not use the accessible fail-closed dialog owner.');
$assert(str_contains($footer, 'commerce_confirm_dialog.php')
    && str_contains($confirmDialog, '<dialog')
    && str_contains($confirmDialog, 'aria-labelledby="commerce-confirm-title"')
    && str_contains($confirmDialog, 'aria-describedby="commerce-confirm-description"')
    && str_contains($confirmDialog, 'data-commerce-confirm-cancel')
    && str_contains($confirmDialog, 'data-commerce-confirm-accept'), 'Commerce confirmation dialog structure is incomplete.');
$assert(str_contains($css, '.commerce-confirm-dialog::backdrop')
    && str_contains($css, 'body.commerce-dialog-open')
    && str_contains($css, '.commerce-confirm-actions .button { min-height: 44px; }'), 'Commerce confirmation dialog lacks modal, scroll or touch-target styling.');

foreach ($views as $name => $view) {
    $assert(str_contains($view, "merchant_header.php") && str_contains($view, "merchant_footer.php"), "{$name} bypasses the merchant shell.");
    $assert(substr_count($view, 'class="button primary') <= 1, "{$name} exposes more than one high-contrast primary action.");
}
foreach (['APP_SECRET', 'ACCESS_TOKEN', 'REFRESH_TOKEN', 'connection_epoch', 'idempotency_key', 'snapshot_set_hash'] as $internalCopy) {
    $assert(!str_contains($allViews, $internalCopy), "Merchant commerce UI exposes internal or secret copy: {$internalCopy}");
}
$assert(!str_contains($allViews, 'ComfyUI') && !str_contains($allViews, 'Sidecar'), 'Retired architecture copy returned to merchant commerce UI.');
$assert(str_contains($views['commerce_connections'], '店铺连接暂未开放'), 'Missing official authorization must fail closed in visible copy.');
$assert(str_contains($views['commerce_connections'], '授权即将到期，刷新完成前已暂停新任务')
    && str_contains($views['commerce_connections'], '授权已过期，请重新连接店铺')
    && str_contains($views['commerce_connections'], '店铺权限已变化，请重新核验并授权'), 'Connection UI does not explain paused, expired and permission-changed recovery states.');
$assert(str_contains($views['commerce_connections'], 'enctype="multipart/form-data"')
    && str_contains($views['commerce_connections'], '原文件不会长期保存')
    && str_contains($views['commerce_connections'], '不会自动读取抖店罗盘数据')
    && str_contains($views['commerce_connections'], 'authorization_confirmed'), 'Merchant file import does not expose its legal, storage and product boundaries.');
$assert(str_contains($controller, 'CommerceMerchantFileImporter')
    && str_contains($controller, "(string) \$connection['platform'] === 'douyin'"), 'Merchant file import or publication-source separation is missing.');
$publicationRepository = $read('app/service/commerce/CommercePublicationRepository.php');
$syncRepository = $read('app/service/commerce/CommerceSyncRepository.php');
$assert(str_contains($publicationRepository, "where('platform', 'douyin')")
    && str_contains($syncRepository, "where('platform', 'douyin')"), 'Merchant file source can cross into official sync or publication paths.');
$assert(str_contains($views['commerce_candidates'], '排行只代表机会')
    && str_contains($views['commerce_supplies'], 'AI 生成内容不能作为货源事实'), 'Selection-to-supply business boundary is not visible.');
$supplyRepository = $read('app/service/commerce/CommerceSupplyRepository.php');
$evidenceRepository = $read('app/service/commerce/CommerceEvidenceRepository.php');
$dossierRepository = $read('app/service/commerce/CommerceDossierRepository.php');
$assert(str_contains($controller, 'matchableItems($merchantId)')
    && str_contains($supplyRepository, 'function matchableItems')
    && str_contains($supplyRepository, "whereIn('qualification_status', ['verified', 'not_required'])")
    && str_contains($evidenceRepository, "whereIn('qualification_status', ['verified', 'not_required'])")
    && str_contains($dossierRepository, "whereIn('qualification_status', ['verified', 'not_required'])"), 'Verified-supply matching and dossier gates are incomplete.');
$assert(str_contains($views['commerce_candidates'], '匹配已核对货源')
    && str_contains($views['commerce_candidates'], '更换货源版本')
    && str_contains($views['commerce_candidates'], '更新匹配')
    && str_contains($views['commerce_candidates'], "matched_supply_item_id")
    && str_contains($views['commerce_candidates'], "' selected'"), 'Candidate UI cannot safely select or replace a verified supply version.');
$assert(str_contains($views['commerce_supplies'], '全部货源版本')
    && str_contains($views['commerce_supplies'], '资质核对状态')
    && str_contains($views['commerce_supplies'], '正式上架仍要经过平台预检')
    && !str_contains($views['commerce_supplies'], '<h3>可匹配版本</h3>'), 'Supply management still implies that pending or merchant-confirmed qualification is platform-verified.');
$assert(str_contains($views['commerce_listings'], '逐商品')
    && str_contains($views['commerce_listings'], '不会盲目重试')
    && str_contains($views['commerce_listings'], '执行平台预检')
    && str_contains($views['commerce_listings'], "configuration['preflight_ready']")
    && str_contains($views['commerce_listings'], '预检只读取并校验当前草稿，不会提交商品'), 'L2 preflight, confirmation or unknown-result recovery is not visible.');
$assert(str_contains($views['commerce_dossiers'], '已确认商品事实')
    && str_contains($views['commerce_dossiers'], '上架文案草稿')
    && str_contains($views['commerce_dossiers'], 'AI 起草文案')
    && str_contains($views['commerce_dossiers'], '保存文案草稿')
    && str_contains($views['commerce_dossiers'], 'data-confirm-title="确认这版商品资料？"')
    && str_contains($views['commerce_dossiers'], "'draft' => '资料编辑中'")
    && str_contains($views['commerce_dossiers'], "'needs_confirmation' => '待最终确认'"), 'Dossier UI does not separate hard facts, editable copy and confirmation.');
$assert(str_contains($views['commerce_listings'], 'listing_copy')
    && str_contains($views['commerce_listings'], '对外标题')
    && str_contains($views['commerce_listings'], "'draft' => '草稿待预检'")
    && !str_contains($views['commerce_listings'], 'commerce_status_label($publication'), 'Listing UI does not expose the confirmed copy package with publication-specific business labels.');
$assert(str_contains($generation, 'CommerceDossierSuiteMapper')
    && str_contains($generation, "foundation_source' => 'commerce_dossier'")
    && !str_contains($controller, 'createGenerationJob'), 'Confirmed dossiers do not enter the existing suite owner cleanly.');

echo "commerce_ui_contracts: ok\n";
