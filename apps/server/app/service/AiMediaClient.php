<?php

declare(strict_types=1);

namespace app\service;

use think\facade\Db;

/** Direct/Sub2API image execution plus published image model discovery. */
final class AiMediaClient
{
    public function __construct(
        private readonly SystemSettings $settings,
        private readonly AiMediaExecutionService $mediaExecution,
        private readonly Sub2ApiClient $sub2Api,
        private readonly AiModelCallRecorder $callRecorder
    ) {
    }

    public function defaultModel(): string
    {
        return $this->settings->get('default_image_model');
    }

    public function imageEditMode(): string
    {
        $mode = $this->settings->get('default_image_edit_mode');
        return in_array($mode, ['auto', 'enabled', 'disabled'], true) ? $mode : 'auto';
    }

    public function supportsImageEdit(string $model): bool
    {
        $mode = $this->imageEditMode();
        if ($mode === 'enabled') {
            return true;
        }
        if ($mode === 'disabled') {
            return false;
        }
        foreach ($this->modelCatalog() as $item) {
            if ($item['id'] === $model) {
                return (bool) $item['imageEdit'];
            }
        }

        return $this->classifyModel($model)['imageEdit'];
    }

    public function modelCatalog(): array
    {
        $models = [];
        foreach (Db::name('ai_models')
            ->where('enabled', 1)
            ->where('source_visible', 1)
            ->whereNull('archived_at')
            ->order('sort_order', 'asc')
            ->order('id', 'asc')
            ->select()
            ->toArray() as $item) {
            $id = trim((string) ($item['model_id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $classification = $this->classifyModel($id);
            $declaredCapabilities = json_decode((string) ($item['capabilities_json'] ?? '[]'), true);
            $declaredCapabilities = is_array($declaredCapabilities) ? array_values(array_filter(array_map('strval', $declaredCapabilities))) : [];
            $classification['imageGeneration'] = $classification['imageGeneration']
                || in_array(AiCapability::IMAGE_GENERATION, $declaredCapabilities, true);
            $classification['imageEdit'] = $classification['imageEdit']
                || in_array(AiCapability::IMAGE_EDIT, $declaredCapabilities, true);
            $models[$id] = $classification + [
                'id' => $id,
                'owner' => trim((string) ($item['provider'] ?? '')),
            ];
        }
        return array_values($models);
    }

    public function capabilityModelCatalog(string $capability): array
    {
        if (!AiCapability::exists($capability)) {
            return [];
        }
        $available = [];
        foreach (Db::name('ai_models')->where('enabled', 1)->order('sort_order', 'asc')->order('id', 'asc')->select()->toArray() as $item) {
            $capabilities = json_decode((string) ($item['capabilities_json'] ?? '[]'), true);
            $capabilities = is_array($capabilities) ? array_values(array_filter(array_map('strval', $capabilities))) : [];
            if (!in_array($capability, $capabilities, true)) {
                continue;
            }
            $adapterConfig = json_decode((string) ($item['adapter_config_json'] ?? '{}'), true);
            $adapterConfig = is_array($adapterConfig) ? $adapterConfig : [];
            $limits = json_decode((string) ($item['limits_json'] ?? '{}'), true);
            $limits = is_array($limits) ? $limits : [];
            $capabilityRelation = Db::name('ai_model_capabilities')
                ->where('ai_model_id', (int) $item['id'])
                ->where('capability_code', $capability)
                ->where('confirmation_status', 'confirmed')
                ->where('test_status', 'passed')
                ->find();
            if (!$capabilityRelation
                || ($adapterConfig['capability_tests'][$capability]['status'] ?? '') !== 'ready'
                || (string) ($limits['release_stage'] ?? 'candidate') !== 'active') {
                continue;
            }
            $modelId = trim((string) ($item['model_id'] ?? ''));
            if ($modelId === '') {
                continue;
            }
            $available[] = [
                'id' => $modelId,
                'name' => trim((string) ($item['display_name'] ?? '')) ?: $modelId,
                'provider' => trim((string) ($item['provider'] ?? '')),
            ];
        }
        return $available;
    }

    public function hasAvailableModels(
        ?string $model = null,
        ?int $modelId = null,
        ?string $gateway = null,
        ?string $capability = null
    ): bool
    {
        $targetModel = trim((string) ($model ?? $this->defaultModel()));
        if (($modelId === null || $modelId <= 0) && $targetModel !== '') {
            $modelId = max(0, (int) Db::name('ai_models')->where('model_id', $targetModel)->value('id')) ?: null;
        }
        if ($modelId !== null && $modelId > 0) {
            if ($capability !== null && $capability !== '') {
                if ($this->mediaExecution->hasCapabilityRoute($modelId, $capability)) {
                    return true;
                }
            } elseif ($this->mediaExecution->hasCapabilityRoute($modelId, AiCapability::IMAGE_GENERATION)
                || $this->mediaExecution->hasCapabilityRoute($modelId, AiCapability::IMAGE_EDIT)) {
                return true;
            }
        }
        return false;
    }

    public function generateImage(
        string $model,
        string $prompt,
        string $size = '1024x1024',
        ?int $modelId = null,
        ?string $gateway = null,
        array $context = []
    ): array
    {
        if (array_key_exists('expected_reference_count', $context)
            && (int) $context['expected_reference_count'] !== 0) {
            throw new \RuntimeException('无参考图生成请求与冻结参考图数量不一致，已停止调用上游。');
        }
        if (!in_array($size, ['1024x1024', '1536x1024', '1024x1536'], true)) {
            $size = '1024x1024';
        }
        $payload = [
            'model' => $model,
            'prompt' => $prompt,
            'n' => 1,
            'size' => $size,
            'response_format' => 'b64_json',
        ];
        foreach (['image', 'images', 'reference_image', 'reference_images', 'conversation', 'thread', 'previous_response_id'] as $forbidden) {
            if (array_key_exists($forbidden, $payload)) {
                throw new \RuntimeException('无参考图请求包含不允许的上游字段，已停止调用。');
            }
        }
        $sub2Api = $this->requestSub2ApiImage(
            AiCapability::IMAGE_GENERATION,
            $modelId,
            '/v1/images/generations',
            $payload,
            $context,
            false
        );
        if ($sub2Api !== null) {
            return $sub2Api;
        }
        $direct = $this->mediaExecution->requestJson(
            AiCapability::IMAGE_GENERATION,
            $modelId,
            'POST',
            '/v1/images/generations',
            $payload,
            450,
            $context
        );
        if (!empty($direct['handled'])) {
            return $direct;
        }
        return $this->sub2ApiUnavailable();
    }

    public function editImage(
        string $model,
        string $prompt,
        array $image,
        ?array $mask = null,
        string $size = '1024x1024',
        ?int $modelId = null,
        ?string $gateway = null,
        array $context = []
    ): array
    {
        $transportContent = (string) ($image['content'] ?? '');
        if (array_key_exists('outbound_reference_sha256', $context)) {
            $expectedTransportFingerprint = trim((string) $context['outbound_reference_sha256']);
            if ($transportContent === ''
                || preg_match('/^[a-f0-9]{64}$/', $expectedTransportFingerprint) !== 1
                || !hash_equals($expectedTransportFingerprint, hash('sha256', $transportContent))) {
                throw new \RuntimeException('实际上传的参考图画板与本任务冻结指纹不一致，已停止调用上游。');
            }
        }
        if (array_key_exists('expected_reference_count', $context)) {
            $expectedCount = max(0, (int) $context['expected_reference_count']);
            $originals = is_array($image['_reference_originals'] ?? null)
                ? $image['_reference_originals']
                : [$image];
            $actualFingerprints = [];
            foreach ($originals as $original) {
                $content = is_array($original) ? (string) ($original['content'] ?? '') : '';
                if ($content !== '') {
                    $actualFingerprints[] = hash('sha256', $content);
                }
            }
            $expectedFingerprints = array_values(array_filter(array_map(
                static fn (mixed $value): string => trim((string) $value),
                is_array($context['reference_fingerprints'] ?? null) ? $context['reference_fingerprints'] : []
            )));
            sort($actualFingerprints);
            sort($expectedFingerprints);
            if ($expectedCount <= 0
                || $expectedCount !== count($actualFingerprints)
                || $actualFingerprints !== $expectedFingerprints) {
                throw new \RuntimeException('参考图编辑请求与冻结内容指纹不一致，已停止调用上游。');
            }
        }
        if (!in_array($size, ['1024x1024', '1536x1024', '1024x1536'], true)) {
            $size = '1024x1024';
        }
        $temporary = tempnam(sys_get_temp_dir(), 'asset-edit-');
        if ($temporary === false || file_put_contents($temporary, $image['content'], LOCK_EX) === false) {
            throw new \RuntimeException('无法准备商品参考图');
        }
        $temporaryMask = null;
        try {
            $payload = [
                'model' => $model,
                'prompt' => $prompt,
                'n' => '1',
                'size' => $size,
                'response_format' => 'b64_json',
                'image' => curl_file_create($temporary, (string) $image['mime'], (string) $image['filename']),
            ];
            if ($mask !== null) {
                $temporaryMask = tempnam(sys_get_temp_dir(), 'asset-mask-');
                if ($temporaryMask === false || file_put_contents($temporaryMask, (string) $mask['content'], LOCK_EX) === false) {
                    throw new \RuntimeException('无法准备画布遮罩');
                }
                $payload['mask'] = curl_file_create($temporaryMask, (string) $mask['mime'], (string) $mask['filename']);
            }

            $sub2Api = $this->requestSub2ApiImage(
                AiCapability::IMAGE_EDIT,
                $modelId,
                '/v1/images/edits',
                $payload,
                $context,
                true
            );
            if ($sub2Api !== null) {
                return $sub2Api;
            }
            $direct = $this->mediaExecution->requestMultipart(
                AiCapability::IMAGE_EDIT,
                $modelId,
                '/v1/images/edits',
                $payload,
                450,
                $context
            );
            if (!empty($direct['handled'])) {
                return $direct;
            }
            return $this->sub2ApiUnavailable();
        } finally {
            @unlink($temporary);
            if ($temporaryMask !== null) {
                @unlink($temporaryMask);
            }
        }
    }

    private function requestSub2ApiImage(
        string $capability,
        ?int $modelId,
        string $path,
        array $payload,
        array $context,
        bool $multipart
    ): ?array {
        $merchantId = isset($context['merchant_id']) ? (int) $context['merchant_id'] : null;
        if (!$this->sub2Api->enabledFor($merchantId, $capability, (string) ($payload['model'] ?? ''))) {
            return null;
        }
        $startedAt = date('Y-m-d H:i:s');
        $result = $multipart
            ? $this->sub2Api->requestMultipart($capability, $path, $payload, $context)
            : $this->sub2Api->requestJson($capability, $path, $payload, $context);
        $this->callRecorder->record(
            $capability,
            $modelId,
            $result,
            max(0, (int) ($result['durationMs'] ?? 0)),
            !empty($result['ok']) ? 'success' : 'failed',
            array_merge($context, [
                'payload' => $payload,
                'attempt_no' => 1,
                'route_role' => 'sub2api_primary',
                'protocol' => $capability === AiCapability::IMAGE_EDIT ? 'image_edits' : 'images',
                'started_at' => $startedAt,
                'finished_at' => date('Y-m-d H:i:s'),
            ])
        );
        return $result;
    }

    private function sub2ApiUnavailable(): array
    {
        return [
            'handled' => true,
            'ok' => false,
            'message' => '当前模型尚未在 Sub2API 中发布或服务暂时不可用，任务未发送，也不会产生模型调用费用。',
            'status' => 503,
            'retryAfter' => 5,
            'sub2ApiExecution' => true,
            'sub2ApiAttempts' => [],
        ];
    }

    private function classifyModel(string $model): array
    {
        $normalizedModel = strtolower(trim($model));
        $glmImageModel = preg_match('/glm[-_.]?image/i', $normalizedModel) === 1
            || $normalizedModel === 'gpt-image-glm';
        $imageGeneration = (bool) preg_match('/(gpt-image|dall-e|imagen|flux|ideogram|stable[-_.]?diffusion|sdxl|seedream|glm[-_.]?image|image)/i', $model);
        $imageEdit = (bool) preg_match('/(gpt-image|dall-e-2|image[-_.]?edit|flux.*fill|imagen|seedream)/i', $model)
            && !$glmImageModel;
        $videoImageToVideo = (bool) preg_match('/(seedance|video[-_.]?(?:i2v|image)|image[-_.]?to[-_.]?video)/i', $model);
        $videoTextToVideo = (bool) preg_match('/(seedance|video[-_.]?(?:t2v|generation)|text[-_.]?to[-_.]?video)/i', $model);
        return [
            'imageGeneration' => $imageGeneration,
            'imageEdit' => $imageEdit,
            'videoImageToVideo' => $videoImageToVideo,
            'videoTextToVideo' => $videoTextToVideo,
        ];
    }
}
