<?php

declare(strict_types=1);

namespace app\controller;

use app\service\AiCapability;
use app\service\AssetStorage;
use app\service\ContentSafetyService;
use app\service\CreativeModelService;
use app\service\GenerationItemQueue;
use app\service\GenerationJobView;
use app\service\NewApiClient;
use app\service\PlanService;
use app\service\PricingService;
use app\support\Audit;
use app\support\Web;
use think\Response;
use think\facade\Db;

final class MerchantFreeCreate extends MerchantController
{
    public function freeCreatePage(
        NewApiClient $newApi,
        PricingService $pricing,
        PlanService $plans,
        CreativeModelService $creativeModels,
        GenerationJobView $jobView
    ): Response {
        [$merchant, $user] = $this->identity();
        $merchantId = (int) $merchant['id'];
        $standardPrice = $pricing->imageGenerationCredits();
        try {
            $textSelection = $creativeModels->resolveTask(AiCapability::IMAGE_GENERATION, null, $merchantId, $standardPrice, 'free');
            $referenceSelection = $creativeModels->resolveTask(AiCapability::IMAGE_EDIT, null, $merchantId, $standardPrice, 'free');
            $textUnitPrice = (int) $textSelection['price']['credits'];
            $referenceUnitPrice = (int) $referenceSelection['price']['credits'];
            $configured = $newApi->configuration()['configured'];
            $textGenerationAvailable = $configured && $newApi->hasAvailableModels(
                (string) $textSelection['model'],
                (int) $textSelection['resolvedModelId'],
                (string) ($textSelection['route']['resolvedGateway'] ?? ''),
                AiCapability::IMAGE_GENERATION
            );
            $referenceGenerationAvailable = $configured && $newApi->hasAvailableModels(
                (string) $referenceSelection['model'],
                (int) $referenceSelection['resolvedModelId'],
                (string) ($referenceSelection['route']['resolvedGateway'] ?? ''),
                AiCapability::IMAGE_EDIT
            );
        } catch (\Throwable) {
            $textUnitPrice = $standardPrice;
            $referenceUnitPrice = $standardPrice;
            $textGenerationAvailable = false;
            $referenceGenerationAvailable = false;
        }
        $quantityLimit = max(1, min(
            generation_asset_quantity_limit(),
            $plans->batchImageLimit($merchantId, generation_job_image_limit())
        ));
        $projectId = max(0, (int) $this->request->get('project_id', 0));
        $referenceAssetId = max(0, (int) $this->request->get('reference_asset_id', 0));
        $initialReferenceAsset = null;
        if ($referenceAssetId > 0) {
            $initialReferenceAsset = Db::name('assets')
                ->field('id,file_url,backup_file_url')
                ->where('id', $referenceAssetId)
                ->where('merchant_id', $merchantId)
                ->where('status', 'active')
                ->where('media_type', 'image')
                ->find();
            if (!$initialReferenceAsset) {
                return Web::redirect('/workspace/free-create', '所选参考图片不存在或已经删除。', 'error');
            }
        }
        [$freeConversation, $freeProject] = $this->loadFreeConversation($merchantId, $projectId, $jobView);
        return $this->render('merchant/free_create', compact(
            'merchant',
            'user',
            'textUnitPrice',
            'referenceUnitPrice',
            'quantityLimit',
            'textGenerationAvailable',
            'referenceGenerationAvailable',
            'freeConversation',
            'freeProject',
            'initialReferenceAsset'
        ) + [
            'pageTitle' => '自由创作',
            'outputPresets' => canvas_output_presets(),
            'languages' => generation_language_options(),
        ]);
    }

