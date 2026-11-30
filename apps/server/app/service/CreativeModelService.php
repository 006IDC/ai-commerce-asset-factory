<?php

declare(strict_types=1);

namespace app\service;

use RuntimeException;
use think\facade\Db;

/** Resolves the single administrator-controlled image route exposed to merchants. */
final class CreativeModelService
{
    public function __construct(
        private readonly ModelCapabilityRouter $router,
        private readonly PricingService $pricing,
        private readonly Sub2ApiClient $sub2Api,
    ) {
    }

    public function resolveTask(
        string $capability,
        ?int $requestedModelId,
        int $merchantId,
        int $legacyPrice,
        string $workflowProfile = 'auto'
    ): array {
        if (!in_array($capability, [AiCapability::IMAGE_GENERATION, AiCapability::IMAGE_EDIT], true)) {
            throw new RuntimeException('当前仅支持图片生成与参考图创作。');
        }

        // Merchant pages no longer expose model choice. The nullable argument is
        // retained only so old queued form submissions stay source-compatible.
        $route = $this->router->resolve($capability, null, $merchantId);
        $resolvedModelId = max(0, (int) ($route['resolvedModelId'] ?? 0));
        $modelName = trim((string) ($route['resolvedModel'] ?? ''));
        $gateway = strtolower(trim((string) ($route['resolvedGateway'] ?? 'sub2api')));
        $model = $resolvedModelId > 0
            ? Db::name('ai_models')->where('id', $resolvedModelId)->find()
            : null;

        if (!$model
            || $modelName === ''
            || (int) ($model['enabled'] ?? 0) !== 1
            || (int) ($model['source_visible'] ?? 1) !== 1
            || !empty($model['archived_at'])
            || $gateway !== 'sub2api'
            || !$this->sub2Api->enabledFor($merchantId, $capability, $modelName)) {
            throw new RuntimeException('当前没有可用的图片生成通道。');
        }

        $route['displayName'] = trim((string) ($model['display_name'] ?? '')) ?: $modelName;
        $route['provider'] = (string) ($model['provider'] ?? '');
        $route['capturedAt'] = date('Y-m-d H:i:s');
        $route['mediaExecution'] = [
            'channel' => 'direct',
            'gateway' => 'sub2api',
            'capability' => $capability,
            'model' => $modelName,
            'modelId' => $resolvedModelId,
            'profile' => in_array($workflowProfile, ['product_suite', 'free'], true) ? $workflowProfile : 'auto',
            'capturedAt' => $route['capturedAt'],
        ];
        $price = $this->pricing->priceForModel(
            $capability,
            $modelName,
            $legacyPrice,
            $resolvedModelId,
            'sub2api'
        );
        $price['captured_at'] = $route['capturedAt'];
        $price['display_name'] = $route['displayName'];

        return [
            'model' => $modelName,
            'requestedModelId' => null,
            'resolvedModelId' => $resolvedModelId,
            'route' => $route,
            'price' => $price,
        ];
    }

    public function canResolve(string $capability, int $merchantId): bool
    {
        try {
            $this->resolveTask($capability, null, $merchantId, $this->pricing->imageGenerationCredits());
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function defaultChoice(string $capability, int $merchantId, int $legacyPrice): array
    {
        $selection = $this->resolveTask($capability, null, $merchantId, $legacyPrice);
        return [
            'id' => (int) $selection['resolvedModelId'],
            'modelId' => (string) $selection['model'],
            'name' => (string) ($selection['route']['displayName'] ?? $selection['model']),
            'price' => (int) ($selection['price']['credits'] ?? $legacyPrice),
        ];
    }
}
