<?php

declare(strict_types=1);

use think\facade\Db;

$databasePath = trim((string) getenv('PHP_DB_DATABASE'));
if ($databasePath === '') {
    throw new RuntimeException('Commerce HTTP contracts require the isolated SQLite database.');
}
$argv[1] = $databasePath;
require __DIR__ . '/support/prepare_ui_acceptance_database.php';

$root = dirname(__DIR__);
$merchantId = (int) Db::name('merchants')->where('slug', 'test-merchant')->value('id');
$dossierId = (int) Db::name('commerce_product_dossiers')->where('merchant_id', $merchantId)->where('status', 'confirmed')->value('id');
$draftDossierId = (int) Db::name('commerce_product_dossiers')->where('merchant_id', $merchantId)->where('status', 'draft')->value('id');
$connectionId = (int) Db::name('commerce_shop_connections')->where('merchant_id', $merchantId)->where('status', 'active')->value('id');
$readyPublicationId = (int) Db::name('commerce_listing_publications')->where('merchant_id', $merchantId)->where('status', 'ready_to_confirm')->value('id');
$matchedCandidateId = (int) Db::name('commerce_selection_candidates')->where('merchant_id', $merchantId)->where('status', 'supply_matched')->value('id');
$originalSupplyId = (int) Db::name('commerce_supply_items')->where('merchant_id', $merchantId)->where('supply_ref', 'ui-authorized-supply')->where('supply_version', '2026-08-30')->value('id');
$replacementSupplyId = (int) Db::name('commerce_supply_items')->where('merchant_id', $merchantId)->where('supply_ref', 'ui-authorized-supply')->where('supply_version', '2026-08-30-v2')->value('id');
$pendingSupplyId = (int) Db::name('commerce_supply_items')->where('merchant_id', $merchantId)->where('supply_ref', 'ui-pending-supply')->value('id');
if ($merchantId <= 0 || $dossierId <= 0 || $draftDossierId <= 0 || $connectionId <= 0 || $readyPublicationId <= 0
    || $matchedCandidateId <= 0 || $originalSupplyId <= 0 || $replacementSupplyId <= 0 || $pendingSupplyId <= 0) {
    throw new RuntimeException('Commerce HTTP fixture is incomplete.');
}

$socket = @stream_socket_server('tcp://127.0.0.1:0', $socketError, $socketMessage);
if (!is_resource($socket)) {
    throw new RuntimeException('Unable to reserve a local HTTP port: ' . $socketMessage);
}
$address = (string) stream_socket_get_name($socket, false);
fclose($socket);
$port = (int) substr(strrchr($address, ':'), 1);
$baseUrl = 'http://127.0.0.1:' . $port;
$cookieJar = tempnam(sys_get_temp_dir(), 'commerce-http-cookie-');
$stdoutFile = tempnam(sys_get_temp_dir(), 'commerce-http-server-out-');
$stderrFile = tempnam(sys_get_temp_dir(), 'commerce-http-server-err-');
if ($cookieJar === false || $stdoutFile === false || $stderrFile === false) {
    throw new RuntimeException('Unable to allocate isolated HTTP test files.');
}

$pipes = [];
$server = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root . '/public', $root . '/public/router.php'],
    [
        0 => ['pipe', 'r'],
        1 => ['file', $stdoutFile, 'w'],
        2 => ['file', $stderrFile, 'w'],
    ],
    $pipes,
    $root,
);
if (!is_resource($server)) {
    throw new RuntimeException('Unable to start the isolated Studio HTTP server.');
}
if (isset($pipes[0]) && is_resource($pipes[0])) {
    fclose($pipes[0]);
}

