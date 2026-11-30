<?php

declare(strict_types=1);

namespace app\service;

trait NewApiMediaFacade
{
    private function mediaClient(): AiMediaClient
    {
        return new AiMediaClient($this->settings, $this->mediaExecution, $this->sub2Api, $this->callRecorder);
    }

    public function imageEditMode(): string
    {
        return $this->mediaClient()->imageEditMode();
    }

    public function supportsImageEdit(string $model): bool
    {
        return $this->mediaClient()->supportsImageEdit($model);
    }

    public function modelCatalog(): array
    {
        return $this->mediaClient()->modelCatalog();
    }

    public function capabilityModelCatalog(string $capability): array
    {
        return $this->mediaClient()->capabilityModelCatalog($capability);
    }

    public function hasAvailableModels(
        ?string $model = null,
        ?int $modelId = null,
        ?string $gateway = null,
        ?string $capability = null
    ): bool {
        return $this->mediaClient()->hasAvailableModels($model, $modelId, $gateway, $capability);
    }

    public function generateImage(
        string $model,
        string $prompt,
        string $size = '1024x1024',
        ?int $modelId = null,
        ?string $gateway = null,
        array $context = []
    ): array {
        return $this->mediaClient()->generateImage($model, $prompt, $size, $modelId, $gateway, $context);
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
    ): array {
        return $this->mediaClient()->editImage($model, $prompt, $image, $mask, $size, $modelId, $gateway, $context);
    }
}
