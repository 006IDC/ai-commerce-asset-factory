<?php

declare(strict_types=1);

namespace app\controller;

use app\service\AiCapability;
use app\service\AssetStorage;
use app\service\ContentSafetyService;
use app\service\CreativeModelService;
use app\service\GenerationItemQueue;
use app\service\GenerationSubmissionGuard;
use app\service\NewApiClient;
use app\service\PlanService;
use app\service\PricingService;
use app\service\commerce\CommerceDossierRepository;
use app\service\commerce\CommerceDossierSuiteMapper;
use app\support\Audit;
use app\support\Web;
use think\Response;
use think\facade\Db;
use think\facade\Session;

/**
 * Product-suite creation owner.
 *
 * A suite is created from one merchant-confirmed product brief. The brief and
 * its reference URLs are frozen into the job snapshot before queue dispatch so
 * later brief edits cannot silently change a retry of an existing paid task.
 */
final class MerchantGeneration extends MerchantController
{
    private const SUITE_ASSET_TYPES = ['main', 'secondary', 'scene', 'lifestyle', 'detail', 'feature'];

    public function generatePage(
        NewApiClient $newApi,
        PricingService $pricing,
        PlanService $plans,
        CreativeModelService $creativeModels
    ): Response {
        [$merchant, $user] = $this->identity();
        $merchantId = (int) $merchant['id'];
        $briefs = Db::name('skus')
            ->where('merchant_id', $merchantId)
            ->where('status', 'active')
            ->order('updated_at', 'desc')
            ->order('id', 'desc')
            ->select()
            ->toArray();
        $forceNew = (int) $this->request->get('new', 0) === 1;
        $selectedBriefId = $forceNew ? 0 : max(0, (int) $this->request->get('brief_id', $this->request->get('sku_id', 0)));
        $selectedBrief = null;
        foreach ($briefs as $brief) {
            if ((int) $brief['id'] === $selectedBriefId) {
                $selectedBrief = $brief;
                break;
            }
        }
        if (!$forceNew && $selectedBrief === null && $selectedBriefId === 0 && $briefs !== []) {
            $selectedBrief = $briefs[0];
            $selectedBriefId = (int) $selectedBrief['id'];
        }

        $briefDraft = (array) Session::get('suite_brief_draft', []);
        if ((int) ($briefDraft['merchant_id'] ?? 0) !== $merchantId || (int) ($briefDraft['brief_id'] ?? 0) !== $selectedBriefId) {
            $briefDraft = [];
        }
        Session::delete('suite_brief_draft');
        $standardPrice = $pricing->imageGenerationCredits();
        try {
            $selection = $creativeModels->resolveTask(
                AiCapability::IMAGE_EDIT,
                null,
                $merchantId,
                $standardPrice,
                'product_suite'
            );
            $unitPrice = (int) $selection['price']['credits'];
            $generationAvailable = $newApi->configuration()['configured']
                && $newApi->hasAvailableModels(
                    (string) $selection['model'],
                    (int) $selection['resolvedModelId'],
                    (string) ($selection['route']['resolvedGateway'] ?? ''),
                    AiCapability::IMAGE_EDIT
                );
        } catch (\Throwable) {
            $unitPrice = $standardPrice;
            $generationAvailable = false;
        }
        $batchImageLimit = max(1, min(
            generation_job_image_limit(),
            $plans->batchImageLimit($merchantId, generation_job_image_limit())
        ));
        return $this->render('merchant/product_launch', compact(
            'merchant',
            'user',
            'briefs',
            'selectedBrief',
            'selectedBriefId',
            'unitPrice',
            'batchImageLimit',
            'generationAvailable',
            'briefDraft'
        ) + [
            'pageTitle' => '商品套图',
            'platforms' => generation_platform_options(),
            'languages' => generation_language_options(),
            'ratios' => generation_image_ratio_options(),
            'suiteAssetTypes' => array_intersect_key(asset_type_options(), array_flip(self::SUITE_ASSET_TYPES)),
        ]);
    }

