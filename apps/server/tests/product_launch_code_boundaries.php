<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$read = static fn (string $path): string => (string) file_get_contents($root . '/' . $path);
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$route = $read('route/app.php');
$merchant = $read('app/controller/Merchant.php');
$workspace = $read('app/controller/MerchantProductWorkspace.php');
$vision = $read('app/service/VisionTaskQueue.php');
$detail = $read('app/controller/MerchantDetailPage.php')
    . $read('app/controller/MerchantDetailPageGenerationActions.php');
$worker = $read('app/command/WorkGenerationJobs.php');
$console = $read('public/static/console.js') . $read('public/static/product-catalog-runtime.js');
$merchantStudio = $read('public/static/merchant-studio.js');
$skuRuntime = $read('public/static/sku-catalog-runtime.js');
$freeRuntime = $read('public/static/free-create-runtime.js');
$freeUiUtils = $read('public/static/free-create-ui-utils.js');
$header = $read('view/partials/merchant_header.php');
$launchView = $read('view/merchant/product_launch.php');
$appCss = $read('public/static/app.css');
$studioCss = $read('public/static/merchant-studio.css');
$launchCss = $read('public/static/product-launch-workbench.css');

$assert(str_contains($route, "Route::get('skus/:id', 'MerchantProductWorkspace/detail')"), 'The SKU workbench route must use the focused controller.');
$assert(!str_contains($merchant, 'function skuDetail('), 'Merchant must not regain the extracted SKU detail action.');
$assert(!str_contains($merchant, 'function updateSkuFoundation('), 'Merchant must not regain the extracted foundation action.');
foreach (['detail', 'updateFoundation', 'updateTargets'] as $action) {
    $assert(str_contains($workspace, 'function ' . $action . '('), "Focused SKU controller is missing {$action}.");
}
$assert(!str_contains($workspace, 'function respondFact('), 'The retired fact-by-fact confirmation action must not return.');
$assert(!str_contains($route, '/facts/'), 'The retired fact confirmation route must not return.');

$assert(str_contains($worker, 'GenerationWorkerLaneService'), 'Generation worker must delegate lane selection to the focused service.');
$assert(str_contains($vision, 'ProductLaunchTargetService'), 'Vision launch flow must own reusable delivery targets.');
$assert(substr_count($vision, 'persistFromLaunch(') === 1, 'The single direct vision onboarding path must persist launch targets exactly once.');
$assert(!str_contains($vision, 'product_launch_stages') && !str_contains($vision, 'processNextProductLaunchStage'), 'The retired staged product-launch pipeline must not return.');
$assert(str_contains($vision, 'catch (ContentSafetyViolationException $exception)')
    && str_contains($vision, "'failure_type' => 'content_safety_violation'")
    && preg_match("/content_safety_violation'[,]?\\s*'retryable' => false/s", $vision) === 1
    && str_contains($vision, 'catch (ContentSafetyUnavailableException $exception)')
    && str_contains($vision, "'failure_type' => 'content_safety_unavailable'")
    && preg_match("/content_safety_unavailable'[,]?[^]]*'retryable' => true/s", $vision) === 1,
    'Product launch must stop on a confirmed violation but retry one safety-service outage from cache.');
$assert(substr_count($detail, 'persistFromLaunch(') >= 2, 'Legacy and SKU-only launch paths must persist launch targets.');
$launchSubmitStart = strpos($detail, 'private function enqueueProductLaunch(');
$launchSubmitEnd = $launchSubmitStart === false ? false : strpos($detail, 'private function ', $launchSubmitStart + 20);
$launchSubmitSource = $launchSubmitStart === false
    ? ''
    : substr($detail, $launchSubmitStart, ($launchSubmitEnd === false ? strlen($detail) : $launchSubmitEnd) - $launchSubmitStart);
$assert($launchSubmitSource !== '', 'Product launch request boundary is missing.');
$assert(substr_count($launchSubmitSource, 'AiCapability::PRODUCT_VISION') >= 1, 'Product launch must resolve its one required vision capability.');
$assert(!str_contains($launchSubmitSource, 'AiCapability::CONTENT_PLANNER')
    && !str_contains($launchSubmitSource, 'planner_route_snapshot'),
    'Product launch still resolves or persists the retired planner gate.');
