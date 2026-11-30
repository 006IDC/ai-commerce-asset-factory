<?php

declare(strict_types=1);

use app\service\commerce\CommerceConnectionRepository;
use app\service\commerce\CommerceEvidenceRepository;
use app\service\commerce\CommerceIdempotency;
use app\service\commerce\CommercePlatformConfiguration;
use app\service\commerce\CommerceSelectionPlanRepository;
use app\service\commerce\CommerceSelectionRunRepository;
use app\service\commerce\CommerceSyncRepository;
use app\service\commerce\CommerceWorkerCoordinator;
use app\support\Web;
use think\App;
use think\facade\Db;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = (new App(dirname(__DIR__)))->initialize();
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$merchantId = (int) Db::name('merchants')->where('slug', 'test-merchant')->value('id');
$userId = (int) Db::name('merchant_users')->where('merchant_id', $merchantId)->value('id');
$now = Web::now();

$connections = $app->make(CommerceConnectionRepository::class);
$connection = $connections->begin($merchantId, 'worker-runtime-connection');
$connection = $connections->activate(
    $merchantId,
    (int) $connection['id'],
    'test-shop-worker',
    '隔离测试店铺',
    ['shop.read'],
    'test-only-access-token',
    'test-only-refresh-token',
    date('Y-m-d H:i:s', time() + 3600),
);

$idempotency = $app->make(CommerceIdempotency::class);
$syncRuns = $app->make(CommerceSyncRepository::class);
$syncKey = $idempotency->syncKey(
    $merchantId,
    (int) $connection['id'],
    (int) $connection['connection_epoch'],
    'category_opportunities',
    ['from' => '2026-08-23 00:00:00', 'to' => '2026-08-30 00:00:00'],
    null,
);
$sync = $syncRuns->queue(
    $merchantId,
    (int) $connection['id'],
    'category_opportunities',
    '2026-08-23 00:00:00',
    '2026-08-30 00:00:00',
    $syncKey,
    $now,
);
$claimedSync = $syncRuns->claimNext($now);
$assert((int) ($claimedSync['id'] ?? 0) === (int) $sync['id'], 'Runtime fixture could not claim its snapshot sync.');

$evidence = $app->make(CommerceEvidenceRepository::class);
$snapshot = $evidence->storeSnapshot(
    $merchantId,
    (int) $connection['id'],
    (int) $sync['id'],
    'category_opportunities',
    'worker-candidate-1',
    $now,
    [
        'selection_candidate' => [
            'source_type' => 'merchant_file',
            'title' => '测试连衣裙机会',
            'category_ref' => '女装-连衣裙',
            'methodology' => '基于已授权导入文件和冻结时间窗计算。',
            'metrics' => ['demand' => 0.82, 'competition_gap' => 0.65, 'store_fit' => 0.9],
            'evidence' => [[
                'field' => 'metrics.demand',
                'source_path' => 'authorized_file.demand',
                'observed_at' => $now,
            ]],
            'features' => [
                'demand' => ['value' => 0.82, 'evidence' => ['snapshot_id' => 1, 'field' => 'demand']],
                'competition_gap' => ['value' => 0.65, 'evidence' => ['snapshot_id' => 1, 'field' => 'competition_gap']],
                'store_fit' => ['value' => 0.9, 'evidence' => ['snapshot_id' => 1, 'field' => 'store_fit']],
            ],
            'gates' => ['category_allowed' => true, 'data_authorized' => true],
        ],
    ],
    [[
        'provider' => 'merchant_authorized_file',
        'method' => 'isolated_contract_fixture',
        'collected_at' => $now,
    ]],
);
$syncRuns->complete((int) $sync['id'], 1, $now);

