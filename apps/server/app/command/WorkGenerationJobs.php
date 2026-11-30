<?php

declare(strict_types=1);

namespace app\command;

use app\service\AssetStorage;
use app\service\AssetTrashService;
use app\service\FreeGenerationRequestContract;
use app\service\GenerationExecutionAttemptService;
use app\service\GenerationItemQueue;
use app\service\GenerationSafetyGate;
use app\service\NewApiClient;
use app\service\PromptTemplateService;
use app\service\SystemSettings;
use app\service\VideoGenerationWorker;
use app\service\VideoJobRequest;
use app\service\WorkerMonitor;
use app\service\commerce\CommerceWorkerCoordinator;
use app\support\Audit;
use app\support\RemoteMediaUrlGuard;
use app\support\Web;
use RuntimeException;
use Throwable;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

/** Shared Studio worker for commerce orchestration and direct image creation. */
final class WorkGenerationJobs extends Command
{
    private const MAX_IMAGE_BYTES = 25 * 1024 * 1024;
    private const MAX_IMAGE_DIMENSION = 4096;
    private const MAX_IMAGE_PIXELS = 16 * 1024 * 1024;

    private FreeGenerationRequestContract $freeRequestContract;

    protected function configure(): void
    {
        $this->setName('jobs:work')
            ->addOption('once', null, Option::VALUE_NONE, 'Process at most one queued Studio task')
            ->addOption('drain', null, Option::VALUE_NONE, 'Process Studio tasks until the available queues are empty')
            ->addOption('slot', null, Option::VALUE_REQUIRED, 'Worker pool slot number', '1')
            ->setDescription('Process Studio commerce, image and video jobs');
    }

    protected function execute(Input $input, Output $output): int
    {
        $client = $this->app->make(NewApiClient::class);
        $storage = $this->app->make(AssetStorage::class);
        $trash = $this->app->make(AssetTrashService::class);
        $prompts = $this->app->make(PromptTemplateService::class);
        $queue = $this->app->make(GenerationItemQueue::class);
        $attempts = $this->app->make(GenerationExecutionAttemptService::class);
        $safety = $this->app->make(GenerationSafetyGate::class);
        $settings = $this->app->make(SystemSettings::class);
        $monitor = $this->app->make(WorkerMonitor::class);
        $commerce = $this->app->make(CommerceWorkerCoordinator::class);
        $this->freeRequestContract = $this->app->make(FreeGenerationRequestContract::class);

        $once = (bool) $input->getOption('once');
        $drain = (bool) $input->getOption('drain');
        $slot = max(1, min(10, (int) $input->getOption('slot')));
        if ($once && $drain) {
            $output->writeln('<error>--once and --drain cannot be used together.</error>');
            return 2;
        }
        $monitor->start($once ? 'once' : ($drain ? 'drain' : 'daemon'), $slot);
        $lastMaintenance = 0;

        try {
            do {
                $monitor->heartbeat('checking');
                if ($slot > max(1, min(10, (int) $settings->get('worker_global_concurrency')))) {
                    if ($once || $drain) {
                        return 0;
                    }
                    $monitor->heartbeat('paused');
                    sleep(5);
                    continue;
                }
                if ($slot === 1 && time() - $lastMaintenance >= 60) {
                    try {
                        $trash->runScheduled(50);
                        $queue->recoverStale(20);
                        $commerce->maintain();
                        $storage->cleanupExpiredVideoReferences();
                    } catch (Throwable $exception) {
                        $output->writeln('<comment>Maintenance skipped: ' . $exception->getMessage() . '</comment>');
                    }
                    $lastMaintenance = time();
                }

                try {
                    $commerceResult = $slot === 1 ? $commerce->processNext() : null;
                    $safetyResult = $commerceResult === null && $slot === 1 ? $safety->processNext() : null;
                    $processed = $commerceResult !== null || $safetyResult !== null;
                    if ($commerceResult !== null) {
                        $workRef = 'commerce:' . $commerceResult['kind'] . ':' . $commerceResult['id'];
                        $monitor->recordJob($workRef, (string) $commerceResult['status'], (string) $commerceResult['message']);
                        $output->writeln('<info>Commerce ' . $commerceResult['kind'] . ' ' . $commerceResult['id'] . ': ' . $commerceResult['status'] . '</info>');
                    } elseif ($safetyResult !== null) {
                        $job = $safetyResult['job'];
                        $monitor->recordJob((string) $job['job_no'], (string) $safetyResult['status'], (string) ($safetyResult['message'] ?? ''));
                        $output->writeln('<info>Safety ' . $safetyResult['status'] . ': ' . $job['job_no'] . '</info>');
                    } else {
                        $processed = $this->processNextItem(
                            $client,
                            $storage,
                            $prompts,
                            $queue,
                            $attempts,
                            $monitor,
                            $output,
                            $slot,
                            max(1, min(5, (int) $settings->get('worker_merchant_concurrency'))),
                            max(1, min(5, (int) $settings->get('worker_job_concurrency')))
                        );
                    }
                } catch (Throwable $exception) {
                    if (!str_contains(strtolower($exception->getMessage()), 'database is locked')) {
                        throw $exception;
                    }
                    usleep(random_int(100000, 300000));
                    $processed = false;
                }

                if ($once || ($drain && !$processed)) {
                    return 0;
                }
                if (!$processed) {
                    $monitor->heartbeat('idle');
                    sleep(3);
                }
            } while (true);
        } finally {
            $monitor->stop();
        }
    }

