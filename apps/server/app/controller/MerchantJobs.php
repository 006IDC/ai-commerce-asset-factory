<?php

declare(strict_types=1);

namespace app\controller;

use app\service\GenerationItemQueue;
use app\service\GenerationJobView;
use app\service\VideoJobRequest;
use app\support\Audit;
use app\support\Web;
use think\Response;
use think\facade\Db;

final class MerchantJobs extends MerchantController
{
    public function jobs(GenerationJobView $jobView): Response
    {
        [$merchant, $user] = $this->identity();
        $status = trim((string) $this->request->get('status', ''));
        $status = match ($status) {
            'queued', 'pending_gateway', 'running' => 'processing',
            'partial', 'failed', 'result_missing', 'manual_review' => 'attention',
            'cancelled' => '',
            default => $status,
        };
        $type = trim((string) $this->request->get('type', ''));
        $period = trim((string) $this->request->get('period', ''));
        $page = max(1, (int) $this->request->get('page', 1));
        if (!in_array($status, ['', 'processing', 'completed', 'attention'], true)) {
            $status = '';
        }
        if (!in_array($type, ['', 'suite', 'free', 'video', 'legacy'], true)) {
            $type = '';
        }
        if (!in_array($period, ['', 'today', '7d', '30d'], true)) {
            $period = '';
        }

        $query = Db::name('generation_jobs')->alias('j')
            ->leftJoin('skus s', 's.id=j.sku_id')
            ->leftJoin('free_generation_jobs f', 'f.job_id=j.id')
            ->field('j.*,s.name as sku_name,f.prompt as free_prompt')
            ->where('j.merchant_id', $merchant['id'])
            ->whereNull('j.merchant_hidden_at');
        if ($status === 'processing') {
            $query->whereIn('j.status', ['queued', 'pending_gateway', 'running']);
        } elseif ($status === 'attention') {
            $query->whereIn('j.status', ['partial', 'failed', 'result_missing', 'manual_review']);
        } elseif ($status !== '') {
            $query->where('j.status', $status);
        }
        if ($type === 'suite') {
            $query->where('j.output_kind', 'image')->whereNotIn('j.platform', ['free', 'canvas']);
        } elseif ($type === 'free') {
            $query->where('j.output_kind', 'image')->where('j.platform', 'free');
        } elseif ($type === 'video') {
            $query->where('j.output_kind', 'video')->where('j.platform', VideoJobRequest::PLATFORM);
        } elseif ($type === 'legacy') {
            $query->where('j.platform', '<>', VideoJobRequest::PLATFORM);
            $query->where(function ($nested): void {
                $nested->where('j.output_kind', '<>', 'image')->whereOr('j.platform', 'canvas');
            });
        }
        if ($period !== '') {
            $startAt = match ($period) {
                'today' => date('Y-m-d 00:00:00'),
                '7d' => date('Y-m-d H:i:s', time() - 7 * 86400),
                '30d' => date('Y-m-d H:i:s', time() - 30 * 86400),
                default => '',
            };
            if ($startAt !== '') {
                $query->where('j.created_at', '>=', $startAt);
            }
        }
        $pageSize = 24;
        $totalJobs = (int) (clone $query)->count();
        $totalPages = max(1, (int) ceil($totalJobs / $pageSize));
        $page = min($page, $totalPages);
        $jobs = $jobView->enrich($query->order('j.id', 'desc')->page($page, $pageSize)->select()->toArray());
        $statusCounts = ['all' => 0, 'processing' => 0, 'completed' => 0, 'attention' => 0];
        foreach (Db::name('generation_jobs')->where('merchant_id', $merchant['id'])->whereNull('merchant_hidden_at')
            ->field('status,COUNT(*) AS total')->group('status')->select()->toArray() as $row) {
            $key = (string) $row['status'];
            $total = (int) $row['total'];
            $statusCounts['all'] += $total;
            if (in_array($key, ['queued', 'pending_gateway', 'running'], true)) {
                $statusCounts['processing'] += $total;
            } elseif (in_array($key, ['partial', 'failed', 'result_missing', 'manual_review'], true)) {
                $statusCounts['attention'] += $total;
            } elseif ($key === 'completed') {
                $statusCounts['completed'] += $total;
            }
        }

        return $this->render('merchant/jobs', compact(
            'merchant', 'user', 'jobs', 'status', 'type', 'period', 'page', 'pageSize', 'totalJobs', 'totalPages', 'statusCounts'
        ) + ['pageTitle' => '我的作品']);
    }

