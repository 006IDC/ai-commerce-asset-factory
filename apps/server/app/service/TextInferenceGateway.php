<?php

declare(strict_types=1);

namespace app\service;

use app\support\RemoteMediaUrlGuard;

/** Optional, scoped text and vision transport. Media generation uses separate gateways. */
final class TextInferenceGateway
{
    private const PROTOCOLS = ['openai_chat', 'openai_responses', 'anthropic_messages', 'gemini_generate_content'];
    private const MAX_RESPONSE_BYTES = 2 * 1024 * 1024;

    public function __construct(private readonly SystemSettings $settings)
    {
    }

    public function enabled(): bool
    {
        return $this->settings->get('text_gateway_enabled') === '1';
    }

    public function modelFor(string $capability): string
    {
        $setting = match ($capability) {
            AiCapability::SAFETY_TEXT => 'text_gateway_safety_text_model',
            AiCapability::SAFETY_VISION => 'text_gateway_safety_vision_model',
            AiCapability::COMMERCE_LISTING_COPY => 'text_gateway_listing_copy_model',
            default => '',
        };
        return $setting !== '' ? trim($this->settings->get($setting)) : '';
    }

    public function selectedFor(string $capability): bool
    {
        return $this->enabled() && $this->modelFor($capability) !== '';
    }

    public function configuredFor(string $capability): bool
    {
        if (!$this->selectedFor($capability)) {
            return false;
        }
        $key = trim($this->settings->get('text_gateway_service_key'));
        return in_array($this->settings->get('text_gateway_protocol'), self::PROTOCOLS, true)
            && $this->validBaseUrl($this->settings->get('text_gateway_base_url'))
            && $key !== '' && !preg_match('/[\x00-\x20\x7f]/', $key);
    }

    /** @return array<string,mixed> Normalized to the existing chat completion consumer shape. */
    public function request(string $capability, array $chatPayload, int $timeout = 120): array
    {
        if (!$this->configuredFor($capability)) {
            return ['handled' => true, 'ok' => false, 'message' => '文本或图片理解能力尚未配置完整。', 'status' => 503, 'retryAfter' => 0];
        }
        $protocol = $this->settings->get('text_gateway_protocol');
        $model = $this->modelFor($capability);
        try {
            [$path, $body, $headers] = $this->wireRequest(
                $protocol,
                $model,
                $chatPayload,
                $capability === AiCapability::COMMERCE_LISTING_COPY ? 4096 : 1024
            );
        } catch (\InvalidArgumentException $exception) {
            return ['handled' => true, 'ok' => false, 'message' => $exception->getMessage(), 'status' => 422, 'retryAfter' => 0];
        }
        $key = trim($this->settings->get('text_gateway_service_key'));
        $headers[] = $protocol === 'gemini_generate_content'
            ? 'x-goog-api-key: ' . $key
            : 'Authorization: Bearer ' . $key;
        if ($protocol === 'anthropic_messages') {
            $headers[] = 'anthropic-version: 2026-10-21';
        }
        $baseUrl = rtrim(trim($this->settings->get('text_gateway_base_url')), '/');
        if (str_ends_with($baseUrl, '/v1') && str_starts_with($path, '/v1/')) {
            $path = substr($path, 3);
        } elseif (str_ends_with($baseUrl, '/v1beta') && str_starts_with($path, '/v1beta/')) {
            $path = substr($path, 7);
        }
        $url = $baseUrl . $path;
        $https = strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https';
        try {
            $target = $https ? RemoteMediaUrlGuard::publicHttpsTarget($url) : ['url' => $url, 'resolve' => []];
        } catch (\RuntimeException) {
            return ['handled' => true, 'ok' => false, 'message' => '文本通道地址不可用。', 'status' => 0, 'retryAfter' => 0];
        }
        $responseBody = '';
        $responseHeaders = [];
        $tooLarge = false;
        $curl = curl_init($target['url']);
        if ($curl === false) {
            return ['handled' => true, 'ok' => false, 'message' => '文本服务连接失败。', 'status' => 0, 'retryAfter' => 0];
        }
        $options = [
            CURLOPT_POST => true,
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => max(10, min(600, $timeout)),
            CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'Content-Type: application/json'], $headers),
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $separator = strpos($line, ':');
                if ($separator !== false) {
                    $responseHeaders[strtolower(trim(substr($line, 0, $separator)))] = trim(substr($line, $separator + 1));
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$responseBody, &$tooLarge): int {
                if (strlen($responseBody) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                    $tooLarge = true;
                    return 0;
                }
                $responseBody .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($target['resolve'] !== []) {
            $options[CURLOPT_RESOLVE] = $target['resolve'];
        }
        curl_setopt_array($curl, $options);
        $started = microtime(true);
        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $durationMs = max(0, (int) round((microtime(true) - $started) * 1000));
        $requestId = trim((string) ($responseHeaders['x-request-id'] ?? $responseHeaders['request-id'] ?? ''));
        $base = ['handled' => true, 'status' => $status, 'durationMs' => $durationMs, 'requestId' => $requestId, 'retryAfter' => 0, 'protocol' => $protocol];
        if ($ok === false || $tooLarge) {
            return $base + ['ok' => false, 'message' => $tooLarge ? '文本服务响应过大。' : '文本服务请求结果无法确认，请稍后核对。', 'dispatchAmbiguous' => true];
        }
        $decoded = json_decode($responseBody, true);
        if (!is_array($decoded)) {
            return $base + ['ok' => false, 'message' => '文本服务返回格式无法识别。'];
        }
        if ($status < 200 || $status >= 300) {
            return $base + ['ok' => false, 'message' => '文本服务返回 HTTP ' . $status . '。'];
        }
        $content = $this->extractText($protocol, $decoded);
        if ($content === '') {
            return $base + ['ok' => false, 'message' => '文本服务没有返回可用内容。'];
        }
        return $base + [
            'ok' => true,
            'message' => '文本服务请求成功。',
            'requestId' => trim((string) ($decoded['id'] ?? '')) ?: $requestId,
            'data' => ['choices' => [['message' => ['role' => 'assistant', 'content' => $content]]]],
        ];
    }

