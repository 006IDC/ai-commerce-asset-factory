<?php

declare(strict_types=1);

namespace app\service;

use app\support\Audit;
use app\support\Web;
use RuntimeException;
use Throwable;
use think\facade\Db;

final class VideoGenerationWorker
{
    private const TASK_PREFIX = 'video-task:';
    private const MAX_POLL_SECONDS = 6 * 3600;

    public function __construct(
        private readonly VideoGateway $gateway,
        private readonly AssetStorage $storage,
        private readonly GenerationItemQueue $queue
    ) {
    }

    public function process(array $job, array $item): string
    {
        $itemId = (int) $item['id'];
        $requestId = trim((string) ($item['request_id'] ?? ''));
        $route = json_decode((string) ($job['route_snapshot_json'] ?? ''), true) ?: [];
        if ($requestId === '') {
            return $this->create($job, $itemId, $route);
        }
        if (!str_starts_with($requestId, self::TASK_PREFIX)) {
            return $this->review($job, $itemId, 'video_create_unconfirmed');
        }
        $taskId = substr($requestId, strlen(self::TASK_PREFIX));
        $stages = json_decode((string) ($item['stage_timestamps_json'] ?? ''), true) ?: [];
        $pollStarted = strtotime((string) ($stages['video_poll_since'] ?? $stages['generation_started_at'] ?? ''));
        if ($pollStarted !== false && time() - $pollStarted > self::MAX_POLL_SECONDS) {
            return $this->review($job, $itemId, 'video_query_deadline');
        }

        try {
            $result = $this->gateway->query($route, $taskId);
        } catch (Throwable) {
            $result = ['state' => 'unavailable'];
        }
        if ($result['state'] === 'failed') {
            return $this->queue->fail($itemId, '视频没有生成成功，暂扣点数已退回。')['status'];
        }
        if ($result['state'] !== 'succeeded') {
            $this->queue->deferVideo($itemId, $requestId, $result['state'] === 'pending' ? 15 : 60);
            return 'running';
        }

        try {
            $file = $this->gateway->download($route, $taskId, $result, $this->storage);
            return $this->save($job, $itemId, $requestId, $file);
        } catch (Throwable) {
            // The provider task already exists; only query/download may be retried.
            $this->queue->deferVideo($itemId, $requestId, 30);
            return 'running';
        }
    }

    private function create(array $job, int $itemId, array $route): string
    {
        try {
            $request = VideoJobRequest::context($job);
            $references = VideoJobRequest::readReferences($request, (int) $job['merchant_id'], $this->storage);
        } catch (Throwable) {
            $status = $this->queue->fail($itemId, '视频资料暂时无法读取，暂扣点数已退回。')['status'];
            VideoJobRequest::discardReferences($job, $this->storage);
            return $status;
        }

        $dispatchId = 'video-create:' . strtolower((string) $job['job_no']);
        $marked = Db::name('generation_job_items')->where('id', $itemId)->where('status', 'processing')
            ->where(static function ($query): void {
                $query->whereNull('request_id')->whereOr('request_id', '');
            })->update(['request_id' => $dispatchId, 'updated_at' => Web::now()]);
        if ($marked !== 1) {
            return 'ignored';
        }
        try {
            $result = $this->gateway->create(
                $route, $request['prompt'], $references, $request['duration'],
                $request['resolution'], $request['ratio'], $dispatchId, $request['reference_mode']
            );
        } catch (Throwable) {
            return $this->review($job, $itemId, 'video_create_unconfirmed');
        }
        if ($result['state'] === 'rejected') {
            $status = $this->queue->fail($itemId, '本次视频没有开始生成，暂扣点数已退回。')['status'];
            VideoJobRequest::discardReferences($job, $this->storage);
            return $status;
        }
        if ($result['state'] !== 'accepted') {
            return $this->review($job, $itemId, 'video_create_unconfirmed');
        }
        $taskId = self::TASK_PREFIX . $result['task_id'];
        $this->queue->deferVideo($itemId, $taskId, 10);
        VideoJobRequest::discardReferences($job, $this->storage);
        return 'running';
    }

    private function review(array $job, int $itemId, string $reason): string
    {
        $result = $this->queue->reviewVideo($itemId, '视频结果待核对，请稍后回来查看。');
        VideoJobRequest::discardReferences($job, $this->storage);
        Audit::log('system', 0, 'video_generation.needs_review', 'generation_job', (int) $job['id'], '127.0.0.1', [
            'reason' => $reason, 'item_id' => $itemId,
        ]);
        return $result['status'];
    }

    private function save(array $job, int $itemId, string $requestId, array $file): string
    {
        $request = VideoJobRequest::context($job);
        $stored = $this->storage->storeVideoRecord(
            $file['content'], $file['mime'], (int) $job['merchant_id'], (string) $job['job_no'], VideoJobRequest::ASSET_TYPE
        );
        $used = false;
        try {
            $result = Db::transaction(function () use ($job, $itemId, $requestId, $file, $request, $stored, &$used): array {
                Db::name('merchants')->where('id', $job['merchant_id'])->lock(true)->find();
                $current = Db::name('generation_jobs')->where('id', $job['id'])->lock(true)->find();
                $item = Db::name('generation_job_items')->where('id', $itemId)->lock(true)->find();
                if (!$current || !$item || $item['status'] !== 'processing' || $item['request_id'] !== $requestId) {
                    return ['status' => 'ignored'];
                }
                $existing = Db::name('assets')->where('generation_item_id', $itemId)->lock(true)->find();
                $id = (int) ($existing['id'] ?? 0);
                if ($id === 0) {
                    $now = Web::now();
                    $id = (int) Db::name('assets')->insertGetId([
                        'merchant_id' => $job['merchant_id'], 'job_id' => $job['id'], 'generation_item_id' => $itemId,
                        'asset_type' => VideoJobRequest::ASSET_TYPE, 'media_type' => 'video', 'mime_type' => $file['mime'],
                        'duration_seconds' => $request['duration'], 'file_url' => $stored['url'],
                        'backup_file_url' => $stored['backupUrl'] ?? null,
                        'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $used = true;
                }
                $result = $this->queue->complete($itemId, $id, $requestId);
                if ($result['status'] !== 'completed') {
                    throw new RuntimeException('视频结果未能结算。');
                }
                Db::name('generation_jobs')->where('id', $job['id'])
                    ->update(['actual_credits' => (int) $item['estimated_credits']]);
                return $result;
            });
        } catch (Throwable $exception) {
            // Check whether a lost commit acknowledgement left the asset attached to its job.
            $used = (bool) Db::name('assets')->where('generation_item_id', $itemId)->where('file_url', $stored['url'])->count();
            throw $exception;
        } finally {
            if (!$used) {
                foreach (array_unique(array_filter([$stored['url'], $stored['backupUrl'] ?? null])) as $url) {
                    try {
                        $this->storage->deleteStoredUrl($url);
                    } catch (Throwable) {
                        // Keep the original processing result.
                    }
                }
            }
        }
        return $result['status'];
    }
}
