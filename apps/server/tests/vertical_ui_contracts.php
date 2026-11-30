<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$read = static fn (string $path): string => (string) file_get_contents($root . '/' . $path);
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$header = $read('view/partials/merchant_header.php');
$footer = $read('view/partials/merchant_footer.php');
$suiteView = $read('view/merchant/product_launch.php');
$freeView = $read('view/merchant/free_create.php');
$jobsView = $read('view/merchant/jobs.php');
$merchantCss = $read('public/static/merchant-studio.css');
$suiteCss = $read('public/static/product-launch-workbench.css');
$freeCss = $read('public/static/free-create-workbench.css');
$taskCss = $read('public/static/task-records.css');
$appCss = $read('public/static/app.css');
$suiteRuntime = $read('public/static/product-suite-runtime.js');
$freeRuntime = $read('public/static/free-create-runtime.js');
$freeChatRuntime = $read('public/static/free-create-chat-runtime.js');
$merchantRuntime = $read('public/static/merchant-studio.js');
$jobsController = $read('app/controller/MerchantJobs.php');
$jobsRuntime = $read('public/static/generation-workbench.js');
$generationController = $read('app/controller/MerchantGeneration.php');
$freeController = $read('app/controller/MerchantFreeCreate.php');

foreach ([$merchantCss, $suiteCss, $freeCss, $taskCss] as $css) {
    $assert(str_contains($css, 'min-width: 0') || str_contains($css, 'minmax(0, 1fr)'), 'A merchant layout owner lacks overflow containment.');
}
$allCss = $merchantCss . $suiteCss . $freeCss . $taskCss . $appCss;
$allViews = $header . $footer . $suiteView . $freeView . $jobsView;
$assert(!str_contains($allCss, 'object-fit: cover'), 'Merchant UI can crop product images.');
$assert(substr_count($allCss, 'object-fit: contain') >= 4, 'Product and result surfaces do not consistently preserve complete images.');
$assert(str_contains($allCss, '44px'), 'Touch controls lost the 44px target baseline.');
$assert(str_contains($appCss, ':not([type="file"])'), 'Shared form controls still override visually hidden file inputs.');
foreach (['1023px', '767px', '390px', '360px'] as $width) {
    $assert(str_contains($allCss, $width), "Responsive CSS inventory misses {$width}.");
}

$assert(str_contains($header, 'merchant-topbar-heading"><h1>'), 'Topbar is not the single page-title owner.');
$assert(str_contains($header, 'merchant-account-menu'), 'Merchant shell lacks the account menu.');
$assert(str_contains($footer, 'merchant-mobile-nav'), 'Merchant shell lacks mobile bottom navigation.');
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
$assert(!str_contains($allViews, 'data-studio-sidebar-toggle'), 'Retired hamburger navigation returned.');
$assert(!str_contains($allViews, 'data-studio-sidebar-backdrop'), 'Retired sidebar backdrop returned.');
$assert(!str_contains($merchantRuntime, 'studio-sidebar-open'), 'Retired sidebar drawer runtime returned.');
$assert(str_contains($merchantCss, '.merchant-account-menu > summary::marker')
    && str_contains($merchantCss, '.merchant-account-menu > summary::-webkit-details-marker'), 'Account menu marker suppression is incomplete.');

foreach ([
    'data-brief-switch', 'data-brief-edit', 'data-reference-preview', 'data-existing-reference-toggle',
    'data-suite-form', 'data-suite-quantity-decrease', 'data-suite-quantity-increase',
    'data-suite-limit-note', 'data-suite-submit', 'data-summary-types',
] as $contract) {
    $assert(str_contains($suiteView, $contract), "Product-suite UI contract is missing {$contract}.");
}
$assert(str_contains($suiteRuntime, 'beforeunload') && str_contains($suiteRuntime, 'window.confirm'), 'Unsaved product data is not protected.');
$assert(str_contains($suiteRuntime, 'DataTransfer') && str_contains($suiteRuntime, 'URL.createObjectURL'), 'Product references lack live removable previews.');
$assert(str_contains($suiteRuntime, 'count > batchLimit'), 'Suite batch-limit recovery logic is missing.');
$assert(str_contains($suiteView, 'form="suite-generation-form"'), 'Suite summary is not the sole submit owner.');
$assert(substr_count($suiteView, 'class="button primary') === 1, 'Product suite exposes more than one high-contrast primary action.');
$assert(str_contains($generationController, "get('new', 0)") && !str_contains($generationController, 'recentJobs'), 'Product selector/new flow or history separation regressed.');
$assert(str_contains($suiteCss, '.suite-optional > summary::marker')
    && str_contains($suiteCss, '.suite-optional > summary::-webkit-details-marker'), 'Suite disclosure marker suppression is incomplete.');

