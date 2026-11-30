<?php

declare(strict_types=1);

namespace app\service\commerce;

use app\contract\CommerceListingCopyTransportInterface;
use app\service\AiCapability;
use app\service\Sub2ApiClient;
use app\service\SystemSettings;
use app\service\TextInferenceGateway;
use DomainException;

final class Sub2ApiCommerceListingCopyTransport implements CommerceListingCopyTransportInterface
{
    public function __construct(
        private readonly Sub2ApiClient $client,
        private readonly SystemSettings $settings,
        private readonly TextInferenceGateway $textInference,
    ) {
    }

    public function configured(): bool
    {
        $model = $this->model();

        return $this->textInference->selectedFor(AiCapability::COMMERCE_LISTING_COPY)
            ? $this->textInference->configuredFor(AiCapability::COMMERCE_LISTING_COPY)
            : ($model !== '' && $this->client->enabledFor(null, AiCapability::COMMERCE_LISTING_COPY, $model));
    }

    public function model(): string
    {
        return $this->textInference->selectedFor(AiCapability::COMMERCE_LISTING_COPY)
            ? $this->textInference->modelFor(AiCapability::COMMERCE_LISTING_COPY)
            : trim($this->settings->get('commerce_listing_copy_model'));
    }

    public function generate(string $prompt, int $merchantId, string $callKey): array
    {
        if (!$this->configured()) {
            throw new DomainException('AI 上架文案模型尚未配置，可以先手动填写文案草稿。');
        }
        $payload = [
            'model' => $this->model(),
            'messages' => [[
                'role' => 'user',
                'content' => $prompt,
            ]],
            'temperature' => 0.35,
        ];
        $result = $this->textInference->selectedFor(AiCapability::COMMERCE_LISTING_COPY)
            ? $this->textInference->request(AiCapability::COMMERCE_LISTING_COPY, $payload, 120)
            : $this->client->requestJson(AiCapability::COMMERCE_LISTING_COPY, '/v1/chat/completions', $payload, [
            'merchant_id' => $merchantId,
            'model' => $this->model(),
            'call_key' => $callKey,
            'timeout_seconds' => 120,
        ]);
        if (($result['ok'] ?? false) !== true) {
            throw new DomainException((string) ($result['message'] ?? 'AI 上架文案生成没有完成。'));
        }
        $content = trim((string) ($result['data']['choices'][0]['message']['content'] ?? ''));
        if ($content === '') {
            throw new DomainException('AI 上架文案没有返回可核对的内容。');
        }

        return [
            'content' => $content,
            'model' => $this->model(),
            'request_id' => mb_strimwidth(trim((string) ($result['requestId'] ?? '')), 0, 190, ''),
        ];
    }
}
