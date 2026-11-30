<?php

declare(strict_types=1);

$baseUrl = rtrim((string) ($argv[1] ?? 'http://127.0.0.1:8089'), '/');
$root = rtrim((string) ($argv[2] ?? dirname(__DIR__)), DIRECTORY_SEPARATOR);
$cookieJar = sys_get_temp_dir() . '/asset-factory-install-' . getmypid() . '.cookies';

function request(string $method, string $path, array $data = []): array
{
    global $baseUrl, $cookieJar;
    $curl = curl_init($baseUrl . $path);
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEJAR => $cookieJar,
        CURLOPT_COOKIEFILE => $cookieJar,
        CURLOPT_POSTFIELDS => $data === [] ? null : http_build_query($data),
        CURLOPT_TIMEOUT => 20,
    ]);
    $response = curl_exec($curl);
    if ($response === false) {
        throw new RuntimeException(curl_error($curl));
    }
    $headerSize = (int) curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    return [
        'status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
        'headers' => substr($response, 0, $headerSize),
        'body' => substr($response, $headerSize),
    ];
}

function csrf(string $html): string
{
    if (!preg_match('/name="_token" value="([^"]+)"/', $html, $matches)) {
        throw new RuntimeException('CSRF token not found.');
    }
    return html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8');
}

function expectStatus(array $response, int $status, string $label): void
{
    if ($response['status'] !== $status) {
        throw new RuntimeException("{$label}: expected {$status}, got {$response['status']}");
    }
    echo "[ok] {$label}\n";
}

function tableExists(PDO $pdo, string $table): bool
{
    $statement = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name = ?");
    $statement->execute([$table]);
    return (int) $statement->fetchColumn() === 1;
}

