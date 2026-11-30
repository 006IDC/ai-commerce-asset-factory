<?php

declare(strict_types=1);

namespace app\controller;

use app\service\AssetStorage;
use app\service\GenerationItemQueue;
use app\service\GenerationSubmissionGuard;
use app\service\PlanService;
use app\service\VideoGateway;
use app\service\VideoJobRequest;
use app\support\Audit;
use app\support\Web;
use DomainException;
use Throwable;
use think\Response;
use think\facade\Db;

final class MerchantVideoCreate extends MerchantController
{
    public function index(VideoGateway $gateway, AssetStorage $storage): Response
    {
        [$merchant] = $this->identity();
        $from = max(0, (int) $this->request->get('from', 0));
        $job = $from > 0 ? Db::name('generation_jobs')->where('id', $from)
            ->where('merchant_id', $merchant['id'])->whereIn('status', ['failed', 'result_missing'])->find() : null;
        if (!$job || !VideoJobRequest::isVideo($job)) {
            return $this->page($gateway, $storage);
        }
        $request = VideoJobRequest::context($job);
        return $this->page($gateway, $storage, [
            'prompt' => $request['prompt'], 'resolution' => $request['resolution'],
            'duration' => $request['duration'], 'aspect_ratio' => $request['ratio'],
        ], $request['references'] !== [] ? '已带入上次的视频描述和规格，如需使用参考图，请重新选择。' : '');
    }