    /** @return array{string,array<string,mixed>,array<int,string>} */
    private function wireRequest(string $protocol, string $model, array $payload, int $defaultMaxTokens): array
    {
        $messages = (array) ($payload['messages'] ?? []);
        if ($messages === []) {
            throw new \InvalidArgumentException('文本请求缺少内容。');
        }
        $maxTokens = max(1, min(8192, (int) ($payload['max_tokens'] ?? $defaultMaxTokens)));
        if ($protocol === 'openai_chat') {
            return ['/v1/chat/completions', ['model' => $model, 'messages' => $messages, 'max_tokens' => $maxTokens], []];
        }
        $system = [];
        $converted = [];
        foreach ($messages as $message) {
            if (!is_array($message)) {
                throw new \InvalidArgumentException('文本请求内容格式不正确。');
            }
            $role = (string) ($message['role'] ?? 'user');
            $parts = is_array($message['content'] ?? null) ? $message['content'] : [['type' => 'text', 'text' => (string) ($message['content'] ?? '')]];
            $mapped = [];
            foreach ($parts as $part) {
                if (!is_array($part)) {
                    throw new \InvalidArgumentException('文本请求内容格式不正确。');
                }
                if ((string) ($part['type'] ?? '') === 'text') {
                    $text = trim((string) ($part['text'] ?? ''));
                    if ($text !== '') {
                        $mapped[] = match ($protocol) {
                            'openai_responses' => ['type' => 'input_text', 'text' => $text],
                            'anthropic_messages' => ['type' => 'text', 'text' => $text],
                            default => ['text' => $text],
                        };
                    }
                    continue;
                }
                if ((string) ($part['type'] ?? '') !== 'image_url') {
                    throw new \InvalidArgumentException('文本请求包含不支持的内容类型。');
                }
                $dataUri = (string) ($part['image_url']['url'] ?? '');
                if (!preg_match('#^data:(image/(?:png|jpeg|webp|gif));base64,([A-Za-z0-9+/=]+)$#', $dataUri, $match)) {
                    throw new \InvalidArgumentException('图片理解请求仅支持已上传的图片数据。');
                }
                $mapped[] = match ($protocol) {
                    'openai_responses' => ['type' => 'input_image', 'image_url' => $dataUri],
                    'anthropic_messages' => ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $match[1], 'data' => $match[2]]],
                    default => ['inline_data' => ['mime_type' => $match[1], 'data' => $match[2]]],
                };
            }
            if ($role === 'system') {
                $system[] = implode("\n", array_map(static fn (array $part): string => (string) ($part['text'] ?? ''), $mapped));
            } elseif ($mapped !== []) {
                $converted[] = ['role' => $role, 'content' => $mapped];
            }
        }
        if ($converted === []) {
            throw new \InvalidArgumentException('文本请求缺少用户内容。');
        }
        if ($protocol === 'openai_responses') {
            $input = array_map(static fn (array $row): array => ['role' => $row['role'], 'content' => $row['content']], $converted);
            $body = ['model' => $model, 'input' => $input, 'max_output_tokens' => $maxTokens, 'store' => false];
            if ($system !== []) {
                $body['instructions'] = implode("\n", $system);
            }
            return ['/v1/responses', $body, []];
        }
        if ($protocol === 'anthropic_messages') {
            $body = ['model' => $model, 'messages' => $converted, 'max_tokens' => $maxTokens];
            if ($system !== []) {
                $body['system'] = implode("\n", $system);
            }
            return ['/v1/messages', $body, []];
        }
        $contents = array_map(static fn (array $row): array => [
            'role' => $row['role'] === 'assistant' ? 'model' : 'user',
            'parts' => $row['content'],
        ], $converted);
        $body = ['contents' => $contents, 'generationConfig' => ['maxOutputTokens' => $maxTokens]];
        if ($system !== []) {
            $body['systemInstruction'] = ['parts' => [['text' => implode("\n", $system)]]];
        }
        return ['/v1beta/models/' . rawurlencode($model) . ':generateContent', $body, []];
    }

    private function extractText(string $protocol, array $decoded): string
    {
        if ($protocol === 'openai_chat') {
            $content = $decoded['choices'][0]['message']['content'] ?? '';
            return trim(is_string($content) ? $content : implode('', array_map(static fn (mixed $part): string => is_array($part) ? (string) ($part['text'] ?? '') : '', (array) $content)));
        }
        if ($protocol === 'openai_responses') {
            $parts = [];
            foreach ((array) ($decoded['output'] ?? []) as $item) {
                if (!is_array($item) || ($item['type'] ?? '') !== 'message') {
                    continue;
                }
                foreach ((array) ($item['content'] ?? []) as $part) {
                    if (is_array($part) && ($part['type'] ?? '') === 'output_text') {
                        $parts[] = (string) ($part['text'] ?? '');
                    }
                }
            }
            return trim(implode('', $parts) ?: (string) ($decoded['output_text'] ?? ''));
        }
        $parts = $protocol === 'anthropic_messages'
            ? (array) ($decoded['content'] ?? [])
            : (array) ($decoded['candidates'][0]['content']['parts'] ?? []);
        return trim(implode('', array_map(static fn (mixed $part): string => is_array($part) ? (string) ($part['text'] ?? '') : '', $parts)));
    }

    private function validBaseUrl(string $value): bool
    {
        $url = trim($value);
        $parsed = parse_url($url);
        if (filter_var($url, FILTER_VALIDATE_URL) === false || !is_array($parsed) || !isset($parsed['host'])
            || isset($parsed['user']) || isset($parsed['pass'])
            || isset($parsed['query']) || isset($parsed['fragment'])) {
            return false;
        }
        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = strtolower(trim((string) $parsed['host'], '[]'));
        if ($scheme === 'http') {
            return in_array($host, ['127.0.0.1', '::1'], true);
        }
        if ($scheme !== 'https' || (int) ($parsed['port'] ?? 443) !== 443 || $host === 'localhost'
            || str_ends_with($host, '.local') || str_ends_with($host, '.localhost')) {
            return false;
        }
        return filter_var($host, FILTER_VALIDATE_IP) === false
            || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }
}
