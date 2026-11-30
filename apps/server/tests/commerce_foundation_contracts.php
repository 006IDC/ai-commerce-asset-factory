<?php

declare(strict_types=1);

use app\service\commerce\CanonicalPayload;
use app\service\commerce\CommerceEvidenceGuard;
use app\service\commerce\CommerceCredentialVault;
use app\service\commerce\CommerceAuditSanitizer;
use app\service\commerce\CommerceAuthorizationSessionRepository;
use app\service\commerce\CommerceConnectionRepository;
use app\service\commerce\CommerceDossierRepository;
use app\service\commerce\CommerceDossierSuiteMapper;
use app\service\commerce\CommerceListingCopyGuard;
use app\service\commerce\CommerceListingCopyService;
use app\service\commerce\CommerceEvidenceRepository;
use app\service\commerce\CommerceFoundationSchemaSql;
use app\service\commerce\CommercePublicationRepository;
use app\service\commerce\CommercePublicationPreflightProcessor;
use app\service\commerce\CommercePublicationProcessor;
use app\service\commerce\CommercePublicationReconciliationProcessor;
use app\service\commerce\CommercePlatformOperationException;
use app\service\commerce\CommerceSelectionPlanRepository;
use app\service\commerce\CommerceSelectionProcessor;
use app\service\commerce\CommerceSelectionRunRepository;
use app\service\commerce\CommerceSelectionScorer;
use app\service\commerce\CommerceSupplyRepository;
use app\service\commerce\CommerceSyncRepository;
use app\service\commerce\CommerceSyncProcessor;
use app\service\commerce\CommerceIdempotency;
use app\service\commerce\CommercePublishGate;
use app\service\commerce\CommerceStateMachine;
use app\service\commerce\DouyinRequestSigner;
use app\service\commerce\DouyinResponseClassifier;
use app\service\commerce\DouyinCurlTransport;
use app\service\commerce\DouyinOpenApiClient;
use app\contract\CommerceHttpTransportInterface;
use app\contract\CommerceListingCopyTransportInterface;
use app\contract\ListingPublisherInterface;
use app\contract\SelectionProviderInterface;
use app\contract\ShopDataReaderInterface;
use app\service\SecretCipher;
use app\service\SchemaUpgrade;
use app\service\PromptTemplateService;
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

$commerceTables = [
    'commerce_shop_connections',
    'commerce_authorization_sessions',
    'commerce_sync_runs',
    'commerce_data_snapshots',
    'commerce_selection_plans',
    'commerce_selection_runs',
    'commerce_selection_candidates',
    'commerce_supply_items',
    'commerce_product_dossiers',
    'commerce_listing_publications',
    'commerce_publication_events',
];
foreach ($commerceTables as $table) {
    $exists = (int) (Db::query("SELECT COUNT(*) AS total FROM sqlite_master WHERE type='table' AND name=?", [$table])[0]['total'] ?? 0);
    $assert($exists === 1, "Commerce foundation table is missing: {$table}");
}
$schemaUpgrade = $app->make(SchemaUpgrade::class);
$schemaUpgrade->run();
$assert($schemaUpgrade->run() === [], 'Commerce SchemaUpgrade is not idempotent after registration.');
$assert(
    (int) Db::name('schema_migrations')->where('version', '20260830_001_commerce_foundation')->count() === 1,
    'Commerce foundation migration was not registered exactly once.'
);
$assert(
    (int) Db::name('schema_migrations')->where('version', '20260830_002_commerce_listing_copy')->count() === 1,
    'Commerce listing-copy migration was not registered exactly once.'
);
$registeredChecksum = (string) Db::name('schema_migrations')
    ->where('version', '20260830_001_commerce_foundation')
    ->value('checksum');
Db::name('schema_migrations')->where('version', '20260830_001_commerce_foundation')->update(['checksum' => str_repeat('0', 64)]);
$assertThrows(static fn () => $schemaUpgrade->run(), 'Commerce migration checksum drift was not detected.');
Db::name('schema_migrations')->where('version', '20260830_001_commerce_foundation')->update(['checksum' => $registeredChecksum]);

$connectionColumns = array_column(Db::query('PRAGMA table_info(commerce_shop_connections)'), 'name');
$syncColumns = array_column(Db::query('PRAGMA table_info(commerce_sync_runs)'), 'name');
$publicationColumns = array_column(Db::query('PRAGMA table_info(commerce_listing_publications)'), 'name');
$dossierColumns = array_column(Db::query('PRAGMA table_info(commerce_product_dossiers)'), 'name');
$assert(in_array('connection_epoch', $connectionColumns, true), 'Shop connection epoch is missing.');
$assert(!in_array('authorization_version', $connectionColumns, true), 'Obsolete authorization version column remains.');
$assert(in_array('connection_epoch', $syncColumns, true), 'Sync task does not freeze its connection epoch.');
$assert(in_array('connection_epoch', $publicationColumns, true), 'Publication does not freeze its connection epoch.');
$assert(!in_array('access_token', $connectionColumns, true), 'Shop connection schema exposes a plaintext access-token column.');
$assert(in_array('copy_payload_json', $dossierColumns, true)
    && in_array('copy_provenance_json', $dossierColumns, true)
    && in_array('copy_source_hash', $dossierColumns, true)
    && in_array('copy_confirmed_at', $dossierColumns, true), 'Dossier schema is missing versioned listing-copy evidence fields.');

$legacyPdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$legacyPdo->exec('PRAGMA foreign_keys = ON');
$legacyPdo->exec('CREATE TABLE merchants (id INTEGER PRIMARY KEY AUTOINCREMENT)');
$legacyPdo->exec('CREATE TABLE merchant_users (id INTEGER PRIMARY KEY AUTOINCREMENT, merchant_id INTEGER NOT NULL, FOREIGN KEY (merchant_id) REFERENCES merchants(id))');
$schemaSql = new CommerceFoundationSchemaSql();
foreach ([1, 2] as $pass) {
    foreach ($schemaSql->statements('sqlite') as $statement) {
        $legacyPdo->exec($statement);
    }
}
$legacyTableCount = (int) $legacyPdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name LIKE 'commerce_%'")->fetchColumn();
$assert($legacyTableCount === count($commerceTables), 'Commerce migration SQL is not idempotent on a legacy SQLite schema.');

$payload = [
    'ids' => [3, 1],
    'filters' => ['page' => 1.0, 'category' => '女装'],
];
$expectedJson = '{"filters":{"category":"女装","page":1},"ids":[3,1]}';
$assert(CanonicalPayload::json($payload) === $expectedJson, 'Canonical JSON does not recursively sort object keys or preserve list order.');
$assert(CanonicalPayload::hash($payload) === CanonicalPayload::hash(array_reverse($payload, true)), 'Canonical payload hash depends on object insertion order.');
$assertThrows(static fn () => CanonicalPayload::json(['bad' => INF]), 'Canonical JSON accepted an infinite float.');

$signer = new DouyinRequestSigner();
$signature = $signer->sign('test-app', 'test-secret', 'product.listV2', 1788076800, $payload);
$assert(
    $signature === 'b614a725c24840209398fb2319a6b05a8cba6055fa44872eef9225b6e8561196',
    'Douyin v2 HMAC-SHA256 signature drifted from the fixed vector.'
);
$assertThrows(
    static fn () => $signer->sign('test-app', 'test-secret', '../invalid', 1788076800, []),
    'Douyin signer accepted an invalid method name.'
);

$classifier = new DouyinResponseClassifier();
$success = $classifier->classify(200, ['code' => 10000, 'msg' => 'success'], false);
$assert($success['ok'] && $success['error_code'] === null, 'Official success code was not accepted.');
$limitedRead = $classifier->classify(200, ['code' => 60000, 'sub_code' => 'isp.traffic-limited:test'], false);
$assert(!$limitedRead['ok'] && $limitedRead['error_code'] === 'rate_limited' && $limitedRead['retryable'], 'Read-side platform rate limit was classified incorrectly.');
$limitedWrite = $classifier->classify(200, ['code' => 60000], true);
$assert(!$limitedWrite['retryable'] && !$limitedWrite['result_unknown'], 'A rejected rate-limited write was scheduled for automatic retry.');
$unknownWrite = $classifier->classify(0, null, true, true);
$assert($unknownWrite['error_code'] === 'result_unknown' && $unknownWrite['result_unknown'] && !$unknownWrite['retryable'], 'Ambiguous write transport failure can be blindly retried.');
$systemWrite = $classifier->classify(200, ['code' => 20000, 'sub_code' => 'isp.service-error:test'], true);
$assert($systemWrite['error_code'] === 'result_unknown' && $systemWrite['result_unknown'], 'Platform system error did not preserve an unknown write result.');
$permission = $classifier->classify(200, ['code' => 40004, 'sub_msg' => '无访问权限'], false);
$assert($permission['error_code'] === 'permission_denied', 'Platform permission error was reduced to generic validation.');
$validation = $classifier->classify(200, ['code' => 40002, 'sub_msg' => '缺少参数'], false);
$assert($validation['error_code'] === 'validation_failed', 'Platform validation error was classified incorrectly.');
$assert(!str_contains($permission['user_message'], 'sub_code'), 'User-safe platform message exposed an internal provider field.');

