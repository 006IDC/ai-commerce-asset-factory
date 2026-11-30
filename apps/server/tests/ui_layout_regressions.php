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
$merchantCss = $read('public/static/merchant-studio.css');
$suiteView = $read('view/merchant/product_launch.php');
$suiteCss = $read('public/static/product-launch-workbench.css');
$suiteRuntime = $read('public/static/product-suite-runtime.js');
$freeView = $read('view/merchant/free_create.php');
$freeCss = $read('public/static/free-create-workbench.css');
$freeRuntime = $read('public/static/free-create-runtime.js');
$jobsView = $read('view/merchant/jobs.php');
$taskCss = $read('public/static/task-records.css');
$commercialSelect = $read('public/static/commercial-select.js');
$appCss = $read('public/static/app.css');
$adminCss = $read('public/static/admin-shell.css');
$adminHeader = $read('view/partials/admin_header.php');
$adminJobs = $read('view/admin/jobs.php');
$adminWorker = $read('view/admin/worker.php');
$adminMerchants = $read('view/admin/merchants.php');
$adminPlans = $read('view/admin/plans.php');
$adminMerchantDetail = $read('view/admin/merchant_detail.php');
$merchantFeedback = $read('view/merchant/feedback.php');
$merchantUsage = $read('view/merchant/usage.php');

foreach ([
    '/workspace/generate' => 'product-launch-workbench.css',
    '/workspace/free-create' => 'free-create-workbench.css',
    '/workspace/jobs' => 'task-records.css',
] as $route => $stylesheet) {
    $assert(str_contains($header, '/static/' . $stylesheet), "{$route} does not load {$stylesheet}.");
}

$assert(str_contains($merchantCss, '--merchant-sidebar-width: 232px')
    && str_contains($merchantCss, '--merchant-topbar-height: 60px')
    && str_contains($merchantCss, 'width: min(100%, 1224px)')
    && str_contains($merchantCss, '@media (max-width: 1023px) and (min-width: 768px)')
    && str_contains($merchantCss, '@media (max-width: 767px)')
    && str_contains($merchantCss, 'container-name: merchant-content')
    && str_contains($merchantCss, 'container-type: inline-size'), 'Merchant shell breakpoints, dimensions or content container drifted.');
$assert(!str_contains($header . $footer, 'hamburger')
    && !str_contains($header . $footer, 'sidebar-toggle')
    && str_contains($footer, 'merchant-mobile-nav'), 'Desktop/mobile navigation ownership regressed.');
$assert(substr_count($header . $footer, '<h1') === 1, 'Merchant shell no longer owns exactly one page title.');

$assert(str_contains($suiteCss, 'grid-template-columns: minmax(0, 1fr) minmax(280px, 320px)')
    && str_contains($suiteCss, '@container merchant-content (max-width: 1039px)')
    && str_contains($suiteCss, 'position: sticky')
    && !str_contains($suiteCss, 'position: fixed')
    && str_contains($suiteCss, 'object-fit: contain'), 'Suite workbench lost its desktop, summary or complete-image layout.');
$assert(str_contains($suiteView, 'suite-product-step')
    && str_contains($suiteView, 'suite-settings-step')
    && str_contains($suiteView, 'suite-generation-summary'), 'Suite no longer renders the three sequential steps.');
$assert(str_contains($suiteRuntime, 'briefIsDirty')
    && str_contains($suiteRuntime, 'renderReferencePreview')
    && str_contains($suiteRuntime, 'data-suite-quantity-increase'), 'Suite interaction owner is incomplete.');

$assert(str_contains($freeCss, '.free-chat-workspace')
    && str_contains($freeCss, '.free-chat-timeline')
    && str_contains($freeCss, '.free-composer')
    && !str_contains($freeCss, 'position: fixed')
    && str_contains($freeCss, 'object-fit: contain'), 'Free-create workbench lost its desktop, summary or complete-image layout.');
$assert(str_contains($freeCss, 'grid-template-rows: minmax(0, 1fr) auto auto')
    && str_contains($freeCss, 'height: min(760px, calc(100dvh - 156px))')
    && str_contains($freeCss, 'overflow-y: auto')
    && preg_match('/\.free-composer\s*\{[^}]*position:\s*relative;/s', $freeCss) === 1,
    'Free-create lost its bounded dialogue viewport or single internal scroll owner.');
$assert(preg_match('/\.free-chat-jump-controls\s*\{[^}]*position:\s*relative;[^}]*min-height:\s*56px;[^}]*border-top:/s', $freeCss) === 1
    && preg_match('/<\/div>\s*<nav class="free-chat-jump-controls"/s', $freeView) === 1,
    'Free-create jump controls can overlap conversation actions instead of owning a dedicated grid row.');
$assert(str_contains($freeView, 'free-chat-timeline')
    && str_contains($freeView, 'free-chat-results')
    && str_contains($freeView, 'free-composer'), 'Free-create dialogue structure is incomplete.');
$assert(str_contains($freeRuntime, 'renderReferences')
    && str_contains($freeRuntime, 'data-free-quantity-increase')
    && str_contains($freeRuntime, 'optimisticTurn')
    && str_contains($freeRuntime, 'generationAvailable'), 'Free-create interaction owner is incomplete.');

$assert(str_contains($suiteCss, 'height: 46px')
    && str_contains($suiteCss, 'height: 44px')
    && str_contains($freeCss, 'height: 46px')
    && str_contains($freeCss, 'height: 44px')
    && str_contains($appCss, '.web-select-list button { min-height: 44px'), 'Quantity or selector hit targets can still shrink below 44px.');
