<?php

declare(strict_types=1);

use app\service\AdminConfigurationAudit;
use app\service\AdminShellService;
use think\App;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = (new App(dirname(__DIR__)))->initialize();
$shell = $app->make(AdminShellService::class);
$audit = $app->make(AdminConfigurationAudit::class);

$navigation = $shell->navigation('/admin/prompts');
$links = [];
foreach ($navigation as $group) {
    foreach ($group['items'] as $item) {
        $links[(string) $item['href']] = $item;
    }
}
foreach ([
    '/admin',
    '/admin/merchants',
    '/admin/commerce',
    '/admin/jobs',
    '/admin/ai-settings',
    '/admin/prompts',
    '/admin/quality-appeals',
    '/admin/plans',
    '/admin/pricing',
    '/admin/system-status',
    '/admin/security',
    '/admin/worker',
    '/admin/configuration-audit',
] as $required) {
    if (!isset($links[$required])) {
        throw new RuntimeException("Unified admin navigation is missing {$required}.");
    }
}
if (empty($links['/admin/prompts']['active'])) {
    throw new RuntimeException('Unified admin navigation did not mark the current prompt page.');
}
foreach ($links as $href => $item) {
    if (str_starts_with($href, '/admin/new-api')
        || in_array($href, ['/admin/ai-capabilities', '/admin/ai-models', '/admin/ai-assignments', '/admin/ai-compatibility'], true)) {
        throw new RuntimeException('Unified admin navigation still exposes a retired engineering AI console.');
    }
}
foreach (['模型与价格', '提示词管理', '质量问题'] as $requiredLabel) {
    $encodedNavigation = json_encode($navigation, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!str_contains((string) $encodedNavigation, $requiredLabel)) {
        throw new RuntimeException("Unified admin navigation is missing {$requiredLabel}.");
    }
}
if (isset($links['/admin/creative-functions'])) {
    throw new RuntimeException('Unified admin navigation still exposes the retired creative-functions entry.');
}
foreach (['上游账号', '渠道密钥', 'API Key'] as $forbiddenLabel) {
    foreach ($navigation as $group) {
        if (str_contains(json_encode($group, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $forbiddenLabel)) {
            throw new RuntimeException("Unified admin navigation exposes forbidden upstream control-plane label {$forbiddenLabel}.");
        }
    }
}

$adminShellCss = (string) file_get_contents(dirname(__DIR__) . '/public/static/admin-shell.css');
$adminShellJs = (string) file_get_contents(dirname(__DIR__) . '/public/static/admin-shell.js');
$adminHeader = (string) file_get_contents(dirname(__DIR__) . '/view/partials/admin_header.php');
$aiSettingsPage = (string) file_get_contents(dirname(__DIR__) . '/view/admin/ai_settings.php');
$modelCatalogService = (string) file_get_contents(dirname(__DIR__) . '/app/service/AiModelCatalogService.php');
$contentSafetyService = (string) file_get_contents(dirname(__DIR__) . '/app/service/ContentSafetyService.php');
$securityPage = (string) file_get_contents(dirname(__DIR__) . '/view/admin/security.php');
$aiModelPage = (string) file_get_contents(dirname(__DIR__) . '/view/admin/ai_model_detail.php');
$promptBusinessPage = (string) file_get_contents(dirname(__DIR__) . '/view/admin/prompt_business.php');
$promptManagerPage = (string) file_get_contents(dirname(__DIR__) . '/view/admin/prompt_manager.php');
$adminDashboardPage = (string) file_get_contents(dirname(__DIR__) . '/view/admin/dashboard.php');
$adminRoutes = (string) file_get_contents(dirname(__DIR__) . '/route/app.php');
foreach (['.admin-sidebar', '.admin-nav-section', '.admin-topnav', '.admin-desktop-navigation', '.admin-mobile-drawer', '.admin-shell-main'] as $requiredCss) {
    if (!str_contains($adminShellCss, $requiredCss)) {
        throw new RuntimeException("Admin shell CSS is missing {$requiredCss}.");
    }
}
foreach (['openMobile', 'closeMobile', "event.key === 'Escape'", 'setTaskReminderOpen', 'closeAccountMenu'] as $requiredJs) {
    if (!str_contains($adminShellJs, $requiredJs)) {
        throw new RuntimeException("Admin shell interaction is missing {$requiredJs}.");
    }
}
foreach (['is-collapsed', 'adminSidebarCollapsed', 'data-admin-sidebar-collapse', 'data-admin-nav-group'] as $retiredSidebarContract) {
    if (str_contains($adminHeader . $adminShellCss . $adminShellJs, $retiredSidebarContract)) {
        throw new RuntimeException("Retired collapsible navigation state remains in the admin shell: {$retiredSidebarContract}.");
    }
}
foreach (['admin-sidebar', 'admin-desktop-navigation', 'admin-nav-section', 'admin-topnav', 'data-admin-mobile-menu', 'data-admin-mobile-drawer', 'admin-sidebar-account'] as $requiredHeader) {
    if (!str_contains($adminHeader, $requiredHeader)) {
        throw new RuntimeException("Admin shell template is missing {$requiredHeader}.");
    }
}
if (!str_contains($adminHeader, 'admin-shell.css?v=20260823-8') || !str_contains($adminHeader, 'admin-shell.js?v=20260823-2')) {
    throw new RuntimeException('Admin shell asset versions were not bumped after the vertical-shell refactor.');
}
if (!str_contains($adminHeader, 'commercial-select.js?v=20260823-1')
    || substr_count($promptBusinessPage, 'data-web-select') < 2) {
    throw new RuntimeException('Prompt management still falls back to inconsistent native select popups.');
}
if (str_contains($adminHeader, 'admin-ai-runtime.js')
    || is_file(dirname(__DIR__) . '/public/static/admin-ai-runtime.js')) {
    throw new RuntimeException('The admin shell still loads the retired AI-console runtime without a DOM consumer.');
}
if (!str_contains($promptBusinessPage, 'class="prompt-template-navigation"')
    || !str_contains($promptBusinessPage, 'class="prompt-template-select"')
    || !str_contains($adminShellCss, '.prompt-template-select')) {
    throw new RuntimeException('Prompt management loses its template navigation when the workspace collapses.');
}
if (!str_contains($adminDashboardPage, 'stats-grid admin-overview-stats panel-gap')
    || !str_contains($adminShellCss, '.admin-overview-stats')
    || !str_contains($adminShellCss, 'grid-template-columns: repeat(2, minmax(0, 1fr));')) {
    throw new RuntimeException('The mobile admin overview still stacks every summary metric in a long single column.');
}
foreach ([
    'data-admin-task-reminder',
    'data-admin-task-reminder-toggle',
    'aria-label="任务提醒"',
    'aria-expanded="false"',
    'aria-controls="admin-task-reminder-panel"',
    '当前没有待处理事项',
    '任务提醒暂时无法读取',
    '查看全部任务',
] as $taskReminderContract) {
    if (!str_contains($adminHeader, $taskReminderContract)) {
        throw new RuntimeException("Admin task reminder template is missing {$taskReminderContract}.");
    }
}
foreach ([
    'setTaskReminderOpen',
    'taskReminderPreviousFocus',
    "setAttribute('aria-expanded', 'true')",
    "setAttribute('aria-expanded', 'false')",
    "document.addEventListener('pointerdown'",
    'taskReminderTitle.focus()',
    'closeAccountMenu(true)',
] as $taskReminderInteraction) {
    if (!str_contains($adminShellJs, $taskReminderInteraction)) {
        throw new RuntimeException("Admin task reminder interaction is missing {$taskReminderInteraction}.");
    }
}
foreach (['ai-function-workspace', 'ai-function-master', 'return_capability', '$selectedCapability === $capability', '用户生成', '平台内部'] as $functionUiContract) {
    if (!str_contains($aiSettingsPage, $functionUiContract)) {
        throw new RuntimeException("Single-capability assignment workspace is missing {$functionUiContract}.");
    }
}
foreach (['needs_attention', 'historical_pass', 'verification_label'] as $verificationContract) {
    if (!str_contains($modelCatalogService . $aiSettingsPage, $verificationContract)) {
        throw new RuntimeException("Model status misses evidence-based state {$verificationContract}.");
    }
}
$failedStatusPosition = strpos($modelCatalogService, "return 'failed';");
$assignedStatusPosition = strpos($modelCatalogService, "return 'assigned';");
if ($failedStatusPosition === false || $assignedStatusPosition === false || $failedStatusPosition > $assignedStatusPosition) {
    throw new RuntimeException('A failed assigned model can still be hidden behind the assigned state.');
}
foreach (["->where('content_type', \$type)", "'serviceState' => \$serviceState", "'modalityDiagnostics' => \$modalityDiagnostics", '最近审核证据'] as $safetyEvidenceContract) {
    if (!str_contains($contentSafetyService . $securityPage, $safetyEvidenceContract)) {
        throw new RuntimeException("Content safety status is not separated by modality: {$safetyEvidenceContract}.");
    }
}
if (str_contains($aiSettingsPage, '<span class="badge completed">正常</span>')) {
    throw new RuntimeException('Historical model evidence is still presented as real-time normal status.');
}
foreach (['section=overview', 'section=validation', 'section=tests', 'data-open-paid-test', 'data-paid-test-dialog', 'data-model-test-drawer', 'data-model-test-template'] as $modelUiContract) {
    if (!str_contains($aiModelPage, $modelUiContract)) {
        throw new RuntimeException("Segmented model detail is missing {$modelUiContract}.");
    }
}
foreach (['完整提示词模板', '模板正文', '保存模板', 'prompt-inline-editor', 'prompt-template-navigation', 'data-prompt-save-state', 'prompt-editor-actions'] as $promptUiContract) {
    if (!str_contains($promptBusinessPage, $promptUiContract)) {
        throw new RuntimeException("Prompt-only management is missing {$promptUiContract}.");
    }
}
if (substr_count($promptBusinessPage, '<textarea class="input prompt-content-input"') !== 1
    || str_contains($adminRoutes, 'prompts/core/:code/:id/edit')
    || is_file(dirname(__DIR__) . '/view/admin/prompt_core_form.php')) {
    throw new RuntimeException('Prompt management still exposes duplicate full-template editors or the retired edit surface.');
}
foreach (['paidTestDialog', 'modelTestDrawer', 'replaceChildren', 'admin-dialog-open'] as $adminInteractionContract) {
    if (!str_contains($adminShellJs . $adminShellCss, $adminInteractionContract)) {
        throw new RuntimeException("Admin visual interaction is missing {$adminInteractionContract}.");
    }
}
foreach (["paidTestDialog.addEventListener('keydown'", "modelTestDrawer.addEventListener('keydown'", "if (event.key !== 'Escape') return;"] as $dialogKeyboardContract) {
    if (!str_contains($adminShellJs, $dialogKeyboardContract)) {
        throw new RuntimeException("Admin dialog keyboard contract is missing {$dialogKeyboardContract}.");
    }
}
$attentionService = (string) file_get_contents(dirname(__DIR__) . '/app/service/AdminJobAttentionService.php');
$adminController = (string) file_get_contents(dirname(__DIR__) . '/app/controller/Admin.php');
$shellService = (string) file_get_contents(dirname(__DIR__) . '/app/service/AdminShellService.php');
if (str_contains($shellService, '/admin/creative-functions')) {
    throw new RuntimeException('Unified admin shell still carries the retired creative-functions route.');
}
foreach (['ATTENTION_STATUSES', 'applyAttention', 'attentionCount'] as $attentionContract) {
    if (!str_contains($attentionService, $attentionContract)) {
        throw new RuntimeException("Shared job attention query misses {$attentionContract}.");
    }
}
if (!str_contains($shellService, "/admin/jobs?attention=1&period=24h")
    || !str_contains($adminController, '$attentionJobs->applyAttention')) {
    throw new RuntimeException('Job attention badge and destination do not share one query service.');
}
if (str_contains($adminRoutes, 'prompts/workflows/templates/:id/')) {
    throw new RuntimeException('Prompt management still registers workflow mutation routes.');
}

$rows = $audit->rows();
if ($rows === []) {
    throw new RuntimeException('Configuration audit returned no settings.');
}
$classes = array_unique(array_column($rows, 'classification'));
foreach (['自动', '向导', '专家'] as $classification) {
    if (!in_array($classification, $classes, true)) {
        throw new RuntimeException("Configuration audit is missing {$classification} settings.");
    }
}
$definitionKeys = array_keys(\app\service\SystemSettings::definitions());
foreach (['zhipu_vision_model', 'ai_routing_gray_merchant_ids'] as $retiredSetting) {
    if (in_array($retiredSetting, $definitionKeys, true)) {
        throw new RuntimeException("Retired setting remains in the runtime contract: {$retiredSetting}.");
    }
}
$configurationView = (string) file_get_contents(dirname(__DIR__) . '/view/admin/configuration_audit.php');
foreach (['配置状态', '展开高级诊断信息', '<details class="asset-technical-meta">', '当前来源', '当前值', '系统初始值'] as $configurationCopy) {
    if (!str_contains($configurationView, $configurationCopy)) {
        throw new RuntimeException("Configuration status view misses {$configurationCopy}.");
    }
}
foreach (['配置读取契约', '<h2>配置审计</h2>'] as $retiredConfigurationCopy) {
    if (str_contains($configurationView, $retiredConfigurationCopy)) {
        throw new RuntimeException("Configuration status view still exposes {$retiredConfigurationCopy}.");
    }
}
foreach ($rows as $row) {
    if (str_contains((string) $row['key'], 'password') || str_contains((string) $row['key'], 'api_key') || str_contains((string) $row['key'], 'secret_key')) {
        if ((string) $row['default'] !== '••••••'
            || !in_array((string) $row['current_value'], ['未配置', '已配置（已隐藏）'], true)) {
            throw new RuntimeException('Configuration audit exposed a secret value.');
        }
    }
}

$results = $shell->search('admin-shell-contract-no-match-' . bin2hex(random_bytes(4)));
if ($results !== []) {
    throw new RuntimeException('Global object search did not scope an impossible query.');
}

echo "Admin shell contract tests completed successfully.\n";