$fakeTransport = new class implements CommerceHttpTransportInterface {
    public int $calls = 0;
    public array $last = [];
    public array $response = [
        'http_status' => 200,
        'headers' => ['x-tt-logid' => 'official-request-1'],
        'body' => '{"code":10000,"msg":"success","data":{"shop_id":"safe-shop"}}',
        'dispatch_attempted' => true,
        'response_too_large' => false,
        'duration_ms' => 12,
    ];

    public function postJson(
        string $url,
        array $headers,
        string $body,
        int $connectTimeoutSeconds,
        int $totalTimeoutSeconds,
        int $maxResponseBytes,
    ): array {
        $this->calls++;
        $this->last = compact(
            'url',
            'headers',
            'body',
            'connectTimeoutSeconds',
            'totalTimeoutSeconds',
            'maxResponseBytes'
        );

        return $this->response;
    }
};
$openApi = new DouyinOpenApiClient($signer, $classifier, $fakeTransport);
$officialResult = $openApi->call(
    'test-app',
    'test-secret',
    'test-access-token',
    'shop.brandList',
    ['page' => 1, 'filters' => ['category' => '女装']],
    false,
    1788076800
);
$assert($officialResult['ok'] && ($officialResult['data']['shop_id'] ?? '') === 'safe-shop', 'Official API client did not decode a successful response.');
$assert($officialResult['request_id'] === 'official-request-1', 'Official API request ID was not preserved.');
$assert(str_starts_with((string) $fakeTransport->last['url'], 'https://openapi-fxg.jinritemai.com/shop/brandList?'), 'Official API client used an unapproved host or path.');
$assert(!str_contains((string) $fakeTransport->last['url'], 'param_json='), 'Official API client duplicated param_json into the query string.');
$assert((string) $fakeTransport->last['body'] === '{"filters":{"category":"女装"},"page":1}', 'Official API body is not canonical JSON.');
$assert(!str_contains((string) $fakeTransport->last['url'], 'test-secret'), 'Official API URL exposed the app secret.');
$assert(!str_contains(json_encode($officialResult, JSON_THROW_ON_ERROR), 'test-access-token'), 'Official API result exposed the shop access token.');
$assertThrows(
    static fn () => (new DouyinCurlTransport())->postJson(
        'https://example.test/product/list',
        [],
        '{}',
        1,
        2,
        1024
    ),
    'Douyin transport accepted a non-official outbound host.'
);
$fakeTransport->response = [
    'http_status' => 0,
    'headers' => [],
    'body' => '',
    'dispatch_attempted' => true,
    'response_too_large' => false,
    'duration_ms' => 20,
];
$unknownOfficialWrite = $openApi->call(
    'test-app',
    'test-secret',
    'test-access-token',
    'product.addV2',
    ['title' => '已确认商品'],
    true,
    1788076801
);
$assert($unknownOfficialWrite['result_unknown'] && !$unknownOfficialWrite['retryable'], 'Ambiguous official write was made retryable.');
$assert($fakeTransport->calls === 2, 'Official API client retried a request inside the transport boundary.');

$idempotency = new CommerceIdempotency();
$publishKey = $idempotency->publishKey(7, 11, 2, 3, 'draft', 'client-request-1');
$assert($publishKey === $idempotency->publishKey(7, 11, 2, 3, 'draft', 'client-request-1'), 'Publish idempotency key is unstable.');
$assert($publishKey !== $idempotency->publishKey(7, 11, 2, 4, 'draft', 'client-request-1'), 'Dossier version is missing from publish idempotency.');
$assert($publishKey !== $idempotency->publishKey(7, 11, 3, 3, 'draft', 'client-request-1'), 'Connection epoch is missing from publish idempotency.');
$preflightA = $idempotency->preflightKey(11, 2, 3, ['stock' => 5, 'price' => 19.9]);
$preflightB = $idempotency->preflightKey(11, 2, 3, ['price' => 19.9, 'stock' => 5]);
$assert($preflightA === $preflightB, 'Preflight idempotency depends on payload insertion order.');
$selectionHash = hash('sha256', 'selection-snapshot-set');
$selectionKey = $idempotency->selectionRunKey(
    7,
    13,
    2,
    3,
    $selectionHash,
    ['from' => '2026-08-23', 'to' => '2026-08-30', 'timezone' => 'Asia/Shanghai']
);
$assert(
    $selectionKey === $idempotency->selectionRunKey(
        7,
        13,
        2,
        3,
        $selectionHash,
        ['timezone' => 'Asia/Shanghai', 'to' => '2026-08-30', 'from' => '2026-08-23']
    ),
    'Selection idempotency depends on scheduled-window insertion order.'
);

$states = new CommerceStateMachine();
$assert($states->canTransition('connection', 'auth_pending', 'active'), 'Connection cannot become active after authorization.');
$assert($states->canTransition('connection', 'active', 'refresh_required'), 'Active connection cannot pause for token refresh.');
$assert($states->canTransition('connection', 'active', 'permission_changed'), 'Permission changes cannot stop an active connection.');
$assert($states->canTransition('connection', 'refresh_required', 'active'), 'Refreshed connection cannot return to active.');
$assert($states->canTransition('connection', 'permission_changed', 'auth_pending'), 'Permission-changed connection cannot start reauthorization.');
$assert(!$states->canTransition('connection', 'revoked', 'auth_pending'), 'Revoked connection is not terminal.');
$assert($states->canTransition('publication', 'submitting', 'result_unknown'), 'Publication cannot preserve an unknown upstream result.');
$assert($states->canTransition('publication', 'result_unknown', 'listed'), 'Unknown publication result cannot reconcile to listed.');
$assert(!$states->canTransition('publication', 'listed', 'submitting'), 'Listed publication can be submitted again without returning to a draft.');
$assertThrows(
    static fn () => $states->assertTransition('dossier', 'draft', 'confirmed'),
    'Dossier skipped the required confirmation state.'
);
$assert($states->canTransition('selection_run', 'running', 'review_required'), 'Selection run cannot reach merchant review.');
$assert($states->canTransition('selection_run', 'running', 'queued'), 'Interrupted selection run cannot return to its checkpoint.');

$selectionScorer = new CommerceSelectionScorer();
$selectionPolicy = [
    'version' => 'women-dress-v1',
    'weights' => ['store_fit' => 0.4, 'trend' => 0.6],
    'required_gates' => ['legal_source'],
    'minimum_score' => 60,
];
$selectionFeatures = [
    'store_fit' => ['value' => 0.8, 'evidence' => ['snapshot' => 1, 'field' => 'store_fit']],
    'trend' => ['value' => 0.7, 'evidence' => ['snapshot' => 1, 'field' => 'trend']],
];
$selectionScore = $selectionScorer->score($selectionFeatures, ['legal_source' => true], $selectionPolicy);
$assert($selectionScore === $selectionScorer->score($selectionFeatures, ['legal_source' => true], $selectionPolicy), 'Selection scoring is not deterministic.');
$assert($selectionScore['eligible'] && $selectionScore['total_score'] === 74.0, 'Configured selection score was calculated incorrectly.');
$failedGateScore = $selectionScorer->score($selectionFeatures, ['legal_source' => false], $selectionPolicy);
$assert(!$failedGateScore['eligible'] && $failedGateScore['gate_failures'] === ['legal_source'], 'Selection hard gate did not reject an otherwise high score.');
$featuresWithoutEvidence = $selectionFeatures;
$featuresWithoutEvidence['trend']['evidence'] = [];
$assertThrows(
    static fn () => $selectionScorer->score($featuresWithoutEvidence, ['legal_source' => true], $selectionPolicy),
    'Selection scoring accepted a feature without provenance.'
);

$guard = new CommerceEvidenceGuard();
$candidate = [
    'source' => ['type' => 'official_api', 'dataset' => 'verified-dataset', 'record_id' => 'record-1'],
    'collected_at' => '2026-08-30T00:00:00+08:00',
    'metric_window' => ['from' => '2026-08-23', 'to' => '2026-08-30', 'timezone' => 'Asia/Shanghai'],
    'methodology' => 'provider-defined',
    'title' => '候选商品',
    'category_ref' => 'category-1',
    'metrics' => ['signal' => 10],
    'evidence' => [[
        'field' => 'metrics.signal',
        'source_path' => 'signal',
        'observed_at' => '2026-08-30T00:00:00+08:00',
    ]],
    'supply_status' => 'needs_supply',
];
$assert($guard->candidateErrors($candidate) === [], 'A complete selection candidate failed evidence validation.');
$candidateWithoutSource = $candidate;
unset($candidateWithoutSource['source']['dataset']);
$assert(in_array('missing:source.dataset', $guard->candidateErrors($candidateWithoutSource), true), 'Candidate without a source dataset was accepted.');
$candidateWithReversedWindow = $candidate;
$candidateWithReversedWindow['metric_window'] = ['from' => '2026-08-31', 'to' => '2026-08-30', 'timezone' => 'Asia/Shanghai'];
$assert(
    in_array('invalid:metric_window_order', $guard->candidateErrors($candidateWithReversedWindow), true),
    'Candidate with a reversed metric window was accepted.'
);

$dossier = [
    'supply_ref' => 'supply-1',
    'supply_version' => 'supply-v1',
    'title' => '已确认商品',
    'category_ref' => 'category-1',
    'version' => 1,
    'skus' => [['sku_ref' => 'sku-1', 'price' => 19.9, 'inventory' => 5]],
    'facts' => ['material' => '已确认材质'],
    'images' => [['asset_ref' => 'asset-1', 'usage_authorized' => true]],
    'qualification_status' => 'verified',
    'fulfillment' => [
        'freight_template_ref' => 'freight-1',
        'ship_from' => '已确认发货地',
        'after_sales' => '已确认售后规则',
    ],
    'pending_confirmation' => [],
    'provenance' => array_map(
        static fn (string $field): array => [
            'field' => $field,
            'source_path' => 'confirmed_supply.' . $field,
            'observed_at' => '2026-08-30T00:00:00+08:00',
        ],
        [
            'title', 'category_ref', 'qualification_status',
            'skus.0.sku_ref', 'skus.0.price', 'skus.0.inventory',
            'facts.material', 'images.0.asset_ref', 'images.0.usage_authorized',
            'fulfillment.freight_template_ref', 'fulfillment.ship_from', 'fulfillment.after_sales',
        ]
    ),
];
$assert($guard->dossierPublicationErrors($dossier, ['facts.material']) === [], 'A confirmed dossier failed the publication evidence gate.');
$dossier['facts']['material'] = null;
$errors = $guard->dossierPublicationErrors($dossier, ['facts.material']);
$assert(in_array('missing_required_fact:facts.material', $errors, true), 'A missing hard fact passed the publication evidence gate.');
$unprovenDossier = $dossier;
$unprovenDossier['facts']['material'] = '已确认材质';
$unprovenDossier['provenance'] = array_values(array_filter(
    $unprovenDossier['provenance'],
    static fn (array $entry): bool => ($entry['field'] ?? '') !== 'facts.material'
));
$assert(
    in_array('unproven_required_fact:facts.material', $guard->dossierPublicationErrors($unprovenDossier, ['facts.material']), true),
    'A hard fact without field-level provenance passed the publication evidence gate.'
);
$fractionalInventory = $dossier;
$fractionalInventory['facts']['material'] = '已确认材质';
$fractionalInventory['skus'][0]['inventory'] = 1.5;
$assert(
    in_array('invalid:skus.0.inventory', $guard->dossierPublicationErrors($fractionalInventory, ['facts.material']), true),
    'Fractional inventory passed the publication evidence gate.'
);

