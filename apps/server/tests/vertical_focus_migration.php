<?php

declare(strict_types=1);

use think\App;
use think\facade\Db;

require dirname(__DIR__) . '/vendor/autoload.php';

$root = dirname(__DIR__);
(new App($root))->initialize();
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$tables = array_map(
    static fn (array $row): string => (string) ($row['name'] ?? ''),
    Db::query("SELECT name FROM sqlite_master WHERE type='table'")
);
foreach ([
    'canvas_edits', 'canvas_workspaces', 'image_tool_results', 'asset_batch_labels',
    'video_generation_requests', 'vision_tasks', 'vision_result_cache',
    'workspace_project_preferences',
    'detail_page_projects', 'detail_page_messages', 'creative_projects',
    'generation_quality_appeals', 'generation_quality_appeal_events',
    'workflow_template_versions', 'workflow_release_events', 'media_workflow_templates',
    'ai_business_compatibilities', 'market_research_cache',
] as $retiredTable) {
    $assert(!in_array($retiredTable, $tables, true), "Retired table remains: {$retiredTable}.");
}
foreach (['generation_jobs', 'generation_job_items', 'assets', 'credit_ledger', 'retired_feature_archive'] as $retainedTable) {
    $assert(in_array($retainedTable, $tables, true), "Retained table is missing: {$retainedTable}.");
}

$promptCodes = Db::name('prompt_templates')->where('status', 'active')->order('code')->column('code');
$assert(count($promptCodes) === 9, 'Prompt migration did not leave the exact vertical set.');
$assert((int) Db::name('ai_models')->where('user_selectable', 1)->count() === 0, 'Migration retained merchant-selectable models.');
$assert((int) Db::name('schema_migrations')->where('version', '20260828_001_vertical_focus')->count() === 1, 'Vertical migration was not registered.');

echo "vertical_focus_migration: ok\n";
