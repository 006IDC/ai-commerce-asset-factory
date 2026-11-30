<?php

declare(strict_types=1);

use app\support\Web;
use app\service\commerce\CommerceConnectionRepository;
use app\service\commerce\CommerceDossierRepository;
use app\service\commerce\CommerceListingCopyService;
use app\service\commerce\CommerceEvidenceRepository;
use app\service\commerce\CommerceIdempotency;
use app\service\commerce\CommercePublicationRepository;
use app\service\commerce\CommerceSelectionPlanRepository;
use app\service\commerce\CommerceSelectionRunRepository;
use app\service\commerce\CommerceSupplyRepository;
use app\service\commerce\CommerceSyncRepository;
use think\facade\Db;

require __DIR__ . '/prepare_isolated_database.php';

$merchantId = (int) Db::name('merchants')->where('slug', 'test-merchant')->value('id');
$userId = (int) Db::name('merchant_users')->where('merchant_id', $merchantId)->value('id');
if ($merchantId <= 0 || $userId <= 0) {
    throw new RuntimeException('UI acceptance fixture requires the isolated merchant and user.');
}

$now = Web::now();
$previewPaths = [
    '/storage/visual-audit/main.jpg',
    '/storage/visual-audit/lifestyle.jpg',
    '/storage/visual-audit/main.jpg',
    '/storage/visual-audit/lifestyle.jpg',
    '/storage/visual-audit/main.jpg',
    '/storage/visual-audit/lifestyle.jpg',
];

$briefId = (int) Db::name('skus')->insertGetId([
    'merchant_id' => $merchantId,
    'sku_code' => 'UI-FIXTURE-DRESS-001',
    'name' => '轻盈通勤吊带连衣裙',
    'category' => '女装-连衣裙',
    'selling_points' => json_encode(['吊带设计', '轻盈裙摆'], JSON_UNESCAPED_UNICODE),
    'product_description' => '浅黄色吊带连衣裙，裙身和下摆完整可见；具体材质、尺码与库存以已确认资料为准。',
    'preferred_image_ratio' => '1:1',
    'source_image_path' => $previewPaths[0],
    'source_image_backup_path' => '',
    'reference_images_json' => json_encode(array_map(
        static fn (string $url): array => ['url' => $url, 'backup_url' => ''],
        array_slice($previewPaths, 1, 5)
    ), JSON_UNESCAPED_SLASHES),
    'status' => 'active',
    'created_at' => $now,
    'updated_at' => $now,
]);

Db::name('skus')->insert([
    'merchant_id' => $merchantId,
    'sku_code' => 'UI-FIXTURE-DRESS-002',
    'name' => '轻盈通勤吊带连衣裙',
    'category' => '女装-连衣裙',
    'selling_points' => '[]',
    'product_description' => '浅黄色吊带连衣裙，商品主体和裙摆完整可见；不补写未确认材质、尺码或功效。',
    'preferred_image_ratio' => '4:5',
    'source_image_path' => $previewPaths[2],
    'source_image_backup_path' => '',
    'reference_images_json' => '[]',
    'status' => 'active',
    'created_at' => $now,
    'updated_at' => $now,
]);

$createJob = static function (array $overrides) use ($merchantId, $userId, $briefId, $now): int {
    static $sequence = 0;
    $sequence++;
    return (int) Db::name('generation_jobs')->insertGetId(array_merge([
        'merchant_id' => $merchantId,
        'sku_id' => $briefId,
        'job_no' => sprintf('UI-%02d-%s', $sequence, strtoupper(bin2hex(random_bytes(3)))),
        'client_submission_id' => sprintf('ui_fixture_%02d_%s', $sequence, bin2hex(random_bytes(8))),
        'submission_payload_hash' => hash('sha256', 'ui-' . $sequence),
        'output_kind' => 'image',
        'platform' => 'douyin',
        'language' => 'zh-CN',
        'asset_types' => json_encode(['main', 'secondary']),
        'task_context_json' => json_encode(['mode' => 'product_suite']),
        'submitted_by_user_id' => $userId,
        'submitted_ip' => '127.0.0.1',
        'safety_status' => 'passed',
        'safety_attempts' => 1,
        'status' => 'completed',
        'estimated_credits' => 20,
        'actual_credits' => 20,
        'progress_current' => 2,
        'progress_total' => 2,
        'progress_stage' => 'completed',
        'progress_message' => '生成完成',
        'created_at' => $now,
        'updated_at' => $now,
    ], $overrides));
};