    public function submit(
        VideoGateway $gateway,
        AssetStorage $storage,
        PlanService $plans,
        GenerationSubmissionGuard $guard,
        GenerationItemQueue $queue
    ): Response {
        [$merchant, $user] = $this->identity();
        $merchantId = (int) $merchant['id'];
        $input = [
            'prompt' => (string) $this->request->post('prompt', ''),
            'duration' => (string) $this->request->post('duration', ''),
            'resolution' => (string) $this->request->post('resolution', ''),
            'aspect_ratio' => (string) $this->request->post('aspect_ratio', ''),
            'reference_mode' => (string) $this->request->post('reference_mode', 'reference'),
        ];
        $stored = [];
        $submissionKey = '';
        $payloadHash = '';

        try {
            $capabilities = $gateway->publicSettings();
            $files = $this->uploadedImages();
            if (count($files) > (int) $capabilities['max_references']) {
                throw new DomainException('参考图数量超过当前上限，请移除多余图片后重试。');
            }
            $images = $this->readImages($files);
            $request = VideoJobRequest::normalize($input, $capabilities, count($images));
            if ($capabilities['protocol'] === 'openai_videos' && $images !== []) {
                $expected = $request['resolution'];
                if ($images[0]['width'] . 'x' . $images[0]['height'] !== $expected) {
                    throw new DomainException('这张参考图的像素尺寸应与所选画面尺寸一致。');
                }
            }
            $submissionKey = $guard->scopedKey(
                $guard->normalize($this->request->post('client_request_id', '')),
                VideoJobRequest::PLATFORM
            );
            $payloadHash = $guard->payloadHash('video-generation-v1', $request + [
                'references' => array_column($images, 'sha256'),
            ]);
            if ($existing = $guard->existing($merchantId, $submissionKey)) {
                $guard->assertMatches($existing, $payloadHash);
                return $this->queued($existing, true);
            }
            if (!$capabilities['ready'] || !$storage->configuration()['configured']) {
                throw new DomainException('视频生成暂不可用，你可以稍后再试。');
            }
            $route = $gateway->snapshot();
            $credits = (int) $capabilities['prices'][$request['resolution']] * $request['duration'];
            if ($this->availableGenerationCredits($merchantId, (int) $merchant['credit_balance']) < $credits) {
                throw new DomainException("可用点数不足，生成视频需要 {$credits} 点。");
            }

            $jobNo = 'VIDEO-' . date('ymd-His') . '-' . strtoupper(bin2hex(random_bytes(5)));
            foreach ($images as $image) {
                $stored[] = ['id' => $storage->storeVideoReference($merchantId, $image['content']), 'sha256' => $image['sha256']];
            }
            unset($images);
            $request['references'] = $stored;
            $created = Db::transaction(function () use (
                $merchantId, $user, $plans, $guard, $submissionKey, $payloadHash, $request, $route, $jobNo, $credits, $queue
            ): array {
                $locked = Db::name('merchants')->where('id', $merchantId)->lock(true)->find();
                if (!$locked || $locked['status'] !== 'active') {
                    throw new DomainException('商户账户当前不可用。');
                }
                if ($existing = $guard->existing($merchantId, $submissionKey)) {
                    $guard->assertMatches($existing, $payloadHash);
                    return $existing;
                }
                $capacity = $plans->canStartJobs($merchantId);
                if (!$capacity['allowed']) {
                    throw new DomainException($capacity['message']);
                }
                if ($this->availableGenerationCredits($merchantId, (int) $locked['credit_balance']) < $credits) {
                    throw new DomainException("可用点数不足，生成视频需要 {$credits} 点。");
                }
                $now = Web::now();
                $id = (int) Db::name('generation_jobs')->insertGetId([
                    'merchant_id' => $merchantId,
                    'job_no' => $jobNo,
                    'client_submission_id' => $submissionKey,
                    'submission_payload_hash' => $payloadHash,
                    'output_kind' => 'video',
                    'platform' => VideoJobRequest::PLATFORM,
                    'asset_types' => json_encode([VideoJobRequest::ASSET_TYPE], JSON_THROW_ON_ERROR),
                    'task_brief' => $request['prompt'],
                    'task_context_json' => json_encode(['video_request' => $request], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'submitted_by_user_id' => (int) $user['id'],
                    'submitted_ip' => $this->request->ip(),
                    'status' => 'queued',
                    'safety_status' => 'pending',
                    'estimated_credits' => $credits,
                    'progress_total' => 1,
                    'progress_message' => '视频任务已提交，正在等待处理。',
                    'model' => (string) $route['model'],
                    'route_snapshot_json' => json_encode($route, JSON_THROW_ON_ERROR),
                    'pricing_snapshot_json' => json_encode(['credits' => $credits, 'seconds' => $request['duration']], JSON_THROW_ON_ERROR),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $queue->createItems($id, $merchantId, [VideoJobRequest::ASSET_TYPE], $credits, 'queued');
                return ['id' => $id, 'job_no' => $jobNo];
            });
            if ($created['job_no'] !== $jobNo) {
                $this->discardReferences($storage, $merchantId, $stored);
                return $this->queued($created, true);
            }
        } catch (Throwable $exception) {
            if ($submissionKey !== '' && $payloadHash !== '') {
                try {
                    $existing = $guard->existing($merchantId, $submissionKey);
                } catch (Throwable) {
                    // Preserve staged files if it is unclear whether the transaction was committed.
                    return $this->page($gateway, $storage, $input, '暂时无法确认提交结果，请在我的作品中查看。')->code(503);
                }
                if ($existing && hash_equals((string) $existing['submission_payload_hash'], $payloadHash)) {
                    if ($existing['job_no'] !== ($jobNo ?? null)) {
                        $this->discardReferences($storage, $merchantId, $stored);
                    }
                    return $this->queued($existing, true);
                }
            }
            $this->discardReferences($storage, $merchantId, $stored);
            $message = $exception instanceof DomainException
                ? $exception->getMessage()
                : merchant_operation_error($exception->getMessage(), '视频任务没有提交，请稍后重试。');
            if ($files ?? []) {
                $message .= ' 请重新选择参考图。';
            }
            return $this->page($gateway, $storage, $input, $message)->code(422);
        }

        Audit::log('merchant_user', (int) $user['id'], 'video_generation.create', 'generation_job', (int) $created['id'], $this->request->ip(), [
            'seconds' => $request['duration'],
            'resolution' => $request['resolution'],
            'reference_count' => count($stored),
        ]);
        return $this->queued($created);
    }

    private function page(VideoGateway $gateway, AssetStorage $storage, array $selected = [], string $error = ''): Response
    {
        [$merchant, $user] = $this->identity();
        $capabilities = $gateway->publicSettings();
        $prices = $capabilities['prices'];
        return $this->render('merchant/video_create', compact('merchant', 'user', 'selected') + [
            'pageTitle' => '视频创作',
            'videoReady' => $capabilities['ready'] && $storage->configuration()['configured'],
            'maxReferences' => $capabilities['max_references'],
            'maxImageBytes' => VideoJobRequest::MAX_IMAGE_BYTES,
            'maxTotalImageBytes' => VideoJobRequest::MAX_TOTAL_IMAGE_BYTES,
            'durations' => $capabilities['durations'],
            'videoUsesFixedSize' => $capabilities['protocol'] === 'openai_videos',
            'allowsFirstFrameMode' => in_array('first_frame', $capabilities['reference_modes'], true),
            'ratios' => $capabilities['ratios'],
            'resolutions' => $capabilities['resolutions'],
            'creditPerSecond' => (int) (reset($prices) ?: 0),
            'creditsByResolution' => $prices,
            'clientRequestId' => bin2hex(random_bytes(16)),
        ] + ($error !== '' ? ['flashError' => $error] : []));
    }

    private function uploadedImages(): array
    {
        foreach ((array) ($_FILES['images']['error'] ?? []) as $error) {
            if ($error !== UPLOAD_ERR_OK && $error !== UPLOAD_ERR_NO_FILE) {
                throw new DomainException('至少一张参考图没有上传成功，请检查文件大小后重试。');
            }
        }
        $uploads = $this->request->file();
        $files = (array) ($uploads['images'] ?? []);
        $expectedCount = $this->request->post('reference_count', '');
        if ($expectedCount !== '' && (string) count($files) !== (string) $expectedCount) {
            throw new DomainException('有参考图没有上传成功，请检查文件后重试。');
        }
        return $files;
    }

    private function readImages(array $files): array
    {
        $images = [];
        $total = 0;
        foreach ($files as $file) {
            $size = (int) $file->getSize();
            if ($size < 1 || $size > VideoJobRequest::MAX_IMAGE_BYTES) {
                throw new DomainException('每张参考图需小于或等于 10 MB。');
            }
            $total += $size;
            if ($total > VideoJobRequest::MAX_TOTAL_IMAGE_BYTES) {
                throw new DomainException('参考图总大小不能超过 24 MB。');
            }
            $content = file_get_contents($file->getPathname(), false, null, 0, VideoJobRequest::MAX_IMAGE_BYTES + 1);
            $images[] = VideoJobRequest::image((string) $content);
        }
        return $images;
    }

    private function discardReferences(AssetStorage $storage, int $merchantId, array $references): void
    {
        foreach ($references as $reference) {
            try {
                $storage->deleteVideoReference($merchantId, $reference['id']);
            } catch (Throwable) {
                // A storage cleanup failure must not hide the original outcome.
            }
        }
    }

    private function queued(array $job, bool $duplicate = false): Response
    {
        return Web::redirect('/workspace/jobs?type=video#job-' . (int) $job['id'], $duplicate
            ? '这条视频任务已提交，本次没有重复扣点。'
            : '视频任务已提交，可在我的作品查看进度。');
    }
}