    public function createFreeGenerationJob(
        NewApiClient $newApi,
        PricingService $pricing,
        PlanService $plans,
        ContentSafetyService $contentSafety,
        AssetStorage $storage,
        GenerationItemQueue $itemQueue,
        CreativeModelService $creativeModels
    ): Response {
        [$merchant, $user] = $this->identity();
        $merchantId = (int) $merchant['id'];
        $clientSubmissionId = trim((string) $this->request->post('client_submission_id', ''));
        if (preg_match('/^[A-Za-z0-9_-]{16,64}$/', $clientSubmissionId) !== 1) {
            return $this->freeCreateError('本次发送标识无效，请刷新页面后重试。', 409);
        }
        $prompt = mb_strimwidth(trim((string) $this->request->post('prompt', '')), 0, 4000, '');
        $quantity = max(1, (int) $this->request->post('quantity', 1));
        $limit = max(1, min(generation_asset_quantity_limit(), $plans->batchImageLimit($merchantId, generation_job_image_limit())));
        $outputPreset = (string) $this->request->post('output_preset', 'square_1_1');
        $language = (string) $this->request->post('language', 'zh-CN');
        $presets = canvas_output_presets();
        if (mb_strlen($prompt) < 4 || $quantity > $limit || !isset($presets[$outputPreset]) || !isset(generation_language_options()[$language])) {
            return $this->freeCreateError("请填写至少 4 个字的图片描述，选择有效比例和语言；单次最多生成 {$limit} 张图片。");
        }
        $capacity = $plans->canStartJobs($merchantId);
        if (!$capacity['allowed']) {
            return $this->freeCreateError((string) $capacity['message']);
        }

        $references = [];
        $fingerprints = [];
        try {
            $referenceAssetId = max(0, (int) $this->request->post('reference_asset_id', 0));
            if ($referenceAssetId > 0) {
                $referenceAsset = Db::name('assets')
                    ->where('id', $referenceAssetId)
                    ->where('merchant_id', $merchantId)
                    ->where('status', 'active')
                    ->where('media_type', 'image')
                    ->find();
                if (!$referenceAsset) {
                    throw new \RuntimeException('所选参考图片不存在或已经删除。');
                }
                $reference = $storage->readImageWithBackup(
                    (string) $referenceAsset['file_url'],
                    (string) ($referenceAsset['backup_file_url'] ?? '')
                );
                $contentSafety->enforceImage($merchant, $user, $reference, 'free_create_reference', $this->request->ip());
                $references[] = $reference;
                $fingerprints[] = hash('sha256', (string) $reference['content']);
            }
            $uploaded = $this->request->file();
            $files = is_array($uploaded) ? ($uploaded['reference_images'] ?? []) : [];
            $files = is_array($files) ? array_values($files) : ($files ? [$files] : []);
            if (count($files) + count($references) > 6) {
                throw new \RuntimeException('自由创作单次最多上传 6 张参考图。');
            }
            foreach ($files as $file) {
                if (!$file) {
                    continue;
                }
                $image = $this->normalizedUploadedProductImage($file);
                $contentSafety->enforceImage($merchant, $user, $image, 'free_create_reference', $this->request->ip());
                $references[] = $image;
                $fingerprints[] = hash('sha256', (string) $image['content']);
            }
            $contentSafety->enforceText($merchant, $user, $prompt, 'free_create_prompt', $this->request->ip());
        } catch (\Throwable $exception) {
            return $this->freeCreateError($exception->getMessage());
        }

        $capability = $references === [] ? AiCapability::IMAGE_GENERATION : AiCapability::IMAGE_EDIT;
        $payloadHash = $this->freeSubmissionPayloadHash([
            'prompt' => $prompt,
            'reference_fingerprints' => $fingerprints,
            'quantity' => $quantity,
            'output_preset' => $outputPreset,
            'language' => $language,
            'capability' => $capability,
        ]);
        $existing = Db::name('generation_jobs')->where('merchant_id', $merchantId)->where('client_submission_id', $clientSubmissionId)->find();
        if ($existing) {
            if (!$this->freeSubmissionMatches($existing, $payloadHash)) {
                return $this->freeCreateError('同一发送标识已用于另一条创作需求，请刷新后重新发送。', 409);
            }
            return $this->freeCreateSuccess($existing, true);
        }

        try {
            $selection = $creativeModels->resolveTask($capability, null, $merchantId, $pricing->imageGenerationCredits(), 'free');
        } catch (\Throwable $exception) {
            return $this->freeCreateError($exception->getMessage());
        }
        $quote = $plans->generationQuote($merchantId, $quantity, (int) $selection['price']['credits']);
        if (!$quote['allowed']) {
            return $this->freeCreateError((string) $quote['message']);
        }
        $estimatedCredits = (int) $quote['credits'];
        $availableCredits = $this->availableGenerationCredits($merchantId, (int) $merchant['credit_balance']);
        if ($availableCredits < $estimatedCredits) {
            return $this->freeCreateError("可用点数不足，当前可用 {$availableCredits} 点，该任务预计需要 {$estimatedCredits} 点。");
        }

        $configured = $newApi->configuration()['configured'];
        $ready = $configured && $newApi->hasAvailableModels(
            (string) $selection['model'],
            (int) $selection['resolvedModelId'],
            (string) ($selection['route']['resolvedGateway'] ?? ''),
            $capability
        );
        $status = $ready ? 'queued' : 'pending_gateway';
        $jobNo = 'FREE-' . date('ymd-His') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $storedReferences = [];
        try {
            foreach ($references as $index => $reference) {
                $stored = $storage->storeSourceImageRecord(
                    (string) $reference['content'],
                    (string) $reference['mime'],
                    $merchantId,
                    $jobNo . '-REF-' . ($index + 1)
                );
                $storedReferences[] = [
                    'url' => (string) $stored['url'],
                    'backup_url' => (string) ($stored['backupUrl'] ?? ''),
                ];
            }
        } catch (\Throwable $exception) {
            $this->cleanupUnclaimedFreeReferences($storage, $storedReferences);
            return $this->freeCreateError($exception->getMessage());
        }

        $assetTypes = array_fill(0, $quantity, 'free');
        $width = (int) $presets[$outputPreset]['width'];
        $height = (int) $presets[$outputPreset]['height'];
        try {
            $submittedIp = $this->request->ip();
            $jobId = Db::transaction(function () use (
                $merchantId,
                $user,
                $submittedIp,
                $assetTypes,
                $status,
                $selection,
                $estimatedCredits,
                $ready,
                $configured,
                $plans,
                $jobNo,
                $prompt,
                $clientSubmissionId,
                $payloadHash,
                $storedReferences,
                $fingerprints,
                $outputPreset,
                $width,
                $height,
                $language,
                $itemQueue
            ): int {
                $locked = Db::name('merchants')->where('id', $merchantId)->lock(true)->find();
                if (!$locked || $locked['status'] !== 'active') {
                    throw new \RuntimeException('商户账户当前不可用。');
                }
                $duplicate = Db::name('generation_jobs')->where('merchant_id', $merchantId)->where('client_submission_id', $clientSubmissionId)->find();
                if ($duplicate) {
                    if (!$this->freeSubmissionMatches($duplicate, $payloadHash)) {
                        throw new \RuntimeException('同一发送标识已用于另一条创作需求。');
                    }
                    return (int) $duplicate['id'];
                }
                $capacity = $plans->canStartJobs($merchantId);
                if (!$capacity['allowed']) {
                    throw new \RuntimeException((string) $capacity['message']);
                }
                if ($this->availableGenerationCredits($merchantId, (int) $locked['credit_balance']) < $estimatedCredits) {
                    throw new \RuntimeException('可用点数不足，本次创作没有创建。');
                }
                $now = Web::now();
                $jobId = (int) Db::name('generation_jobs')->insertGetId([
                    'merchant_id' => $merchantId,
                    'sku_id' => null,
                    'job_no' => $jobNo,
                    'client_submission_id' => $clientSubmissionId,
                    'submission_payload_hash' => $payloadHash,
                    'output_kind' => 'image',
                    'platform' => 'free',
                    'language' => $language,
                    'asset_types' => json_encode($assetTypes),
                    'submitted_by_user_id' => (int) $user['id'],
                    'submitted_ip' => $submittedIp,
                    'requested_model_id' => null,
                    'resolved_ai_model_id' => (int) $selection['resolvedModelId'],
                    'route_snapshot_json' => json_encode($selection['route'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'pricing_snapshot_json' => json_encode($selection['price'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'safety_status' => 'pending',
                    'safety_attempts' => 0,
                    'status' => $status,
                    'estimated_credits' => $estimatedCredits,
                    'actual_credits' => 0,
                    'progress_current' => 0,
                    'progress_total' => count($assetTypes),
                    'progress_stage' => $ready ? 'safety_pending' : 'pending_gateway',
                    'progress_message' => $ready ? '自由创作已提交，等待开始生成' : '当前生成服务暂不可用',
                    'model' => (string) $selection['model'],
                    'error_message' => $ready ? null : ($configured ? '当前没有可用的图片生成服务' : '生成服务尚未完成配置'),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                Db::name('free_generation_jobs')->insert([
                    'job_id' => $jobId,
                    'prompt' => $prompt,
                    'reference_image_url' => $storedReferences[0]['url'] ?? null,
                    'reference_image_backup_url' => $storedReferences[0]['backup_url'] ?? null,
                    'reference_images_json' => json_encode(array_slice($storedReferences, 1), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'reference_count' => count($storedReferences),
                    'reference_fingerprints_json' => json_encode($fingerprints, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'output_preset' => $outputPreset,
                    'output_width' => $width,
                    'output_height' => $height,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $itemQueue->createItems($jobId, $merchantId, $assetTypes, $estimatedCredits, $status);
                return $jobId;
            });
        } catch (\Throwable $exception) {
            $existing = Db::name('generation_jobs')->where('merchant_id', $merchantId)->where('client_submission_id', $clientSubmissionId)->find();
            $this->cleanupUnclaimedFreeReferences($storage, $storedReferences);
            if ($existing && $this->freeSubmissionMatches($existing, $payloadHash)) {
                return $this->freeCreateSuccess($existing, true);
            }
            return $this->freeCreateError($exception->getMessage());
        }

        Audit::log('merchant_user', (int) $user['id'], 'free_generation.create', 'generation_job', $jobId, $this->request->ip(), [
            'quantity' => $quantity,
            'output_preset' => $outputPreset,
            'output_size' => $width . 'x' . $height,
            'language' => $language,
            'reference_count' => count($storedReferences),
        ]);
        $created = Db::name('generation_jobs')->where('id', $jobId)->find() ?: [
            'id' => $jobId,
            'job_no' => $jobNo,
            'status' => $status,
            'progress_total' => $quantity,
            'progress_message' => $ready ? '自由创作已提交，等待开始生成' : '当前生成服务暂不可用',
            'created_at' => Web::now(),
        ];
        return $this->freeCreateSuccess($created);
    }

    private function loadFreeConversation(int $merchantId, int $projectId, GenerationJobView $jobView): array
    {
        $query = static fn () => Db::name('generation_jobs')->alias('j')
            ->leftJoin('free_generation_jobs f', 'f.job_id=j.id')
            ->field('j.*,f.prompt,f.output_preset,f.output_width,f.output_height,f.reference_image_url,f.reference_image_backup_url,f.reference_images_json,f.reference_count')
            ->where('j.merchant_id', $merchantId)
            ->where('j.platform', 'free')
            ->whereNull('j.merchant_hidden_at');

        $rows = $query()
            ->where('j.created_at', '>=', date('Y-m-d 00:00:00'))
            ->order('j.id', 'desc')
            ->limit(100)
            ->select()
            ->toArray();
        if ($projectId > 0 && !array_filter(
            $rows,
            static fn (array $row): bool => (int) ($row['id'] ?? 0) === $projectId
        )) {
            $selected = $query()->where('j.id', $projectId)->find();
            if ($selected) {
                $rows[] = $selected;
            }
        }

        $conversation = [];
        $selectedProject = null;
        foreach ($jobView->enrich($rows) as $row) {
            $row['reference_images'] = $this->freeReferenceImages($row);
            $row['assets'] = (array) ($row['result_assets'] ?? []);
            $conversation[] = $row;
            if ($projectId > 0 && (int) ($row['id'] ?? 0) === $projectId) {
                $selectedProject = $row;
            }
        }
        usort($conversation, static fn (array $left, array $right): int => (int) $left['id'] <=> (int) $right['id']);

        return [$conversation, $selectedProject];
    }

    private function freeReferenceImages(array $row): array
    {
        $references = [];
        $primary = trim((string) ($row['reference_image_url'] ?? ''));
        $primaryBackup = trim((string) ($row['reference_image_backup_url'] ?? ''));
        if ($primary !== '' || $primaryBackup !== '') {
            $references[] = ['url' => $primary, 'backup_url' => $primaryBackup];
        }
        $additional = json_decode((string) ($row['reference_images_json'] ?? ''), true);
        foreach (is_array($additional) ? $additional : [] as $reference) {
            if (!is_array($reference)) {
                continue;
            }
            $url = trim((string) ($reference['url'] ?? ''));
            $backup = trim((string) ($reference['backup_url'] ?? ''));
            if ($url !== '' || $backup !== '') {
                $references[] = ['url' => $url, 'backup_url' => $backup];
            }
        }
        return $references;
    }
}