    private function processNextItem(
        NewApiClient $client,
        AssetStorage $storage,
        PromptTemplateService $prompts,
        GenerationItemQueue $queue,
        GenerationExecutionAttemptService $attempts,
        WorkerMonitor $monitor,
        Output $output,
        int $slot,
        int $merchantLimit,
        int $jobLimit
    ): bool {
        $prepared = $queue->prepareNextJob();
        if ($prepared && !empty($prepared['_rejected'])) {
            if (VideoJobRequest::isVideo($prepared)) {
                VideoJobRequest::discardReferences($prepared, $storage);
            }
            $monitor->recordJob((string) $prepared['job_no'], 'failed', (string) $prepared['_message']);
            return true;
        }
        $claim = $queue->claimNext($slot, $merchantLimit, $jobLimit);
        if (!$claim) {
            return $prepared !== null;
        }

        $job = $this->jobWithCapturedModel($claim['job']);
        $item = $claim['item'];
        if (VideoJobRequest::isVideo($job)) {
            $monitor->heartbeat('working', (string) $job['job_no']);
            $status = $this->app->make(VideoGenerationWorker::class)->process($job, $item);
            $monitor->recordJob((string) $job['job_no'], $status);
            $output->writeln('<info>Video ' . $job['job_no'] . ': ' . $status . '</info>');
            return true;
        }
        $job['_generation_item_id'] = (int) $item['id'];
        $job['_manual_retry_no'] = max(0, (int) ($item['manual_retry_count'] ?? 0));
        $attemptId = $attempts->start($item, $job);
        $monitor->heartbeat('working', (string) $job['job_no']);

        try {
            $result = (string) $job['platform'] === 'free'
                ? $this->runFreeItem($client, $storage, $prompts, $job, $item, $claim['merchant'])
                : $this->runSuiteItem($client, $storage, $prompts, $job, $item, $claim['merchant']);
            $aggregate = $queue->complete((int) $item['id'], (int) $result['assetId'], $result['requestId']);
            $attempts->succeed($attemptId, $result['requestId'], (int) $result['assetId'], (array) ($result['providerMetadata'] ?? []));
            $monitor->recordJob((string) $job['job_no'], (string) ($aggregate['status'] ?? 'running'));
            $output->writeln('<info>Completed ' . $job['job_no'] . ' image ' . $item['position'] . '</info>');
        } catch (Throwable $exception) {
            $aggregate = $queue->fail((int) $item['id'], $exception->getMessage());
            $attempts->fail($attemptId, $exception->getMessage());
            Audit::log('system', 0, 'generation_item.failed', 'generation_job_item', $item['id'], '127.0.0.1', [
                'job_id' => $job['id'],
                'position' => $item['position'],
                'message' => $exception->getMessage(),
            ]);
            $monitor->recordJob((string) $job['job_no'], (string) ($aggregate['status'] ?? 'failed'), $exception->getMessage());
            $output->writeln('<error>Failed ' . $job['job_no'] . ': ' . localized_job_error($exception->getMessage()) . '</error>');
        }
        return true;
    }