$completedJobId = $createJob([]);
foreach (array_slice($previewPaths, 0, 2) as $index => $url) {
    Db::name('assets')->insert([
        'merchant_id' => $merchantId,
        'sku_id' => $briefId,
        'job_id' => $completedJobId,
        'asset_type' => $index === 0 ? 'main' : 'secondary',
        'media_type' => 'image',
        'mime_type' => 'image/png',
        'width' => 1024,
        'height' => 1024,
        'file_url' => $url,
        'status' => 'active',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
}

$createJob([
    'status' => 'running',
    'actual_credits' => 0,
    'progress_current' => 1,
    'progress_total' => 4,
    'progress_stage' => 'generating',
    'progress_message' => '正在生成第 2 张图片',
    'asset_types' => json_encode(['main', 'secondary', 'scene', 'feature']),
]);

$createFreeJob = static function (array $jobOverrides, array $freeOverrides = []) use ($createJob, $now): int {
    $jobId = $createJob(array_merge([
        'sku_id' => null,
        'platform' => 'free',
        'actual_credits' => 0,
        'progress_current' => 0,
        'progress_total' => 1,
        'asset_types' => json_encode(['free']),
        'task_context_json' => json_encode(['mode' => 'free']),
    ], $jobOverrides));
    Db::name('free_generation_jobs')->insert(array_merge([
        'job_id' => $jobId,
        'prompt' => '冷白背景上的浅黄色吊带连衣裙，柔和侧光，裙身完整，不显示价格。',
        'reference_images_json' => '[]',
        'reference_count' => 0,
        'reference_fingerprints_json' => '[]',
        'output_preset' => 'square_1_1',
        'output_width' => 1024,
        'output_height' => 1024,
        'created_at' => $now,
        'updated_at' => $now,
    ], $freeOverrides));

    return $jobId;
};

$completedFreeJobId = $createFreeJob([
    'status' => 'completed',
    'actual_credits' => 20,
    'progress_current' => 2,
    'progress_total' => 2,
    'progress_stage' => 'completed',
    'progress_message' => '生成完成',
], [
    'prompt' => '先做一组冷白电商主图：浅黄色吊带连衣裙居中，保留完整裙身，柔和侧光。',
    'reference_images_json' => json_encode([
        ['url' => $previewPaths[2], 'backup_url' => ''],
    ], JSON_UNESCAPED_SLASHES),
    'reference_count' => 1,
]);
foreach (array_slice($previewPaths, 2, 2) as $index => $url) {
    Db::name('assets')->insert([
        'merchant_id' => $merchantId,
        'sku_id' => null,
        'job_id' => $completedFreeJobId,
        'asset_type' => 'free',
        'media_type' => 'image',
        'mime_type' => 'image/png',
        'width' => 1200,
        'height' => 900,
        'file_url' => $url,
        'status' => 'active',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
}

$createFreeJob([
    'status' => 'running',
    'progress_current' => 1,
    'progress_total' => 2,
    'progress_stage' => 'generating',
    'progress_message' => '正在根据上一轮继续生成',
], [
    'prompt' => '把背景改成带有清晨光感的浅米色空间，商品位置和裙身细节保持不变。',
]);

$freeJobId = $createFreeJob([
    'status' => 'failed',
    'progress_stage' => 'failed',
    'progress_message' => '生成未完成',
    'error_message' => '图片生成服务暂时不可用，请稍后重试。',
], [
    'prompt' => '再做一张更适合手机端投放的竖图，留出顶部标题安全区。',
    'output_preset' => 'portrait_4_5',
    'output_width' => 1024,
    'output_height' => 1280,
]);

$connectionRepository = $app->make(CommerceConnectionRepository::class);
$connection = $connectionRepository->begin($merchantId, 'ui-commerce-connection');
$connection = $connectionRepository->activate(
    $merchantId,
    (int) $connection['id'],
    'ui-shop-006',
    '轻生活测试店',
    ['shop.read', 'product.read'],
    'ui-test-access-token',
    'ui-test-refresh-token',
    date('Y-m-d H:i:s', time() + 30 * 86400)
);

$refreshFixture = $connectionRepository->begin($merchantId, 'ui-commerce-refresh-required');
$refreshFixture = $connectionRepository->activate(
    $merchantId,
    (int) $refreshFixture['id'],
    'ui-shop-refresh',
    '待刷新授权测试店',
    ['shop.read', 'product.read'],
    'ui-refresh-access-token',
    'ui-refresh-refresh-token',
    '2099-09-30 23:59:59'
);
$connectionRepository->markAuthorizationIssue(
    $merchantId,
    (int) $refreshFixture['id'],
    'refresh_required',
    'token_refresh_required',
    '店铺授权即将到期，请刷新授权。'
);

$expiredFixture = $connectionRepository->begin($merchantId, 'ui-commerce-expired');
$expiredFixture = $connectionRepository->activate(
    $merchantId,
    (int) $expiredFixture['id'],
    'ui-shop-expired',
    '授权过期测试店',
    ['shop.read', 'product.read'],
    'ui-expired-access-token',
    'ui-expired-refresh-token',
    '2099-09-30 23:59:59'
);
$connectionRepository->markAuthorizationIssue(
    $merchantId,
    (int) $expiredFixture['id'],
    'expired',
    'authorization_expired',
    '店铺授权已失效，请重新连接店铺。'
);

$permissionFixture = $connectionRepository->begin($merchantId, 'ui-commerce-permission-changed');
$permissionFixture = $connectionRepository->activate(
    $merchantId,
    (int) $permissionFixture['id'],
    'ui-shop-permission',
    '权限变化测试店',
    ['shop.read', 'product.read'],
    'ui-permission-access-token',
    'ui-permission-refresh-token',
    '2099-09-30 23:59:59'
);
$connectionRepository->markAuthorizationIssue(
    $merchantId,
    (int) $permissionFixture['id'],
    'permission_changed',
    'permission_denied',
    '当前店铺权限已变化，请重新完成官方授权。'
);

$idempotency = $app->make(CommerceIdempotency::class);
$syncRepository = $app->make(CommerceSyncRepository::class);
$evidenceRepository = $app->make(CommerceEvidenceRepository::class);
$snapshotIds = [];
foreach ([
    ['category_opportunities', 'ui-category-opportunity', ['rank' => 3, 'demand_index' => 86]],
    ['shop_performance', 'ui-shop-performance', ['store_fit' => 78, 'return_rate' => 0.03]],
] as [$dataset, $recordId, $record]) {
    $syncKey = $idempotency->syncKey(
        $merchantId,
        (int) $connection['id'],
        (int) $connection['connection_epoch'],
        $dataset,
        ['from' => '2026-08-23 00:00:00', 'to' => '2026-08-30 00:00:00'],
        null
    );
    $sync = $syncRepository->queue(
        $merchantId,
        (int) $connection['id'],
        $dataset,
        '2026-08-23 00:00:00',
        '2026-08-30 00:00:00',
        $syncKey,
        $now
    );
    $claimedSync = $syncRepository->claimNext($now);
    if ((int) ($claimedSync['id'] ?? 0) !== (int) $sync['id']) {
        throw new RuntimeException('UI acceptance fixture could not claim its commerce sync task.');
    }
    $snapshot = $evidenceRepository->storeSnapshot(
        $merchantId,
        (int) $connection['id'],
        (int) $sync['id'],
        $dataset,
        $recordId,
        $now,
        $record + ['category_ref' => '女装-连衣裙'],
        [[
            'provider' => 'licensed_ui_fixture',
            'dataset' => $dataset,
            'method' => 'authorized_test_fixture',
            'collected_at' => $now,
        ]]
    );
    Db::name('commerce_sync_runs')->where('id', (int) $sync['id'])->update([
        'status' => 'completed',
        'record_count' => 1,
        'heartbeat_at' => null,
        'finished_at' => $now,
        'updated_at' => $now,
    ]);
    $snapshotIds[] = (int) $snapshot['id'];
}

$planRepository = $app->make(CommerceSelectionPlanRepository::class);
$plan = $planRepository->createVersion(
    $merchantId,
    $userId,
    (int) $connection['id'],
    'ui-selection-plan',
    1,
    '连衣裙每日机会',
    ['女装-连衣裙'],
    ['category_opportunities', 'shop_performance'],
    [
        'version' => 'ui-policy-v1',
        'weights' => ['demand' => .45, 'competition_gap' => .25, 'store_fit' => .30],
        'required_gates' => ['category_allowed', 'data_authorized'],
        'minimum_score' => 60,
    ],
    10
);
$plan = $planRepository->activate($merchantId, (int) $plan['id']);
$selectionRunRepository = $app->make(CommerceSelectionRunRepository::class);
$selectionRun = $selectionRunRepository->queue(
    $merchantId,
    (int) $plan['id'],
    $snapshotIds,
    ['from' => '2026-08-23 00:00:00', 'to' => '2026-08-30 00:00:00', 'timezone' => 'Asia/Shanghai'],
    $now
);
Db::name('commerce_selection_runs')->where('id', (int) $selectionRun['id'])->update([
    'status' => 'completed',
    'candidate_count' => 2,
    'finished_at' => $now,
    'updated_at' => $now,
]);

$candidate = $evidenceRepository->recordCandidate(
    $merchantId,
    (int) $connection['id'],
    $snapshotIds[0],
    [
        'source' => ['type' => 'official_api', 'dataset' => 'category_opportunities', 'record_id' => 'ui-category-opportunity'],
        'collected_at' => $now,
        'metric_window' => ['from' => '2026-08-23 00:00:00', 'to' => '2026-08-30 00:00:00', 'timezone' => 'Asia/Shanghai'],
        'methodology' => '基于已授权类目机会与当前店铺匹配度综合判断，货源另行核对。',
        'title' => '轻盈通勤吊带连衣裙',
        'category_ref' => '女装-连衣裙',
        'metrics' => ['rank' => 3, 'demand_index' => 86],
        'evidence' => [['field' => 'metrics.rank', 'source_path' => 'rank', 'observed_at' => $now]],
        'supply_status' => 'needs_supply',
    ],
    [
        'policy_version' => 'ui-policy-v1',
        'eligible' => true,
        'total_score' => 82,
        'minimum_score' => 60,
        'gate_failures' => [],
        'components' => [],
    ]
);

$hardFactFields = [
    'title', 'category_ref', 'qualification_status',
    'skus.0.sku_ref', 'skus.0.price', 'skus.0.inventory',
    'facts.material', 'images.0.asset_ref', 'images.0.file_url', 'images.0.usage_authorized',
    'fulfillment.freight_template_ref', 'fulfillment.ship_from', 'fulfillment.after_sales',
];
$supplyRepository = $app->make(CommerceSupplyRepository::class);
$supplyFixture = [
    'supply_ref' => 'ui-authorized-supply',
    'supply_version' => '2026-08-30',
    'source_type' => 'merchant_file',
    'title' => '轻盈通勤吊带连衣裙',
    'category_ref' => '女装-连衣裙',
    'skus' => [['sku_ref' => 'DRESS-YELLOW-S', 'price' => 59.90, 'inventory' => 120]],
    'facts' => ['material' => '聚酯纤维面料，里料信息以吊牌为准'],
    'images' => [['asset_ref' => 'ui-dress-reference', 'file_url' => $previewPaths[0], 'usage_authorized' => true]],
    'qualification_status' => 'verified',
    'qualifications' => [],
    'fulfillment' => ['freight_template_ref' => 'UI-FREIGHT-01', 'ship_from' => '广东广州', 'after_sales' => '支持平台规则内退换货'],
    'provenance' => array_map(static fn (string $field): array => [
        'field' => $field,
        'source_path' => 'ui_confirmed_supply.' . $field,
        'observed_at' => $now,
    ], $hardFactFields),
];
$supply = $supplyRepository->register($merchantId, $supplyFixture);
$supplyRepository->register($merchantId, array_replace($supplyFixture, [
    'supply_version' => '2026-08-30-v2',
]));
$supplyRepository->register($merchantId, array_replace($supplyFixture, [
    'supply_ref' => 'ui-pending-supply',
    'supply_version' => 'pending-review',
    'title' => '未完成资质核对的测试货源',
    'qualification_status' => 'pending',
]));
$candidate = $evidenceRepository->matchSupply($merchantId, (int) $candidate['id'], (int) $supply['id']);

$evidenceRepository->recordCandidate(
    $merchantId,
    (int) $connection['id'],
    $snapshotIds[0],
    [
        'source' => ['type' => 'official_api', 'dataset' => 'category_opportunities', 'record_id' => 'ui-category-opportunity'],
        'collected_at' => $now,
        'metric_window' => ['from' => '2026-08-16 00:00:00', 'to' => '2026-08-23 00:00:00', 'timezone' => 'Asia/Shanghai'],
        'methodology' => '基于上一统计时间窗识别的机会，尚未匹配合法货源。',
        'title' => '夏季基础款防晒开衫',
        'category_ref' => '女装-针织衫',
        'metrics' => ['rank' => 8, 'demand_index' => 71],
        'evidence' => [['field' => 'metrics.rank', 'source_path' => 'rank', 'observed_at' => $now]],
        'supply_status' => 'needs_supply',
    ],
    ['policy_version' => 'ui-policy-v1', 'eligible' => true, 'total_score' => 71, 'minimum_score' => 60, 'gate_failures' => [], 'components' => []]
);

$dossierRepository = $app->make(CommerceDossierRepository::class);
$dossier = $dossierRepository->createVersion(
    $merchantId,
    (int) $candidate['id'],
    (int) $supply['id'],
    1,
    $hardFactFields
);
$dossier = $app->make(CommerceListingCopyService::class)->saveManual(
    $merchantId,
    (int) $dossier['id'],
    $userId,
    [
        'title' => '夏季轻盈吊带连衣裙',
        'short_title' => '轻盈吊带连衣裙',
        'merchant_recommendation' => '已确认材质与履约信息，适合按商品资料核对选购。',
        'selling_points' => ['已确认材质信息', '已确认履约信息'],
        'product_introduction' => '商品资料来自商家确认的合法货源版本。',
        'detail_description' => '页面展示已确认的商品事实、规格、资质与履约信息。',
        'specification_draft' => '具体规格以当前已确认商品资料为准。',
    ]
);
$dossierRepository->requestConfirmation($merchantId, (int) $dossier['id']);
$dossier = $dossierRepository->confirm($merchantId, (int) $dossier['id'], $userId, $now);
$editableDossier = $dossierRepository->createVersion(
    $merchantId,
    (int) $candidate['id'],
    (int) $supply['id'],
    2,
    $hardFactFields
);
$app->make(CommerceListingCopyService::class)->saveManual(
    $merchantId,
    (int) $editableDossier['id'],
    $userId,
    [
        'title' => '夏季轻盈吊带连衣裙',
        'short_title' => '轻盈吊带连衣裙',
        'merchant_recommendation' => '商品事实和履约信息已经商家核对。',
        'selling_points' => ['已确认材质信息', '已确认履约信息'],
        'product_introduction' => '这是可继续编辑的上架文案草稿。',
        'detail_description' => '请在最终确认前逐项核对商品事实和对外表达。',
        'specification_draft' => '具体规格以当前已确认商品资料为准。',
    ]
);
$pendingDossier = $dossierRepository->createVersion(
    $merchantId,
    (int) $candidate['id'],
    (int) $supply['id'],
    3,
    $hardFactFields
);
$app->make(CommerceListingCopyService::class)->saveManual(
    $merchantId,
    (int) $pendingDossier['id'],
    $userId,
    [
        'title' => '夏季轻盈吊带连衣裙',
        'short_title' => '轻盈吊带连衣裙',
        'merchant_recommendation' => '这版资料专门用于最终确认对话框的隔离验收。',
        'selling_points' => ['已确认材质信息', '已确认履约信息'],
        'product_introduction' => '商品事实与上架文案均已进入待确认状态。',
        'detail_description' => '确认后内容会冻结，并进入套图和后续上架准备。',
        'specification_draft' => '具体规格以当前已确认商品资料为准。',
    ]
);
$dossierRepository->requestConfirmation($merchantId, (int) $pendingDossier['id']);

$publicationRepository = $app->make(CommercePublicationRepository::class);
$publication = $publicationRepository->createDraft(
    $merchantId,
    (int) $connection['id'],
    (int) $dossier['id'],
    'draft',
    'ui-publication-draft',
    [
        'title' => (string) $dossier['title'],
        'category_ref' => (string) $dossier['category_ref'],
        'skus' => $dossier['skus'],
        'facts' => $dossier['facts'],
        'images' => $dossier['images'],
        'qualifications' => $dossier['qualifications'],
        'fulfillment' => $dossier['fulfillment'],
        'listing_copy' => $dossier['copy_payload'],
        'listing_copy_provenance' => $dossier['copy_provenance'],
    ]
);
$publicationRepository->recordPreflight($merchantId, (int) $publication['id'], true, [
    'passed' => true,
    'message' => '测试预检通过，真实平台写入仍未启用。',
]);

$publicationPayload = [
    'title' => (string) $dossier['title'],
    'category_ref' => (string) $dossier['category_ref'],
    'skus' => $dossier['skus'],
    'facts' => $dossier['facts'],
    'images' => $dossier['images'],
    'qualifications' => $dossier['qualifications'],
    'fulfillment' => $dossier['fulfillment'],
    'listing_copy' => $dossier['copy_payload'],
    'listing_copy_provenance' => $dossier['copy_provenance'],
];
$publicationRepository->createDraft(
    $merchantId,
    (int) $connection['id'],
    (int) $dossier['id'],
    'draft',
    'ui-publication-awaiting-preflight',
    $publicationPayload
);

$unknownPublication = $publicationRepository->createDraft(
    $merchantId,
    (int) $connection['id'],
    (int) $dossier['id'],
    'draft',
    'ui-publication-result-unknown',
    $publicationPayload
);
$publicationRepository->recordPreflight($merchantId, (int) $unknownPublication['id'], true, ['passed' => true]);
$publicationRepository->confirmAndQueue(
    $merchantId,
    (int) $unknownPublication['id'],
    $userId,
    $now,
    true,
    $now
);
$publicationRepository->claimNext($now);
$publicationRepository->markResultUnknown(
    $merchantId,
    (int) $unknownPublication['id'],
    'ui-platform-request-unknown',
    '平台返回中断，系统正在使用原请求标识自动回读。',
    $now
);

$reviewingPublication = $publicationRepository->createDraft(
    $merchantId,
    (int) $connection['id'],
    (int) $dossier['id'],
    'draft',
    'ui-publication-reviewing',
    $publicationPayload
);
$publicationRepository->recordPreflight($merchantId, (int) $reviewingPublication['id'], true, ['passed' => true]);
$publicationRepository->confirmAndQueue(
    $merchantId,
    (int) $reviewingPublication['id'],
    $userId,
    $now,
    true,
    $now
);
$publicationRepository->claimNext($now);
$publicationRepository->markSubmitted(
    $merchantId,
    (int) $reviewingPublication['id'],
    'ui-platform-request-reviewing',
    'ui-external-listing-reviewing',
    $now
);
$publicationRepository->reconcile(
    $merchantId,
    (int) $reviewingPublication['id'],
    'reviewing',
    'ui-platform-request-reviewing',
    'ui-external-listing-reviewing',
    ['source' => 'ui_acceptance_fixture'],
    $now,
    date('Y-m-d H:i:s', strtotime($now) + 60)
);

echo "UI acceptance database prepared.\n";
