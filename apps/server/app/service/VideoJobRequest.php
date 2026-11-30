<?php

declare(strict_types=1);

namespace app\service;

use DomainException;
use RuntimeException;

final class VideoJobRequest
{
    public const PLATFORM = 'video_create';
    public const ASSET_TYPE = 'product_video';
    public const MAX_IMAGE_BYTES = 10 * 1024 * 1024;
    public const MAX_TOTAL_IMAGE_BYTES = 24 * 1024 * 1024;
    public const MAX_PROMPT_LENGTH = 7000;

    public static function isVideo(array $job): bool
    {
        return ($job['output_kind'] ?? '') === 'video' && ($job['platform'] ?? '') === self::PLATFORM;
    }

    /** Keep retired video and canvas records out of the active generation queues. */
    public static function activeJobs($query, string $prefix = ''): void
    {
        $query->where(static function ($types) use ($prefix): void {
            $types->where(static function ($images) use ($prefix): void {
                $images->where($prefix . 'output_kind', 'image')->where($prefix . 'platform', '<>', 'canvas');
            })->whereOr(static function ($videos) use ($prefix): void {
                $videos->where($prefix . 'output_kind', 'video')->where($prefix . 'platform', self::PLATFORM);
            });
        });
    }

    public static function normalize(array $input, array $capabilities, int $imageCount): array
    {
        $prompt = trim((string) ($input['prompt'] ?? ''));
        if ($prompt === '' || !mb_check_encoding($prompt, 'UTF-8') || mb_strlen($prompt) > self::MAX_PROMPT_LENGTH) {
            throw new DomainException('请填写视频描述，最多 7000 字。');
        }
        if ($imageCount > (int) $capabilities['max_references']) {
            throw new DomainException('参考图数量超过当前上限，请移除多余图片后重试。');
        }
        $mode = (string) ($input['reference_mode'] ?? 'reference');
        if (!in_array($mode, $capabilities['reference_modes'], true) || ($mode === 'first_frame' && $imageCount !== 1)) {
            throw new DomainException('用作视频首帧时，请只选择一张图片。');
        }
        $duration = filter_var($input['duration'] ?? null, FILTER_VALIDATE_INT);
        if ($duration === false || !in_array($duration, $capabilities['durations'], true)) {
            throw new DomainException('请选择可用的视频时长。');
        }
        $resolution = (string) ($input['resolution'] ?? '');
        if (!isset($capabilities['prices'][$resolution])) {
            throw new DomainException('请选择可用的清晰度。');
        }
        $ratio = (string) ($input['aspect_ratio'] ?? '');
        if ($mode === 'first_frame') {
            $ratio = '';
        } elseif ($capabilities['protocol'] === 'openai_videos') {
            [$width, $height] = array_map('intval', explode('x', $resolution, 2));
            $ratio = $width < $height ? '9:16' : '16:9';
        } elseif (!in_array($ratio, $capabilities['ratios'], true)) {
            throw new DomainException('请选择可用的视频画幅。');
        }

        return ['prompt' => $prompt, 'duration' => $duration, 'resolution' => $resolution, 'ratio' => $ratio, 'reference_mode' => $mode];
    }

    public static function image(string $content): array
    {
        $size = strlen($content);
        if ($size === 0 || $size > self::MAX_IMAGE_BYTES) {
            throw new DomainException('每张参考图需小于或等于 10 MB。');
        }
        $dimensions = @getimagesizefromstring($content);
        $mime = (string) ($dimensions['mime'] ?? '');
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new DomainException('参考图仅支持有效的 JPG、PNG 或 WebP 图片。');
        }
        [$width, $height] = $dimensions;
        if (min($width, $height) < 256 || max($width, $height) > 5760 || $width / $height < 0.4 || $width / $height > 2.5) {
            throw new DomainException('参考图每边应为 256 至 5760 像素，宽高比例应在 2:5 至 5:2 之间。');
        }

        return ['content' => $content, 'mime' => $mime, 'sha256' => hash('sha256', $content),
            'width' => $width, 'height' => $height];
    }

    public static function context(array $job): array
    {
        $context = json_decode((string) ($job['task_context_json'] ?? ''), true);
        if (!is_array($context['video_request'] ?? null)) {
            throw new RuntimeException('视频任务资料缺失。');
        }
        return $context['video_request'];
    }

    public static function readReferences(array $request, int $merchantId, AssetStorage $storage): array
    {
        $total = 0;
        $images = [];
        foreach ($request['references'] ?? [] as $reference) {
            $image = self::image($storage->readVideoReference($merchantId, $reference['id']));
            if (!hash_equals((string) $reference['sha256'], $image['sha256'])) {
                throw new RuntimeException('视频参考图已改变，请重新选择图片。');
            }
            $total += strlen($image['content']);
            if ($total > self::MAX_TOTAL_IMAGE_BYTES) {
                throw new RuntimeException('参考图总大小不能超过 24 MB。');
            }
            $images[] = $image;
        }
        return $images;
    }

    public static function discardReferences(array $job, AssetStorage $storage): void
    {
        try {
            $request = self::context($job);
            foreach ($request['references'] ?? [] as $reference) {
                $storage->deleteVideoReference((int) $job['merchant_id'], $reference['id']);
            }
        } catch (\Throwable) {
            // Scheduled cleanup also removes expired unclaimed references.
        }
    }
}