    private function runSuiteItem(NewApiClient $client, AssetStorage $storage, PromptTemplateService $prompts, array $job, array $item, array $merchant): array
    {
        $brief = $this->briefForJob($job);
        if (!$brief || (string) $merchant['status'] !== 'active') {
            throw new RuntimeException('商品简报或商户当前不可用');
        }
        $reference = !empty($brief['source_image_path']) && $client->supportsImageEdit((string) $job['model'])
            ? $this->combinedReferenceImage($storage, $brief)
            : null;
        $type = (string) $item['asset_type'];
        $occurrence = max(1, (int) $item['occurrence']);
        $typeTotal = max(1, (int) $item['type_total']);
        $label = asset_type_label($type) . ($typeTotal > 1 ? "（第 {$occurrence}/{$typeTotal} 张）" : '');
        $completed = (int) Db::name('generation_job_items')->where('job_id', $job['id'])->where('status', 'completed')->count();
        $total = max(1, (int) $job['progress_total']);
        $this->updateProgress((int) $job['id'], $completed, $total, 'generating', "正在生成：{$label}");
        $prompt = $prompts->buildImagePrompt(
            $brief,
            (string) $job['platform'],
            $type,
            $reference !== null,
            $occurrence,
            $typeTotal,
            (string) ($job['language'] ?? 'zh-CN'),
            (string) ($job['task_brief'] ?? '')
        );
        $dimensions = $this->suiteDimensions($brief);
        $result = $this->requestImage(
            $client,
            $job,
            $prompt,
            $reference,
            $this->upstreamSize($dimensions['width'], $dimensions['height']),
            ['asset_type' => $type, 'position' => (int) $item['position'], 'occurrence' => $occurrence]
        );
        $result = $reference === null ? $result : $this->retryUnchangedReference($client, $prompts, $job, $reference, $prompt, $result, $this->upstreamSize($dimensions['width'], $dimensions['height']), ['asset_type' => $type]);
        return $this->storeResult($storage, $job, $merchant, $brief, $item, $result, $type, $occurrence, $dimensions);
    }