$plans = $app->make(CommerceSelectionPlanRepository::class);
$plan = $plans->createVersion(
    $merchantId,
    $userId,
    (int) $connection['id'],
    'worker-runtime-plan',
    1,
    '隔离 Worker 选品计划',
    ['女装-连衣裙'],
    ['category_opportunities'],
    [
        'version' => 'worker-runtime-v1',
        'weights' => ['demand' => .45, 'competition_gap' => .25, 'store_fit' => .30],
        'required_gates' => ['category_allowed', 'data_authorized'],
        'minimum_score' => 60,
    ],
    5,
);
$plan = $plans->activate($merchantId, (int) $plan['id']);
$selectionRuns = $app->make(CommerceSelectionRunRepository::class);
$run = $selectionRuns->queue(
    $merchantId,
    (int) $plan['id'],
    [(int) $snapshot['id']],
    ['from' => '2026-08-23 00:00:00', 'to' => '2026-08-30 00:00:00', 'timezone' => 'Asia/Shanghai'],
    $now,
);

$listingCopyMigration = Db::name('schema_migrations')
    ->where('version', '20260830_002_commerce_listing_copy')
    ->find();
$assert(is_array($listingCopyMigration), 'Listing-copy migration fixture is missing.');
Db::name('schema_migrations')
    ->where('version', '20260830_002_commerce_listing_copy')
    ->delete();
$coordinator = $app->make(CommerceWorkerCoordinator::class);
$assert($coordinator->processNext() === null, 'Worker started before all commerce migrations were registered.');
$assert(
    (string) $selectionRuns->run($merchantId, (int) $run['id'])['status'] === 'queued',
    'Incomplete commerce schema changed a queued selection run.'
);
Db::name('schema_migrations')->insert($listingCopyMigration);

$result = $coordinator->processNext();
$assert(($result['kind'] ?? '') === 'selection'
    && ($result['status'] ?? '') === 'review_required', 'Shared Studio worker did not process the queued selection run.');
$processedRun = $selectionRuns->run($merchantId, (int) $run['id']);
$assert((string) $processedRun['status'] === 'review_required'
    && (int) $processedRun['candidate_count'] === 1, 'Selection run did not reach durable merchant review.');
$candidate = Db::name('commerce_selection_candidates')
    ->where('merchant_id', $merchantId)
    ->where('selection_run_id', (int) $run['id'])
    ->find();
$assert($candidate
    && (string) $candidate['status'] === 'needs_supply'
    && (int) $candidate['snapshot_id'] === (int) $snapshot['id'], 'Worker candidate lost evidence or bypassed supply matching.');

$queuedSync = $syncRuns->queue(
    $merchantId,
    (int) $connection['id'],
    'shop_performance',
    '2026-08-23 00:00:00',
    '2026-08-30 00:00:00',
    'worker-runtime-unconfigured-reader',
    $now,
);
$assert($coordinator->processNext() === null, 'Worker claimed a real shop sync without an approved reader adapter.');
$assert((string) $syncRuns->run($merchantId, (int) $queuedSync['id'])['status'] === 'queued', 'Unavailable shop adapter changed the sync state.');

putenv('DOUYIN_APPLICATION_TYPE=tool');
putenv('DOUYIN_APP_KEY=test-only-app');
putenv('DOUYIN_APP_SECRET=test-only-secret');
putenv('DOUYIN_REDIRECT_URI=https://studio.example.test/douyin/callback');
putenv('DOUYIN_AUTHORIZATION_ENTRY_URL=https://op.jinritemai.com/authorized-test-entry');
putenv('DOUYIN_PLATFORM_WRITES_ENABLED=true');
$platform = $app->make(CommercePlatformConfiguration::class)->status();
$assert(!$platform['tool_application_verified'] && !$platform['authorization_ready'], 'Claimed application type was treated as independently verified qualification.');
putenv('DOUYIN_TOOL_APPLICATION_VERIFIED=true');
$platform = $app->make(CommercePlatformConfiguration::class)->status();
$assert(!$platform['preflight_ready']
    && !$platform['publishing_ready']
    && !$platform['listing_adapter_ready'], 'Environment flags enabled platform writes without a verified publisher implementation.');

echo "commerce_worker_runtime: ok\n";
