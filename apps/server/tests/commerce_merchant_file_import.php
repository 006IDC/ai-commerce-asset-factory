<?php

declare(strict_types=1);

use app\service\commerce\CommerceAuditSanitizer;
use app\service\commerce\CommerceConnectionRepository;
use app\service\commerce\CommerceEvidenceRepository;
use app\service\commerce\CommerceMerchantFileImporter;
use app\service\commerce\CommerceSelectionPlanRepository;
use app\service\commerce\CommerceSelectionProcessor;
use app\service\commerce\CommerceSelectionRunRepository;
use app\service\commerce\CommerceSelectionScorer;
use app\service\commerce\CommerceSnapshotSelectionProvider;
use app\service\commerce\CommerceSyncRepository;
use app\service\commerce\CommerceWorkspaceReadModel;
use think\App;
use think\facade\Db;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = new App(dirname(__DIR__));
$app->initialize();

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$assertThrows = static function (callable $callback, string $message): void {
    try {
        $callback();
    } catch (Throwable) {
        return;
    }
    throw new RuntimeException($message);
};

$merchantId = (int) Db::name('merchants')->where('slug', 'test-merchant')->value('id');
$userId = (int) Db::name('merchant_users')->where('merchant_id', $merchantId)->where('status', 'active')->value('id');
$assert($merchantId > 0 && $userId > 0, 'Merchant file test fixture is incomplete.');

$importer = $app->make(CommerceMerchantFileImporter::class);
$csv = "\xEF\xBB\xBF记录编号,商品名称,类目标识,类目可经营,市场需求评分,竞争空间评分,店铺匹配度评分,统计开始,统计结束,采集时间\r\n"
    . "dress-001,轻盈通勤连衣裙,女装-连衣裙,是,82,68,76,2026-08-20 00:00:00,2026-08-27 23:59:59,2026-08-28 09:00:00\r\n"
    . "dress-002,简约吊带连衣裙,女装-连衣裙,否,74,81,70,2026-08-20 00:00:00,2026-08-27 23:59:59,2026-08-28 09:05:00\r\n";
$result = $importer->import(
    $merchantId,
    $userId,
    $csv,
    '../../merchant-selection.csv',
    '商家授权的类目机会整理数据',
    '三项评分来自同一统计窗口，并按 0–100 归一化。',
    true
);
$connectionId = (int) $result['connection']['id'];
$runId = (int) $result['run']['id'];
$assert(!$result['replayed'] && $result['record_count'] === 2, 'Authorized CSV did not create exactly two immutable records.');
$connection = Db::name('commerce_shop_connections')->where('id', $connectionId)->find();
$assert($connection
    && (string) $connection['platform'] === 'merchant_file'
    && (string) $connection['status'] === 'active'
    && trim((string) ($connection['access_token_ciphertext'] ?? '')) === ''
    && trim((string) ($connection['refresh_token_ciphertext'] ?? '')) === '', 'Merchant file source was confused with a token-bearing shop authorization.');
$workspace = $app->make(CommerceWorkspaceReadModel::class);
$dashboard = $workspace->dashboard($merchantId);
$realShops = (int) Db::name('commerce_shop_connections')->where('merchant_id', $merchantId)->where('platform', 'douyin')->where('status', 'active')->count();
$assert((int) $dashboard['counts']['active_connections'] === $realShops
    && (int) $dashboard['counts']['registered_sources'] >= 1
    && ($realShops > 0 || $dashboard['active_connection'] === null),
    'Imported merchant file was counted as an authorized Douyin shop.');
$assert((int) $workspace->adminCounts()['active_connections'] === (int) Db::name('commerce_shop_connections')->where('platform', 'douyin')->where('status', 'active')->count(),
    'Administrator shop count includes merchant file sources.');
$assert((int) Db::name('commerce_data_snapshots')->where('sync_run_id', $runId)->count() === 2, 'Merchant file snapshots were not persisted atomically.');
$checkpoint = (string) Db::name('commerce_sync_runs')->where('id', $runId)->value('checkpoint_json');
$assert(str_contains($checkpoint, 'studio-selection-csv-v1')
    && str_contains($checkpoint, 'merchant-selection.csv')
    && !str_contains($checkpoint, '轻盈通勤连衣裙'), 'Import checkpoint lost metadata or persisted raw CSV rows.');