    private function runFreeItem(NewApiClient $client, AssetStorage $storage, PromptTemplateService $prompts, array $job, array $item, array $merchant): array
    {
        $request = Db::name('free_generation_jobs')->where('job_id', $job['id'])->find();
        if (!$request || (string) $merchant['status'] !== 'active') {
            throw new RuntimeException('自由创作任务当前不可用');
        }
        $width = max(320, min(2048, (int) ($request['output_width'] ?? 1024)));
        $height = max(320, min(2048, (int) ($request['output_height'] ?? 1024)));
        $reference = $this->freeReferenceImage($storage, $request);
        $this->freezeFreeReference((int) $job['id'], $request, $reference);
        $this->freeRequestContract->assertFrozen(
            $request,
            $reference,
            $this->capturedCapability($job),
            trim((string) ($job['client_submission_id'] ?? '')) !== ''
        );
        if ($reference !== null && !$client->supportsImageEdit((string) $job['model'])) {
            throw new RuntimeException('当前图片模型不支持参考图生成');
        }
        $occurrence = max(1, (int) $item['occurrence']);
        $total = max(1, (int) $job['progress_total']);
        $prompt = $prompts->buildFreeGenerationPrompt(
            trim((string) $request['prompt']),
            $width,
            $height,
            $occurrence,
            $total,
            $reference !== null,
            (int) ($reference['_reference_count'] ?? 0),
            (string) ($job['language'] ?? 'zh-CN')
        );
        $context = ['asset_type' => 'free', 'position' => (int) $item['position'], 'occurrence' => $occurrence];
        if (trim((string) ($job['client_submission_id'] ?? '')) !== '') {
            $context['expected_reference_count'] = max(0, (int) ($request['reference_count'] ?? 0));
            $context['reference_fingerprints'] = $this->freeRequestContract->fingerprints($request);
        }
        $result = $this->requestImage($client, $job, $prompt, $reference, $this->upstreamSize($width, $height), $context);
        $result = $reference === null ? $result : $this->retryUnchangedReference($client, $prompts, $job, $reference, $prompt, $result, $this->upstreamSize($width, $height), $context);
        return $this->storeResult($storage, $job, $merchant, null, $item, $result, 'free', $occurrence, compact('width', 'height'));
    }

    private function requestImage(NewApiClient $client, array $job, string $prompt, ?array $reference, string $size, array $context): array
    {
        $route = $this->capturedMediaRoute($job);
        $context += [
            'merchant_id' => (int) $job['merchant_id'],
            'job_id' => (int) $job['id'],
            'generation_item_id' => (int) ($job['_generation_item_id'] ?? 0),
            'require_sub2api' => true,
        ];
        if ($reference !== null) {
            $context['outbound_reference_sha256'] = hash('sha256', (string) ($reference['content'] ?? ''));
        }
        $suffix = trim((string) ($context['call_key_suffix'] ?? ''));
        $key = ':' . (int) $job['id'] . ':' . (int) ($job['_generation_item_id'] ?? 0)
            . ':manual-retry:' . max(0, (int) ($job['_manual_retry_no'] ?? 0)) . $suffix;
        $result = $reference !== null
            ? $client->editImage((string) $job['model'], $prompt, $reference, null, $size, $route['modelId'], $route['gateway'], $context + ['call_key' => 'image-edit' . $key])
            : $client->generateImage((string) $job['model'], $prompt, $size, $route['modelId'], $route['gateway'], $context + ['call_key' => 'image-generate' . $key]);
        if (empty($result['ok'])) {
            throw new RuntimeException((string) ($result['message'] ?? '图片生成接口请求失败'));
        }
        return $result;
    }

    private function retryUnchangedReference(NewApiClient $client, PromptTemplateService $prompts, array $job, array $reference, string $prompt, array $result, string $size, array $context): array
    {
        $image = $result['data']['data'][0] ?? null;
        if (!is_array($image)) {
            throw new RuntimeException('模型没有返回图片数据');
        }
        if (!$this->matchesReferenceBytes($image, $reference)) {
            return $result;
        }
        $context['call_key_suffix'] = ':unchanged-reference-retry';
        $retry = $this->requestImage($client, $job, $prompts->buildImageReferenceRetryPrompt($prompt), $reference, $size, $context);
        $retryImage = $retry['data']['data'][0] ?? null;
        if (!is_array($retryImage) || $this->matchesReferenceBytes($retryImage, $reference)) {
            throw new RuntimeException('上游连续返回未修改的参考图，结果已拦截且不会扣除额度');
        }
        return $retry;
    }

