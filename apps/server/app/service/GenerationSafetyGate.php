<?php

declare(strict_types=1);

namespace app\service;

use app\support\Audit;
use app\support\Web;
use Throwable;
use think\facade\Db;

final class GenerationSafetyGate
{
    public function __construct(
        private readonly ContentSafetyService $safety,
        private readonly AssetStorage $storage
    ) {
    }

    /**
     * Claims and checks one queued generation job. A null result means no safety work is due.
     */
    public function processNext(): ?array
    {
        $this->recoverStaleChecks();
        $job = $this->claimNext();
        if ($job === null) {
            return null;
        }

        $configuration = $this->safety->configuration();
        if (!$configuration['enabled']) {
            $this->markPassed($job, [
                'schema_version' => 'generation_safety_coverage_v1',
                'mode' => 'disabled',
                'checked_at' => Web::now(),
            ]);
            return ['job' => $job, 'status' => 'passed'];
        }

        $merchant = Db::name('merchants')->where('id', $job['merchant_id'])->find();
        $user = $this->submittedUser($job);
        if (!$merchant || !$user) {
            $message = '任务提交账户不存在，内容安全检查无法继续。';
            $this->markFailed($job, $message, 'failed');
            return ['job' => $job, 'status' => 'failed', 'message' => $message];
        }

        try {
            $input = $this->safetyInput($job, (bool) $configuration['externalEnabled']);
            $ipAddress = trim((string) ($job['submitted_ip'] ?? '')) ?: '127.0.0.1';
            foreach ($input['texts'] as $entry) {
                $this->safety->enforceText($merchant, $user, (string) $entry['content'], (string) $entry['source'], $ipAddress);
            }
            if ($input['images'] !== []) {
                $images = array_map(static fn (array $entry): array => (array) $entry['content'], $input['images']);
                foreach (array_chunk($images, 6) as $batch) {
                    $this->safety->enforceImages($merchant, $user, $batch, 'generation_frozen_references', $ipAddress);
                }
            }
            $this->markPassed($job, $this->coverage($input));
            return ['job' => $job, 'status' => 'passed'];
        } catch (ContentSafetyViolationException $exception) {
            $this->markFailed($job, $exception->getMessage(), 'blocked');
            return ['job' => $job, 'status' => 'blocked', 'message' => $exception->getMessage()];
        } catch (Throwable $exception) {
            $attempts = (int) ($job['safety_attempts'] ?? 0) + 1;
            if ($exception instanceof ContentSafetyUnavailableException || $attempts < 3) {
                $this->defer($job, $exception->getMessage(), $attempts);
                return ['job' => $job, 'status' => 'retrying', 'message' => $exception->getMessage()];
            }
            $message = '内容安全检查失败：' . localized_job_error($exception->getMessage());
            $this->markFailed($job, $message, 'failed');
            return ['job' => $job, 'status' => 'failed', 'message' => $message];
        }
    }

    private function claimNext(): ?array
    {
        $now = Web::now();
        $query = Db::name('generation_jobs')->where('status', 'queued');
        VideoJobRequest::activeJobs($query);
        $candidateIds = $query
            ->whereIn('safety_status', ['pending', 'retrying'])
            ->where(static function ($query) use ($now): void {
                $query->whereNull('safety_next_retry_at')->whereOr('safety_next_retry_at', '<=', $now);
            })
            ->order('id', 'asc')->limit(20)->column('id');

        foreach ($candidateIds as $candidateId) {
            $claimed = Db::transaction(function () use ($candidateId): ?array {
                $job = Db::name('generation_jobs')->where('id', (int) $candidateId)->lock(true)->find();
                if (!$job || $job['status'] !== 'queued' || !in_array((string) ($job['safety_status'] ?? 'pending'), ['pending', 'retrying'], true)) {
                    return null;
                }
                if (!empty($job['safety_next_retry_at']) && (string) $job['safety_next_retry_at'] > Web::now()) {
                    return null;
                }
                Db::name('generation_jobs')->where('id', $job['id'])->update([
                    'safety_status' => 'checking',
                    'progress_stage' => 'safety_check',
                    'progress_message' => '正在后台进行内容安全检查',
                    'updated_at' => Web::now(),
                ]);
                return $job;
            });
            if ($claimed !== null) {
                return $claimed;
            }
        }

        return null;
    }