$replay = $importer->import(
    $merchantId,
    $userId,
    $csv,
    'merchant-selection.csv',
    '商家授权的类目机会整理数据',
    '三项评分来自同一统计窗口，并按 0–100 归一化。',
    true
);
$assert($replay['replayed']
    && (int) $replay['run']['id'] === $runId
    && (int) Db::name('commerce_data_snapshots')->where('connection_id', $connectionId)->count() === 2,
    'Identical merchant file replay created duplicate evidence.');

$syncs = $app->make(CommerceSyncRepository::class);
$assertThrows(
    static fn () => $syncs->queue($merchantId, $connectionId, 'shop_performance', null, null, 'must-not-queue'),
    'Merchant file source was accepted as an official shop API sync connection.'
);
$connections = $app->make(CommerceConnectionRepository::class);
$assertThrows(
    static fn () => $connections->accessToken($merchantId, $connectionId),
    'Merchant file source exposed a shop access-token path.'
);
$assertThrows(
    static fn () => $importer->import(
        $merchantId,
        $userId,
        $csv,
        'unconfirmed.csv',
        '未确认来源',
        '未确认方法',
        false
    ),
    'Unconfirmed merchant data was accepted.'
);
$invalidCsv = str_replace(',是,82,68,76,', ',是,101,68,76,', $csv);
$runCountBeforeInvalid = (int) Db::name('commerce_sync_runs')->where('connection_id', $connectionId)->count();
$assertThrows(
    static fn () => $importer->import(
        $merchantId,
        $userId,
        $invalidCsv,
        'invalid.csv',
        '商家授权的类目机会整理数据',
        '三项评分来自同一统计窗口，并按 0–100 归一化。',
        true
    ),
    'Out-of-range merchant score was accepted.'
);
$assert((int) Db::name('commerce_sync_runs')->where('connection_id', $connectionId)->count() === $runCountBeforeInvalid,
    'Rejected merchant file left a partial sync run.');

$plans = $app->make(CommerceSelectionPlanRepository::class);
$plan = $plans->createVersion(
    $merchantId,
    $userId,
    $connectionId,
    'merchant-file-plan',
    1,
    '授权文件选品验证',
    ['女装-连衣裙'],
    ['category_opportunities'],
    [
        'version' => 'merchant-file-plan-v1',
        'weights' => ['demand' => 0.45, 'competition_gap' => 0.25, 'store_fit' => 0.30],
        'required_gates' => ['category_allowed', 'data_authorized'],
        'minimum_score' => 60,
    ],
    10
);
$plan = $plans->activate($merchantId, (int) $plan['id']);
$snapshotIds = array_map('intval', Db::name('commerce_data_snapshots')->where('sync_run_id', $runId)->order('id')->column('id'));
$selectionRuns = $app->make(CommerceSelectionRunRepository::class);
$selectionRun = $selectionRuns->queue($merchantId, (int) $plan['id'], $snapshotIds, [
    'from' => '2026-08-20 00:00:00',
    'to' => '2026-08-27 23:59:59',
    'timezone' => 'Asia/Shanghai',
]);
$claimed = $selectionRuns->claimNext(date('Y-m-d H:i:s'));
$assert($claimed && (int) $claimed['id'] === (int) $selectionRun['id'], 'Merchant file selection run was not claimable.');
$processor = new CommerceSelectionProcessor(
    $selectionRuns,
    $plans,
    $app->make(CommerceEvidenceRepository::class),
    $app->make(CommerceSelectionScorer::class),
    $app->make(CommerceSnapshotSelectionProvider::class),
    $app->make(CommerceAuditSanitizer::class),
);
$processed = $processor->process($claimed, 5);
$assert($processed['status'] === 'review_required'
    && $processed['candidate_count'] === 2
    && (int) Db::name('commerce_selection_candidates')->where('selection_run_id', (int) $selectionRun['id'])->count() === 2,
    'Merchant file evidence did not reach the existing review-required selection path.');
$candidate = Db::name('commerce_selection_candidates')->where('selection_run_id', (int) $selectionRun['id'])->find();
$assert($candidate
    && (string) $candidate['source_type'] === 'merchant_file'
    && (string) $candidate['status'] === 'needs_supply', 'Imported selection bypassed source labeling or legal-supply review.');
$assert((int) Db::name('commerce_selection_candidates')->where('selection_run_id', (int) $selectionRun['id'])->where('status', 'rejected')->count() === 1,
    'A merchant row without category permission passed the selection hard gate.');

echo "commerce_merchant_file_import: ok\n";
