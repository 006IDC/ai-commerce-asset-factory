<?php

declare(strict_types=1);

use app\service\ContentSafetyService;
use think\App;
use think\facade\Db;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$app = (new App($root))->initialize();
$now = date('Y-m-d H:i:s');
foreach (['content_safety_enabled' => '1', 'content_safety_external_enabled' => '1'] as $key => $value) {
    $existing = Db::name('system_settings')->where('setting_key', $key)->find();
    if ($existing) {
        Db::name('system_settings')->where('setting_key', $key)->update([
            'setting_value' => $value,
            'is_secret' => 0,
            'updated_at' => $now,
        ]);
    } else {
        Db::name('system_settings')->insert([
            'setting_key' => $key,
            'setting_value' => $value,
            'is_secret' => 0,
            'updated_by' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}

$record = static function (string $type, string $status, string $reason, string $suffix) use ($now): void {
    Db::name('content_moderation_checks')->insert([
        'merchant_id' => null,
        'user_id' => null,
        'content_type' => $type,
        'content_hash' => hash('sha256', $type . $status . $suffix),
        'source' => 'diagnostic-regression',
        'status' => $status,
        'categories' => '[]',
        'reason' => $reason,
        'model' => $type === 'image' ? 'vision-fixture' : 'text-fixture',
        'request_id' => null,
        'cache_hit_count' => 0,
        'last_cache_hit_at' => null,
        'created_at' => $now,
    ]);
};

$record('image', 'error', 'image upstream unavailable', '1');
$record('text', 'safe', '', '1');
$service = $app->make(ContentSafetyService::class);
$configuration = $service->configuration();
if (($configuration['serviceState'] ?? '') !== 'degraded'
    || ($configuration['modalityDiagnostics']['text']['state'] ?? '') !== 'ready'
    || ($configuration['modalityDiagnostics']['image']['state'] ?? '') !== 'degraded'
    || !str_contains((string) ($configuration['lastServiceError'] ?? ''), '图片：image upstream unavailable')) {
    throw new RuntimeException('A newer text success still hides the latest image moderation failure.');
}

$record('image', 'safe', '', '2');
$configuration = $service->configuration();
if (($configuration['serviceState'] ?? '') !== 'ready') {
    throw new RuntimeException('Separate successful text and image evidence did not produce a ready diagnostic.');
}

Db::name('content_moderation_checks')->where('content_type', 'image')->delete();
$configuration = $service->configuration();
if (($configuration['serviceState'] ?? '') !== 'unchecked'
    || ($configuration['modalityDiagnostics']['image']['state'] ?? '') !== 'unchecked') {
    throw new RuntimeException('Missing image evidence is still presented as a ready safety service.');
}

echo "Content-safety modality diagnostic regression completed successfully.\n";