$assert(substr_count($vision, 'analyzeDetailPageProduct(') === 1, 'Product launch must call the product vision model exactly once per worker attempt.');
$assert(str_contains($vision, "\$context['launch_plan'] ?? 'bundle'"), 'Product launch worker did not adopt the real default launch plan.');

$assert(!str_contains($launchView, 'value="smart"')
    && !str_contains($launchView, '智能推荐')
    && str_contains($launchView, 'value="bundle" checked')
    && str_contains($launchView, '完整上新（推荐）'),
    'Product launch still exposes a fake smart option or lacks a concrete default.');
$assert(str_contains($console, "draft.launchPlan === 'smart' ? 'bundle'")
    && str_contains($console, "['quick', 'bundle', 'detail']"),
    'Legacy landing drafts are not normalized into the current launch plans.');
$assert(str_contains($console, "form.removeAttribute('data-submitting');")
    && str_contains($console, "submit.classList.remove('is-loading');")
    && str_contains($console, "form.removeAttribute('aria-busy');")
    && substr_count($console, 'resetLaunchSubmit();') >= 4,
    'Product launch terminal failures do not consistently release the form state.');
$assert(str_contains($console, "retryButton.disabled = false;\n                        retryButton.hidden = false;"),
    'A failed retry can leave the product launch recovery action disabled.');
$assert(str_contains($launchCss, '.product-launch-workbench {')
    && str_contains($launchCss, 'grid-template-columns: minmax(0, 1fr) 360px;')
    && str_contains($launchCss, '.product-launch-composer { position: sticky; top: 22px;'),
    'Product launch is not using the selected desktop stage-and-settings layout.');
$assert(str_contains($launchCss, '.product-launch-progress {')
    && str_contains($launchCss, '.product-launch-progress-track')
    && str_contains($launchCss, '@media (max-width: 1160px)')
    && str_contains($launchCss, '.product-launch-composer { position: static; width: 100%; }'),
    'Product launch progress or compact settings layout can overlap the content stage.');
$assert(str_contains($launchCss, '.product-launch-media-input { min-height: 0; height: auto; }'),
    'The mobile supplemental upload panel can still overflow its fixed media height.');
$assert(str_contains($launchCss, '.product-launch-image img { width: 100%; height: 100%; padding: 10px; object-fit: contain; }'),
    'Product launch previews can crop the product or its visible copy.');

$assert(!str_contains($console, 'setupGenerationPresets'), 'The legacy duplicate generation preset initializer must stay removed.');
$assert(str_contains($merchantStudio, 'setupListingPresets'), 'The restored listing presets must stay scoped to the merchant studio shell.');
$assert(str_contains($skuRuntime, "document.querySelector('[data-one-flow-workbench]')")
    && str_contains($skuRuntime, 'function setupDeliveryTargets()')
    && str_contains($skuRuntime, 'window.CommercialSelect.enhanceDeclared(row)'),
    'SKU workbench interactions must stay in the SKU runtime and enhance added selectors.');
$assert(str_contains($freeUiUtils, 'function setupRatioPickers()')
    && str_contains($freeRuntime, 'window.FreeCreateUi.setupRatioPickers();')
    && str_contains($freeUiUtils, "select.dispatchEvent(new Event('change', {bubbles: true}))")
    && !str_contains($skuRuntime, 'setupRatioPickers'),
    'Free-create UI utilities must own and synchronize ratio values without relying on the SKU runtime.');
$assert(str_contains($header, '/static/product-launch-workbench.css'), 'Merchant shell must load the split workbench stylesheet.');
$assert(!str_contains($header, '/static/product-launch-workbench.js')
    && !is_file($root . '/public/static/product-launch-workbench.js'),
    'The unconsumed duplicate product workbench runtime must stay physically deleted.');
$assert(!str_contains($appCss, '.one-flow-workbench'), 'Workbench-only CSS must not leak back into the global stylesheet.');

$focusedFiles = [
    'app/controller/MerchantProductWorkspace.php',
    'app/service/DetailPageScreenType.php',
    'app/service/ProductLaunchTargetService.php',
    'app/service/SkuWorkbenchService.php',
    'app/service/GenerationWorkerLaneService.php',
    'view/merchant/sku_workbench.php',
];
foreach ($focusedFiles as $file) {
    $lines = count(file($root . '/' . $file));
    $assert($lines <= 260, "Focused module {$file} is too large ({$lines} lines).");
}

echo "Product launch code boundary contract passed.\n";
