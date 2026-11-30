<?php

declare(strict_types=1);

namespace app\service;

use app\support\RemoteMediaUrlGuard;
use RuntimeException;

/** Video gateway transport. A snapshot contains identity only, never a credential. */
final class VideoGateway
{
    private const RATIOS = ['16:9', '9:16', '1:1', '4:3', '3:4', '21:9'];
    private const OPENAI_SIZES = ['720x1280', '1280x720', '1024x1792', '1792x1024'];
    private const MAX_RESPONSE_BYTES = 1048576;

    public function __construct(private readonly SystemSettings $settings)
    {
    }

    public function publicSettings(): array
    {
        $protocol = $this->settings->get('video_protocol');
        $price768 = min(1000000, (int) $this->settings->get('video_768p_credits_per_second'));
        $price2k = min(1000000, (int) $this->settings->get('video_2k_credits_per_second'));
        $prices = [];
        if ($protocol === 'openai_videos') {
            $price720 = min(1000000, (int) $this->settings->get('video_openai_720p_credits_per_second'));
            $price1024 = min(1000000, (int) $this->settings->get('video_openai_1024p_credits_per_second'));
            foreach (self::OPENAI_SIZES as $size) {
                $price = str_starts_with($size, '1024') || str_starts_with($size, '1792') ? $price1024 : $price720;
                if ($price > 0) {
                    $prices[$size] = $price;
                }
            }
        } else {
            if ($price768 > 0) $prices['768P'] = $price768;
            if ($price2k > 0) $prices['2K'] = $price2k;
        }
        $enabled = $this->settings->get('video_gateway_enabled') === '1';
        return [
            'enabled' => $enabled,
            'ready' => $enabled && $this->currentRoute() !== null && $prices !== [],
            'protocol' => $protocol,
            'max_references' => $protocol === 'openai_videos' ? 1 : max(1, min(9, (int) $this->settings->get('video_max_references'))),
            'min_duration' => 4,
            'max_duration' => $protocol === 'openai_videos' ? 12 : 15,
            'durations' => $protocol === 'openai_videos' ? [4, 8, 12] : range(4, 15),
            'ratios' => $protocol === 'openai_videos' ? ['9:16', '16:9'] : self::RATIOS,
            'reference_modes' => $protocol === 'openai_videos' ? ['reference'] : ['reference', 'first_frame'],
            'resolutions' => array_keys($prices),
            'prices' => $prices,
        ];
    }

    public function adminSettings(): array
    {
        return [
            'enabled' => $this->settings->get('video_gateway_enabled') === '1',
            'protocol' => $this->settings->get('video_protocol'),
            'base_url' => $this->settings->get('video_base_url'),
            'h3_create_path' => $this->settings->get('video_h3_create_path'),
            'h3_query_path' => $this->settings->get('video_h3_query_path'),
            'key_configured' => trim($this->settings->get('video_service_key')) !== '',
            'sub2api_fallback_available' => $this->settings->get('sub2api_enabled') === '1'
                && trim($this->settings->get('sub2api_service_key')) !== ''
                && self::validBaseUrl($this->settings->get('sub2api_base_url')),
            'model' => $this->settings->get('video_model'),
            'max_references' => max(1, min(9, (int) $this->settings->get('video_max_references'))),
            'price_768p' => $this->settings->get('video_768p_credits_per_second'),
            'price_2k' => $this->settings->get('video_2k_credits_per_second'),
            'price_openai_720p' => $this->settings->get('video_openai_720p_credits_per_second'),
            'price_openai_1024p' => $this->settings->get('video_openai_1024p_credits_per_second'),
            'timeout_seconds' => $this->settings->get('video_timeout_seconds'),
            'ready' => $this->publicSettings()['ready'],
        ];
    }

    public function snapshot(): array
    {
        $route = $this->currentRoute();
        if ($this->settings->get('video_gateway_enabled') !== '1' || $route === null) {
            throw new RuntimeException('视频服务尚未配置完成。');
        }
        unset($route['key']);
        return $route;
    }

