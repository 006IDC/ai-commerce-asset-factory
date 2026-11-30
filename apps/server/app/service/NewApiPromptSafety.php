<?php

declare(strict_types=1);

namespace app\service;

use Throwable;
trait NewApiPromptSafety
{
    public function moderateContent(?string $text, ?array $image, string $model, string $fallbackModel, ?int $merchantId = null): array
    {
        return $this->moderateByCapability($text, $image, $merchantId);
    }

    private function moderateByCapability(?string $text, ?array $image, ?int $merchantId = null): array
    {
        $capability = $image !== null ? AiCapability::SAFETY_VISION : AiCapability::SAFETY_TEXT;
        if ($this->textInference->selectedFor($capability)) {
            $model = $this->textInference->modelFor($capability);
            return $this->classifyContentSafety(
                $text,
                $image,
                $model,
                '文本或图片理解能力尚未配置完整。',
                $capability,
                null,
                'success',
                ['merchant_id' => $merchantId],
                'text_gateway'
            ) + ['routingCapability' => $capability];
        }
        try {
            $resolution = $this->router->resolve($capability, null, $merchantId);
        } catch (Throwable $exception) {
            return ['ok' => false, 'flagged' => false, 'categories' => [], 'reason' => $exception->getMessage(), 'model' => ''];
        }
        $context = ['merchant_id' => $merchantId];
        $routeStartedAt = microtime(true);
        $primary = $this->classifyContentSafety(
            $text,
            $image,
            (string) $resolution['resolvedModel'],
            '能力路由主模型不可用。',
            $capability,
            (int) ($resolution['resolvedModelId'] ?? 0),
            'success',
            $context,
            (string) ($resolution['resolvedGateway'] ?? 'sub2api')
        );
        if ($primary['ok']) {
            return $primary + ['routingCapability' => $capability];
        }
        $fallbackModel = trim((string) ($resolution['fallbackModel'] ?? ''));
        if ($fallbackModel !== '') {
            $fallbackTimeout = self::SAFETY_VISION_TIMEOUT_SECONDS
                - (int) ceil(microtime(true) - $routeStartedAt);
            if ($fallbackTimeout < 10) {
                $primary['reason'] = (string) $primary['reason']
                    . '；备用模型未调用：图片审核已达总等待上限。';
                return $primary + ['routingCapability' => $capability];
            }
            $fallback = $this->classifyContentSafety(
                $text,
                $image,
                $fallbackModel,
                (string) $primary['reason'],
                $capability,
                (int) ($resolution['fallbackModelId'] ?? 0),
                'fallback',
                $context,
                (string) ($resolution['fallbackGateway'] ?? 'sub2api'),
                $fallbackTimeout
            );
            if ($fallback['ok']) {
                $fallback['fallbackUsed'] = true;
                $fallback['primaryError'] = $primary['reason'];
                $fallback['routingCapability'] = $capability;
                return $fallback;
            }
            $primary['reason'] = (string) $primary['reason'] . '；备用模型不可用：' . (string) $fallback['reason'];
        }
        return $primary + ['routingCapability' => $capability];
    }

    private function classifyContentSafety(
        ?string $text,
        ?array $image,
        string $model,
        string $primaryError,
        string $capability,
        ?int $modelId = null,
        string $successStatus = 'success',
        array $context = [],
        string $gateway = 'sub2api',
        int $timeoutSeconds = self::SAFETY_VISION_TIMEOUT_SECONDS
    ): array
    {
        if (trim($model) === '') {
            return ['ok' => false, 'flagged' => false, 'categories' => [], 'reason' => $primaryError ?: '内容安全模型未配置。', 'model' => ''];
        }
        $content = [[
            'type' => 'text',
            'text' => $this->prompts->systemPrompt('content_safety', [
                '{user_prompt}' => json_encode(mb_strimwidth(trim((string) $text), 0, 12000, ''), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]),
        ]];
        if ($image !== null) {
            $content[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $image['mime'] . ';base64,' . base64_encode($image['content'])]];
        }
        $payload = [
            'model' => $model,
            'temperature' => 0,
            'max_tokens' => 400,
            'messages' => [['role' => 'user', 'content' => $content]],
        ];
        $result = $this->executeCapabilityTransport(
            $capability,
            $modelId,
            $gateway,
            $payload,
            max(10, min(self::SAFETY_VISION_TIMEOUT_SECONDS, $timeoutSeconds)),
            $successStatus,
            $context,
            $successStatus === 'fallback' ? 'fallback' : 'primary',
            true
        );
        if (!$result['ok']) {
            return ['ok' => false, 'flagged' => false, 'categories' => [], 'reason' => (string) $result['message'], 'model' => $model];
        }
        $response = $result['data']['choices'][0]['message']['content'] ?? '';
        if (is_array($response)) {
            $response = implode('', array_map(static fn (mixed $item): string => is_array($item) ? (string) ($item['text'] ?? '') : (string) $item, $response));
        }
        $response = trim((string) $response);
        $response = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $response) ?? $response;
        $classified = json_decode($response, true);
        if (!is_array($classified)) {
            $start = strpos($response, '{');
            $end = strrpos($response, '}');
            if ($start !== false && $end !== false && $end > $start) {
                $classified = json_decode(substr($response, $start, $end - $start + 1), true);
            }
        }
        if (!is_array($classified)
            || !array_key_exists('flagged', $classified)
            || !is_bool($classified['flagged'])
            || !is_array($classified['categories'] ?? null)
            || !is_string($classified['reason'] ?? null)
            || array_filter($classified['categories'], static fn (mixed $category): bool => !is_string($category)) !== []) {
            if ($capability !== null) {
                $this->recordDeferredTransport($result, false, '内容安全模型返回格式无法识别。');
            }
            return ['ok' => false, 'flagged' => false, 'categories' => [], 'reason' => '内容安全模型返回格式无法识别。', 'model' => $model];
        }

        if ($capability !== null) {
            $this->recordDeferredTransport($result, true);
        }

        return [
            'ok' => true,
            'flagged' => (bool) $classified['flagged'],
            'categories' => array_values(array_filter(array_map('strval', is_array($classified['categories'] ?? null) ? $classified['categories'] : []))),
            'reason' => mb_strimwidth(trim((string) ($classified['reason'] ?? '')), 0, 500, ''),
            'model' => $model,
            'requestId' => $result['requestId'] ?? null,
        ];
    }
}