$assert(!str_contains($suiteCss, '.suite-intro a span {\n        display: none;')
    && !str_contains($taskCss, '.task-page-intro .button span {\n        display: none;'), 'Mobile primary links can still lose their visible names.');

$assert(str_contains($taskCss, 'grid-template-columns: repeat(4, minmax(0, 1fr))')
    && str_contains($taskCss, 'grid-template-columns: repeat(2, minmax(0, 1fr))')
    && str_contains($taskCss, 'object-fit: contain'), 'Records tabs, mobile result grid or complete-image rule is missing.');
$assert(str_contains($jobsView, '处理中')
    && str_contains($jobsView, '已完成')
    && str_contains($jobsView, '需处理')
    && !str_contains($jobsView, '>等待中<'), 'Records page exposes raw backend statuses.');

$assert(str_contains($commercialSelect, "event.key === 'Escape'")
    && str_contains($commercialSelect, "event.key === 'Tab'")
    && str_contains($commercialSelect, 'aria-selected')
    && str_contains($commercialSelect, 'web-select-sync')
    && str_contains($commercialSelect, 'window.lucide.createIcons()'), 'Shared selector lost keyboard, selection, sync or icon behavior.');

$assert(str_contains($merchantCss, '.plan-grid')
    && str_contains($merchantCss, '.plan-card')
    && str_contains($merchantCss, '.plan-features')
    && str_contains($merchantCss, '.feedback-layout')
    && str_contains($merchantCss, '.feedback-rating-options')
    && str_contains($merchantCss, ':has(input:checked)'), 'Merchant plan or feedback relation groups lost their layout owner.');
$assert(str_contains($merchantCss, '@media (max-width: 840px)')
    && str_contains($merchantCss, '.merchant-responsive-table')
    && str_contains($merchantFeedback, 'merchant-responsive-table')
    && str_contains($merchantUsage, 'merchant-responsive-table')
    && str_contains($merchantFeedback, 'merchant-responsive-empty')
    && str_contains($merchantUsage, 'merchant-responsive-empty'),
    'Merchant narrow-screen data tables can regress to horizontal scrolling.');
$assert(str_contains($suiteCss, '.suite-edit-button')
    && str_contains($suiteCss, 'flex: 0 0 64px')
    && str_contains($suiteCss, 'white-space: nowrap'), 'Product edit control can shrink or split again.');
$assert(preg_match('/\.suite-product-complete strong\s*\{[^}]*overflow-wrap:\s*anywhere;[^}]*white-space:\s*normal;/s', $suiteCss) === 1
    && preg_match('/\.suite-summary-product strong\s*\{[^}]*overflow-wrap:\s*anywhere;[^}]*white-space:\s*normal;/s', $suiteCss) === 1,
    'Long product names can be clipped instead of wrapping in the product summary.');

$assert(str_contains($adminCss, '@media (max-width: 1280px)')
    && str_contains($adminCss, '@media (max-width: 1199px)')
    && str_contains($adminCss, '.admin-job-table')
    && str_contains($adminCss, '.admin-responsive-table')
    && str_contains($adminCss, '.storage-options')
    && str_contains($adminCss, '.command-block'), 'Admin shell, job, table, storage or command layout owner is missing.');
$assert(str_contains($adminJobs, 'class="table-wrap admin-job-list"')
    && str_contains($adminJobs, 'class="data-table admin-job-table"')
    && substr_count($adminJobs, '<th>') === 5
    && str_contains($adminJobs, 'admin-job-error'), 'Admin jobs did not retain the compact five-column/card structure.');
$assert(substr_count($adminWorker, '<pre class="command-block"><code data-command-value>') === 3,
    'Worker commands are not owned by semantic scrollable code blocks.');
$assert(str_contains($adminHeader, 'admin-mobile-account-tools')
    && str_contains($adminMerchants, 'admin-responsive-table')
    && str_contains($adminPlans, 'admin-responsive-table')
    && str_contains($adminMerchantDetail, 'admin-responsive-table')
    && str_contains($adminMerchantDetail, 'admin-responsive-empty'), 'Admin mobile controls or card-table fallbacks are incomplete.');

foreach ([
    'view/admin/ai_settings.php',
    'view/admin/audit.php',
    'view/admin/cards.php',
    'view/admin/configuration_audit.php',
    'view/admin/dashboard.php',
    'view/admin/merchant_detail.php',
    'view/admin/merchants.php',
    'view/admin/plans.php',
    'view/admin/security.php',
    'view/admin/storage.php',
    'view/admin/worker.php',
] as $responsiveTableView) {
    $viewSource = $read($responsiveTableView);
    $assert(!str_contains($viewSource, '<table class="data-table">'),
        "{$responsiveTableView} still contains a desktop-only data table.");
}

$selectedCss = $merchantCss . "\n" . $suiteCss . "\n" . $freeCss . "\n" . $taskCss;
preg_match_all('/([^{}]+)::-webkit-details-marker\s*\{/', $selectedCss, $webkitMarkerMatches);
$assert($webkitMarkerMatches[1] !== [], 'No custom disclosure marker owners were discovered.');
foreach ($webkitMarkerMatches[1] as $webkitSelector) {
    $baseSelector = trim((string) $webkitSelector);
    $assert(str_contains($selectedCss, $baseSelector . '::marker'), "Disclosure {$baseSelector} hides only the WebKit marker.");
}

foreach ([1440, 1280, 1024, 768, 390, 360] as $viewport) {
    $assert($viewport >= 320, "Invalid acceptance viewport {$viewport}.");
}

echo 'ui_layout_regressions: ok (' . count($webkitMarkerMatches[1]) . " disclosure owners)\n";