    private function storeResult(AssetStorage $storage, array $job, array $merchant, ?array $brief, array $item, array $result, string $type, int $occurrence, array $dimensions): array
    {
        $this->assertItemActive((int) $job['id'], (int) $item['id']);
        $image = $result['data']['data'][0] ?? null;
        if (!is_array($image)) {
            throw new RuntimeException('模型没有返回图片数据');
        }
        $stored = $this->persistOutput(
            $storage,
            $image,
            (int) $job['merchant_id'],
            (string) $job['job_no'] . '-' . $type . '-' . $occurrence,
            (int) $dimensions['width'],
            (int) $dimensions['height']
        );
        $requestId = $result['requestId'] ?? ($result['data']['id'] ?? null);
        $assetId = $this->saveAsset($storage, $job, $merchant, $brief, [
            'asset_type' => $type,
            'file_url' => $stored['url'],
            'backup_file_url' => $stored['backupUrl'],
            'request_id' => $requestId,
        ], (int) $item['estimated_credits'], $occurrence, (int) $item['id']);
        return [
            'assetId' => $assetId,
            'requestId' => $requestId ? (string) $requestId : null,
            'providerMetadata' => (array) ($result['providerMetadata'] ?? []),
        ];
    }

    private function saveAsset(AssetStorage $storage, array $job, array $merchant, ?array $brief, array $asset, int $credits, int $occurrence, int $itemId): int
    {
        try {
            $result = $this->transactionWithRetry(function () use ($job, $merchant, $brief, $asset, $credits, $occurrence, $itemId): array {
                $locked = Db::name('generation_jobs')->where('id', $job['id'])->lock(true)->find();
                if (!$locked || (string) $locked['status'] === 'cancelled') {
                    throw new RuntimeException('任务已取消，上游返回结果已丢弃');
                }
                $existing = Db::name('assets')->where('generation_item_id', $itemId)->lock(true)->find();
                if ($existing) {
                    return ['id' => (int) $existing['id'], 'adopted' => false];
                }
                $now = Web::now();
                $assetId = (int) Db::name('assets')->insertGetId([
                    'merchant_id' => $merchant['id'],
                    'sku_id' => $brief['id'] ?? null,
                    'job_id' => $job['id'],
                    'generation_item_id' => $itemId,
                    'asset_type' => $asset['asset_type'],
                    'file_url' => $asset['file_url'],
                    'backup_file_url' => $asset['backup_file_url'],
                    'score' => null,
                    'is_favorite' => 0,
                    'status' => 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                if ($asset['request_id']) {
                    Db::name('usage_records')->insert([
                        'merchant_id' => $merchant['id'],
                        'job_id' => $job['id'],
                        'new_api_request_id' => $asset['request_id'],
                        'model' => $job['model'],
                        'provider' => null,
                        'business_credits' => $credits,
                        'gateway_cost' => 0,
                        'status' => 'pending',
                        'occurred_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
                Db::name('generation_jobs')->where('id', $job['id'])->update([
                    'actual_credits' => (int) $locked['actual_credits'] + $credits,
                    'new_api_request_id' => $locked['new_api_request_id'] ?: $asset['request_id'],
                    'updated_at' => $now,
                ]);
                return ['id' => $assetId, 'adopted' => true];
            });
        } catch (Throwable $exception) {
            $this->cleanupStoredAsset($storage, $asset);
            throw $exception;
        }
        if (empty($result['adopted'])) {
            $this->cleanupStoredAsset($storage, $asset);
        }
        return (int) $result['id'];
    }

    private function briefForJob(array $job): ?array
    {
        $context = json_decode((string) ($job['task_context_json'] ?? ''), true);
        $snapshot = is_array($context) && is_array($context['brief_snapshot'] ?? null) ? $context['brief_snapshot'] : null;
        if ($snapshot !== null) {
            $references = array_values(array_filter((array) ($snapshot['references'] ?? []), 'is_array'));
            $primary = (array) ($references[0] ?? []);
            return [
                'id' => (int) ($snapshot['id'] ?? $job['sku_id'] ?? 0),
                'merchant_id' => (int) $job['merchant_id'],
                'status' => 'active',
                'name' => (string) ($snapshot['name'] ?? ''),
                'category' => (string) ($snapshot['category'] ?? ''),
                'selling_points' => json_encode(array_values((array) ($snapshot['selling_points'] ?? [])), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'product_description' => (string) ($snapshot['confirmed_facts'] ?? ''),
                'creative_brief' => null,
                'preferred_image_ratio' => (string) ($snapshot['preferred_image_ratio'] ?? '1:1'),
                'source_image_path' => (string) ($primary['url'] ?? ''),
                'source_image_backup_path' => (string) ($primary['backup_url'] ?? ''),
                'reference_images_json' => json_encode(array_slice($references, 1), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ];
        }
        $legacy = Db::name('skus')->where('id', $job['sku_id'])->where('merchant_id', $job['merchant_id'])->find();
        return $legacy ?: null;
    }

    private function suiteDimensions(array $brief): array
    {
        $options = generation_image_ratio_options();
        $selected = $options[(string) ($brief['preferred_image_ratio'] ?? 'auto')] ?? $options['auto'];
        return ['width' => (int) $selected['width'], 'height' => (int) $selected['height']];
    }

    private function combinedReferenceImage(AssetStorage $storage, array $brief): array
    {
        $images = [$storage->readImageWithBackup((string) $brief['source_image_path'], (string) ($brief['source_image_backup_path'] ?? ''))];
        $records = json_decode((string) ($brief['reference_images_json'] ?? '[]'), true);
        foreach (array_slice(is_array($records) ? $records : [], 0, 5) as $record) {
            if (is_array($record) && trim((string) ($record['url'] ?? '')) !== '') {
                $images[] = $storage->readImageWithBackup((string) $record['url'], (string) ($record['backup_url'] ?? ''));
            }
        }
        if (count($images) === 1) {
            return $images[0] + ['_reference_originals' => $images, '_reference_count' => 1];
        }
        if (!extension_loaded('gd')) {
            throw new RuntimeException('服务器缺少 GD 扩展，无法合并多张参考图');
        }
        $columns = count($images) <= 4 ? 2 : 3;
        $rows = (int) ceil(count($images) / $columns);
        $cell = 512;
        $canvas = imagecreatetruecolor($columns * $cell, $rows * $cell);
        if ($canvas === false) {
            throw new RuntimeException('无法创建参考图画板');
        }
        $background = imagecolorallocate($canvas, 255, 255, 255);
        imagefill($canvas, 0, 0, $background);
        foreach ($images as $index => $image) {
            $source = @imagecreatefromstring((string) ($image['content'] ?? ''));
            if ($source === false) {
                throw new RuntimeException('其中一张参考图无法解码');
            }
            $scale = min(($cell - 32) / max(1, imagesx($source)), ($cell - 32) / max(1, imagesy($source)));
            $width = max(1, (int) round(imagesx($source) * $scale));
            $height = max(1, (int) round(imagesy($source) * $scale));
            $x = ($index % $columns) * $cell + (int) (($cell - $width) / 2);
            $y = (int) floor($index / $columns) * $cell + (int) (($cell - $height) / 2);
            imagecopyresampled($canvas, $source, $x, $y, 0, 0, $width, $height, imagesx($source), imagesy($source));
        }
        ob_start();
        $ok = imagepng($canvas, null, 6);
        $content = (string) ob_get_clean();
        if (!$ok || $content === '') {
            throw new RuntimeException('参考图画板编码失败');
        }
        return ['content' => $content, 'mime' => 'image/png', 'filename' => 'reference-board.png', '_reference_originals' => $images, '_reference_count' => count($images)];
    }

    private function freeReferenceImage(AssetStorage $storage, array $request): ?array
    {
        if (trim((string) ($request['reference_image_url'] ?? '')) === '') {
            return null;
        }
        return $this->combinedReferenceImage($storage, [
            'source_image_path' => $request['reference_image_url'],
            'source_image_backup_path' => $request['reference_image_backup_url'] ?? '',
            'reference_images_json' => $request['reference_images_json'] ?? '[]',
        ]);
    }

    private function freezeFreeReference(int $jobId, array $request, ?array $reference): void
    {
        $actual = $reference === null ? '' : hash('sha256', (string) ($reference['content'] ?? ''));
        $frozen = trim((string) ($request['outbound_reference_sha256'] ?? ''));
        if ($frozen !== '' && !hash_equals($frozen, $actual)) {
            throw new RuntimeException('自由创作参考图与已冻结内容不一致');
        }
        if ($frozen === '' && $actual !== '') {
            Db::name('free_generation_jobs')->where('job_id', $jobId)->update(['outbound_reference_sha256' => $actual, 'updated_at' => Web::now()]);
        }
    }

    private function matchesReferenceBytes(array $item, array $reference): bool
    {
        $generated = $this->imageContent($item);
        if ($generated === null) {
            return false;
        }
        foreach ((array) ($reference['_reference_originals'] ?? [$reference]) as $original) {
            $content = is_array($original) ? (string) ($original['content'] ?? '') : '';
            if ($content !== '' && hash_equals(hash('sha256', $content), hash('sha256', $generated))) {
                return true;
            }
        }
        return false;
    }

    private function persistOutput(AssetStorage $storage, array $item, int $merchantId, string $jobNo, int $width, int $height): array
    {
        $content = $this->imageContent($item);
        if ($content === null) {
            throw new RuntimeException('模型返回中没有图片数据');
        }
        $this->assertImageBounds($content);
        if (!extension_loaded('gd')) {
            return $storage->storeImageRecord($content, $merchantId, $jobNo, 'generation-output');
        }
        $source = @imagecreatefromstring($content);
        $destination = imagecreatetruecolor($width, $height);
        if ($source === false || $destination === false) {
            throw new RuntimeException('生成图片无法处理尺寸');
        }
        $white = imagecolorallocate($destination, 255, 255, 255);
        imagefill($destination, 0, 0, $white);
        $scale = min($width / max(1, imagesx($source)), $height / max(1, imagesy($source)));
        $drawWidth = max(1, (int) round(imagesx($source) * $scale));
        $drawHeight = max(1, (int) round(imagesy($source) * $scale));
        imagecopyresampled($destination, $source, (int) (($width - $drawWidth) / 2), (int) (($height - $drawHeight) / 2), 0, 0, $drawWidth, $drawHeight, imagesx($source), imagesy($source));
        ob_start();
        $ok = imagepng($destination, null, 6);
        $output = (string) ob_get_clean();
        if (!$ok || $output === '') {
            throw new RuntimeException('生成图片尺寸编码失败');
        }
        return $storage->storeImageRecord($output, $merchantId, $jobNo, 'generation-output-' . $width . 'x' . $height);
    }

    private function imageContent(array $item): ?string
    {
        if (!empty($item['b64_json'])) {
            $encoded = trim((string) $item['b64_json']);
            if ($encoded === '' || strlen($encoded) > (int) ceil(self::MAX_IMAGE_BYTES * 4 / 3) + 8) {
                throw new RuntimeException('模型返回的图片编码超过安全上限');
            }
            $content = base64_decode($encoded, true);
            return is_string($content) ? $content : null;
        }
        return !empty($item['url']) ? $this->download((string) $item['url']) : null;
    }

    private function assertImageBounds(string $content): void
    {
        $size = @getimagesizefromstring($content);
        $width = (int) ($size[0] ?? 0);
        $height = (int) ($size[1] ?? 0);
        if ($content === '' || strlen($content) > self::MAX_IMAGE_BYTES || !is_array($size)
            || $width <= 0 || $height <= 0
            || $width > self::MAX_IMAGE_DIMENSION || $height > self::MAX_IMAGE_DIMENSION
            || $width * $height > self::MAX_IMAGE_PIXELS) {
            throw new RuntimeException('模型返回的图片为空或超过安全尺寸');
        }
    }

    private function download(string $url): string
    {
        $target = RemoteMediaUrlGuard::publicHttpsTarget($url);
        $content = '';
        $curl = curl_init($target['url']);
        curl_setopt_array($curl, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_RESOLVE => $target['resolve'],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 90,
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$content): int {
                if (strlen($content) + strlen($chunk) > self::MAX_IMAGE_BYTES) {
                    return 0;
                }
                $content .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($ok === false || $status < 200 || $status >= 300 || $content === '') {
            throw new RuntimeException('下载生成图片失败');
        }
        return $content;
    }

    private function cleanupStoredAsset(AssetStorage $storage, array $asset): void
    {
        foreach (array_unique(array_filter([(string) ($asset['file_url'] ?? ''), (string) ($asset['backup_file_url'] ?? '')])) as $url) {
            try {
                $storage->deleteStoredUrl($url);
            } catch (Throwable) {
            }
        }
    }

    private function assertItemActive(int $jobId, int $itemId): void
    {
        if ((string) Db::name('generation_jobs')->where('id', $jobId)->value('status') === 'cancelled'
            || (string) Db::name('generation_job_items')->where('id', $itemId)->value('status') === 'cancelled') {
            throw new RuntimeException('任务已取消，上游返回结果已丢弃');
        }
    }

    private function updateProgress(int $jobId, int $current, int $total, string $stage, string $message): void
    {
        Db::name('generation_jobs')->where('id', $jobId)->update([
            'progress_current' => max(0, min($current, $total)),
            'progress_total' => max(0, $total),
            'progress_stage' => $stage,
            'progress_message' => $message,
            'updated_at' => Web::now(),
        ]);
    }

    private function transactionWithRetry(callable $callback): mixed
    {
        for ($attempt = 1; $attempt <= 12; $attempt++) {
            try {
                return Db::transaction($callback);
            } catch (Throwable $exception) {
                $message = strtolower($exception->getMessage());
                if ((!str_contains($message, 'database is locked') && !str_contains($message, 'deadlock') && !str_contains($message, 'serialization failure')) || $attempt >= 12) {
                    throw $exception;
                }
                usleep(random_int(50000, 150000) * $attempt);
            }
        }
        throw new RuntimeException('数据库并发事务重试失败');
    }

    private function upstreamSize(int $width, int $height): string
    {
        $ratio = $width / max(1, $height);
        return $ratio >= 1.15 ? '1536x1024' : ($ratio <= 0.87 ? '1024x1536' : '1024x1024');
    }

    private function jobWithCapturedModel(array $job): array
    {
        $snapshot = json_decode((string) ($job['route_snapshot_json'] ?? ''), true);
        $captured = is_array($snapshot) ? trim((string) ($snapshot['resolvedModel'] ?? '')) : '';
        if ($captured !== '') {
            $job['model'] = $captured;
        }
        return $job;
    }

    private function capturedMediaRoute(array $job): array
    {
        $snapshot = json_decode((string) ($job['route_snapshot_json'] ?? ''), true);
        $snapshot = is_array($snapshot) ? $snapshot : [];
        $modelId = max(0, (int) ($snapshot['resolvedModelId'] ?? $job['resolved_ai_model_id'] ?? 0));
        $gateway = strtolower(trim((string) ($snapshot['resolvedGateway'] ?? 'sub2api')));
        return ['modelId' => $modelId > 0 ? $modelId : null, 'gateway' => $gateway ?: 'sub2api'];
    }

    private function capturedCapability(array $job): string
    {
        $snapshot = json_decode((string) ($job['route_snapshot_json'] ?? ''), true);
        return is_array($snapshot) ? trim((string) ($snapshot['capability'] ?? '')) : '';
    }
}
