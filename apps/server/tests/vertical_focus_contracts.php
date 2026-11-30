<?php

declare(strict_types=1);

use app\service\AiCapability;
use app\service\PromptTemplateCatalog;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/app/common.php';

$root = dirname(__DIR__);
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$read = static fn (string $path): string => (string) file_get_contents($root . '/' . $path);

$assert(AiCapability::codes() === ['safety_text', 'safety_vision', 'image_generation', 'image_edit'], 'Runtime AI capability set is not minimal.');
$assert(array_filter(AiCapability::definitions(), static fn (array $definition): bool => !empty($definition['user_selectable'])) === [], 'Merchant model selection remains enabled.');
$assert(array_keys(asset_type_options()) === ['main', 'secondary', 'scene', 'lifestyle', 'detail', 'feature'], 'Suite asset types drifted from the six vertical types.');

$definitions = (new PromptTemplateCatalog())->builtInDefinitions();
$assert(count($definitions) === 9, 'Vertical release must own six suite, one free-create, one safety and one listing-copy prompt.');
$codes = array_column($definitions, 'code');
foreach (['builtin.image.main', 'builtin.image.feature', 'builtin.system.free_runtime', 'builtin.system.content_safety'] as $code) {
    $assert(in_array($code, $codes, true), "Missing complete prompt {$code}.");
}

$routes = $read('route/app.php');
foreach (['MerchantGeneration/generatePage', 'MerchantFreeCreate/freeCreatePage', 'MerchantJobs/jobs', 'MerchantAssets/downloadAsset'] as $owner) {
    $assert(str_contains($routes, $owner), "Missing active route owner {$owner}.");
}
foreach (['MerchantCanvas/', 'MerchantVideo/', 'MerchantTools/', 'MerchantDetailPage/', 'MerchantCatalog/'] as $retiredOwner) {
    $assert(!str_contains($routes, $retiredOwner), "Retired route owner remains: {$retiredOwner}.");
}

$requiredFiles = [
    'app/controller/MerchantGeneration.php',
    'app/controller/MerchantFreeCreate.php',
    'app/command/WorkGenerationJobs.php',
    'app/contract/SelectionProviderInterface.php',
    'app/contract/ListingPublisherInterface.php',
    'app/contract/CommerceHttpTransportInterface.php',
    'app/contract/ShopDataReaderInterface.php',
    'app/service/commerce/CanonicalPayload.php',
    'app/service/commerce/DouyinRequestSigner.php',
    'app/service/commerce/DouyinResponseClassifier.php',
    'app/service/commerce/DouyinCurlTransport.php',
    'app/service/commerce/DouyinOpenApiClient.php',
    'app/service/commerce/CommerceIdempotency.php',
    'app/service/commerce/CommerceStateMachine.php',
    'app/service/commerce/CommerceEvidenceGuard.php',
    'app/service/commerce/CommerceCredentialVault.php',
    'app/service/commerce/CommerceAuditSanitizer.php',
    'app/service/commerce/CommercePublishGate.php',
    'app/service/commerce/CommerceFoundationSchemaSql.php',
    'app/service/commerce/CommerceFoundationMigration.php',
    'app/service/commerce/CommerceConnectionRepository.php',
    'app/service/commerce/CommerceAuthorizationSessionRepository.php',
    'app/service/commerce/CommerceSyncRepository.php',
    'app/service/commerce/CommerceSyncProcessor.php',
    'app/service/commerce/CommerceSelectionScorer.php',
    'app/service/commerce/CommerceSelectionPlanRepository.php',
    'app/service/commerce/CommerceSelectionRunRepository.php',
    'app/service/commerce/CommerceSelectionProcessor.php',
    'app/service/commerce/CommerceEvidenceRepository.php',
    'app/service/commerce/CommerceSupplyRepository.php',
    'app/service/commerce/CommerceDossierRepository.php',
    'app/service/commerce/CommerceDossierSuiteMapper.php',
    'app/service/commerce/CommercePublicationRepository.php',
    'app/service/commerce/CommercePublicationProcessor.php',
    'public/static/product-suite-runtime.js',
];
foreach ($requiredFiles as $file) $assert(is_file($root . '/' . $file), "Required vertical file is missing: {$file}.");

$retiredFiles = [
    'app/controller/MerchantCanvas.php',
    'app/controller/MerchantVideo.php',
    'app/controller/MerchantTools.php',
    'app/controller/MerchantDetailPage.php',
    'app/service/ComfyUiClient.php',
    'app/service/VideoJobService.php',
    'app/service/VisionTaskQueue.php',
    'public/static/canvas-workflow.js',
    'public/static/image-tools.js',
    'public/static/free-create-ui-utils.js',
    'view/merchant/dashboard.php',
    '../../infra/systemd/comfyui.service',
    '../../infra/systemd/asset-factory-video-worker.service',
];
foreach ($retiredFiles as $file) $assert(!is_file($root . '/' . $file), "Retired runtime remains: {$file}.");

$worker = $read('app/command/WorkGenerationJobs.php');
foreach (['generateImage(', 'editImage(', "(string) \$job['platform'] === 'free'"] as $contract) {
    $assert(str_contains($worker, $contract), "Image worker misses {$contract}.");
}
foreach (['ComfyUi', 'comfyui', 'createVideo(', "'detail_page'", "'canvas_workflow'"] as $retired) {
    $assert(!str_contains($worker, $retired), "Image worker still owns retired path {$retired}.");
}

$modelService = $read('app/service/CreativeModelService.php');
$assert(str_contains($modelService, "'gateway' => 'sub2api'") && str_contains($modelService, "'channel' => 'direct'"), 'Merchant generation is not a direct Sub2API route.');
$assert(!str_contains($modelService, 'requestedModelId, $merchantId'), 'Merchant route still honors a requested model.');

$header = $read('view/partials/merchant_header.php');
foreach (['商品套图', '自由创作', '我的作品'] as $label) $assert(str_contains($header, $label), "Merchant navigation misses {$label}.");
foreach (['商品识别', '产品报告', '画布编辑', '图片工具', '素材管理', '视频生成'] as $label) $assert(!str_contains($header, $label), "Merchant navigation exposes {$label}.");

$installer = $read('scripts/install-worker-service.sh');
$assert(str_contains($installer, 'asset-factory-worker@') && !str_contains($installer, 'video-worker') && !str_contains($installer, 'comfyui'), 'Worker installer can restore a retired service.');

$merchantCopy = $read('view/home.php')
    . $read('view/auth/login.php')
    . $read('view/auth/register.php')
    . $read('view/merchant/usage.php')
    . $read('view/merchant/feedback.php');
foreach (['识别商品', '关联任务编号或 SKU', '使用 AI 工具', '图片数量和模型'] as $staleCopy) {
    $assert(!str_contains($merchantCopy, $staleCopy), "Merchant copy exposes retired wording: {$staleCopy}.");
}

$legacyQualityCopy = localized_job_error('发布前质量检查暂不可用');
$assert(!str_contains($legacyQualityCopy, '质量检查') && str_contains($legacyQualityCopy, '本次不扣费'), 'Historical quality-gate wording still reaches merchant pages.');

echo "vertical_focus_contracts: ok\n";