try {
    $home = request('GET', '/');
    expectStatus($home, 302, 'fresh package redirects to installer');
    if (!preg_match('/^Location:\s*\/install\s*$/mi', $home['headers'])) {
        throw new RuntimeException('Installer redirect location is incorrect.');
    }

    $page = request('GET', '/install');
    expectStatus($page, 200, 'installer page');
    if (!str_contains($page['body'], '初始化业务系统')) {
        throw new RuntimeException('Installer form did not render.');
    }

    $installed = request('POST', '/install', [
        '_token' => csrf($page['body']),
        'db_driver' => 'sqlite',
        'admin_name' => '安装测试管理员',
        'admin_email' => 'installer@example.test',
        'admin_password' => 'InstallerTest!2026',
        'admin_password_confirmation' => 'InstallerTest!2026',
    ]);
    expectStatus($installed, 302, 'installer submission');
    if (!preg_match('/^Location:\s*\/admin\/login\s*$/mi', $installed['headers'])) {
        throw new RuntimeException('Installer completion redirect is incorrect.');
    }

    foreach (['.env', 'runtime/install.lock', 'database/asset_factory.sqlite'] as $file) {
        if (!is_file($root . DIRECTORY_SEPARATOR . $file)) {
            throw new RuntimeException("Installer did not create {$file}.");
        }
    }
    $installedEnvironment = (string) file_get_contents($root . '/.env');
    foreach ([
        'COMMERCE_LISTING_COPY_MODEL' => '/^COMMERCE_LISTING_COPY_MODEL\s*=\s*$/m',
        'DOUYIN_APPLICATION_TYPE' => '/^DOUYIN_APPLICATION_TYPE\s*=\s*$/m',
        'DOUYIN_TOOL_APPLICATION_VERIFIED' => '/^DOUYIN_TOOL_APPLICATION_VERIFIED\s*=\s*false\s*$/m',
        'DOUYIN_APP_KEY' => '/^DOUYIN_APP_KEY\s*=\s*$/m',
        'DOUYIN_APP_SECRET' => '/^DOUYIN_APP_SECRET\s*=\s*$/m',
        'DOUYIN_REDIRECT_URI' => '/^DOUYIN_REDIRECT_URI\s*=\s*$/m',
        'DOUYIN_AUTHORIZATION_ENTRY_URL' => '/^DOUYIN_AUTHORIZATION_ENTRY_URL\s*=\s*$/m',
        'DOUYIN_PLATFORM_WRITES_ENABLED' => '/^DOUYIN_PLATFORM_WRITES_ENABLED\s*=\s*false\s*$/m',
    ] as $key => $pattern) {
        if (preg_match($pattern, $installedEnvironment) !== 1) {
            throw new RuntimeException("Installer did not create the fail-closed {$key} setting.");
        }
    }
    echo "[ok] future commerce settings are present and fail closed\n";
    $pdo = new PDO('sqlite:' . $root . '/database/asset_factory.sqlite');
    if ((int) $pdo->query('SELECT COUNT(*) FROM admin_users')->fetchColumn() !== 1) {
        throw new RuntimeException('Initial administrator was not created.');
    }
    echo "[ok] installer files and administrator created\n";

    foreach ([
        'merchant_users', 'generation_jobs', 'generation_job_items', 'assets', 'credit_ledger',
        'content_moderation_checks', 'content_violations', 'subscription_plans',
        'merchant_subscriptions', 'prompt_templates', 'product_feedback', 'ai_models',
        'ai_capability_routes', 'ai_model_prices', 'ai_model_calls', 'ai_model_sync_batches',
        'ai_model_capabilities', 'ai_capability_tests', 'generation_execution_attempts',
        'admin_navigation_preferences', 'admin_onboarding_progress', 'schema_migrations',
        'retired_feature_archive',
        'commerce_shop_connections', 'commerce_authorization_sessions', 'commerce_sync_runs', 'commerce_data_snapshots',
        'commerce_selection_plans', 'commerce_selection_runs', 'commerce_selection_candidates',
        'commerce_supply_items', 'commerce_product_dossiers',
        'commerce_listing_publications', 'commerce_publication_events',
    ] as $table) {
        if (!tableExists($pdo, $table)) {
            throw new RuntimeException("Fresh installer is missing retained table {$table}.");
        }
    }

    foreach ([
        'vision_tasks', 'vision_result_cache', 'detail_page_projects', 'image_tool_results',
        'asset_batch_labels',
        'media_workflow_templates', 'video_generation_requests', 'workspace_project_preferences',
        'creative_projects', 'creative_project_revisions', 'creative_project_assets',
        'creative_project_runs', 'creative_products', 'workflow_template_versions',
        'workflow_release_events', 'generation_quality_appeals',
        'generation_quality_appeal_events', 'ai_business_compatibilities',
    ] as $retiredTable) {
        if (tableExists($pdo, $retiredTable)) {
            throw new RuntimeException("Fresh installer retained vertical-scope table {$retiredTable}.");
        }
    }
    echo "[ok] fresh schema contains only retained product domains\n";

    $promptCodes = $pdo->query('SELECT code FROM prompt_templates ORDER BY code')->fetchAll(PDO::FETCH_COLUMN);
    $expectedPromptCodes = [
        'builtin.image.detail', 'builtin.image.feature', 'builtin.image.lifestyle',
        'builtin.image.main', 'builtin.image.scene', 'builtin.image.secondary',
        'builtin.system.content_safety', 'builtin.system.free_runtime', 'builtin.system.listing_copy',
    ];
    if ($promptCodes !== $expectedPromptCodes) {
        throw new RuntimeException('Browser installer did not seed the nine vertical prompt templates.');
    }
    if ((int) $pdo->query("SELECT COUNT(*) FROM ai_capability_routes WHERE routing_strategy <> 'primary_only' OR fallback_model_id IS NOT NULL")->fetchColumn() !== 0) {
        throw new RuntimeException('Fresh installer retained non-primary model routes.');
    }
    if ((int) $pdo->query('SELECT COUNT(*) FROM ai_models WHERE user_selectable <> 0')->fetchColumn() !== 0) {
        throw new RuntimeException('Fresh installer exposed model selection to merchants.');
    }
    echo "[ok] vertical prompt and model-routing defaults installed\n";

    $landingPage = request('GET', '/');
    expectStatus($landingPage, 200, 'public landing page after installation');
    foreach (['AI 商品套图', '从已确认商品资料，直接得到一组电商图片', '进入自由创作'] as $copy) {
        if (!str_contains($landingPage['body'], $copy)) {
            throw new RuntimeException("Landing page is missing {$copy}.");
        }
    }
    echo "[ok] vertical landing page available after installation\n";

    $releasePage = request('GET', '/releases');
    expectStatus($releasePage, 200, 'public release history after installation');
    $installedVersion = trim((string) file_get_contents($root . '/VERSION'));
    if (preg_match('/^(\d+\.\d+\.\d+)/', $installedVersion, $versionMatch) !== 1) {
        throw new RuntimeException('Installed version is not a valid public semantic version.');
    }
    $publicVersion = $versionMatch[1];
    if (!str_contains($releasePage['body'], '产品更新') || !str_contains($releasePage['body'], $publicVersion)) {
        throw new RuntimeException('Public release history did not render the installed version.');
    }

    expectStatus(request('GET', '/install'), 403, 'installer locked after completion');
    $adminLogin = request('GET', '/admin/login');
    expectStatus($adminLogin, 200, 'admin login available');
    $adminLoginResult = request('POST', '/admin/login', [
        '_token' => csrf($adminLogin['body']),
        'email' => 'installer@example.test',
        'password' => 'InstallerTest!2026',
    ]);
    expectStatus($adminLoginResult, 302, 'installed administrator login');
    if (!preg_match('/^Location:\s*\/admin\s*$/mi', $adminLoginResult['headers'])) {
        throw new RuntimeException('Fresh administrator was not sent to the dashboard.');
    }

    foreach ([
        '/admin' => 'admin dashboard',
        '/admin/worker' => 'image worker status',
        '/admin/storage' => 'asset storage settings',
        '/admin/security' => 'content security settings',
        '/admin/pricing' => 'merchant pricing settings',
        '/admin/ai-settings' => 'minimal model settings',
        '/admin/system-status' => 'system status',
    ] as $path => $label) {
        expectStatus(request('GET', $path), 200, $label);
    }

    $promptEntry = request('GET', '/admin/prompts');
    expectStatus($promptEntry, 200, 'complete prompt template page');
    $promptPage = $promptEntry;
    foreach (['商品套图', '自由创作', '上架文案', '完整提示词模板'] as $copy) {
        if (!str_contains($promptPage['body'], $copy)) {
            throw new RuntimeException("Prompt management is missing {$copy}.");
        }
    }
    foreach (['商品识别', '产品报告', '商品详情页', '画布编辑', '视频生成'] as $retiredCopy) {
        if (str_contains($promptPage['body'], $retiredCopy)) {
            throw new RuntimeException("Prompt management exposes retired business {$retiredCopy}.");
        }
    }

    foreach (['/workspace/canvas', '/workspace/tools', '/workspace/skus'] as $retiredPath) {
        $retiredResponse = request('GET', $retiredPath);
        if (!in_array($retiredResponse['status'], [302, 404], true)) {
            throw new RuntimeException("Retired merchant route {$retiredPath} unexpectedly returned {$retiredResponse['status']}.");
        }
        echo "[ok] retired merchant route {$retiredPath}\n";
    }
    foreach ([
        '/admin/quality-appeals', '/admin/creative-functions', '/admin/new-api',
        '/admin/api/ai-gateway/bootstrap', '/index/index',
    ] as $retiredPath) {
        expectStatus(request('GET', $retiredPath), 404, "retired route {$retiredPath}");
    }

    foreach ([1, 2] as $upgradeRound) {
        $upgradeOutput = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/think') . ' app:upgrade 2>&1', $upgradeOutput, $upgradeExitCode);
        if ($upgradeExitCode !== 0) {
            throw new RuntimeException("Installed package upgrade round {$upgradeRound} failed:\n" . implode("\n", $upgradeOutput));
        }
    }
    echo "[ok] post-install upgrade remains idempotent\n";
    echo "Install smoke test completed successfully.\n";
} finally {
    @unlink($cookieJar);
}