    /** @param array<int,array{content:string,mime:string}> $references */
    public function create(array $route, string $prompt, array $references, int $duration, string $resolution, string $ratio, string $requestId, string $referenceMode = 'reference'): array
    {
        $rejected = ['state' => 'rejected', 'task_id' => ''];
        if ($this->settings->get('video_gateway_enabled') !== '1') {
            return $rejected;
        }
        $current = $this->matchingRoute($route);
        if ($current === null) {
            return $rejected;
        }
        if ($current['protocol'] === 'openai_videos') {
            return $this->createOpenAi($current, $prompt, $references, $duration, $resolution, $ratio, $requestId, $referenceMode);
        }
        $ratioAllowed = $referenceMode === 'first_frame'
            || in_array($ratio, self::RATIOS, true)
            || ($references !== [] && $ratio === 'adaptive');
        if (trim($prompt) === '' || mb_strlen($prompt) > 7000 || $duration < 4 || $duration > 15
            || !in_array($resolution, ['768P', '2K'], true) || !$ratioAllowed
            || !in_array($referenceMode, ['reference', 'first_frame'], true)
            || count($references) > max(1, min(9, (int) $this->settings->get('video_max_references')))
            || ($referenceMode === 'first_frame' && count($references) !== 1)
            || !preg_match('/^[A-Za-z0-9._:-]{1,120}$/', $requestId)) {
            return $rejected;
        }
        $content = [['type' => 'text', 'text' => $prompt]];
        $bytes = 0;
        foreach ($references as $reference) {
            $mime = (string) ($reference['mime'] ?? '');
            $image = $reference['content'] ?? null;
            if (!is_string($image) || $image === '' || !in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)
                || strlen($image) > 10 * 1024 * 1024) {
                return $rejected;
            }
            $bytes += strlen($image);
            if ($bytes > 24 * 1024 * 1024) {
                return $rejected;
            }
            $content[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $mime . ';base64,' . base64_encode($image)],
                'role' => $referenceMode === 'first_frame' ? 'first_frame' : 'reference_image'];
        }
        $payload = ['model' => $current['model'], 'content' => $content, 'duration' => $duration, 'resolution' => $resolution];
        if ($referenceMode !== 'first_frame') {
            $payload['ratio'] = $ratio;
        }
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json) || strlen($json) > 64 * 1024 * 1024) {
            return $rejected;
        }
        $response = $this->request($current, 'POST', $current['create_path'], $json, $requestId);
        if (!$response['attempted'] || in_array($response['status'], [400, 401, 403, 404, 405, 413, 415, 422, 429], true)) {
            return $rejected;
        }
        if ($response['status'] < 200 || $response['status'] >= 300) {
            return ['state' => 'unknown', 'task_id' => ''];
        }
        $body = json_decode($response['body'], true);
        $taskId = is_array($body) ? trim((string) ($body['task_id'] ?? '')) : '';
        if (!self::validTaskId($taskId)) {
            return ['state' => 'unknown', 'task_id' => ''];
        }
        return ['state' => 'accepted', 'task_id' => $taskId];
    }

    public function query(array $route, string $taskId): array
    {
        $unavailable = ['state' => 'unavailable', 'url' => ''];
        $current = $this->matchingRoute($route);
        if ($current === null || !self::validTaskId($taskId)) {
            return $unavailable;
        }
        if ($current['protocol'] === 'openai_videos') {
            return $this->queryOpenAi($current, $taskId);
        }
        $path = str_replace('{task_id}', rawurlencode($taskId), $current['query_path']);
        $response = $this->request($current, 'GET', $path, null, '');
        if ($response['status'] < 200 || $response['status'] >= 300) {
            return $unavailable;
        }
        $body = json_decode($response['body'], true);
        if (!is_array($body)) {
            return $unavailable;
        }
        $task = isset($body['task']) && is_array($body['task']) ? $body['task'] : $body;
        if ((string) ($task['id'] ?? $task['task_id'] ?? '') !== $taskId) {
            return $unavailable;
        }
        $status = strtolower((string) ($task['status'] ?? ''));
        if (in_array($status, ['queued', 'running', 'pending', 'processing'], true)) {
            return ['state' => 'pending', 'url' => ''];
        }
        if (in_array($status, ['failed', 'cancelled', 'canceled'], true)) {
            return ['state' => 'failed', 'url' => ''];
        }
        if ($status === 'succeeded') {
            $url = trim((string) ($task['content']['url'] ?? $task['url'] ?? ''));
            if (filter_var($url, FILTER_VALIDATE_URL)) {
                return ['state' => 'succeeded', 'url' => $url];
            }
        }
        return $unavailable;
    }

    /** OpenAI Videos compatible gateways accept one image file and discrete sizes/durations. */
    private function createOpenAi(array $route, string $prompt, array $references, int $duration, string $size, string $ratio, string $requestId, string $referenceMode): array
    {
        $rejected = ['state' => 'rejected', 'task_id' => ''];
        $expectedRatio = str_starts_with($size, '720x') || str_starts_with($size, '1024x') ? '9:16' : '16:9';
        if (trim($prompt) === '' || mb_strlen($prompt) > 7000 || !in_array($duration, [4, 8, 12], true)
            || !in_array($size, self::OPENAI_SIZES, true) || $ratio !== $expectedRatio
            || count($references) > 1 || $referenceMode !== 'reference'
            || !preg_match('/^[A-Za-z0-9._:-]{1,120}$/', $requestId)) {
            return $rejected;
        }
        $payload = ['model' => $route['model'], 'prompt' => $prompt, 'size' => $size, 'seconds' => (string) $duration];
        if ($references !== []) {
            $reference = $references[0];
            $mime = (string) ($reference['mime'] ?? '');
            $image = $reference['content'] ?? null;
            if (!is_string($image) || $image === '' || strlen($image) > 10 * 1024 * 1024
                || !in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
                return $rejected;
            }
            $dimensions = @getimagesizefromstring($image);
            [$expectedWidth, $expectedHeight] = array_map('intval', explode('x', $size));
            if (!is_array($dimensions) || (int) $dimensions[0] !== $expectedWidth || (int) $dimensions[1] !== $expectedHeight) {
                return $rejected;
            }
            $extension = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][$mime];
            $payload['input_reference'] = new \CURLStringFile($image, 'reference.' . $extension, $mime);
        }
        $response = $this->request($route, 'POST', '/v1/videos', $payload, $requestId);
        if (!$response['attempted'] || in_array($response['status'], [400, 401, 403, 404, 405, 413, 415, 422, 429], true)) {
            return $rejected;
        }
        if ($response['status'] < 200 || $response['status'] >= 300) {
            return ['state' => 'unknown', 'task_id' => ''];
        }
        $body = json_decode($response['body'], true);
        $taskId = is_array($body) ? trim((string) ($body['id'] ?? '')) : '';
        if (!self::validTaskId($taskId)) {
            return ['state' => 'unknown', 'task_id' => ''];
        }
        return ['state' => 'accepted', 'task_id' => $taskId];
    }

    private function queryOpenAi(array $route, string $taskId): array
    {
        $unavailable = ['state' => 'unavailable', 'url' => ''];
        $response = $this->request($route, 'GET', '/v1/videos/' . rawurlencode($taskId), null, '');
        if ($response['status'] < 200 || $response['status'] >= 300) return $unavailable;
        $body = json_decode($response['body'], true);
        if (!is_array($body) || (string) ($body['id'] ?? '') !== $taskId) return $unavailable;
        $status = strtolower((string) ($body['status'] ?? ''));
        if (in_array($status, ['queued', 'in_progress'], true)) return ['state' => 'pending', 'url' => ''];
        if ($status === 'failed') return ['state' => 'failed', 'url' => ''];
        if ($status === 'completed') return ['state' => 'succeeded', 'url' => '', 'download' => 'authenticated'];
        return $unavailable;
    }

    /** @return array{content:string,mime:string} */
    public function download(array $route, string $taskId, array $result, AssetStorage $storage): array
    {
        if (($result['state'] ?? '') !== 'succeeded' || !self::validTaskId($taskId)) {
            throw new RuntimeException('视频结果尚不可下载。');
        }
        $current = $this->matchingRoute($route);
        if ($current === null) throw new RuntimeException('视频网关配置已改变，请先核对任务。');
        if ($current['protocol'] === 'minimax_h3_v2') {
            return $storage->downloadVideo((string) ($result['url'] ?? ''), 80 * 1024 * 1024);
        }
        if (($result['download'] ?? '') !== 'authenticated') {
            throw new RuntimeException('视频下载方式无效。');
        }
        $content = '';
        $curl = $this->initCurl($current, '/v1/videos/' . rawurlencode($taskId) . '/content');
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => 'GET',
            CURLOPT_HTTPHEADER => ['Accept: video/mp4, video/webm', 'Authorization: Bearer ' . $current['key']],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$content): int {
                if (strlen($content) + strlen($chunk) > 80 * 1024 * 1024) return 0;
                $content .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($curl);
        $status = $ok === false ? 0 : (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($status < 200 || $status >= 300 || $content === '') throw new RuntimeException('下载生成视频失败。');
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($content) ?: '';
        if (!in_array($mime, ['video/mp4', 'application/mp4', 'video/webm'], true)) {
            throw new RuntimeException('上游返回的内容不是视频文件。');
        }
        return ['content' => $content, 'mime' => $mime === 'application/mp4' ? 'video/mp4' : $mime];
    }

    private function matchingRoute(array $snapshot): ?array
    {
        $current = $this->currentRoute();
        if ($current === null) {
            return null;
        }
        foreach (['base_url', 'model', 'protocol', 'create_path', 'query_path', 'credential_fingerprint'] as $field) {
            if (!isset($snapshot[$field]) || !is_string($snapshot[$field]) || !hash_equals($current[$field], $snapshot[$field])) {
                return null;
            }
        }
        return $current;
    }

    private function currentRoute(): ?array
    {
        $explicitBase = rtrim(trim($this->settings->get('video_base_url')), '/');
        if ($explicitBase !== '') {
            $base = $explicitBase;
            $key = trim($this->settings->get('video_service_key'));
        } elseif ($this->settings->get('sub2api_enabled') === '1') {
            $base = rtrim(trim($this->settings->get('sub2api_base_url')), '/');
            $key = trim($this->settings->get('sub2api_service_key'));
        } else {
            return null;
        }
        $model = trim($this->settings->get('video_model'));
        $protocol = $this->settings->get('video_protocol');
        $createPath = $protocol === 'openai_videos' ? '/v1/videos' : $this->settings->get('video_h3_create_path');
        $queryPath = $protocol === 'openai_videos' ? '/v1/videos/{task_id}' : $this->settings->get('video_h3_query_path');
        if (!self::validBaseUrl($base) || $key === '' || preg_match('/[\x00-\x20\x7f]/', $key) || !self::validModel($model)
            || !in_array($protocol, ['minimax_h3_v2', 'openai_videos'], true)
            || !self::validPath($createPath, false) || !self::validPath($queryPath, true)) {
            return null;
        }
        return ['base_url' => $base, 'model' => $model, 'protocol' => $protocol,
            'create_path' => $createPath, 'query_path' => $queryPath,
            'credential_fingerprint' => hash('sha256', implode("\0", [$base, $protocol, $model, $createPath, $queryPath, $key])), 'key' => $key];
    }

    public static function validModel(string $model): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:\/-]{0,119}$/D', $model) === 1;
    }

    public static function validBaseUrl(string $value): bool
    {
        if ($value === '' || strlen($value) > 500 || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($value);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($scheme === 'http') return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
        if ($scheme !== 'https' || (int) ($parts['port'] ?? 443) !== 443 || $host === 'localhost'
            || str_ends_with($host, '.local') || str_ends_with($host, '.localhost')) return false;
        return filter_var($host, FILTER_VALIDATE_IP) === false
            || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private static function validTaskId(string $value): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_-]{1,128}$/', $value);
    }

    public static function validPath(string $path, bool $query): bool
    {
        if (strlen($path) > 200 || !preg_match('~^/[A-Za-z0-9/_\.\-{}]+$~D', $path)
            || str_contains($path, '..') || str_contains($path, '//')) return false;
        if (substr_count($path, '{task_id}') !== ($query ? 1 : 0)) return false;
        return !str_contains(str_replace('{task_id}', '', $path), '{')
            && !str_contains(str_replace('{task_id}', '', $path), '}');
    }

    private function request(array $route, string $method, string $path, string|array|null $payload, string $requestId): array
    {
        $body = '';
        $headers = ['Accept: application/json', 'Authorization: Bearer ' . $route['key']];
        if ($payload !== null) {
            if (is_string($payload)) $headers[] = 'Content-Type: application/json';
            $headers[] = 'X-Request-ID: ' . $requestId;
            $headers[] = 'Idempotency-Key: ' . $requestId;
        }
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => max(15, min(300, (int) $this->settings->get('video_timeout_seconds'))),
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($payload !== null) {
            $options[CURLOPT_POSTFIELDS] = $payload;
        }
        try {
            $curl = $this->initCurl($route, $path);
            if (!curl_setopt_array($curl, $options)) {
                return ['attempted' => false, 'status' => 0, 'body' => ''];
            }
        } catch (\Throwable) {
            return ['attempted' => false, 'status' => 0, 'body' => ''];
        }
        $ok = curl_exec($curl);
        $status = $ok === false ? 0 : (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        return ['attempted' => true, 'status' => $status, 'body' => $body];
    }

    private function initCurl(array $route, string $path): \CurlHandle
    {
        $url = $route['base_url'] . $path;
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme === 'https') {
            $target = RemoteMediaUrlGuard::publicHttpsTarget($url);
            $curl = curl_init($target['url']);
            if ($curl === false) throw new RuntimeException('视频网关连接失败。');
            curl_setopt_array($curl, [CURLOPT_RESOLVE => $target['resolve'], CURLOPT_PROXY => '']);
            return $curl;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($scheme !== 'http' || !in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) {
            throw new RuntimeException('视频网关地址无效。');
        }
        $curl = curl_init($url);
        if ($curl === false) throw new RuntimeException('视频网关连接失败。');
        curl_setopt($curl, CURLOPT_PROXY, '');
        return $curl;
    }
}
