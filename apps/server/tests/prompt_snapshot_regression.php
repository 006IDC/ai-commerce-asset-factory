<?php

declare(strict_types=1);

use app\service\PromptTemplateMigrationService;
use app\service\PromptTemplateService;
use think\App;
use think\facade\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/app/common.php';
require __DIR__ . '/support/prompt_snapshot_samples.php';

function assertPromptSnapshot(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$root = dirname(__DIR__);
$app = (new App($root))->initialize();
$expected = json_decode(
    (string) file_get_contents(__DIR__ . '/fixtures/prompt_snapshots.json'),
    true,
    512,
    JSON_THROW_ON_ERROR
);

Db::startTrans();
try {
    $prompts = $app->make(PromptTemplateService::class);
    (new PromptTemplateMigrationService())->synchronizeBuiltIns($prompts);
    foreach ($prompts->builtInDefinitions() as $definition) {
        Db::name('prompt_templates')->where('code', (string) $definition['code'])->update([
            'content' => (string) $definition['content'],
            'status' => 'active',
            'is_default' => (int) ($definition['is_default'] ?? 1),
            'is_system' => 1,
            'is_customized' => 0,
        ]);
    }
    $actual = buildPromptSnapshotSamples($app->make(PromptTemplateService::class));
    $expected = array_intersect_key($expected, $actual);
    assertPromptSnapshot(
        count($actual) === 5 && count($expected) === count($actual),
        'Prompt snapshots must cover the five current product-suite and free-creation samples.'
    );
    assertPromptSnapshot($actual === $expected, 'Complete prompt snapshots changed. Run the exporter and review the full diff intentionally.');
    foreach ($actual as $name => $prompt) {
        assertPromptSnapshot(preg_match('/\{[a-z][a-z0-9_]*\}/i', $prompt) !== 1, "Unresolved placeholder remains in {$name}.");
        foreach (['营销角色合同', '文案合同', '证据密度合同', '套图风格锁', 'AI 视觉质量门', '自动质量重生'] as $retired) {
            assertPromptSnapshot(!str_contains($prompt, $retired), "Retired generation constraint returned in {$name}: {$retired}");
        }
    }
    assertPromptSnapshot(
        str_contains($actual['product_main_en_landscape_no_reference'], '1920×1080')
            && str_contains($actual['product_main_en_landscape_no_reference'], '画幅：16:9'),
        'Landscape prompt snapshot did not use the requested dimensions.'
    );
    assertPromptSnapshot(
        str_contains($actual['listing_feature_zh_tw_portrait_multi_reference'], '繁体字形')
            && str_contains($actual['free_zh_tw_portrait_multi_reference'], '禁止混入任何简体字'),
        'Traditional Chinese prompt snapshots lost the explicit script requirement.'
    );
} finally {
    Db::rollBack();
}

echo "Complete prompt snapshot regression completed successfully.\n";