    public function saveBrief(
        AssetStorage $storage,
        ContentSafetyService $contentSafety,
        PlanService $plans
    ): Response {
        [$merchant, $user] = $this->identity();
        $merchantId = (int) $merchant['id'];
        $briefId = max(0, (int) $this->request->post('brief_id', 0));
        $existing = $briefId > 0
            ? Db::name('skus')->where('id', $briefId)->where('merchant_id', $merchantId)->where('status', 'active')->find()
            : null;
        if ($briefId > 0 && !$existing) {
            return Web::redirect('/workspace/generate', '这份商品简报不存在或已经归档。', 'error');
        }
        $name = mb_strimwidth(trim((string) $this->request->post('name', '')), 0, 160, '');
        $category = mb_strimwidth(trim((string) $this->request->post('category', '')), 0, 100, '');
        $confirmedFacts = mb_strimwidth(trim((string) $this->request->post('confirmed_facts', '')), 0, 4000, '');
        $sellingPoints = array_values(array_unique(array_filter(array_map(
            static fn (string $value): string => mb_strimwidth(trim($value), 0, 160, ''),
            preg_split('/[\r\n,，、]+/u', (string) $this->request->post('selling_points', '')) ?: []
        ))));
        Session::set('suite_brief_draft', [
            'merchant_id' => $merchantId, 'brief_id' => $briefId,
            'name' => $name, 'category' => $category, 'confirmed_facts' => $confirmedFacts,
            'selling_points' => implode("\n", $sellingPoints),
        ]);
        if (!$existing) {
            $limit = $plans->limit($merchantId, 'skus');
            $count = (int) Db::name('skus')->where('merchant_id', $merchantId)->where('status', '<>', 'deleted')->count();
            if ($limit > 0 && $count >= $limit) {
                return Web::redirect($this->briefReturnUrl($briefId), "当前套餐最多保存 {$limit} 份商品简报，文字已保留，可在“套餐与额度”查看升级方案。", 'error');
            }
        }

        if (mb_strlen($name) < 2 || $confirmedFacts === '') {
            return Web::redirect($this->briefReturnUrl($briefId), '请填写商品名称和已经确认的商品事实。', 'error');
        }
        $category = $category !== '' ? $category : '未分类';

        try {
            $contentSafety->enforceText($merchant, $user, implode("\n", [
                $name,
                $category,
                $confirmedFacts,
                implode("\n", $sellingPoints),
            ]), 'product_brief_text', $this->request->ip());
        } catch (\Throwable $exception) {
            return Web::redirect($this->briefReturnUrl($briefId), merchant_operation_error($exception->getMessage(), '商品简报没有保存，请检查填写内容。'), 'error');
        }

        $currentReferences = $existing ? $this->briefReferenceRecords($existing) : [];
        $removeIndexes = array_values(array_unique(array_map('intval', (array) $this->request->post('remove_reference_indexes', []))));
        $keptReferences = [];
        $removedReferences = [];
        foreach ($currentReferences as $index => $reference) {
            if (in_array($index, $removeIndexes, true)) {
                $removedReferences[] = $reference;
            } else {
                $keptReferences[] = $reference;
            }
        }

        $newReferences = [];
        try {
            $uploaded = $this->request->file();
            $files = is_array($uploaded) ? ($uploaded['reference_images'] ?? []) : [];
            $files = is_array($files) ? array_values($files) : ($files ? [$files] : []);
            if (count($keptReferences) + count($files) > 6) {
                throw new \RuntimeException('每份商品简报最多保留 6 张参考图。');
            }
            foreach ($files as $index => $file) {
                if (!$file) {
                    continue;
                }
                $image = $this->normalizedUploadedProductImage($file);
                $contentSafety->enforceImage($merchant, $user, $image, 'product_brief_reference', $this->request->ip());
                $stored = $storage->storeSourceImageRecord(
                    (string) $image['content'],
                    (string) $image['mime'],
                    $merchantId,
                    'BRIEF-' . ($briefId > 0 ? $briefId : date('ymdHis')) . '-' . ($index + 1)
                );
                $newReferences[] = [
                    'url' => (string) $stored['url'],
                    'backup_url' => (string) ($stored['backupUrl'] ?? ''),
                ];
            }
        } catch (\Throwable $exception) {
            $this->cleanupUnclaimedFreeReferences($storage, $newReferences);
            return Web::redirect($this->briefReturnUrl($briefId), merchant_operation_error($exception->getMessage(), '参考图没有保存，请检查格式和内容后重试。'), 'error');
        }
        $references = [...$keptReferences, ...$newReferences];
        if ($references === []) {
            $this->cleanupUnclaimedFreeReferences($storage, $newReferences);
            return Web::redirect($this->briefReturnUrl($briefId), '商品套图至少需要 1 张参考图。', 'error');
        }

        $now = Web::now();
        try {
            $savedBriefId = Db::transaction(function () use (
                $existing,
                $briefId,
                $merchantId,
                $name,
                $category,
                $confirmedFacts,
                $sellingPoints,
                $references,
                $now
            ): int {
                $data = [
                    'name' => $name,
                    'category' => $category,
                    'selling_points' => json_encode($sellingPoints, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'product_description' => $confirmedFacts,
                    'source_image_path' => (string) $references[0]['url'],
                    'source_image_backup_path' => (string) ($references[0]['backup_url'] ?? ''),
                    'reference_images_json' => json_encode(array_slice($references, 1), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'updated_at' => $now,
                ];
                if ($existing) {
                    Db::name('skus')->where('id', $briefId)->where('merchant_id', $merchantId)->update($data);
                    return $briefId;
                }
                return (int) Db::name('skus')->insertGetId($data + [
                    'merchant_id' => $merchantId,
                    'sku_code' => 'BRIEF-' . date('ymd-His') . '-' . strtoupper(bin2hex(random_bytes(2))),
                    'creative_brief' => null,
                    'preferred_image_ratio' => '1:1',
                    'status' => 'active',
                    'created_at' => $now,
                ]);
            });
        } catch (\Throwable $exception) {
            $this->cleanupUnclaimedFreeReferences($storage, $newReferences);
            return Web::redirect($this->briefReturnUrl($briefId), merchant_operation_error($exception->getMessage(), '商品简报没有保存，请稍后重试。'), 'error');
        }

        foreach ($removedReferences as $reference) {
            foreach (array_unique(array_filter([(string) ($reference['url'] ?? ''), (string) ($reference['backup_url'] ?? '')])) as $url) {
                try {
                    $storage->deleteStoredUrl($url);
                } catch (\Throwable) {
                    // The brief is already valid. A storage cleanup warning must not
                    // turn a completed business write into a false failure.
                }
            }
        }
        Audit::log('merchant_user', (int) $user['id'], $existing ? 'product_brief.update' : 'product_brief.create', 'sku', $savedBriefId, $this->request->ip(), [
            'reference_count' => count($references),
            'selling_point_count' => count($sellingPoints),
        ]);

        Session::delete('suite_brief_draft');
        return Web::redirect('/workspace/generate?brief_id=' . $savedBriefId . '#suite-step-settings-title', '商品简报已保存，可以选择套图规格并生成。');
    }

    public function importCommerceDossier(
        int $id,
        CommerceDossierRepository $dossiers,
        CommerceDossierSuiteMapper $mapper,
        PlanService $plans,
    ): Response {
        [$merchant, $user] = $this->identity();
        $merchantId = (int) $merchant['id'];
        try {
            $brief = $mapper->map($dossiers->dossier($merchantId, $id));
            $skuCode = 'COMMERCE-DOSSIER-' . (int) $brief['dossier_id'] . '-V' . (int) $brief['dossier_version'];
            $existing = Db::name('skus')
                ->where('merchant_id', $merchantId)
                ->where('sku_code', $skuCode)
                ->where('status', 'active')
                ->find();
            if ($existing) {
                return Web::redirect(
                    '/workspace/generate?brief_id=' . (int) $existing['id'],
                    '这版商品资料已经进入套图，不会重复建立商品简报。'
                );
            }

            $limit = $plans->limit($merchantId, 'skus');
            $count = (int) Db::name('skus')
                ->where('merchant_id', $merchantId)
                ->where('status', '<>', 'deleted')
                ->count();
            if ($limit > 0 && $count >= $limit) {
                throw new \DomainException("当前套餐最多保存 {$limit} 份商品简报，请先处理已有简报或升级套餐。");
            }

            $references = $brief['references'];
            $primary = array_shift($references);
            if (!is_array($primary)) {
                throw new \DomainException('商品资料缺少可用参考图。');
            }
            $now = Web::now();
            $briefId = (int) Db::name('skus')->insertGetId([
                'merchant_id' => $merchantId,
                'sku_code' => $skuCode,
                'name' => (string) $brief['name'],
                'category' => (string) $brief['category'],
                'selling_points' => '[]',
                'creative_brief' => null,
                'product_description' => (string) $brief['confirmed_facts'],
                'preferred_image_ratio' => '1:1',
                'source_image_path' => (string) $primary['url'],
                'source_image_backup_path' => (string) ($primary['backup_url'] ?? ''),
                'reference_images_json' => json_encode($references, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'foundation_source' => 'commerce_dossier',
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            Audit::log('merchant_user', (int) $user['id'], 'commerce.dossier.imported_to_suite', 'sku', $briefId, $this->request->ip(), [
                'dossier_id' => (int) $brief['dossier_id'],
                'dossier_version' => (int) $brief['dossier_version'],
                'reference_count' => count($brief['references']),
            ]);

            return Web::redirect('/workspace/generate?brief_id=' . $briefId, '已带入确认过的商品资料，请选择套图规格。');
        } catch (\Throwable $exception) {
            return Web::redirect(
                '/workspace/commerce/dossiers',
                merchant_operation_error($exception->getMessage(), '商品资料没有进入套图，请检查确认状态和参考图。'),
                'error'
            );
        }
    }

    public function createGenerationJob(
        NewApiClient $newApi,
        PricingService $pricing,
        PlanService $plans,
        ContentSafetyService $contentSafety,
        GenerationItemQueue $itemQueue,
        CreativeModelService $creativeModels,
        GenerationSubmissionGuard $submissionGuard
    ): Response {
        [$merchant, $user] = $this->identity();
        $merchantId = (int) $merchant['id'];
        $briefId = max(0, (int) $this->request->post('brief_id', $this->request->post('sku_id', 0)));
        $brief = Db::name('skus')->where('id', $briefId)->where('merchant_id', $merchantId)->where('status', 'active')->find();
        $platform = (string) $this->request->post('platform', 'douyin');
        $language = (string) $this->request->post('language', 'zh-CN');
        $ratio = (string) $this->request->post('image_ratio', '1:1');
        $taskBrief = mb_strimwidth(trim((string) $this->request->post('task_brief', '')), 0, 1200, '');
        if (!$brief || !isset(generation_platform_options()[$platform]) || !isset(generation_language_options()[$language])
            || !isset(generation_image_ratio_options()[$ratio]) || trim((string) ($brief['source_image_path'] ?? '')) === '') {
            return Web::redirect($this->briefReturnUrl($briefId), '请选择有效的商品简报、平台、语言和画幅。', 'error');
        }

        $selectedTypes = array_values(array_intersect(
            self::SUITE_ASSET_TYPES,
            array_map('strval', (array) $this->request->post('asset_types', []))
        ));
        $quantities = (array) $this->request->post('asset_quantities', []);
        $assetTypes = [];
        foreach ($selectedTypes as $assetType) {
            $quantity = max(1, min(4, (int) ($quantities[$assetType] ?? 1)));
            for ($index = 0; $index < $quantity; $index++) {
                $assetTypes[] = $assetType;
            }
        }
        $batchLimit = max(1, min(generation_job_image_limit(), $plans->batchImageLimit($merchantId, generation_job_image_limit())));
        if ($assetTypes === [] || count($assetTypes) > $batchLimit) {
            return Web::redirect($this->briefReturnUrl($briefId), "请选择至少一种套图素材，单次最多生成 {$batchLimit} 张。", 'error');
        }

        try {
            $clientSubmissionId = $submissionGuard->normalize($this->request->post('client_submission_id', ''));
            $submissionKey = $submissionGuard->scopedKey($clientSubmissionId, 'product_suite');
            $contentSafety->enforceText($merchant, $user, $taskBrief, 'product_suite_request', $this->request->ip());
        } catch (\Throwable $exception) {
            return Web::redirect($this->briefReturnUrl($briefId), merchant_operation_error($exception->getMessage()), 'error');
        }

        $snapshot = $this->briefSnapshot($brief, $ratio);
        try {
            $selection = $creativeModels->resolveTask(
                AiCapability::IMAGE_EDIT,
                null,
                $merchantId,
                $pricing->imageGenerationCredits(),
                'product_suite'
            );
        } catch (\Throwable $exception) {
            return Web::redirect($this->briefReturnUrl($briefId), localized_job_error($exception->getMessage()), 'error');
        }
        $submissionPayloadHash = $submissionGuard->payloadHash('product_suite_submission_v1', [
            'brief_id' => $briefId,
            'brief_snapshot' => $snapshot,
            'platform' => $platform,
            'language' => $language,
            'asset_types' => $assetTypes,
            'task_brief' => $taskBrief,
            'resolved_model_id' => (int) $selection['resolvedModelId'],
        ]);
        $existing = $submissionGuard->existing($merchantId, $submissionKey);
        if ($existing !== null) {
            try {
                $submissionGuard->assertMatches($existing, $submissionPayloadHash);
            } catch (\Throwable $exception) {
                return Web::redirect($this->briefReturnUrl($briefId), merchant_operation_error($exception->getMessage()), 'error');
            }
            return Web::redirect('/workspace/jobs', '相同套图请求已经提交，本次没有重复创建任务或扣点。');
        }

        $capacity = $plans->canStartJobs($merchantId);
        if (!$capacity['allowed']) {
            return Web::redirect('/workspace/jobs', (string) $capacity['message'], 'error');
        }
        $quote = $plans->generationQuote($merchantId, count($assetTypes), (int) $selection['price']['credits']);
        if (!$quote['allowed']) {
            return Web::redirect('/workspace/plans', (string) $quote['message'], 'error');
        }
        $estimatedCredits = (int) $quote['credits'];
        $availableCredits = $this->availableGenerationCredits($merchantId, (int) $merchant['credit_balance']);
        if ($availableCredits < $estimatedCredits) {
            return Web::redirect('/workspace/usage', "可用点数不足，当前可用 {$availableCredits} 点，本次套图预计需要 {$estimatedCredits} 点。", 'error');
        }

        $configured = $newApi->configuration()['configured'];
        $ready = $configured && $newApi->hasAvailableModels(
            (string) $selection['model'],
            (int) $selection['resolvedModelId'],
            (string) ($selection['route']['resolvedGateway'] ?? ''),
            AiCapability::IMAGE_EDIT
        );
        $status = $ready ? 'queued' : 'pending_gateway';
        $bundleNo = 'SUITE-' . date('ymd-His') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $context = [
            'schema_version' => 'product_suite_v1',
            'mode' => 'product_suite',
            'brief_snapshot' => $snapshot,
            'submitted_at' => Web::now(),
        ];

        try {
            $submittedIp = $this->request->ip();
            $jobId = Db::transaction(function () use (
                $merchantId,
                $user,
                $submittedIp,
                $briefId,
                $platform,
                $language,
                $ratio,
                $assetTypes,
                $taskBrief,
                $context,
                $status,
                $ready,
                $configured,
                $selection,
                $estimatedCredits,
                $plans,
                $itemQueue,
                $bundleNo,
                $submissionGuard,
                $submissionKey,
                $submissionPayloadHash
            ): int {
                $locked = Db::name('merchants')->where('id', $merchantId)->lock(true)->find();
                if (!$locked || $locked['status'] !== 'active') {
                    throw new \RuntimeException('商户账户当前不可用。');
                }
                $duplicate = $submissionGuard->existing($merchantId, $submissionKey);
                if ($duplicate !== null) {
                    $submissionGuard->assertMatches($duplicate, $submissionPayloadHash);
                    return (int) $duplicate['id'];
                }
                $capacity = $plans->canStartJobs($merchantId);
                if (!$capacity['allowed']) {
                    throw new \RuntimeException((string) $capacity['message']);
                }
                if ($this->availableGenerationCredits($merchantId, (int) $locked['credit_balance']) < $estimatedCredits) {
                    throw new \RuntimeException('可用点数不足，本次套图没有创建。');
                }
                $now = Web::now();
                $jobId = (int) Db::name('generation_jobs')->insertGetId([
                    'merchant_id' => $merchantId,
                    'sku_id' => $briefId,
                    'bundle_no' => $bundleNo,
                    'bundle_part' => 'suite',
                    'job_no' => $bundleNo,
                    'client_submission_id' => $submissionKey,
                    'submission_payload_hash' => $submissionPayloadHash,
                    'output_kind' => 'image',
                    'platform' => $platform,
                    'language' => $language,
                    'asset_types' => json_encode($assetTypes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'task_brief' => $taskBrief !== '' ? $taskBrief : null,
                    'task_context_json' => json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'submitted_by_user_id' => (int) $user['id'],
                    'submitted_ip' => $submittedIp,
                    'safety_status' => 'pending',
                    'safety_attempts' => 0,
                    'status' => $status,
                    'estimated_credits' => $estimatedCredits,
                    'actual_credits' => 0,
                    'progress_current' => 0,
                    'progress_total' => count($assetTypes),
                    'progress_stage' => $ready ? 'safety_pending' : 'pending_gateway',
                    'progress_message' => $ready ? '商品套图已提交，等待开始生成' : '当前生成服务暂不可用',
                    'model' => (string) $selection['model'],
                    'requested_model_id' => null,
                    'resolved_ai_model_id' => (int) $selection['resolvedModelId'],
                    'route_snapshot_json' => json_encode($selection['route'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'pricing_snapshot_json' => json_encode($selection['price'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'error_message' => $ready ? null : ($configured ? '生成服务已连接，但当前没有可用图片能力' : '生成服务尚未完成配置'),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $itemQueue->createItems($jobId, $merchantId, $assetTypes, $estimatedCredits, $status);
                Db::name('skus')->where('id', $briefId)->where('merchant_id', $merchantId)->update([
                    'preferred_image_ratio' => $ratio,
                    'updated_at' => $now,
                ]);
                return $jobId;
            });
        } catch (\Throwable $exception) {
            $duplicate = $submissionGuard->existing($merchantId, $submissionKey);
            if ($duplicate !== null) {
                try {
                    $submissionGuard->assertMatches($duplicate, $submissionPayloadHash);
                    return Web::redirect('/workspace/jobs', '相同套图请求已经提交，本次没有重复创建任务或扣点。');
                } catch (\Throwable) {
                }
            }
            return Web::redirect($this->briefReturnUrl($briefId), merchant_operation_error($exception->getMessage(), '套图任务没有提交成功，请稍后重试。'), 'error');
        }

        Audit::log('merchant_user', (int) $user['id'], 'product_suite.create', 'generation_job', $jobId, $this->request->ip(), [
            'brief_id' => $briefId,
            'asset_type_counts' => array_count_values($assetTypes),
            'reference_count' => count($snapshot['references']),
            'language' => $language,
            'platform' => $platform,
            'ratio' => $ratio,
        ]);

        return Web::redirect('/workspace/jobs', $ready
            ? '商品套图已提交，可以在生成记录查看进度和下载结果。'
            : '商品套图已保存；生成服务恢复后可以在生成记录中重试。');
    }

    private function briefReturnUrl(int $briefId): string
    {
        return '/workspace/generate' . ($briefId > 0 ? '?brief_id=' . $briefId : '?new=1');
    }

    private function briefReferenceRecords(array $brief): array
    {
        $records = [];
        $primary = trim((string) ($brief['source_image_path'] ?? ''));
        if ($primary !== '') {
            $records[] = [
                'url' => $primary,
                'backup_url' => trim((string) ($brief['source_image_backup_path'] ?? '')),
            ];
        }
        foreach (decode_json_list($brief['reference_images_json'] ?? '[]') as $record) {
            if (!is_array($record) || trim((string) ($record['url'] ?? '')) === '') {
                continue;
            }
            $records[] = [
                'url' => trim((string) $record['url']),
                'backup_url' => trim((string) ($record['backup_url'] ?? '')),
            ];
        }
        return array_slice($records, 0, 6);
    }

    private function briefSnapshot(array $brief, string $ratio): array
    {
        return [
            'id' => (int) $brief['id'],
            'name' => trim((string) $brief['name']),
            'category' => trim((string) $brief['category']),
            'selling_points' => array_slice(decode_json_list($brief['selling_points'] ?? '[]'), 0, 12),
            'confirmed_facts' => mb_strimwidth(trim((string) ($brief['product_description'] ?? '')), 0, 4000, ''),
            'preferred_image_ratio' => $ratio,
            'references' => $this->briefReferenceRecords($brief),
        ];
    }
}