foreach ([
    'data-free-chat-feed', 'data-free-chat-job', 'data-free-form', 'data-free-reference-preview',
    'data-free-quantity-decrease', 'data-free-quantity-increase', 'data-free-settings',
    'data-free-reuse-turn', 'data-free-submit', 'data-free-submit-reason',
] as $contract) {
    $assert(str_contains($freeView, $contract), "Free-create UI contract is missing {$contract}.");
}
$assert(str_contains($freeRuntime, 'DataTransfer') && str_contains($freeRuntime, 'URL.createObjectURL'), 'Free-create references lack live removable previews.');
$assert(str_contains($freeRuntime, "headers: {'Accept': 'application/json'")
    && str_contains($freeRuntime, 'submission_unconfirmed')
    && str_contains($freeRuntime, "new CustomEvent('free-chat-poll')"), 'Free-create dialogue submission or unknown-result recovery is incomplete.');
$assert(str_contains($freeChatRuntime, "document.addEventListener('free-chat-poll', pollChatTurns)"), 'New dialogue turns cannot enter the status polling owner.');
$assert(substr_count($freeView, 'class="button primary') === 1, 'Free-create exposes more than one high-contrast primary action.');
$assert(str_contains($freeCss, '.free-composer-settings > summary::marker')
    && str_contains($freeCss, '.free-composer-settings > summary::-webkit-details-marker'), 'Composer-settings marker suppression is incomplete.');
$assert(str_contains($freeController, 'loadFreeConversation')
    && str_contains($freeController, 'GenerationJobView')
    && str_contains($freeController, "where('j.platform', 'free')")
    && str_contains($freeController, "where('merchant_id', \$merchantId)"), 'Free-create no longer reads merchant-owned persisted dialogue turns.');
$assert(!str_contains($freeView . $freeCss, 'free-generation-summary')
    && !str_contains($freeView . $freeCss, 'free-workbench')
    && !str_contains($freeView, '/workspace/canvas')
    && !str_contains($freeView, '/workspace/tools')
    && !str_contains($freeView, '质量复核'), 'The retired form-summary or removed creation tools returned.');
$assert(!str_contains($freeView, '图片能力') && !str_contains($freeView, '模型参数'), 'Free-create exposes internal generation copy.');

foreach (['processing', 'completed', 'attention'] as $status) {
    $assert(str_contains($jobsView, "'{$status}' =>") || str_contains($jobsController, "'{$status}'"), "Merchant status group {$status} is missing.");
}
$assert(str_contains($jobsController, "['queued', 'pending_gateway', 'running']"), 'Processing status mapping is incomplete.');
$assert(str_contains($jobsController, "['partial', 'failed', 'result_missing', 'manual_review']"), 'Attention status mapping is incomplete.');
$assert(substr_count($jobsView, 'class="button primary') === 1, 'Records page exposes more than one high-contrast primary action.');
$assert(str_contains($jobsView, 'task-filter-drawer') && str_contains($jobsView, 'task-record-details'), 'Records filtering or details disclosure is missing.');
$assert(str_contains($jobsView, 'data-task-filter-drawer open')
    && str_contains($jobsRuntime, "matchMedia('(max-width: 767px)')")
    && str_contains($jobsRuntime, 'filterDrawer.open = !mobileFilterQuery.matches'), 'Records filters do not explicitly separate desktop and mobile disclosure state.');
$assert(str_contains($taskCss, '.task-filter-drawer > summary::marker')
    && str_contains($taskCss, '.task-filter-drawer > summary::-webkit-details-marker')
    && str_contains($taskCss, '.task-record-details > summary::marker')
    && str_contains($taskCss, '.task-record-details > summary::-webkit-details-marker'), 'Records disclosure marker suppression is incomplete.');
$assert(!str_contains($jobsView, "job['job_no']"), 'Merchant history exposes an internal job identifier.');

foreach (['PRODUCT SUITE', 'FREE CREATE', 'HOW TO WRITE', '>RECENT<'] as $engineeringCopy) {
    $assert(!str_contains($allViews, $engineeringCopy), "Merchant UI exposes engineering copy: {$engineeringCopy}");
}
$assert(!preg_match('/<(?:img|video)[^>]+style=["\'][^"\']*object-fit\s*:\s*cover/i', $allViews), 'Inline media styling crops a result.');

echo "vertical_ui_contracts: ok\n";