$request = static function (string $method, string $path, ?array $form = null, bool $follow = true) use ($baseUrl, $cookieJar): array {
    $handle = curl_init($baseUrl . $path);
    if ($handle === false) {
        throw new RuntimeException('Unable to initialize the HTTP client.');
    }
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_COOKIEJAR => $cookieJar,
        CURLOPT_COOKIEFILE => $cookieJar,
        CURLOPT_HTTPHEADER => ['Accept: text/html,application/json'],
    ]);
    if ($form !== null) {
        $multipart = false;
        foreach ($form as $value) {
            if ($value instanceof CURLFile) {
                $multipart = true;
                break;
            }
        }
        curl_setopt($handle, CURLOPT_POST, true);
        curl_setopt($handle, CURLOPT_POSTFIELDS, $multipart ? $form : http_build_query($form));
        curl_setopt($handle, CURLOPT_HTTPHEADER, $multipart
            ? ['Accept: text/html,application/json']
            : ['Accept: text/html,application/json', 'Content-Type: application/x-www-form-urlencoded']);
    } elseif ($method !== 'GET') {
        curl_setopt($handle, CURLOPT_CUSTOMREQUEST, $method);
    }
    $raw = curl_exec($handle);
    if (!is_string($raw)) {
        throw new RuntimeException('HTTP request failed: ' . curl_error($handle));
    }
    $result = [
        'status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
        'url' => (string) curl_getinfo($handle, CURLINFO_EFFECTIVE_URL),
        'body' => substr($raw, (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE)),
    ];
    return $result;
};
$csrf = static function (string $html): string {
    if (preg_match('/<meta\s+name="csrf-token"\s+content="([^"]*)"/i', $html, $matches) !== 1
        && preg_match('/<input[^>]+name="_token"[^>]+value="([^"]*)"/i', $html, $matches) !== 1) {
        throw new RuntimeException('HTTP response is missing its CSRF token.');
    }

    return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
};
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$selectionCsvFile = null;
try {
    $ready = false;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $probe = @file_get_contents($baseUrl . '/login');
        if (is_string($probe) && str_contains($probe, '商家登录')) {
            $ready = true;
            break;
        }
        usleep(100000);
    }
    if (!$ready) {
        $serverOutput = trim(
            (string) file_get_contents($stdoutFile) . "\n" . (string) file_get_contents($stderrFile)
        );
        $serverOutput = preg_replace(
            '/(?i)(authorization|password|secret|token)(\s*[:=]\s*)\S+/',
            '$1$2[redacted]',
            $serverOutput
        ) ?? $serverOutput;
        throw new RuntimeException(
            'Isolated Studio HTTP server did not become ready.'
            . ($serverOutput !== '' ? ' Server output: ' . mb_strimwidth($serverOutput, 0, 1200, '...') : '')
        );
    }

    $loginPage = $request('GET', '/login');
    $login = $request('POST', '/login', [
        '_token' => $csrf($loginPage['body']),
        'email' => 'merchant@example.test',
        'password' => 'TestOnly!2026',
        'return_to' => '/workspace',
    ]);
    $assert(
        $login['status'] === 200 && str_contains($login['url'], '/workspace'),
        'Merchant login did not reach the commerce workspace (status=' . $login['status']
            . ', path=' . (string) parse_url($login['url'], PHP_URL_PATH) . ').'
    );

    $pages = [
        '/workspace' => '好素材，从一件商品开始',
        '/workspace/commerce/overview' => '从经营信号到可确认上架',
        '/workspace/commerce/connections' => '连接官方店铺，或导入有权使用的选品数据',
        '/workspace/commerce/plans' => '先定义边界，再让系统找机会',
        '/workspace/commerce/candidates' => '排行只代表机会，不代表可以直接卖',
        '/workspace/commerce/supplies' => '只登记真实可履约的货源',
        '/workspace/commerce/dossiers' => '先核对硬事实，再确认对外表达',
        '/workspace/commerce/listings' => '预检通过后，由商家确认每一次提交',
    ];
    $pageBodies = [];
    foreach ($pages as $path => $heading) {
        $page = $request('GET', $path);
        $assert(
            $page['status'] === 200 && str_contains($page['body'], $heading),
            "Commerce page failed: {$path} (status={$page['status']}, body="
                . mb_strimwidth(trim(strip_tags($page['body'])), 0, 240, '') . ')'
        );
        foreach (['test-only-access-token', 'test-only-refresh-token', 'access_token_ciphertext', 'idempotency_key'] as $forbidden) {
            $assert(!str_contains($page['body'], $forbidden), "Commerce page exposed internal data: {$path}");
        }
        $pageBodies[$path] = $page['body'];
    }

    $candidatePage = $pageBodies['/workspace/commerce/candidates'];
    $assert(!str_contains($candidatePage, '未完成资质核对的测试货源')
        && str_contains($candidatePage, '更换货源版本')
        && str_contains($candidatePage, '2026-08-30-v2')
        && preg_match('/<option value="' . $originalSupplyId . '" selected>/', $candidatePage) === 1,
        'Candidate page exposed pending supply or lost verified rematching/current-version selection.');
    $blockedPendingMatch = $request('POST', '/workspace/commerce/candidates/' . $matchedCandidateId . '/match-supply', [
        '_token' => $csrf($candidatePage),
        'supply_item_id' => $pendingSupplyId,
    ]);
    $assert($blockedPendingMatch['status'] === 200
        && str_contains($blockedPendingMatch['body'], '只有资质已核对或已确认无需额外资质')
        && (int) Db::name('commerce_selection_candidates')->where('id', $matchedCandidateId)->value('matched_supply_item_id') === $originalSupplyId,
        'HTTP matching path accepted a pending-qualified supply or changed the durable match.');
    $updatedMatch = $request('POST', '/workspace/commerce/candidates/' . $matchedCandidateId . '/match-supply', [
        '_token' => $csrf($blockedPendingMatch['body']),
        'supply_item_id' => $replacementSupplyId,
    ]);
    $assert($updatedMatch['status'] === 200
        && str_contains($updatedMatch['body'], '已核对货源版本已匹配')
        && (int) Db::name('commerce_selection_candidates')->where('id', $matchedCandidateId)->value('matched_supply_item_id') === $replacementSupplyId
        && (int) Db::name('commerce_product_dossiers')->where('id', $dossierId)->value('supply_item_id') === $originalSupplyId,
        'HTTP matching path could not replace a verified supply without mutating an existing dossier.');

    $template = $request('GET', '/workspace/commerce/connections/selection-template');
    $assert($template['status'] === 200
        && str_starts_with($template['body'], "\xEF\xBB\xBF记录编号,商品名称,类目标识,类目可经营"),
        'Merchant selection template was not downloadable in the Studio schema.');
    $selectionCsvFile = tempnam(sys_get_temp_dir(), 'commerce-selection-upload-');
    if ($selectionCsvFile === false) {
        throw new RuntimeException('Unable to allocate merchant selection upload fixture.');
    }
    file_put_contents(
        $selectionCsvFile,
        "\xEF\xBB\xBF记录编号,商品名称,类目标识,类目可经营,市场需求评分,竞争空间评分,店铺匹配度评分,统计开始,统计结束,采集时间\r\n"
        . "http-dress-001,HTTP 验证连衣裙,女装-连衣裙,是,80,70,75,2026-08-20 00:00:00,2026-08-27 23:59:59,2026-08-28 09:00:00\r\n"
    );
    $connectionsPage = $pageBodies['/workspace/commerce/connections'];
    $fileImport = $request('POST', '/workspace/commerce/connections/import-selection-data', [
        '_token' => $csrf($connectionsPage),
        'source_label' => 'HTTP 合同测试授权数据',
        'methodology' => '三项评分来自同一时间窗，并按 0–100 归一化。',
        'authorization_confirmed' => '1',
        'selection_file' => new CURLFile($selectionCsvFile, 'text/csv', 'selection-data.csv'),
    ]);
    $fileConnectionId = (int) Db::name('commerce_shop_connections')
        ->where('merchant_id', $merchantId)
        ->where('platform', 'merchant_file')
        ->value('id');
    $assert($fileImport['status'] === 200
        && str_contains($fileImport['body'], '授权数据已导入，可以在选品计划中使用。')
        && $fileConnectionId > 0
        && (int) Db::name('commerce_data_snapshots')->where('connection_id', $fileConnectionId)->count() === 1,
        'Multipart merchant selection import did not reach the immutable snapshot path.');
    // A creation home must never reveal another merchant's or a hidden task's subject.
    $sourceJob = Db::name('generation_jobs')->where('merchant_id', $merchantId)->where('platform', '<>', 'free')->find();
    $sourceBrief = Db::name('skus')->where('id', $sourceJob['sku_id'])->find();
    $now = date('Y-m-d H:i:s');
    $otherMerchantId = Db::name('merchants')->insertGetId(['name'=>'Other tenant', 'slug'=>'home-other-tenant', 'status'=>'active', 'created_at'=>$now, 'updated_at'=>$now]);
    unset($sourceBrief['id']);
    $sourceBrief['merchant_id'] = $otherMerchantId;
    $sourceBrief['sku_code'] = 'HOME-OTHER-TENANT';
    $sourceBrief['name'] = 'NEVER-EXPOSE-OTHER-TENANT';
    $otherSkuId = Db::name('skus')->insertGetId($sourceBrief);
    unset($sourceJob['id']);
    $sourceJob['merchant_id'] = $otherMerchantId;
    $sourceJob['sku_id'] = $otherSkuId;
    $sourceJob['job_no'] = 'HOME-OTHER-TENANT';
    $sourceJob['client_submission_id'] = 'home_other_tenant_fixture';
    Db::name('generation_jobs')->insert($sourceJob);
    $tenantHome = $request('GET', '/workspace');
    $assert(!str_contains($tenantHome['body'], 'NEVER-EXPOSE-OTHER-TENANT'), 'Creation home leaked another tenant subject.');
    $sourceBrief['merchant_id'] = $merchantId;
    $sourceBrief['sku_code'] = 'HOME-HIDDEN';
    $sourceBrief['name'] = 'NEVER-EXPOSE-HIDDEN-TASK';
    $hiddenSkuId = Db::name('skus')->insertGetId($sourceBrief);
    $sourceJob['merchant_id'] = $merchantId;
    $sourceJob['sku_id'] = $hiddenSkuId;
    $sourceJob['job_no'] = 'HOME-HIDDEN';
    $sourceJob['client_submission_id'] = 'home_hidden_fixture';
    $sourceJob['merchant_hidden_at'] = $now;
    Db::name('generation_jobs')->insert($sourceJob);
    $tenantHome = $request('GET', '/workspace');
    $assert(!str_contains($tenantHome['body'], 'NEVER-EXPOSE-HIDDEN-TASK'), 'Creation home revived a hidden task.');
    preg_match_all('~href="(/workspace/jobs\#job-(\d+))"~', $tenantHome['body'], $recentLinks, PREG_SET_ORDER);
    $assert(count($recentLinks) > 0, 'Creation home has no actionable recent suite result.');
    foreach ($recentLinks as $recentLink) {
        $worksPage = $request('GET', $recentLink[1]);
        $assert($worksPage['status'] === 200 && str_contains($worksPage['body'], 'id="job-' . $recentLink[2] . '"'),
            'A recent suite result could not be located on the works page.');
    }
    $invalidBrief = $request('POST', '/workspace/generate/brief', ['_token'=>$csrf($tenantHome['body']), 'brief_id'=>0, 'name'=>'需要保留的未保存商品', 'category'=>'本地测试', 'confirmed_facts'=>'']);
    $assert(str_contains($invalidBrief['url'], 'new=1') && str_contains($invalidBrief['body'], 'value="需要保留的未保存商品"')
        && str_contains($invalidBrief['body'], '上次未保存的文字已保留'), 'Rejected new product lost its entered text or selected an unrelated product.');
    $assert((int) Db::name('skus')->where('name', '需要保留的未保存商品')->count() === 0, 'Rejected product was persisted.');
    $skuCount = (int) Db::name('skus')->where('merchant_id', $merchantId)->where('status', '<>', 'deleted')->count();
    $quotaPlanId = (int) Db::name('subscription_plans')->insertGetId([
        'code'=>'http-quota-fixture', 'name'=>'HTTP quota fixture', 'duration_days'=>1, 'price_credits'=>0,
        'status'=>'active', 'created_at'=>$now, 'updated_at'=>$now,
    ]);
    $subscriptionId = (int) Db::name('merchant_subscriptions')->insertGetId([
        'merchant_id'=>$merchantId, 'plan_id'=>$quotaPlanId, 'plan_code'=>'http-quota-fixture', 'plan_name'=>'HTTP quota fixture',
        'price_credits'=>0, 'starts_at'=>$now, 'expires_at'=>date('Y-m-d H:i:s', time()+86400),
        'status'=>'active', 'sku_limit'=>$skuCount, 'purchased_at'=>$now, 'created_at'=>$now,
    ]);
    try {
        $quotaBrief = $request('POST', '/workspace/generate/brief', ['_token'=>$csrf($invalidBrief['body']), 'brief_id'=>0,
            'name'=>'达到上限仍保留商品', 'category'=>'保留分类', 'confirmed_facts'=>'这段已确认事实不能丢失', 'selling_points'=>'保留卖点']);
        $assert(str_contains($quotaBrief['url'], 'new=1') && str_contains($quotaBrief['body'], 'value="达到上限仍保留商品"')
            && str_contains($quotaBrief['body'], '这段已确认事实不能丢失') && str_contains($quotaBrief['body'], '保留卖点')
            && str_contains($quotaBrief['body'], '文字已保留'), 'A full product quota discarded the draft or left the new-product flow.');
        $assert((int) Db::name('skus')->where('merchant_id', $merchantId)->where('status', '<>', 'deleted')->count() === $skuCount,
            'Quota rejection wrote a product.');
    } finally {
        Db::name('merchant_subscriptions')->where('id', $subscriptionId)->delete();
        Db::name('subscription_plans')->where('id', $quotaPlanId)->delete();
    }
    echo "creation home isolation, recent-result destinations and validation/quota draft recovery: ok\n";

    $listingAfterImport = $request('GET', '/workspace/commerce/listings');
    $assert(!str_contains($listingAfterImport['body'], '商家授权文件 · 只读文件'),
        'Merchant file source appeared in the publication connection selector.');

    $dossierPage = $pageBodies['/workspace/commerce/dossiers'];
    $previousCopyVersion = (int) Db::name('commerce_product_dossiers')->where('id', $draftDossierId)->value('copy_version');
    $savedCopy = $request('POST', '/workspace/commerce/dossiers/' . $draftDossierId . '/copy', [
        '_token' => $csrf($dossierPage),
        'title' => '夏季轻盈吊带连衣裙',
        'short_title' => '轻盈吊带连衣裙',
        'merchant_recommendation' => '商品事实和履约信息已经商家核对。',
        'selling_points' => "已确认材质信息\n已确认履约信息",
        'product_introduction' => '商品资料来自商家确认的合法货源版本。',
        'detail_description' => '页面展示已确认的商品事实、规格、资质与履约信息。',
        'specification_draft' => '具体规格以当前已确认商品资料为准。',
    ]);
    $assert($savedCopy['status'] === 200
        && str_contains($savedCopy['body'], '上架文案草稿已保存')
        && (int) Db::name('commerce_product_dossiers')->where('id', $draftDossierId)->value('copy_version') === $previousCopyVersion + 1,
        'Merchant listing-copy edit was not validated, versioned and persisted.');
    $importOne = $request('POST', '/workspace/generate/from-dossier/' . $dossierId, ['_token' => $csrf($dossierPage)]);
    $assert($importOne['status'] === 200
        && preg_match('/brief_id=(\d+)/', $importOne['url'], $briefMatch) === 1, 'Confirmed dossier did not enter the existing suite.');
    $briefId = (int) $briefMatch[1];
    $importTwo = $request('POST', '/workspace/generate/from-dossier/' . $dossierId, ['_token' => $csrf($importOne['body'])]);
    $assert(str_contains($importTwo['url'], 'brief_id=' . $briefId)
        && str_contains($importTwo['body'], '不会重复建立商品简报'), 'Dossier-to-suite replay was not idempotent.');
    $assert((int) Db::name('skus')->where('merchant_id', $merchantId)->where('foundation_source', 'commerce_dossier')->count() === 1, 'Dossier replay created duplicate suite briefs.');

    $listingPage = $request('GET', '/workspace/commerce/listings');
    $clientRequestId = 'http-contract-listing';
    $draft = $request('POST', '/workspace/commerce/listings', [
        '_token' => $csrf($listingPage['body']),
        'client_request_id' => $clientRequestId,
        'dossier_id' => $dossierId,
        'connection_id' => $connectionId,
    ]);
    $assert($draft['status'] === 200 && str_contains($draft['body'], '上架草稿已建立'), 'Local listing draft was not created.');
    $replay = $request('POST', '/workspace/commerce/listings', [
        '_token' => $csrf($draft['body']),
        'client_request_id' => $clientRequestId,
        'dossier_id' => $dossierId,
        'connection_id' => $connectionId,
    ]);
    $assert($replay['status'] === 200
        && (int) Db::name('commerce_listing_publications')->where('client_request_id', $clientRequestId)->count() === 1, 'Listing draft replay created a duplicate.');
    $draftPublicationId = (int) Db::name('commerce_listing_publications')
        ->where('merchant_id', $merchantId)
        ->where('client_request_id', $clientRequestId)
        ->value('id');
    $blockedPreflight = $request('POST', '/workspace/commerce/listings/' . $draftPublicationId . '/preflight', [
        '_token' => $csrf($replay['body']),
    ]);
    $assert($blockedPreflight['status'] === 200
        && str_contains($blockedPreflight['body'], '平台预检暂不可用'), 'Unconfigured platform preflight did not fail closed.');
    $assert(
        (string) Db::name('commerce_listing_publications')->where('id', $draftPublicationId)->value('status') === 'draft',
        'Unavailable platform preflight changed the durable draft.'
    );

    $blocked = $request('POST', '/workspace/commerce/listings/' . $readyPublicationId . '/confirm', [
        '_token' => $csrf($replay['body']),
        'explicit_action' => '1',
    ]);
    $assert($blocked['status'] === 200
        && str_contains($blocked['body'], '暂不能提交商品上架'), 'Unconfigured platform write did not fail closed.');
    $assert((string) Db::name('commerce_listing_publications')->where('id', $readyPublicationId)->value('status') === 'ready_to_confirm', 'Blocked platform write changed the durable publication state.');

    $missingCsrf = $request('POST', '/workspace/commerce/listings', [
        'client_request_id' => 'missing-csrf',
        'dossier_id' => $dossierId,
        'connection_id' => $connectionId,
    ], false);
    $missingCsrfCount = (int) Db::name('commerce_listing_publications')->where('client_request_id', 'missing-csrf')->count();
    $assert(in_array($missingCsrf['status'], [302, 403, 419], true)
        && $missingCsrfCount === 0, 'Commerce write accepted a request without CSRF protection (status='
            . $missingCsrf['status'] . ', writes=' . $missingCsrfCount . ').');
    $missingPreflightCsrf = $request(
        'POST',
        '/workspace/commerce/listings/' . $draftPublicationId . '/preflight',
        [],
        false
    );
    $assert(
        in_array($missingPreflightCsrf['status'], [302, 403, 419], true)
        && (string) Db::name('commerce_listing_publications')->where('id', $draftPublicationId)->value('status') === 'draft',
        'Platform preflight accepted a request without CSRF protection.'
    );

    $adminBoundary = $request('GET', '/admin/commerce');
    $assert(str_contains($adminBoundary['url'], '/admin/login')
        && str_contains($adminBoundary['body'], '登录管理后台'), 'Merchant session crossed into the admin commerce control plane.');
    $adminLogin = $request('POST', '/admin/login', [
        '_token' => $csrf($adminBoundary['body']),
        'email' => 'admin@example.test',
        'password' => 'TestOnly!2026',
    ]);
    $assert($adminLogin['status'] === 200 && str_ends_with($adminLogin['url'], '/admin'), 'Administrator login did not reach the control plane.');
    $adminCommerce = $request('GET', '/admin/commerce');
    $assert($adminCommerce['status'] === 200
        && str_contains($adminCommerce['body'], '查看店铺连接、数据同步、选品与 L2 上架状态')
        && str_contains($adminCommerce['body'], '店铺只读连接器')
        && str_contains($adminCommerce['body'], '商品发布连接器'), 'Admin commerce control plane did not render safe runtime status.');
    foreach (['test-only-access-token', 'test-only-refresh-token', 'DOUYIN_APP_SECRET', 'access_token_ciphertext'] as $forbidden) {
        $assert(!str_contains($adminCommerce['body'], $forbidden), 'Admin commerce page exposed a secret or internal field.');
    }

    echo "commerce_http_contracts: ok\n";
} finally {
    proc_terminate($server);
    proc_close($server);
    foreach ([$cookieJar, $stdoutFile, $stderrFile] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    if (is_string($selectionCsvFile) && is_file($selectionCsvFile)) {
        unlink($selectionCsvFile);
    }
}