$cipher = new SecretCipher();
$ciphertext = $cipher->encryptScoped('test-token', 'commerce:merchant:7:connection:11:access_token');
$assert(str_starts_with($ciphertext, 'enc:v2:'), 'Scoped commerce secret did not use the v2 envelope.');
$assert(
    $cipher->decryptScoped($ciphertext, 'commerce:merchant:7:connection:11:access_token') === 'test-token',
    'Scoped commerce secret did not decrypt in its original context.'
);
$assertThrows(
    static fn () => $cipher->decryptScoped($ciphertext, 'commerce:merchant:8:connection:11:access_token'),
    'Scoped commerce secret could be moved to another merchant context.'
);

$vault = new CommerceCredentialVault($cipher);
$sealed = $vault->seal(7, 11, 'access_token', 'shop-access-token');
$assert(str_starts_with($sealed['ciphertext'], 'enc:v2:'), 'Credential vault did not store a scoped ciphertext.');
$assert(strlen($sealed['fingerprint']) === 64, 'Credential vault did not create an audit-safe fingerprint.');
$assert($vault->open(7, 11, 'access_token', $sealed['ciphertext']) === 'shop-access-token', 'Credential vault could not open the token in its original scope.');
$assertThrows(
    static fn () => $vault->open(7, 12, 'access_token', $sealed['ciphertext']),
    'Credential vault allowed a token to move between shop connections.'
);

