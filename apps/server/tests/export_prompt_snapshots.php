<?php

declare(strict_types=1);

use app\service\PromptTemplateService;
use app\service\PromptTemplateMigrationService;
use think\App;
use think\facade\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/app/common.php';
require __DIR__ . '/support/prompt_snapshot_samples.php';

$root = dirname(__DIR__);
$app = (new App($root))->initialize();

Db::startTrans();
try {
    $prompts = $app->make(PromptTemplateService::class);
    (new PromptTemplateMigrationService())->synchronizeBuiltIns($prompts);
    foreach ($prompts->builtInDefinitions() as $definition) {
        Db::name('prompt_templates')->where('code', (string) $definition['code'])->update([
            'name' => (string) $definition['name'],
            'scene' => (string) $definition['scene'],
            'platform' => (string) $definition['platform'],
            'asset_type' => (string) $definition['asset_type'],
            'content' => (string) $definition['content'],
            'status' => 'active',
            'is_default' => (int) ($definition['is_default'] ?? 1),
            'is_system' => 1,
            'is_customized' => 0,
        ]);
    }

    $samples = buildPromptSnapshotSamples($app->make(PromptTemplateService::class));
    foreach ($samples as $key => $prompt) {
        if (!mb_check_encoding($prompt, 'UTF-8')) {
            throw new RuntimeException('Prompt snapshot is not valid UTF-8: ' . $key);
        }
    }
    echo json_encode(
        $samples,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    ) . PHP_EOL;
} finally {
    Db::rollBack();
}