    public function jobStatuses(GenerationJobView $jobView): Response
    {
        [$merchant] = $this->identity();
        $jobs = Db::name('generation_jobs')->alias('j')
            ->leftJoin('skus s', 's.id=j.sku_id')
            ->leftJoin('free_generation_jobs f', 'f.job_id=j.id')
            ->field('j.*,s.name as sku_name,f.prompt as free_prompt')
            ->where('j.merchant_id', $merchant['id'])->whereNull('j.merchant_hidden_at')
            ->order('j.id', 'desc')->limit(100)->select()->toArray();
        $jobs = $jobView->enrich($jobs);
        $items = array_map(static function (array $job): array {
            $isFree = (string) ($job['platform'] ?? '') === 'free';
            $isVideo = !empty($job['is_video_creation']);
            $isLegacy = empty($job['is_active_vertical_job']);
            $available = (int) ($job['available_result_count'] ?? 0);
            $expected = max(1, (int) ($job['expected_result_count'] ?? 0));
            return [
                'id' => (int) $job['id'],
                'jobNo' => (string) $job['job_no'],
                'title' => $isVideo ? '视频创作' : ($isLegacy ? '历史生成记录' : ($isFree ? '自由创作' : '商品套图')),
                'projectTitle' => $isVideo ? (string) $job['task_brief'] : ($isFree
                    ? (trim((string) ($job['free_prompt'] ?? '')) ?: '自由创作')
                    : (trim((string) ($job['sku_name'] ?? '')) ?: '商品套图')),
                'status' => (string) $job['status'],
                'statusLabel' => job_status_label((string) $job['status']),
                'progressCurrent' => $available,
                'progressTotal' => $expected,
                'progressMessage' => (string) ($job['progress_message'] ?? ''),
                'errorMessage' => (string) ($job['error_message'] ?? ''),
                'resultStatus' => (string) ($job['result_status'] ?? 'none'),
                'availableResults' => $available,
                'expectedResults' => $expected,
                'canRetry' => !$isLegacy && !$isVideo && (in_array((string) $job['status'], ['failed', 'partial', 'pending_gateway', 'result_missing'], true)
                    || (string) ($job['result_status'] ?? '') === 'missing')
                    && (string) ($job['safety_status'] ?? '') !== 'blocked',
                'canCancel' => !empty($job['can_cancel']),
                'updatedAt' => (string) $job['updated_at'],
                'createdAt' => (string) $job['created_at'],
                'previewUrls' => (array) ($job['result_preview_urls'] ?? []),
                'detailUrl' => $isVideo ? '/workspace/jobs?type=video#job-' . (int) $job['id'] : '/workspace/jobs',
            ];
        }, $jobs);
        $failedCount = (int) Db::name('generation_jobs')->where('merchant_id', $merchant['id'])
            ->whereIn('status', ['failed', 'partial', 'result_missing'])->whereNull('merchant_hidden_at')->count();

        return Response::create(['ok' => true, 'jobs' => $items, 'failedCount' => $failedCount], 'json');
    }

