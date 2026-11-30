<?php

declare(strict_types=1);

namespace app\controller;

use app\BaseController;
use app\service\AssetStorage;
use app\service\GenerationOperationResult;
use app\support\Web;
use think\Response;
use think\facade\Db;
use think\facade\Session;

abstract class MerchantController extends BaseController
{
    protected const ASSET_EXPORT_MAX_ITEMS = 100;
    protected const ASSET_EXPORT_MAX_BYTES = 500 * 1024 * 1024;

    protected function safeArchiveName(string $name): string
    {
        $name = preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/u', '-', trim($name)) ?? '';
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name, " .\t\n\r\0\x0B");
        return mb_substr($name !== '' ? $name : '生成结果', 0, 80);
    }

    protected function identity(): array
    {
        return [
            Db::name('merchants')->where('id', (int) Session::get('merchant_id'))->find(),
            Db::name('merchant_users')->where('id', (int) Session::get('merchant_user_id'))->find(),
        ];
    }

    protected function availableGenerationCredits(int $merchantId, int $balance): int
    {
        $pendingJobs = Db::name('generation_jobs')->where('merchant_id', $merchantId)
            ->whereIn('status', ['queued', 'pending_gateway'])->field('estimated_credits,actual_credits')->select()->toArray();
        $committed = array_reduce($pendingJobs, static fn (int $total, array $job): int =>
            $total + max(0, (int) $job['estimated_credits'] - (int) $job['actual_credits']), 0);
        return max(0, $balance - $committed);
    }

    protected function freeCreateWantsJson(): bool
    {
        return $this->request->isAjax()
            || str_contains(strtolower((string) $this->request->header('accept', '')), 'application/json');
    }

    protected function freeCreateError(
        string $message,
        int $status = 422,
        string $errorCode = 'validation_failed',
        string $stage = 'validation',
        bool $jobCreated = false,
        bool $creditsReserved = false,
        string $refundStatus = 'not_applicable',
        bool $retryable = false,
        ?int $jobId = null
    ): Response {
        if ($this->freeCreateWantsJson()) {
            return Response::create(GenerationOperationResult::failure(
                $errorCode, $stage, localized_job_error($message), $jobCreated, $creditsReserved,
                $refundStatus, $retryable, null, $jobId
            ), 'json')->code($status)->header(['Cache-Control' => 'no-store']);
        }
        return Web::redirect('/workspace/free-create', localized_job_error($message), 'error');
    }

    protected function freeCreateSuccess(array $job, bool $duplicate = false): Response
    {
        $jobId = max(0, (int) ($job['id'] ?? 0));
        $conversationUrl = '/workspace/free-create' . ($jobId > 0 ? '?project_id=' . $jobId : '');
        $message = $duplicate
            ? '这条创作需求已经发送，本次没有重复创建或扣点。'
            : ((string) ($job['status'] ?? '') === 'pending_gateway'
                ? '创作任务已保存，生成服务恢复后可在生成记录中重试。'
                : '创作需求已发送，可在生成记录查看进度。');
        if ($this->freeCreateWantsJson()) {
            return Response::create(GenerationOperationResult::success([
                'stage' => 'queued', 'taskCreated' => true, 'jobCreated' => true, 'jobId' => $jobId,
                'duplicate' => $duplicate, 'message' => $message, 'jobNo' => (string) ($job['job_no'] ?? ''),
                'status' => (string) ($job['status'] ?? 'queued'),
                'progressCurrent' => max(0, (int) ($job['progress_current'] ?? 0)),
                'progressTotal' => max(1, (int) ($job['progress_total'] ?? 1)),
                'progressMessage' => (string) ($job['progress_message'] ?? ''),
                'createdAt' => (string) ($job['created_at'] ?? ''),
                'redirectUrl' => $conversationUrl,
            ]), 'json')->header(['Cache-Control' => 'no-store']);
        }
        return Web::redirect($conversationUrl, $message);
    }

    protected function freeSubmissionPayloadHash(array $payload): string
    {
        $encoded = json_encode(['schema_version' => 'free_submission_v1'] + $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($encoded)) {
            throw new \RuntimeException('本次创作需求没有完整保存，请重试。');
        }
        return hash('sha256', $encoded);
    }

    protected function freeSubmissionMatches(array $job, string $payloadHash): bool
    {
        $stored = trim((string) ($job['submission_payload_hash'] ?? ''));
        return $stored === '' || hash_equals($stored, $payloadHash);
    }

    protected function cleanupUnclaimedFreeReferences(AssetStorage $storage, array $references): void
    {
        $seen = [];
        foreach ($references as $reference) {
            foreach (['url', 'backup_url'] as $key) {
                $url = trim((string) ($reference[$key] ?? ''));
                if ($url === '' || isset($seen[$url])) {
                    continue;
                }
                $seen[$url] = true;
                try { $storage->deleteStoredUrl($url); } catch (\Throwable) {}
            }
        }
    }

    protected function normalizedUploadedProductImage(object $file): array
    {
        $mime = (string) $file->getMime();
        $size = (int) $file->getSize();
        if ($size <= 0 || $size > 24 * 1024 * 1024 || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new \RuntimeException('图片仅支持 JPG、PNG、WebP，原文件不能超过 24MB。');
        }
        $path = (string) $file->getPathname();
        $content = file_get_contents($path);
        $dimensions = is_string($content) ? getimagesizefromstring($content) : false;
        if (!is_string($content) || $content === '' || !$dimensions) {
            throw new \RuntimeException('上传的图片无法识别。');
        }
        $width = (int) $dimensions[0];
        $height = (int) $dimensions[1];
        if ($size <= 8 * 1024 * 1024 && max($width, $height) <= 2400) {
            return ['content' => $content, 'mime' => $mime, 'filename' => 'reference-image'];
        }
        if (!extension_loaded('gd')) {
            throw new \RuntimeException('服务器暂时无法优化手机大图。');
        }
        $source = @imagecreatefromstring($content);
        if ($source === false) {
            throw new \RuntimeException('上传的图片无法解码。');
        }
        $scale = min(1, 2400 / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));
        $target = imagecreatetruecolor($targetWidth, $targetHeight);
        $white = imagecolorallocate($target, 255, 255, 255);
        imagefill($target, 0, 0, $white);
        imagecopyresampled($target, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
        ob_start();
        $encoded = imagewebp($target, null, 86);
        $optimized = (string) ob_get_clean();
        unset($target, $source);
        if (!$encoded || $optimized === '' || strlen($optimized) > 10 * 1024 * 1024) {
            throw new \RuntimeException('图片自动优化失败，请先压缩后重试。');
        }
        return ['content' => $optimized, 'mime' => 'image/webp', 'filename' => 'reference-image.webp'];
    }
}
