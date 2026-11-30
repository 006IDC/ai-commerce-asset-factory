<?php

declare(strict_types=1);

use app\service\AdminOnboardingService;
use app\service\AiCapability;
use app\service\SystemSettings;
use think\App;
use think\facade\Db;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = (new App(dirname(__DIR__)))->initialize();
$settings = $app->make(SystemSettings::class);
$onboarding = $app->make(AdminOnboardingService::class);
$aliases = [
    'gpt-image-2',
    'deepseek-v4-flash',
    'deepseek-v4-pro',
    'glm-4.6v',
    'gpt-image-seedream-5',
];
$models = [];
foreach (Db::name('ai_models')->whereIn('model_id', $aliases)->order('id', 'asc')->select()->toArray() as $model) {
    $modelId = (int) $model['id'];
    $declaredCapabilities = json_decode((string) ($model['capabilities_json'] ?? '[]'), true);
    $declaredCapabilities = is_array($declaredCapabilities) ? array_map('strval', $declaredCapabilities) : [];
    $relations = [];
    foreach (Db::name('ai_model_capabilities')->where('ai_model_id', $modelId)->select()->toArray() as $relation) {
        if (!in_array((string) $relation['capability_code'], $declaredCapabilities, true)) {
            continue;
        }
        $relations[(string) $relation['capability_code']] = [
            'confirmation' => (string) ($relation['confirmation_status'] ?? ''),
            'test' => (string) ($relation['test_status'] ?? ''),
            'last_test_id' => (int) ($relation['last_test_id'] ?? 0),
        ];
    }
    $recentTests = [];
    foreach (Db::name('ai_capability_tests')->where('ai_model_id', $modelId)->order('id', 'desc')->limit(8)->select()->toArray() as $test) {
        $result = json_decode((string) ($test['result_json'] ?? '{}'), true);
        $recentTests[] = [
            'id' => (int) $test['id'],
            'capability' => (string) $test['capability_code'],
            'status' => (string) $test['status'],
            'message' => mb_strimwidth(trim((string) ($result['message'] ?? '')), 0, 500, ''),
            'request_id_present' => trim((string) ($test['request_id'] ?? '')) !== '',
        ];
    }
    $models[(string) $model['model_id']] = [
        'id' => $modelId,
        'enabled' => (int) $model['enabled'] === 1,
        'selectable' => (int) $model['user_selectable'] === 1,
        'source_visible' => (int) $model['source_visible'] === 1,
        'health' => (string) $model['health_status'],
        'lifecycle' => (string) $model['lifecycle_status'],
        'capabilities' => $relations,
        'recent_tests' => $recentTests,
    ];
}

$routes = [];
foreach (Db::name('ai_capability_routes')->order('id', 'asc')->select()->toArray() as $route) {
    $config = json_decode((string) ($route['route_config_json'] ?? '{}'), true);
    $routes[(string) $route['capability_code']] = [
        'primary' => (int) ($route['primary_model_id'] ?? 0),
        'fallback' => (int) ($route['fallback_model_id'] ?? 0),
        'pool' => array_values(array_map('intval', (array) ($config['pool_model_ids'] ?? []))),
        'default' => (int) ($config['default_model_id'] ?? 0),
        'failure_mode' => (string) ($config['failure_mode'] ?? ''),
        'review_low_confidence' => !empty($config['review_low_confidence']),
    ];
}

$progress = $onboarding->progress(1);
$output = [
    'models' => $models,
    'routes' => $routes,
    'onboarding' => [
        'status' => (string) ($progress['status'] ?? ''),
        'current_step' => (string) ($progress['current_step'] ?? ''),
        'percent' => (int) ($progress['percent'] ?? 0),
    ],
    'settings' => [
        'sub2api_enabled' => $settings->get('sub2api_enabled') === '1',
        'geetest_id_configured' => $settings->get('geetest_captcha_id') !== '',
        'geetest_private_key_configured' => $settings->get('geetest_private_key') !== '',
        'gray_release_enabled' => $settings->get('ai_routing_gray_merchant_ids') !== '[]'
            || $settings->get('sub2api_gray_merchant_ids') !== '[]',
    ],
    'capability_labels' => array_map(
        static fn (string $capability): string => AiCapability::label($capability),
        AiCapability::codes()
    ),
];
echo json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT) . PHP_EOL;
