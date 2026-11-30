<?php

declare(strict_types=1);

namespace app\service;

use think\facade\Db;

final class GenerationJobView
{
    public function enrich(array $jobs): array
    {
        $jobIds = array_values(array_filter(array_map(
            static fn (array $job): int => (int) ($job['id'] ?? 0),
            $jobs
        )));
        $itemsByJob = [];
        $assetsByJob = [];
        $assetsByItem = [];
        if ($jobIds !== []) {
            foreach (Db::name('generation_job_items')->whereIn('job_id', $jobIds)
                ->field('id,job_id,position,asset_type,status,request_id,started_at,completed_at')
                ->order('position', 'asc')->select()->toArray() as $item) {
                $itemsByJob[(int) $item['job_id']][] = $item;
            }
            foreach (Db::name('assets')->whereIn('job_id', $jobIds)->where('status', 'active')
                ->field('id,job_id,generation_item_id,asset_type,media_type,file_url,poster_url')
                ->order('id', 'asc')->select()->toArray() as $asset) {
                if (trim((string) ($asset['file_url'] ?? '')) === '') {
                    continue;
                }
                $assetsByJob[(int) $asset['job_id']][] = $asset;
                if ((int) ($asset['generation_item_id'] ?? 0) > 0) {
                    $assetsByItem[(int) $asset['generation_item_id']] = $asset;
                }
            }
        }

        foreach ($jobs as &$job) {
            $items = $itemsByJob[(int) $job['id']] ?? [];
            $assets = $assetsByJob[(int) $job['id']] ?? [];
            $startedAt = '';
            $completedAt = '';
            $completedItems = 0;
            foreach ($items as $item) {
                $started = trim((string) ($item['started_at'] ?? ''));
                $completed = trim((string) ($item['completed_at'] ?? ''));
                if ($started !== '' && ($startedAt === '' || $started < $startedAt)) {
                    $startedAt = $started;
                }
                if ($completed !== '' && ($completedAt === '' || $completed > $completedAt)) {
                    $completedAt = $completed;
                }
                if ((string) ($item['status'] ?? '') === 'completed' && isset($assetsByItem[(int) $item['id']])) {
                    $completedItems++;
                }
            }
            $expected = max(count($items), count(\decode_json_list($job['asset_types'] ?? '[]')), (int) ($job['progress_total'] ?? 0));
            $available = $items !== [] ? $completedItems : count($assets);
            if ($expected === 0 && $available > 0) {
                $expected = $available;
            }
            $job['generation_items'] = $items;
            $job['is_video_creation'] = VideoJobRequest::isVideo($job);
            $job['result_assets'] = $assets;
            $job['available_result_count'] = $available;
            $job['expected_result_count'] = $expected;
            $job['result_preview_urls'] = array_values(array_filter(array_map(
                static fn (array $asset): string => (string) (
                    (string) ($asset['media_type'] ?? 'image') === 'video'
                        ? ($asset['poster_url'] ?? '')
                        : ($asset['file_url'] ?? '')
                ),
                array_slice($assets, 0, 4)
            )));
            $job['duration_label'] = $this->durationLabel($job, $startedAt, $completedAt);
            $job['progress_message'] = VisibleCopy::merchantProgress(
                \user_credit_terms((string) ($job['progress_message'] ?? ''))
            );
            $rawError = trim((string) ($job['error_message'] ?? ''));
            $job['error_message'] = $rawError === '' ? '' : \localized_job_error($rawError);
            $job['can_cancel'] = $this->canCancel($job, $items);
            $job['result_status'] = $this->resultStatus((string) ($job['status'] ?? ''), $available, $expected);
            $job['result_status_label'] = match ($job['result_status']) {
                'available' => '结果可用',
                'partial' => '部分可用',
                'missing' => '结果缺失',
                'pending' => '等待结果',
                default => '暂无结果',
            };
            $job['is_active_vertical_job'] = $job['is_video_creation']
                || ((string) ($job['output_kind'] ?? 'image') === 'image' && (string) ($job['platform'] ?? '') !== 'canvas');
        }
        unset($job);

        return $jobs;
    }

    private function canCancel(array $job, array $items): bool
    {
        if ((string) ($job['output_kind'] ?? 'image') !== 'image'
            || (string) ($job['platform'] ?? '') === 'canvas'
            || !in_array((string) ($job['status'] ?? ''), ['pending_gateway', 'queued', 'running'], true)
            || trim((string) ($job['new_api_request_id'] ?? '')) !== '') {
            return false;
        }
        if ($items === []) {
            return in_array((string) ($job['status'] ?? ''), ['pending_gateway', 'queued'], true);
        }
        foreach ($items as $item) {
            if (!in_array((string) ($item['status'] ?? ''), ['pending_gateway', 'queued'], true)
                || trim((string) ($item['request_id'] ?? '')) !== ''
                || !empty($item['started_at'])) {
                return false;
            }
        }
        return true;
    }

    private function resultStatus(string $status, int $available, int $expected): string
    {
        if (in_array($status, ['pending_gateway', 'queued', 'running', 'processing', 'retrying', 'manual_review'], true)) {
            return 'pending';
        }
        if ($expected > 0 && $available >= $expected) {
            return 'available';
        }
        if ($available > 0) {
            return 'partial';
        }
        return in_array($status, ['completed', 'partial', 'failed', 'result_missing'], true) && $expected > 0
            ? 'missing'
            : 'none';
    }

    private function durationLabel(array $job, string $startedAt, string $completedAt): string
    {
        $status = (string) ($job['status'] ?? '');
        if ($startedAt === '') {
            if (in_array($status, ['pending_gateway', 'queued'], true)) {
                return '尚未开始';
            }
            $startedAt = (string) ($job['created_at'] ?? '');
        }
        $started = strtotime($startedAt);
        if ($started === false) {
            return '-';
        }
        if (in_array($status, ['running', 'processing', 'manual_review'], true)) {
            return '已用 ' . $this->formatSeconds(max(0, time() - $started));
        }
        $ended = strtotime($completedAt !== '' ? $completedAt : (string) ($job['updated_at'] ?? ''));
        return $ended === false || $ended < $started ? '-' : $this->formatSeconds($ended - $started);
    }

    private function formatSeconds(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . ' 秒';
        }
        $minutes = intdiv($seconds, 60);
        if ($minutes < 60) {
            return $minutes . ' 分 ' . ($seconds % 60) . ' 秒';
        }
        return intdiv($minutes, 60) . ' 小时 ' . ($minutes % 60) . ' 分';
    }
}