    public function retryJob(int $id, GenerationItemQueue $itemQueue): Response
    {
        [$merchant, $user] = $this->identity();
        $job = Db::name('generation_jobs')->where('id', $id)->where('merchant_id', $merchant['id'])->find();
        if ($job && VideoJobRequest::isVideo($job)) {
            return Web::redirect('/workspace/jobs?type=video', '可在视频创作中提交新任务。', 'error');
        }
        if (!$job || !$this->isRetryableVerticalJob($job)) {
            return Web::redirect('/workspace/jobs', '该历史任务已下线，结果仍可下载，但不再支持重试。', 'error');
        }
        $expected = max((int) ($job['progress_total'] ?? 0), count(decode_json_list($job['asset_types'] ?? '[]')));
        $available = (int) Db::name('assets')->where('job_id', $id)->where('status', 'active')->where('file_url', '<>', '')->count();
        $resultMissing = in_array((string) $job['status'], ['completed', 'partial'], true) && $expected > $available;
        if ((!in_array((string) $job['status'], ['failed', 'partial', 'result_missing', 'pending_gateway'], true) && !$resultMissing)
            || (string) ($job['safety_status'] ?? '') === 'blocked') {
            return Web::redirect('/workspace/jobs', '该任务当前不可重试。', 'error');
        }
        $hasItems = $itemQueue->hasItems($id);
        $reactivated = $hasItems ? $itemQueue->activatePendingItems($id) : 0;
        if ($hasItems && $reactivated === 0) {
            return Web::redirect('/workspace/jobs', '没有可重新生成的失败图片。', 'error');
        }
        $now = Web::now();
        Db::name('generation_jobs')->where('id', $id)->update([
            'status' => 'queued', 'error_message' => null, 'progress_current' => min($available, $expected),
            'progress_total' => $expected, 'progress_stage' => 'queued',
            'progress_message' => $available > 0 ? "已重新排队，将从 {$available}/{$expected} 继续生成" : '已重新排队，等待处理',
            'safety_status' => (string) ($job['safety_status'] ?? '') === 'failed' ? 'pending' : (string) ($job['safety_status'] ?? 'pending'),
            'updated_at' => $now,
        ]);
        Audit::log('merchant_user', (int) $user['id'], 'generation_job.retry', 'generation_job', $id, $this->request->ip());

        return Web::redirect('/workspace/jobs', '任务已重新排队。');
    }

    public function cancelJob(int $id, GenerationItemQueue $itemQueue): Response
    {
        [$merchant, $user] = $this->identity();
        $job = Db::name('generation_jobs')->where('id', $id)->where('merchant_id', $merchant['id'])->find();
        if (!$job || !$this->isRetryableVerticalJob($job)) {
            return Web::redirect('/workspace/jobs', '该任务不支持取消。', 'error');
        }
        $result = $itemQueue->cancel($id, (int) $merchant['id']);
        if ($result === null) {
            return Web::redirect('/workspace/jobs', '任务已开始请求生成服务，当前不能取消。', 'error');
        }
        Audit::log('merchant_user', (int) $user['id'], 'generation_job.cancel', 'generation_job', $id, $this->request->ip(), $result);
        return Web::redirect('/workspace/jobs', (int) $result['completed'] > 0
            ? '任务已取消，已完成图片仍可下载，未使用点数已退回。'
            : '任务已取消，未使用点数已退回。');
    }

    public function hideFailedJob(int $id): Response
    {
        [$merchant, $user] = $this->identity();
        $job = Db::name('generation_jobs')->where('id', $id)->where('merchant_id', $merchant['id'])->find();
        if (!$job || !in_array((string) $job['status'], ['failed', 'result_missing'], true) || !empty($job['merchant_hidden_at'])) {
            return Web::redirect('/workspace/jobs', '只能隐藏失败任务。', 'error');
        }
        $now = Web::now();
        Db::name('generation_jobs')->where('id', $id)->update(['merchant_hidden_at' => $now, 'updated_at' => $now]);
        Audit::log('merchant_user', (int) $user['id'], 'generation_job.hide_failed', 'generation_job', $id, $this->request->ip());
        return Web::redirect('/workspace/jobs', '失败任务已从列表隐藏。');
    }

    private function isRetryableVerticalJob(array $job): bool
    {
        if ((string) ($job['output_kind'] ?? 'image') !== 'image' || (string) ($job['platform'] ?? '') === 'canvas') {
            return false;
        }
        $context = json_decode((string) ($job['task_context_json'] ?? ''), true);
        $mode = is_array($context) ? (string) ($context['mode'] ?? '') : '';
        return !in_array($mode, ['detail_page', 'image_tool', 'video', 'canvas'], true);
    }
}