$sanitizer = new CommerceAuditSanitizer();
$sanitized = $sanitizer->sanitize([
    'access_token' => 'must-not-appear',
    'nested' => ['app_secret' => 'must-not-appear-either'],
    'message' => 'Authorization: Bearer visible-token',
    'url' => 'https://example.test/callback?access_token=query-token&safe=1',
]);
$encodedSanitized = json_encode($sanitized, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$assert(!str_contains($encodedSanitized, 'must-not-appear'), 'Audit sanitizer retained a token field.');
$assert(!str_contains($encodedSanitized, 'visible-token'), 'Audit sanitizer retained a bearer token.');
$assert(!str_contains($encodedSanitized, 'query-token'), 'Audit sanitizer retained a query-string token.');
$assert(str_contains($encodedSanitized, 'safe=1'), 'Audit sanitizer removed non-sensitive diagnostic context.');

$publishGate = new CommercePublishGate();
$normalizedHash = hash('sha256', 'confirmed-listing-payload');
$publication = [
    'merchant_id' => 7,
    'dossier_status' => 'confirmed',
    'dossier_version' => 3,
    'status' => 'ready_to_confirm',
    'normalized_payload_hash' => $normalizedHash,
    'automation_level' => 'L2',
];
$confirmation = [
    'merchant_id' => 7,
    'dossier_version' => 3,
    'normalized_payload_hash' => $normalizedHash,
    'confirmed_at' => '2026-08-30 12:00:00',
    'explicit_action' => true,
];
$assert($publishGate->errors($publication, $confirmation) === [], 'An explicit L2 confirmation did not open the publish gate.');
$automaticConfirmation = $confirmation;
$automaticConfirmation['explicit_action'] = false;
$assert(
    in_array('explicit_confirmation_required', $publishGate->errors($publication, $automaticConfirmation), true),
    'Publish gate accepted an automatic confirmation.'
);
$changedPublication = $publication;
$changedPublication['normalized_payload_hash'] = hash('sha256', 'changed-after-confirmation');
$assert(
    in_array('confirmation_payload_mismatch', $publishGate->errors($changedPublication, $confirmation), true),
    'Publish gate accepted a payload changed after confirmation.'
);
$l3Publication = $publication;
$l3Publication['automation_level'] = 'L3';
$assert(
    in_array('unsupported_automation_level', $publishGate->errors($l3Publication, $confirmation), true),
    'Publish gate enabled L3 without a separate approval.'
);

$merchantId = (int) Db::name('merchants')->where('status', 'active')->order('id', 'asc')->value('id');
$assert($merchantId > 0, 'Commerce repository test requires an active merchant.');
$connectionRepository = $app->make(CommerceConnectionRepository::class);
$pendingConnection = $connectionRepository->begin($merchantId, 'connect-request-1');
$pendingConnectionReplay = $connectionRepository->begin($merchantId, 'connect-request-1');
$assert((int) $pendingConnection['id'] === (int) $pendingConnectionReplay['id'], 'Connection begin is not idempotent.');
$merchantUserId = (int) Db::name('merchant_users')
    ->where('merchant_id', $merchantId)
    ->where('status', 'active')
    ->order('id', 'asc')
    ->value('id');
$authorizationSessions = $app->make(CommerceAuthorizationSessionRepository::class);
$authorization = $authorizationSessions->begin(
    $merchantId,
    $merchantUserId,
    (int) $pendingConnection['id'],
    '2026-08-30 11:59:00',
    '2026-08-30 12:04:00'
);
$rawAuthorization = Db::name('commerce_authorization_sessions')->where('id', (int) $authorization['id'])->find();
$assert(
    !str_contains(json_encode($rawAuthorization, JSON_THROW_ON_ERROR), (string) $authorization['state']),
    'Raw OAuth state was stored instead of a one-way hash.'
);
$assertThrows(
    static fn () => $authorizationSessions->consume(
        $merchantId,
        $merchantUserId + 999,
        (string) $authorization['state'],
        '2026-08-30 12:00:00'
    ),
    'OAuth callback state crossed the Studio merchant-user session boundary.'
);
$consumedAuthorization = $authorizationSessions->consume(
    $merchantId,
    $merchantUserId,
    (string) $authorization['state'],
    '2026-08-30 12:00:00'
);
$assert((int) $consumedAuthorization['connection_id'] === (int) $pendingConnection['id'], 'OAuth state did not resolve to its original connection.');
$assertThrows(
    static fn () => $authorizationSessions->consume(
        $merchantId,
        $merchantUserId,
        (string) $authorization['state'],
        '2026-08-30 12:00:01'
    ),
    'OAuth callback state could be replayed.'
);
$connection = $connectionRepository->activate(
    $merchantId,
    (int) $pendingConnection['id'],
    'external-shop-1',
    '测试店铺',
    ['product.read', 'product.write', 'product.read'],
    'repository-access-token',
    'repository-refresh-token',
    date('Y-m-d H:i:s', time() + 30 * 86400)
);
$assert($connection['status'] === 'active', 'Authorized connection did not become active.');
$assert($connection['scopes'] === ['product.read', 'product.write'], 'Connection scopes were not normalized.');
$assert(!array_key_exists('access_token_ciphertext', $connection), 'Safe connection projection exposed token ciphertext.');
$assert($connectionRepository->accessToken($merchantId, (int) $connection['id']) === 'repository-access-token', 'Connection repository could not open the scoped token.');
$rawConnection = Db::name('commerce_shop_connections')->where('id', (int) $connection['id'])->find();
$assert(str_starts_with((string) $rawConnection['access_token_ciphertext'], 'enc:v2:'), 'Connection stored a non-v2 access token.');
$assert(!str_contains(json_encode($rawConnection, JSON_THROW_ON_ERROR), 'repository-access-token'), 'Connection row stored the access token in plaintext.');
$connectionEpochBeforeRefresh = (int) $connection['connection_epoch'];
$refreshRequired = $connectionRepository->markAuthorizationIssue(
    $merchantId,
    (int) $connection['id'],
    'refresh_required',
    'token_refresh_required',
    '店铺授权即将到期，请刷新授权。'
);
$assert($refreshRequired['status'] === 'refresh_required', 'Connection did not pause while token refresh was required.');
$refreshRequiredRaw = Db::name('commerce_shop_connections')->where('id', (int) $connection['id'])->find();
$assert(
    str_starts_with((string) $refreshRequiredRaw['access_token_ciphertext'], 'enc:v2:')
    && str_starts_with((string) $refreshRequiredRaw['refresh_token_ciphertext'], 'enc:v2:'),
    'Refresh-required connection discarded encrypted credentials before a controlled refresh.'
);
$assertThrows(
    static fn () => $connectionRepository->accessToken($merchantId, (int) $connection['id']),
    'Refresh-required connection still exposed an access token to workers.'
);
$refreshRequiredReplay = $connectionRepository->markAuthorizationIssue(
    $merchantId,
    (int) $connection['id'],
    'refresh_required',
    'token_refresh_required',
    '店铺授权即将到期，请刷新授权。'
);
$assert(
    (int) $refreshRequiredReplay['connection_epoch'] === $connectionEpochBeforeRefresh,
    'Idempotent refresh-required reconciliation changed the connection epoch.'
);
$connection = $connectionRepository->refreshAuthorization(
    $merchantId,
    (int) $connection['id'],
    ['product.write', 'product.read'],
    'repository-refreshed-access-token',
    'repository-refreshed-refresh-token',
    '2099-09-30 00:00:00'
);
$assert($connection['status'] === 'active', 'Controlled token refresh did not restore the connection.');
$assert(
    (int) $connection['connection_epoch'] === $connectionEpochBeforeRefresh,
    'Routine token refresh invalidated the unchanged shop authorization epoch.'
);
$assert(
    $connectionRepository->accessToken($merchantId, (int) $connection['id']) === 'repository-refreshed-access-token',
    'Controlled token refresh did not replace the encrypted access token.'
);
$reauthorizedEpoch = (int) $connection['connection_epoch'];
$connection = $connectionRepository->activate(
    $merchantId,
    (int) $connection['id'],
    'external-shop-1',
    '测试店铺重新授权',
    ['product.read', 'product.write'],
    'repository-reauthorized-access-token',
    'repository-reauthorized-refresh-token',
    '2099-09-30 00:00:00'
);
$assert(
    (int) $connection['connection_epoch'] === $reauthorizedEpoch + 1
    && (string) $connection['external_shop_id'] === 'external-shop-1',
    'Same-shop reauthorization did not create a fresh immutable connection epoch.'
);
$assertThrows(
    static fn () => $connectionRepository->activate(
        $merchantId,
        (int) $connection['id'],
        'external-shop-2',
        '另一家店铺',
        ['product.read', 'product.write'],
        'must-not-rebind-access-token',
        'must-not-rebind-refresh-token',
        '2099-09-30 00:00:00'
    ),
    'A historical connection was rebound to another shop.'
);
$assert(
    (string) $connectionRepository->connection($merchantId, (int) $connection['id'])['external_shop_id'] === 'external-shop-1',
    'Rejected cross-shop rebind changed the connection owner.'
);
$duePendingConnection = $connectionRepository->begin($merchantId, 'connect-local-expiry-scan');
$dueConnection = $connectionRepository->activate(
    $merchantId,
    (int) $duePendingConnection['id'],
    'external-shop-local-expiry-scan',
    '本地到期门禁测试店铺',
    ['product.read'],
    'due-access-token',
    'due-refresh-token',
    '2099-09-30 00:00:00'
);
Db::name('commerce_shop_connections')->where('id', (int) $dueConnection['id'])->update([
    'expires_at' => '2026-08-29 23:59:59',
]);
$assertThrows(
    static fn () => $connectionRepository->accessToken($merchantId, (int) $dueConnection['id']),
    'Access-token gate accepted an active connection whose local expiry time had passed.'
);
$assert(
    $connectionRepository->expireDueConnections('2026-08-30 12:00:00') === 1,
    'Local expiry scan did not stop an expired connection before a worker claim.'
);
$dueConnectionAfter = $connectionRepository->connection($merchantId, (int) $dueConnection['id']);
$assert(
    $dueConnectionAfter['status'] === 'expired'
    && (int) $dueConnectionAfter['connection_epoch'] === (int) $dueConnection['connection_epoch'] + 1,
    'Local expiry scan did not invalidate the expired authorization epoch.'
);
$assertThrows(
    static fn () => $connectionRepository->accessToken($merchantId, (int) $dueConnection['id']),
    'Locally expired connection still returned an access token.'
);

$otherMerchantId = (int) Db::name('merchants')->insertGetId([
    'name' => '其他测试商户',
    'slug' => 'commerce-other-' . bin2hex(random_bytes(4)),
    'status' => 'active',
    'plan_code' => 'trial',
    'credit_balance' => 0,
    'owner_user_id' => null,
    'created_at' => '2026-08-30 12:00:00',
    'updated_at' => '2026-08-30 12:00:00',
]);
$assertThrows(
    static fn () => $connectionRepository->connection($otherMerchantId, (int) $connection['id']),
    'A shop connection crossed the merchant boundary.'
);

$syncRepository = $app->make(CommerceSyncRepository::class);
$syncKey = $idempotency->syncKey($merchantId, (int) $connection['id'], (int) $connection['connection_epoch'], 'shop_metrics', [
    'from' => '2026-08-23 00:00:00',
    'to' => '2026-08-30 00:00:00',
], null);
$sync = $syncRepository->queue(
    $merchantId,
    (int) $connection['id'],
    'shop_metrics',
    '2026-08-23 00:00:00',
    '2026-08-30 00:00:00',
    $syncKey,
    '2026-08-30 12:00:00'
);
$syncReplay = $syncRepository->queue(
    $merchantId,
    (int) $connection['id'],
    'shop_metrics',
    '2026-08-23 00:00:00',
    '2026-08-30 00:00:00',
    $syncKey,
    '2026-08-30 12:00:00'
);
$assert((int) $sync['id'] === (int) $syncReplay['id'], 'Sync queue is not idempotent.');
$assertThrows(
    static fn () => $syncRepository->queue(
        $merchantId,
        (int) $connection['id'],
        'different_dataset',
        '2026-08-23 00:00:00',
        '2026-08-30 00:00:00',
        $syncKey,
        '2026-08-30 12:00:00'
    ),
    'Sync queue accepted a different payload under the same idempotency key.'
);
$claimed = $syncRepository->claimNext('2026-08-30 12:00:01');
$assert((int) ($claimed['id'] ?? 0) === (int) $sync['id'] && (int) $claimed['attempts'] === 1, 'Queued sync was not claimed exactly once.');
$syncRepository->checkpoint((int) $sync['id'], ['cursor' => 'page-2'], 20, '2026-08-30 12:00:02');
$assert($syncRepository->recoverStale('2026-08-30 12:00:03', '2026-08-30 12:00:04') === 1, 'Interrupted sync was not recovered from its checkpoint.');
$reclaimed = $syncRepository->claimNext('2026-08-30 12:00:05');
$assert((int) ($reclaimed['attempts'] ?? 0) === 2, 'Recovered sync did not preserve and increment attempts.');
$checkpoint = json_decode((string) ($reclaimed['checkpoint_json'] ?? '{}'), true);
$assert(($checkpoint['cursor'] ?? '') === 'page-2', 'Recovered sync lost its checkpoint.');

$evidenceRepository = $app->make(CommerceEvidenceRepository::class);
$snapshotProvenance = [[
    'provider' => 'douyin_open_platform',
    'dataset' => 'shop_metrics',
    'method' => 'official_api',
    'collected_at' => '2026-08-30 12:00:05',
]];
$snapshot = $evidenceRepository->storeSnapshot(
    $merchantId,
    (int) $connection['id'],
    (int) $sync['id'],
    'shop_metrics',
    'ranking-record-1',
    '2026-08-30 12:00:05',
    ['rank' => 1, 'signal' => 88, 'category_ref' => 'category-1'],
    $snapshotProvenance
);
$snapshotReplay = $evidenceRepository->storeSnapshot(
    $merchantId,
    (int) $connection['id'],
    (int) $sync['id'],
    'shop_metrics',
    'ranking-record-1',
    '2026-08-30 12:00:05',
    ['category_ref' => 'category-1', 'signal' => 88, 'rank' => 1],
    $snapshotProvenance
);
$assert((int) $snapshot['id'] === (int) $snapshotReplay['id'], 'Immutable data snapshot replay created a duplicate.');
$assertThrows(
    static fn () => $evidenceRepository->snapshot($otherMerchantId, (int) $snapshot['id']),
    'A raw commerce snapshot crossed the merchant boundary.'
);
$snapshotTwo = $evidenceRepository->storeSnapshot(
    $merchantId,
    (int) $connection['id'],
    (int) $sync['id'],
    'shop_metrics',
    'ranking-record-2',
    '2026-08-30 12:00:05',
    ['rank' => 2, 'signal' => 70, 'category_ref' => 'category-1'],
    $snapshotProvenance
);

$candidateInput = [
    'source' => ['type' => 'official_api', 'dataset' => 'shop_metrics', 'record_id' => 'ranking-record-1'],
    'collected_at' => '2026-08-30 12:00:05',
    'metric_window' => [
        'from' => '2026-08-23 00:00:00',
        'to' => '2026-08-30 00:00:00',
        'timezone' => 'Asia/Shanghai',
    ],
    'methodology' => 'official ranking opportunity only; supply eligibility evaluated separately',
    'title' => '测试候选商品',
    'category_ref' => 'category-1',
    'metrics' => ['rank' => 1, 'signal' => 88],
    'evidence' => [[
        'field' => 'metrics.rank',
        'source_path' => 'rank',
        'observed_at' => '2026-08-30 12:00:05',
    ]],
    'supply_status' => 'needs_supply',
];
$storedCandidate = $evidenceRepository->recordCandidate(
    $merchantId,
    (int) $connection['id'],
    (int) $snapshot['id'],
    $candidateInput,
    ['opportunity_score' => 82]
);
$candidateReplay = $evidenceRepository->recordCandidate(
    $merchantId,
    (int) $connection['id'],
    (int) $snapshot['id'],
    $candidateInput,
    ['opportunity_score' => 82]
);
$assert((int) $storedCandidate['id'] === (int) $candidateReplay['id'], 'Selection candidate replay created a duplicate.');
$assert($storedCandidate['status'] === 'needs_supply', 'Ranking opportunity bypassed the legal supply gate.');

$supplyRepository = $app->make(CommerceSupplyRepository::class);
$hardFactFields = [
    'title', 'category_ref', 'qualification_status',
    'skus.0.sku_ref', 'skus.0.price', 'skus.0.inventory',
    'facts.material', 'images.0.asset_ref', 'images.0.usage_authorized',
    'fulfillment.freight_template_ref', 'fulfillment.ship_from', 'fulfillment.after_sales',
];
$supplyInput = [
    'supply_ref' => 'authorized-supply-1',
    'supply_version' => 'v1',
    'source_type' => 'merchant_file',
    'title' => '已确认测试商品',
    'category_ref' => 'category-1',
    'skus' => [['sku_ref' => 'sku-1', 'price' => 19.9, 'inventory' => 50]],
    'facts' => ['material' => '已确认材质'],
    'images' => [['asset_ref' => 'asset-1', 'usage_authorized' => true]],
    'qualification_status' => 'verified',
    'qualifications' => [],
    'fulfillment' => [
        'freight_template_ref' => 'freight-1',
        'ship_from' => '已确认发货地',
        'after_sales' => '已确认售后规则',
    ],
    'provenance' => array_map(
        static fn (string $field): array => [
            'field' => $field,
            'source_path' => 'merchant_file.' . $field,
            'observed_at' => '2026-08-30 12:00:05',
        ],
        $hardFactFields
    ),
];
$supply = $supplyRepository->register($merchantId, $supplyInput);
$supplyReplay = $supplyRepository->register($merchantId, $supplyInput);
$assert((int) $supply['id'] === (int) $supplyReplay['id'], 'Legal supply version replay created a duplicate.');
$pendingSupply = $supplyRepository->register($merchantId, array_replace($supplyInput, [
    'supply_ref' => 'pending-supply-1',
    'qualification_status' => 'pending',
]));
$matchableSupplyIds = array_map(
    static fn (array $item): int => (int) $item['id'],
    $supplyRepository->matchableItems($merchantId)
);
$assert(in_array((int) $supply['id'], $matchableSupplyIds, true), 'A verified active supply was hidden from matching.');
$assert(!in_array((int) $pendingSupply['id'], $matchableSupplyIds, true), 'A pending-qualified supply appeared in the matching list.');
$assertThrows(
    static fn () => $supplyRepository->register($merchantId, array_replace($supplyInput, ['source_type' => 'ai_generated'])),
    'AI-generated data was accepted as a legal supply source.'
);
$matchedCandidate = $evidenceRepository->matchSupply($merchantId, (int) $storedCandidate['id'], (int) $supply['id']);
$assert($matchedCandidate['status'] === 'supply_matched', 'Candidate did not reach the supply-matched state.');
$assert((int) $matchedCandidate['matched_supply_item_id'] === (int) $supply['id'], 'Candidate did not freeze the matched supply version.');

$dossierRepository = $app->make(CommerceDossierRepository::class);
$differentSupplyVersion = $supplyRepository->register($merchantId, array_replace($supplyInput, ['supply_version' => 'v2']));
$secondCandidateInput = $candidateInput;
$secondCandidateInput['source']['record_id'] = 'ranking-record-2';
$secondCandidateInput['title'] = '测试候选商品二';
$secondCandidateInput['metrics'] = ['rank' => 2, 'signal' => 70];
$secondCandidate = $evidenceRepository->recordCandidate(
    $merchantId,
    (int) $connection['id'],
    (int) $snapshotTwo['id'],
    $secondCandidateInput,
    ['opportunity_score' => 70]
);
$assertThrows(
    static fn () => $evidenceRepository->matchSupply($merchantId, (int) $secondCandidate['id'], (int) $pendingSupply['id']),
    'A pending-qualified supply was matched to a selection candidate.'
);
Db::name('commerce_selection_candidates')->where('id', (int) $secondCandidate['id'])->update([
    'status' => 'supply_matched',
    'supply_status' => 'supply_matched',
    'matched_supply_item_id' => (int) $pendingSupply['id'],
]);
$assertThrows(
    static fn () => $dossierRepository->createVersion(
        $merchantId,
        (int) $secondCandidate['id'],
        (int) $pendingSupply['id'],
        1,
        $hardFactFields
    ),
    'A historical pending-qualified match could create a product dossier.'
);
$secondCandidate = $evidenceRepository->matchSupply($merchantId, (int) $secondCandidate['id'], (int) $supply['id']);
$secondDossier = $dossierRepository->createVersion(
    $merchantId,
    (int) $secondCandidate['id'],
    (int) $supply['id'],
    1,
    $hardFactFields
);
$secondCandidate = $evidenceRepository->matchSupply(
    $merchantId,
    (int) $secondCandidate['id'],
    (int) $differentSupplyVersion['id']
);
$assert((int) $secondCandidate['matched_supply_item_id'] === (int) $differentSupplyVersion['id'], 'A matched candidate could not move to a newly verified supply version.');
$assert((int) $dossierRepository->dossier($merchantId, (int) $secondDossier['id'])['supply_item_id'] === (int) $supply['id'], 'An existing dossier changed when its candidate was rematched.');
$assertThrows(
    static fn () => $dossierRepository->createVersion(
        $merchantId,
        (int) $storedCandidate['id'],
        (int) $differentSupplyVersion['id'],
        1,
        $hardFactFields
    ),
    'Product dossier switched to a supply version that the merchant did not match.'
);
$storedDossier = $dossierRepository->createVersion(
    $merchantId,
    (int) $storedCandidate['id'],
    (int) $supply['id'],
    1,
    $hardFactFields
);
$assertThrows(
    static fn () => $dossierRepository->requestConfirmation($merchantId, (int) $storedDossier['id']),
    'A dossier without a complete listing-copy draft entered merchant confirmation.'
);
$listingCopyService = $app->make(CommerceListingCopyService::class);
$storedDossier = $listingCopyService->saveManual($merchantId, (int) $storedDossier['id'], $merchantUserId, [
    'title' => '已确认测试商品',
    'short_title' => '已确认测试商品',
    'merchant_recommendation' => '已确认货源，商品信息清楚。',
    'selling_points' => ['材质信息已确认', '履约信息已确认'],
    'product_introduction' => '商品资料来自已确认货源，可按页面信息核对。',
    'detail_description' => '展示已确认的商品事实、材质信息与履约信息。',
    'specification_draft' => '具体规格以已确认商品资料为准。',
]);
$assert($storedDossier['copy_status'] === 'draft' && (int) $storedDossier['copy_version'] === 1, 'Manual listing-copy draft was not versioned.');
$needsConfirmation = $dossierRepository->requestConfirmation($merchantId, (int) $storedDossier['id']);
$assert($needsConfirmation['status'] === 'needs_confirmation', 'Product dossier skipped the merchant confirmation state.');
$confirmedDossier = $dossierRepository->confirm(
    $merchantId,
    (int) $storedDossier['id'],
    $merchantUserId,
    '2026-08-30 12:00:05'
);
$assert($confirmedDossier['status'] === 'confirmed', 'Explicit merchant dossier confirmation was not persisted.');
$assert($confirmedDossier['copy_status'] === 'confirmed', 'Explicit merchant confirmation did not freeze the listing copy.');
$assert($confirmedDossier['pending_confirmation'] === [], 'Confirmed dossier retained unresolved hard facts.');
$suiteMapper = new CommerceDossierSuiteMapper();
$suiteDossier = $confirmedDossier;
$suiteDossier['images'][0]['file_url'] = '/storage/merchant/product-reference.png';
$suiteBrief = $suiteMapper->map($suiteDossier);
$assert($suiteBrief['name'] === '已确认测试商品' && $suiteBrief['category'] === 'category-1', 'Confirmed dossier did not map to the existing suite brief identity.');
$assert($suiteBrief['selling_points'] === ['材质信息已确认', '履约信息已确认'], 'Dossier-to-suite mapping lost confirmed listing-copy selling points.');
$assert(str_contains($suiteBrief['confirmed_facts'], '19.9') && str_contains($suiteBrief['confirmed_facts'], '50'), 'Dossier-to-suite mapping lost confirmed price or inventory facts.');
$assert($suiteBrief['references'][0]['url'] === '/storage/merchant/product-reference.png', 'Dossier-to-suite mapping lost the authorized reference image.');
$unconfirmedSuiteDossier = $suiteDossier;
$unconfirmedSuiteDossier['status'] = 'draft';
$assertThrows(static fn () => $suiteMapper->map($unconfirmedSuiteDossier), 'Unconfirmed dossier entered the existing suite flow.');
$unsafeSuiteDossier = $suiteDossier;
$unsafeSuiteDossier['images'][0]['file_url'] = 'http://unsafe.example.test/reference.png';
$assertThrows(static fn () => $suiteMapper->map($unsafeSuiteDossier), 'Unsafe dossier reference URL entered the existing suite flow.');
$copyGuard = $app->make(CommerceListingCopyGuard::class);
$aiDossier = $dossierRepository->createVersion(
    $merchantId,
    (int) $storedCandidate['id'],
    (int) $supply['id'],
    2,
    $hardFactFields
);
$copySourcePath = $copyGuard->allowedSourcePaths($aiDossier)[0];
$fakeCopyTransport = new class implements CommerceListingCopyTransportInterface {
    public string $content = '';
    public string $lastPrompt = '';

    public function configured(): bool { return true; }
    public function model(): string { return 'test-copy-model'; }
    public function generate(string $prompt, int $merchantId, string $callKey): array
    {
        $this->lastPrompt = $prompt;
        return ['content' => $this->content, 'model' => $this->model(), 'request_id' => 'copy-request-test'];
    }
};
$fakeCopyTransport->content = CanonicalPayload::json([
    'title' => '已确认测试商品',
    'short_title' => '已确认测试商品',
    'merchant_recommendation' => '已确认货源，商品信息清楚。',
    'selling_points' => ['材质信息已确认', '履约信息已确认'],
    'product_introduction' => '商品资料来自已确认货源，可按页面信息核对。',
    'detail_description' => '展示已确认的商品事实、材质信息与履约信息。',
    'specification_draft' => '具体规格以已确认商品资料为准。',
    'source_paths' => array_fill_keys([
        'title', 'short_title', 'merchant_recommendation', 'selling_points',
        'product_introduction', 'detail_description', 'specification_draft',
    ], [$copySourcePath]),
]);
$aiCopyService = new CommerceListingCopyService(
    $dossierRepository,
    $copyGuard,
    $fakeCopyTransport,
    $app->make(PromptTemplateService::class)
);
$aiDossier = $aiCopyService->generate($merchantId, (int) $aiDossier['id'], $merchantUserId);
$assert($aiDossier['copy_status'] === 'draft'
    && $aiDossier['copy_model'] === 'test-copy-model'
    && $aiDossier['copy_request_id'] === 'copy-request-test', 'AI listing-copy draft did not preserve model and request evidence.');
$assert(str_contains($fakeCopyTransport->lastPrompt, '已确认测试商品')
    && str_contains($fakeCopyTransport->lastPrompt, $copySourcePath), 'AI listing-copy prompt lost confirmed facts or allowed source paths.');
$assertThrows(
    static fn () => $aiCopyService->saveManual($merchantId, (int) $aiDossier['id'], $merchantUserId, [
        'title' => '限时 2 件已确认测试商品',
        'short_title' => '已确认测试商品',
        'merchant_recommendation' => '已确认货源，商品信息清楚。',
        'selling_points' => ['材质信息已确认'],
        'product_introduction' => '商品资料来自已确认货源。',
        'detail_description' => '展示已确认的商品事实。',
        'specification_draft' => '具体规格以已确认商品资料为准。',
    ]),
    'Listing-copy guard accepted a numeric claim absent from confirmed facts.'
);
$dossierReplay = $dossierRepository->createVersion(
    $merchantId,
    (int) $storedCandidate['id'],
    (int) $supply['id'],
    1,
    $hardFactFields
);
$assert($dossierReplay['status'] === 'confirmed', 'Dossier idempotent replay regressed a confirmed version.');

$publicationRepository = $app->make(CommercePublicationRepository::class);
$listingPayload = [
    'title' => '已确认测试商品',
    'category_ref' => 'category-1',
    'skus' => [['sku_ref' => 'sku-1', 'price' => 19.9, 'inventory' => 50]],
    'description' => '只使用已确认商品资料生成的上架草稿。',
];
$publication = $publicationRepository->createDraft(
    $merchantId,
    (int) $connection['id'],
    (int) $confirmedDossier['id'],
    'draft',
    'publish-request-1',
    $listingPayload
);
$publicationReplay = $publicationRepository->createDraft(
    $merchantId,
    (int) $connection['id'],
    (int) $confirmedDossier['id'],
    'draft',
    'publish-request-1',
    $listingPayload
);
$assert((int) $publication['id'] === (int) $publicationReplay['id'], 'Listing draft replay created a duplicate.');
$assertThrows(
    static fn () => $publicationRepository->createDraft(
        $merchantId,
        (int) $connection['id'],
        (int) $confirmedDossier['id'],
        'draft',
        'publish-secret-rejection',
        $listingPayload + ['access_token' => 'must-never-be-stored']
    ),
    'Listing business payload accepted an access token.'
);
$preflightPublication = $publicationRepository->createDraft(
    $merchantId,
    (int) $connection['id'],
    (int) $confirmedDossier['id'],
    'draft',
    'publish-request-preflight-processor',
    $listingPayload
);
$preflightPublisher = new class implements ListingPublisherInterface {
    public array $receivedListing = [];

    public function preflight(int $merchantId, int $connectionId, array $listing): array
    {
        $this->receivedListing = $listing;
        return [
            'status' => 'passed',
            'errors' => [],
            'normalized_payload_hash' => (string) $listing['normalized_payload_hash'],
        ];
    }

    public function publish(int $merchantId, int $connectionId, array $listing): array
    {
        throw new RuntimeException('Preflight fixture must not publish.');
    }

    public function status(int $merchantId, int $connectionId, array $reference): array
    {
        throw new RuntimeException('Preflight fixture must not read status.');
    }
};
$preflightProcessor = new CommercePublicationPreflightProcessor(
    $publicationRepository,
    $connectionRepository,
    $preflightPublisher,
    $sanitizer
);
$preflightResult = $preflightProcessor->process($merchantId, (int) $preflightPublication['id']);
$assert(
    $preflightResult['status'] === 'ready_to_confirm'
    && (string) ($preflightPublisher->receivedListing['client_request_id'] ?? '') === 'publish-request-preflight-processor'
    && hash_equals(
        (string) $preflightPublication['normalized_payload_hash'],
        (string) ($preflightPublisher->receivedListing['normalized_payload_hash'] ?? '')
    ),
    'Dynamic preflight did not bind the immutable Studio draft identity.'
);

$mismatchPublication = $publicationRepository->createDraft(
    $merchantId,
    (int) $connection['id'],
    (int) $confirmedDossier['id'],
    'draft',
    'publish-request-preflight-mismatch',
    $listingPayload
);
$mismatchPublisher = new class implements ListingPublisherInterface {
    public function preflight(int $merchantId, int $connectionId, array $listing): array
    {
        return [
            'status' => 'passed',
            'errors' => [],
            'normalized_payload_hash' => str_repeat('0', 64),
        ];
    }

    public function publish(int $merchantId, int $connectionId, array $listing): array
    {
        throw new RuntimeException('Preflight fixture must not publish.');
    }

    public function status(int $merchantId, int $connectionId, array $reference): array
    {
        throw new RuntimeException('Preflight fixture must not read status.');
    }
};
$mismatchResult = (new CommercePublicationPreflightProcessor(
    $publicationRepository,
    $connectionRepository,
    $mismatchPublisher,
    $sanitizer
))->process($merchantId, (int) $mismatchPublication['id']);
$assert(
    $mismatchResult['status'] === 'preflight_failed'
    && $mismatchResult['last_error_code'] === 'preflight_payload_changed',
    'A preflight result for another payload opened the publish gate.'
);
$preflighted = $publicationRepository->recordPreflight($merchantId, (int) $publication['id'], true, [
    'passed' => true,
    'provider_message' => 'ok',
    'access_token' => 'must-be-redacted',
]);
$assert($preflighted['status'] === 'ready_to_confirm', 'Successful preflight did not reach explicit confirmation.');
$assert(($preflighted['preflight']['access_token'] ?? '') === '[REDACTED]', 'Stored preflight evidence retained a secret.');
$assertThrows(
    static fn () => $publicationRepository->confirmAndQueue(
        $merchantId,
        (int) $publication['id'],
        $merchantUserId,
        '2026-08-30 12:00:05',
        false
    ),
    'L2 publication accepted a non-explicit confirmation.'
);
$queuedPublication = $publicationRepository->confirmAndQueue(
    $merchantId,
    (int) $publication['id'],
    $merchantUserId,
    '2026-08-30 12:00:05',
    true,
    '2026-08-30 12:00:05'
);
$assert($queuedPublication['status'] === 'submitting', 'Confirmed listing was not queued for controlled submission.');
$claimedPublication = $publicationRepository->claimNext('2026-08-30 12:00:06');
$assert((int) ($claimedPublication['id'] ?? 0) === (int) $publication['id'], 'Listing worker did not claim the confirmed publication.');
$unknownPublication = $publicationRepository->markResultUnknown(
    $merchantId,
    (int) $publication['id'],
    'platform-request-1',
    '提交响应中断，结果待回读。',
    '2026-08-30 12:00:07'
);
$assert($unknownPublication['status'] === 'result_unknown', 'Ambiguous platform write was not preserved as result_unknown.');
$assert($publicationRepository->claimNext('2026-08-30 12:00:08') === null, 'Unknown platform write was blindly retried.');
$listedPublication = $publicationRepository->reconcile(
    $merchantId,
    (int) $publication['id'],
    'listed',
    'platform-request-1',
    'external-listing-1',
    ['source' => 'official_status_readback'],
    '2026-08-30 12:00:09'
);
$assert($listedPublication['status'] === 'listed', 'Official readback did not reconcile the unknown publication.');
$assert(count($publicationRepository->events($merchantId, (int) $publication['id'])) >= 5, 'Publication audit event chain is incomplete.');

$processorPublication = $publicationRepository->createDraft(
    $merchantId,
    (int) $connection['id'],
    (int) $confirmedDossier['id'],
    'draft',
    'publish-request-processor',
    $listingPayload
);
$publicationRepository->recordPreflight($merchantId, (int) $processorPublication['id'], true, ['passed' => true]);
$publicationRepository->confirmAndQueue(
    $merchantId,
    (int) $processorPublication['id'],
    $merchantUserId,
    '2026-08-30 12:00:09',
    true,
    '2026-08-30 12:00:09'
);
$claimedProcessorPublication = $publicationRepository->claimNext('2026-08-30 12:00:10');
$fakePublisher = new class implements ListingPublisherInterface {
    public int $calls = 0;

    public function preflight(int $merchantId, int $connectionId, array $listing): array
    {
        return [
            'status' => 'passed',
            'errors' => [],
            'normalized_payload_hash' => (string) $listing['normalized_payload_hash'],
        ];
    }

    public function publish(int $merchantId, int $connectionId, array $listing): array
    {
        $this->calls++;
        return [
            'external_listing_id' => 'mock-listing-processor',
            'status' => 'listed',
            'request_id' => 'mock-request-processor',
        ];
    }

    public function status(int $merchantId, int $connectionId, array $reference): array
    {
        return [
            'external_listing_id' => (string) ($reference['external_listing_id'] ?? ''),
            'status' => 'listed',
        ];
    }
};
$publicationProcessor = new CommercePublicationProcessor(
    $publicationRepository,
    $connectionRepository,
    $fakePublisher,
    $sanitizer
);
$processedPublication = $publicationProcessor->process((array) $claimedProcessorPublication, '2026-08-30 12:00:11');
$assert($processedPublication['status'] === 'listed', 'Publication processor did not reconcile the mock platform terminal state.');
$assert($fakePublisher->calls === 1, 'Publication processor retried a platform write inside one processing attempt.');

$permissionPendingConnection = $connectionRepository->begin($merchantId, 'connect-permission-failure');
$permissionConnection = $connectionRepository->activate(
    $merchantId,
    (int) $permissionPendingConnection['id'],
    'external-shop-permission-failure',
    '权限变化测试店铺',
    ['product.read', 'product.write'],
    'permission-access-token',
    'permission-refresh-token',
    '2099-09-30 00:00:00'
);
$permissionEpoch = (int) $permissionConnection['connection_epoch'];
$permissionPublication = $publicationRepository->createDraft(
    $merchantId,
    (int) $permissionConnection['id'],
    (int) $confirmedDossier['id'],
    'draft',
    'publish-request-permission-failure',
    $listingPayload
);
$publicationRepository->recordPreflight($merchantId, (int) $permissionPublication['id'], true, ['passed' => true]);
$publicationRepository->confirmAndQueue(
    $merchantId,
    (int) $permissionPublication['id'],
    $merchantUserId,
    '2026-08-30 12:00:11',
    true,
    '2026-08-30 12:00:11'
);
$claimedPermissionPublication = $publicationRepository->claimNext('2026-08-30 12:00:12');
$permissionPublisher = new class implements ListingPublisherInterface {
    public function preflight(int $merchantId, int $connectionId, array $listing): array
    {
        return [
            'status' => 'passed',
            'errors' => [],
            'normalized_payload_hash' => (string) $listing['normalized_payload_hash'],
        ];
    }

    public function publish(int $merchantId, int $connectionId, array $listing): array
    {
        throw new CommercePlatformOperationException(
            'permission_denied',
            '当前店铺权限不足，请重新授权。',
            false,
            false,
            'permission-request-1'
        );
    }

    public function status(int $merchantId, int $connectionId, array $reference): array
    {
        return [
            'external_listing_id' => (string) ($reference['external_listing_id'] ?? ''),
            'status' => 'rejected',
        ];
    }
};
$permissionProcessor = new CommercePublicationProcessor(
    $publicationRepository,
    $connectionRepository,
    $permissionPublisher,
    $sanitizer
);
$permissionFailureThrown = false;
try {
    $permissionProcessor->process((array) $claimedPermissionPublication, '2026-08-30 12:00:13');
} catch (CommercePlatformOperationException $exception) {
    $permissionFailureThrown = $exception->errorCode() === 'permission_denied';
}
$assert($permissionFailureThrown, 'Structured platform permission failure was not propagated to the worker boundary.');
$permissionPublicationAfter = $publicationRepository->publication($merchantId, (int) $permissionPublication['id']);
$assert(
    $permissionPublicationAfter['status'] === 'preflight_failed'
    && $permissionPublicationAfter['last_error_code'] === 'permission_denied',
    'Deterministic platform permission rejection was misclassified as an unknown write result.'
);
$permissionConnectionAfter = $connectionRepository->connection($merchantId, (int) $permissionConnection['id']);
$assert(
    $permissionConnectionAfter['status'] === 'permission_changed'
    && (int) $permissionConnectionAfter['connection_epoch'] === $permissionEpoch + 1,
    'Platform permission failure did not invalidate the connection epoch.'
);
$permissionRaw = Db::name('commerce_shop_connections')->where('id', (int) $permissionConnection['id'])->find();
$assert(
    $permissionRaw['access_token_ciphertext'] === null && $permissionRaw['refresh_token_ciphertext'] === null,
    'Permission-changed connection retained encrypted shop tokens.'
);
$permissionReauthorization = $authorizationSessions->begin(
    $merchantId,
    $merchantUserId,
    (int) $permissionConnection['id'],
    '2026-08-30 12:00:14',
    '2026-08-30 12:05:14'
);
$assert(
    (int) $permissionReauthorization['connection_id'] === (int) $permissionConnection['id']
    && $connectionRepository->connection($merchantId, (int) $permissionConnection['id'])['status'] === 'auth_pending',
    'Permission-changed connection could not enter a fresh official authorization session.'
);

$stalePublication = $publicationRepository->createDraft(
    $merchantId,
    (int) $connection['id'],
    (int) $confirmedDossier['id'],
    'draft',
    'publish-request-stale',
    $listingPayload
);
$publicationRepository->recordPreflight($merchantId, (int) $stalePublication['id'], true, ['passed' => true]);
$publicationRepository->confirmAndQueue(
    $merchantId,
    (int) $stalePublication['id'],
    $merchantUserId,
    '2026-08-30 12:00:10',
    true,
    '2026-08-30 12:00:10'
);
$publicationRepository->claimNext('2026-08-30 12:00:11');
$assert($publicationRepository->recoverStale('2026-08-30 12:00:12', '2026-08-30 12:00:13') === 1, 'Interrupted platform write was not isolated for readback.');
$assert(
    $publicationRepository->publication($merchantId, (int) $stalePublication['id'])['status'] === 'result_unknown',
    'Interrupted platform write was incorrectly requeued.'
);
$reconciliationAttempts = (int) $publicationRepository->publication($merchantId, (int) $stalePublication['id'])['attempts'];
$claimedReconciliation = $publicationRepository->claimNextReconciliation('2026-08-30 12:00:13');
$assert(
    (int) ($claimedReconciliation['id'] ?? 0) === (int) $stalePublication['id'],
    'Unknown platform result was not claimed for readback.'
);
$reconciliationPublisher = new class implements ListingPublisherInterface {
    public int $statusCalls = 0;
    public array $lastReference = [];

    public function preflight(int $merchantId, int $connectionId, array $listing): array
    {
        throw new RuntimeException('Reconciliation fixture must not preflight.');
    }

    public function publish(int $merchantId, int $connectionId, array $listing): array
    {
        throw new RuntimeException('Reconciliation fixture must never resubmit.');
    }

    public function status(int $merchantId, int $connectionId, array $reference): array
    {
        $this->statusCalls++;
        $this->lastReference = $reference;
        if ($this->statusCalls === 1) {
            return ['status' => 'not_found', 'message' => '平台暂未找到原请求。'];
        }

        return [
            'status' => 'listed',
            'request_id' => 'readback-request-stale',
            'external_listing_id' => 'readback-listing-stale',
        ];
    }
};
$reconciliationProcessor = new CommercePublicationReconciliationProcessor(
    $publicationRepository,
    $connectionRepository,
    $states,
    $reconciliationPublisher,
    $sanitizer
);
$deferredPublication = $reconciliationProcessor->process((array) $claimedReconciliation, '2026-08-30 12:00:13');
$assert(
    $deferredPublication['status'] === 'result_unknown'
    && empty($deferredPublication['heartbeat_at'])
    && (int) $deferredPublication['attempts'] === $reconciliationAttempts
    && (string) ($reconciliationPublisher->lastReference['client_request_id'] ?? '') === 'publish-request-stale'
    && isset($reconciliationPublisher->lastReference['idempotency_key']),
    'Unknown-result readback was not deferred safely with the original request identity.'
);
$assert(
    $publicationRepository->claimNextReconciliation('2026-08-30 12:01:12') === null,
    'Deferred platform readback entered a hot loop.'
);
$staleReconciliation = $publicationRepository->claimNextReconciliation('2026-08-30 12:01:14');
$assert((int) ($staleReconciliation['id'] ?? 0) === (int) $stalePublication['id'], 'Deferred readback was not claimable after its delay.');
$assert(
    $publicationRepository->recoverStaleReconciliations('2026-08-30 12:01:15', '2026-08-30 12:01:16') === 1,
    'Interrupted status readback did not recover without resubmission.'
);
$recoveredReconciliation = $publicationRepository->claimNextReconciliation('2026-08-30 12:01:17');
$listedAfterReadback = $reconciliationProcessor->process((array) $recoveredReconciliation, '2026-08-30 12:01:17');
$assert(
    $listedAfterReadback['status'] === 'listed'
    && $listedAfterReadback['external_listing_id'] === 'readback-listing-stale'
    && (int) $listedAfterReadback['attempts'] === $reconciliationAttempts
    && $reconciliationPublisher->statusCalls === 2,
    'Recovered platform readback did not reach a terminal state without another publish attempt.'
);

$syncRepository->complete((int) $sync['id'], 25, '2026-08-30 12:00:06');
$completedSync = $syncRepository->run($merchantId, (int) $sync['id']);
$assert($completedSync['status'] === 'completed' && (int) $completedSync['record_count'] === 25, 'Sync did not reach a durable completed state.');
$assert($syncRepository->recoverStale('2099-01-01 00:00:00', '2099-01-01 00:00:01') === 0, 'Completed sync was requeued during recovery.');

$selectionPlanRepository = $app->make(CommerceSelectionPlanRepository::class);
$selectionPlan = $selectionPlanRepository->createVersion(
    $merchantId,
    $merchantUserId,
    (int) $connection['id'],
    'first-vertical-plan',
    1,
    '首个垂直选品计划',
    ['category-1'],
    ['shop_metrics'],
    $selectionPolicy,
    2
);
$selectionPlanReplay = $selectionPlanRepository->createVersion(
    $merchantId,
    $merchantUserId,
    (int) $connection['id'],
    'first-vertical-plan',
    1,
    '首个垂直选品计划',
    ['category-1'],
    ['shop_metrics'],
    $selectionPolicy,
    2
);
$assert((int) $selectionPlan['id'] === (int) $selectionPlanReplay['id'], 'Selection-plan version replay created a duplicate.');
$assertThrows(
    static fn () => $selectionPlanRepository->createVersion(
        $merchantId,
        $merchantUserId,
        (int) $connection['id'],
        'first-vertical-plan',
        1,
        '已篡改计划',
        ['category-1'],
        ['shop_metrics'],
        $selectionPolicy,
        2
    ),
    'Immutable selection-plan version accepted changed content.'
);
$selectionPlan = $selectionPlanRepository->activate($merchantId, (int) $selectionPlan['id']);
$assert($selectionPlan['status'] === 'active', 'Selection plan did not become active.');
$assertThrows(
    static fn () => $selectionPlanRepository->plan($otherMerchantId, (int) $selectionPlan['id']),
    'Selection plan crossed the merchant boundary.'
);

$selectionRuns = $app->make(CommerceSelectionRunRepository::class);
$selectionWindow = [
    'from' => '2026-08-23 00:00:00',
    'to' => '2026-08-30 00:00:00',
    'timezone' => 'Asia/Shanghai',
];
$selectionRun = $selectionRuns->queue(
    $merchantId,
    (int) $selectionPlan['id'],
    [(int) $snapshotTwo['id'], (int) $snapshot['id']],
    $selectionWindow,
    '2026-08-30 12:00:18'
);
$selectionRunReplay = $selectionRuns->queue(
    $merchantId,
    (int) $selectionPlan['id'],
    [(int) $snapshot['id'], (int) $snapshotTwo['id']],
    $selectionWindow,
    '2026-08-30 12:00:19'
);
$assert((int) $selectionRun['id'] === (int) $selectionRunReplay['id'], 'Selection-run idempotency depends on snapshot order.');
$assertThrows(
    static fn () => $selectionRuns->run($otherMerchantId, (int) $selectionRun['id']),
    'Selection run crossed the merchant boundary.'
);
$claimedSelection = $selectionRuns->claimNext('2026-08-30 12:00:20');
$assert((int) ($claimedSelection['id'] ?? 0) === (int) $selectionRun['id'], 'Selection worker did not claim the queued plan run.');
$assert($selectionRuns->recoverStale('2026-08-30 12:00:21', '2026-08-30 12:00:22') === 1, 'Interrupted selection run did not return to its checkpoint.');
$claimedSelection = $selectionRuns->claimNext('2026-08-30 12:00:23');
$assert((int) ($claimedSelection['attempts'] ?? 0) === 2, 'Recovered selection run did not preserve and increment attempts.');

$fakeSelectionProvider = new class((int) $snapshot['id'], (int) $snapshotTwo['id']) implements SelectionProviderInterface {
    public int $calls = 0;

    public function __construct(private readonly int $firstSnapshotId, private readonly int $secondSnapshotId)
    {
    }

    public function search(int $merchantId, int $connectionId, array $criteria): array
    {
        $this->calls++;
        $item = static function (int $snapshotId, string $recordId, float $trend, bool $legal): array {
            return [
                'snapshot_id' => $snapshotId,
                'source' => ['type' => 'official_api', 'dataset' => 'shop_metrics', 'record_id' => $recordId],
                'collected_at' => '2026-08-30 12:00:05',
                'metric_window' => [
                    'from' => '2026-08-23 00:00:00',
                    'to' => '2026-08-30 00:00:00',
                    'timezone' => 'Asia/Shanghai',
                ],
                'methodology' => 'deterministic mock features derived from immutable snapshots',
                'title' => '运行候选 ' . $recordId,
                'category_ref' => 'category-1',
                'metrics' => ['trend' => $trend],
                'evidence' => [[
                    'field' => 'metrics.trend',
                    'source_path' => 'trend',
                    'observed_at' => '2026-08-30 12:00:05',
                ]],
                'supply_status' => 'needs_supply',
                'features' => [
                    'store_fit' => ['value' => 0.8, 'evidence' => ['snapshot_id' => $snapshotId, 'field' => 'store_fit']],
                    'trend' => ['value' => $trend, 'evidence' => ['snapshot_id' => $snapshotId, 'field' => 'trend']],
                ],
                'gates' => ['legal_source' => $legal],
            ];
        };

        return [
            'items' => [
                $item($this->firstSnapshotId, 'ranking-record-1', 0.8, true),
                $item($this->secondSnapshotId, 'ranking-record-2', 0.9, false),
            ],
            'next_cursor' => null,
        ];
    }

    public function detail(int $merchantId, int $connectionId, string $externalProductId): array
    {
        return [];
    }
};
$selectionProcessor = new CommerceSelectionProcessor(
    $selectionRuns,
    $selectionPlanRepository,
    $evidenceRepository,
    $selectionScorer,
    $fakeSelectionProvider,
    $sanitizer
);
$processedSelection = $selectionProcessor->process((array) $claimedSelection, 5);
$assert(
    $processedSelection === ['status' => 'review_required', 'candidate_count' => 2, 'rejected_count' => 1, 'pages' => 1],
    'Selection processor did not persist eligible and rejected evidence deterministically.'
);
$assert($fakeSelectionProvider->calls === 1, 'Selection processor made an unexpected number of provider reads.');
$selectionCandidateRows = Db::name('commerce_selection_candidates')
    ->where('selection_run_id', (int) $selectionRun['id'])
    ->order('id', 'asc')
    ->select()
    ->toArray();
$assert(count($selectionCandidateRows) === 2, 'Selection processor did not attach every candidate to its run.');
$assert(
    array_values(array_unique(array_column($selectionCandidateRows, 'status'))) === ['needs_supply', 'rejected'],
    'Selection hard-gate outcome was not preserved on candidate state.'
);
$completedSelection = $selectionRuns->completeReview($merchantId, (int) $selectionRun['id'], '2026-08-30 12:00:24');
$assert($completedSelection['status'] === 'completed', 'Merchant selection review did not reach a durable completed state.');

$obsoleteSelectionRun = $selectionRuns->queue(
    $merchantId,
    (int) $selectionPlan['id'],
    [(int) $snapshot['id'], (int) $snapshotTwo['id']],
    [
        'from' => '2026-08-30 00:00:00',
        'to' => '2026-08-31 00:00:00',
        'timezone' => 'Asia/Shanghai',
    ],
    '2026-09-01 00:00:00'
);

$processorSyncKey = $idempotency->syncKey(
    $merchantId,
    (int) $connection['id'],
    (int) $connection['connection_epoch'],
    'shop_catalog',
    ['from' => '2026-08-30 00:00:00', 'to' => '2026-08-30 12:00:00'],
    null
);
$processorSync = $syncRepository->queue(
    $merchantId,
    (int) $connection['id'],
    'shop_catalog',
    '2026-08-30 00:00:00',
    '2026-08-30 12:00:00',
    $processorSyncKey,
    '2026-08-30 12:00:16'
);
$claimedProcessorSync = $syncRepository->claimNext('2026-08-30 12:00:17');
$fakeReader = new class implements ShopDataReaderInterface {
    public int $calls = 0;

    public function readPage(
        int $merchantId,
        int $connectionId,
        string $dataset,
        array $window,
        array $checkpoint,
    ): array {
        $this->calls++;
        $page = (int) ($checkpoint['page'] ?? 1);

        return [
            'records' => [[
                'source_record_id' => 'catalog-record-' . $page,
                'collected_at' => '2026-08-30 12:00:' . (20 + $page),
                'record' => ['page' => $page, 'product_ref' => 'product-' . $page],
                'provenance' => [['provider' => 'mock_official_reader', 'method' => 'contract_test']],
            ]],
            'next_checkpoint' => ['page' => $page + 1],
            'complete' => $page >= 2,
        ];
    }
};
$syncProcessor = new CommerceSyncProcessor(
    $syncRepository,
    $evidenceRepository,
    $connectionRepository,
    $fakeReader,
    $sanitizer
);
$processedSync = $syncProcessor->process((array) $claimedProcessorSync, 5);
$assert($processedSync === ['status' => 'completed', 'record_count' => 2, 'pages' => 2], 'Sync processor did not persist and finish both mock pages.');
$assert($fakeReader->calls === 2, 'Sync processor made an unexpected number of provider reads.');
$assert(
    (int) Db::name('commerce_data_snapshots')->where('sync_run_id', (int) $processorSync['id'])->count() === 2,
    'Sync processor did not persist every immutable page record.'
);
$assert(
    trim((string) Db::name('commerce_shop_connections')->where('id', (int) $connection['id'])->value('last_synced_at')) !== '',
    'Completed sync did not advance the current connection freshness marker.'
);

$expiredPendingConnection = $connectionRepository->begin($merchantId, 'connect-expired-sync');
$expiredConnection = $connectionRepository->activate(
    $merchantId,
    (int) $expiredPendingConnection['id'],
    'external-shop-expired-sync',
    '授权过期测试店铺',
    ['product.read'],
    'expired-sync-access-token',
    'expired-sync-refresh-token',
    '2099-09-30 00:00:00'
);
$expiredEpoch = (int) $expiredConnection['connection_epoch'];
$expiredSyncKey = $idempotency->syncKey(
    $merchantId,
    (int) $expiredConnection['id'],
    $expiredEpoch,
    'shop_products',
    ['from' => '2026-08-30 00:00:00', 'to' => '2026-08-30 12:00:00'],
    'authorization-expired'
);
$expiredSync = $syncRepository->queue(
    $merchantId,
    (int) $expiredConnection['id'],
    'shop_products',
    '2026-08-30 00:00:00',
    '2026-08-30 12:00:00',
    $expiredSyncKey,
    '2026-08-30 12:00:25'
);
$claimedExpiredSync = $syncRepository->claimNext('2026-08-30 12:00:26');
$expiredReader = new class implements ShopDataReaderInterface {
    public function readPage(
        int $merchantId,
        int $connectionId,
        string $dataset,
        array $window,
        array $checkpoint,
    ): array {
        throw new CommercePlatformOperationException(
            'authorization_expired',
            '店铺授权已失效，请重新连接店铺。',
            false,
            false,
            'expired-sync-request-1'
        );
    }
};
$expiredSyncProcessor = new CommerceSyncProcessor(
    $syncRepository,
    $evidenceRepository,
    $connectionRepository,
    $expiredReader,
    $sanitizer
);
$expiredFailureThrown = false;
try {
    $expiredSyncProcessor->process((array) $claimedExpiredSync, 1);
} catch (CommercePlatformOperationException $exception) {
    $expiredFailureThrown = $exception->errorCode() === 'authorization_expired';
}
$assert($expiredFailureThrown, 'Structured authorization expiry was not propagated to the worker boundary.');
$expiredSyncAfter = $syncRepository->run($merchantId, (int) $expiredSync['id']);
$assert(
    $expiredSyncAfter['status'] === 'failed' && $expiredSyncAfter['error_code'] === 'authorization_expired',
    'Authorization expiry was reduced to a generic provider failure.'
);
$expiredConnectionAfter = $connectionRepository->connection($merchantId, (int) $expiredConnection['id']);
$assert(
    $expiredConnectionAfter['status'] === 'expired'
    && (int) $expiredConnectionAfter['connection_epoch'] === $expiredEpoch + 1,
    'Authorization expiry did not stop the connection and invalidate its epoch.'
);
$expiredRaw = Db::name('commerce_shop_connections')->where('id', (int) $expiredConnection['id'])->find();
$assert(
    $expiredRaw['access_token_ciphertext'] === null && $expiredRaw['refresh_token_ciphertext'] === null,
    'Expired connection retained encrypted shop tokens.'
);
$expiredReplay = $connectionRepository->markAuthorizationIssue(
    $merchantId,
    (int) $expiredConnection['id'],
    'expired',
    'authorization_expired',
    '店铺授权已失效，请重新连接店铺。'
);
$assert(
    (int) $expiredReplay['connection_epoch'] === $expiredEpoch + 1,
    'Repeated authorization-expired reconciliation invalidated the epoch more than once.'
);

$obsoleteSyncKey = $idempotency->syncKey(
    $merchantId,
    (int) $connection['id'],
    (int) $connection['connection_epoch'],
    'shop_products',
    ['from' => '2026-08-30 00:00:00', 'to' => '2026-08-30 12:00:00'],
    null
);
$obsoleteSync = $syncRepository->queue(
    $merchantId,
    (int) $connection['id'],
    'shop_products',
    '2026-08-30 00:00:00',
    '2026-08-30 12:00:00',
    $obsoleteSyncKey,
    '2026-09-01 00:00:00'
);
$obsoletePublication = $publicationRepository->createDraft(
    $merchantId,
    (int) $connection['id'],
    (int) $confirmedDossier['id'],
    'draft',
    'publish-request-obsolete-epoch',
    $listingPayload
);
$publicationRepository->recordPreflight($merchantId, (int) $obsoletePublication['id'], true, ['passed' => true]);
$publicationRepository->confirmAndQueue(
    $merchantId,
    (int) $obsoletePublication['id'],
    $merchantUserId,
    '2026-08-30 12:00:14',
    true,
    '2026-09-01 00:00:00'
);

$revoked = $connectionRepository->revoke($merchantId, (int) $connection['id']);
$assert($revoked['status'] === 'revoked', 'Connection did not become revoked.');
$assert(
    (int) $revoked['connection_epoch'] === (int) $connection['connection_epoch'] + 1,
    'Revoking a shop connection did not invalidate its old authorization epoch.'
);
$assert($syncRepository->failObsoleteEpochs('2026-08-30 12:00:15') === 1, 'Old-epoch sync was not stopped after revocation.');
$assert(
    $syncRepository->run($merchantId, (int) $obsoleteSync['id'])['status'] === 'failed',
    'Old-epoch sync remained runnable after revocation.'
);
$assert($selectionRuns->failObsolete('2026-08-30 12:00:15') === 1, 'Old-epoch selection run was not stopped after revocation.');
$assert(
    $selectionRuns->run($merchantId, (int) $obsoleteSelectionRun['id'])['status'] === 'failed',
    'Old-epoch selection run remained active after revocation.'
);
$assert(
    $publicationRepository->invalidateObsoleteEpochs('2026-08-30 12:00:15') === 1,
    'Unstarted old-epoch publication was not returned to preflight.'
);
$assert(
    $publicationRepository->publication($merchantId, (int) $obsoletePublication['id'])['status'] === 'preflight_failed',
    'Old-epoch publication remained submit-ready after revocation.'
);
$assert($publicationRepository->claimNext('2026-09-01 00:00:01') === null, 'Revoked shop publication could still be claimed.');
$revokedRaw = Db::name('commerce_shop_connections')->where('id', (int) $connection['id'])->find();
$assert($revokedRaw['access_token_ciphertext'] === null && $revokedRaw['refresh_token_ciphertext'] === null, 'Revocation retained encrypted shop tokens.');
$assertThrows(
    static fn () => $connectionRepository->accessToken($merchantId, (int) $connection['id']),
    'Revoked connection still returned an access token.'
);

echo "Commerce foundation contracts completed successfully.\n";