    private function safetyInput(array $job, bool $includeImages): array
    {
        $texts = [];
        $images = [];
        $platform = (string) $job['platform'];

        if (VideoJobRequest::isVideo($job)) {
            $request = VideoJobRequest::context($job);
            $texts[] = ['source' => 'video_description', 'content' => (string) $request['prompt']];
            if ($includeImages) {
                foreach (VideoJobRequest::readReferences($request, (int) $job['merchant_id'], $this->storage) as $index => $reference) {
                    $images[] = ['source' => 'video_reference_' . ($index + 1), 'content' => $reference];
                }
            }
            return compact('texts', 'images');
        }

        if ($platform === 'free') {
            $free = Db::name('free_generation_jobs')->where('job_id', $job['id'])->find();
            if ($free) {
                $texts[] = ['source' => 'free_generation_text', 'content' => (string) $free['prompt']];
                if ($includeImages && !empty($free['reference_image_url'])) {
                    $images[] = ['source' => 'free_generation_image', 'content' => $this->storage->readImageWithBackup((string) $free['reference_image_url'], (string) ($free['reference_image_backup_url'] ?? ''))];
                }
                if ($includeImages) {
                    foreach ($this->decodeList($free['reference_images_json'] ?? null) as $index => $reference) {
                        $url = trim((string) ($reference['url'] ?? ''));
                        if ($url === '') {
                            continue;
                        }
                        $images[] = [
                            'source' => 'free_generation_image_' . ($index + 2),
                            'content' => $this->storage->readImageWithBackup($url, (string) ($reference['backup_url'] ?? '')),
                        ];
                    }
                }
            }
            return compact('texts', 'images');
        }

        $context = json_decode((string) ($job['task_context_json'] ?? ''), true);
        $snapshot = is_array($context) && is_array($context['brief_snapshot'] ?? null)
            ? $context['brief_snapshot']
            : [];
        $texts[] = ['source' => 'product_suite_text', 'content' => json_encode([
            'name' => (string) ($snapshot['name'] ?? ''),
            'category' => (string) ($snapshot['category'] ?? ''),
            'confirmed_facts' => (string) ($snapshot['confirmed_facts'] ?? ''),
            'selling_points' => (array) ($snapshot['selling_points'] ?? []),
            'task_brief' => (string) ($job['task_brief'] ?? ''),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''];
        if ($includeImages) {
            foreach (array_slice((array) ($snapshot['references'] ?? []), 0, 6) as $index => $reference) {
                if (!is_array($reference) || trim((string) ($reference['url'] ?? '')) === '') {
                    continue;
                }
                $images[] = [
                    'source' => 'product_suite_reference_' . ($index + 1),
                    'content' => $this->storage->readImageWithBackup(
                        (string) $reference['url'],
                        (string) ($reference['backup_url'] ?? '')
                    ),
                ];
            }
        }

        return compact('texts', 'images');
    }

    private function coverage(array $input): array
    {
        $texts = array_map(static fn (array $entry): array => [
            'source' => (string) $entry['source'],
            'sha256' => hash('sha256', (string) $entry['content']),
        ], (array) ($input['texts'] ?? []));
        $images = array_map(static fn (array $entry): array => [
            'source' => (string) $entry['source'],
            'sha256' => hash('sha256', (string) ($entry['content']['content'] ?? '')),
        ], (array) ($input['images'] ?? []));
        $payload = ['texts' => $texts, 'images' => $images];
        return [
            'schema_version' => 'generation_safety_coverage_v1',
            'mode' => 'frozen_inputs',
            'text_count' => count($texts),
            'image_count' => count($images),
            'inputs' => $payload,
            'input_hash' => hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''),
            'checked_at' => Web::now(),
        ];
    }

    private function decodeList(mixed $value): array
    {
        if (is_array($value)) {
            return array_values($value);
        }
        $decoded = json_decode((string) $value, true);
        return is_array($decoded) ? array_values($decoded) : [];
    }

    private function submittedUser(array $job): ?array
    {
        $userId = (int) ($job['submitted_by_user_id'] ?? 0);
        if ($userId > 0) {
            $user = Db::name('merchant_users')->where('id', $userId)->where('merchant_id', $job['merchant_id'])->find();
            if ($user) {
                return $user;
            }
        }
        return Db::name('merchant_users')->where('merchant_id', $job['merchant_id'])->where('status', 'active')->order('id', 'asc')->find();
    }

    private function markPassed(array $job, array $coverage = []): void
    {
        $taskContext = json_decode((string) ($job['task_context_json'] ?? ''), true);
        $taskContext = is_array($taskContext) ? $taskContext : [];
        if ($coverage !== []) {
            $taskContext['safety_input_coverage'] = $coverage;
        }
        $taskContextJson = json_encode($taskContext, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        Db::name('generation_jobs')->where('id', $job['id'])->where('safety_status', 'checking')->update([
            'safety_status' => 'passed',
            'safety_next_retry_at' => null,
            'safety_checked_at' => Web::now(),
            'progress_stage' => 'queued',
            'progress_message' => '安全检查已通过，等待生成',
            'task_context_json' => $taskContextJson,
            'updated_at' => Web::now(),
        ]);
    }

    private function defer(array $job, string $message, int $attempts): void
    {
        $delay = min(300, 10 * (2 ** min(5, max(0, $attempts - 1))));
        $retryAt = date('Y-m-d H:i:s', time() + $delay);
        Db::name('generation_jobs')->where('id', $job['id'])->where('safety_status', 'checking')->update([
            'safety_status' => 'retrying',
            'safety_attempts' => $attempts,
            'safety_next_retry_at' => $retryAt,
            'progress_stage' => 'safety_retrying',
            'progress_message' => "内容安全服务暂时繁忙，{$delay} 秒后自动重试",
            'error_message' => mb_strimwidth($message, 0, 500, '...'),
            'updated_at' => Web::now(),
        ]);
        Audit::log('system', 0, 'generation_safety.retry_scheduled', 'generation_job', (int) $job['id'], '127.0.0.1', [
            'attempts' => $attempts, 'retry_at' => $retryAt, 'message' => $message,
        ]);
    }

    private function markFailed(array $job, string $message, string $safetyStatus): void
    {
        Db::transaction(function () use ($job, $message, $safetyStatus): void {
            $now = Web::now();
            Db::name('generation_job_items')->where('job_id', $job['id'])->whereIn('status', ['queued', 'pending_gateway'])->update([
                'status' => 'failed', 'error_message' => mb_strimwidth($message, 0, 500, '...'),
                'completed_at' => $now, 'updated_at' => $now,
            ]);
            Db::name('generation_jobs')->where('id', $job['id'])->update([
                'status' => 'failed',
                'safety_status' => $safetyStatus,
                'safety_checked_at' => $now,
                'safety_next_retry_at' => null,
                'progress_stage' => 'failed',
                'progress_message' => mb_strimwidth($message, 0, 500, '...'),
                'error_message' => mb_strimwidth($message, 0, 500, '...'),
                'updated_at' => $now,
            ]);
        });
        if (VideoJobRequest::isVideo($job)) {
            VideoJobRequest::discardReferences($job, $this->storage);
        }
        Audit::log('system', 0, 'generation_safety.blocked', 'generation_job', (int) $job['id'], '127.0.0.1', ['message' => $message]);
    }

    private function recoverStaleChecks(): void
    {
        $cutoff = date('Y-m-d H:i:s', time() - 10 * 60);
        Db::name('generation_jobs')->where('status', 'queued')->where('safety_status', 'checking')->where('updated_at', '<', $cutoff)->update([
            'safety_status' => 'retrying',
            'safety_next_retry_at' => Web::now(),
            'progress_stage' => 'safety_retrying',
            'progress_message' => '安全检查进程中断，已自动重新排队',
            'updated_at' => Web::now(),
        ]);
    }
}
