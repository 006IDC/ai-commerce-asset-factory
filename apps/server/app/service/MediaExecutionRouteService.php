<?php

declare(strict_types=1);

namespace app\service;

/** Freezes the direct Sub2API route selected when an image task is created. */
final class MediaExecutionRouteService
{
    public function __construct(
        private readonly NewApiClient $direct,
        private readonly AiMediaExecutionService $mediaExecution,
    ) {
    }

    public function image(
        string $capability,
        string $model,
        string $profile = 'auto',
        ?int $modelId = null
    ): array {
        $profile = strtolower(trim($profile)) ?: 'auto';
        $capability = in_array($capability, [AiCapability::IMAGE_GENERATION, AiCapability::IMAGE_EDIT], true)
            ? $capability
            : AiCapability::IMAGE_GENERATION;

        return [
            'routing_policy_version' => 3,
            'product_code' => in_array($profile, ['free', 'free_create'], true) ? 'free_create' : 'listing_bundle',
            'execution_type' => 'direct',
            'execution_lane' => 'direct_sub2api',
            'transport' => 'sub2api',
            'capability' => $capability,
            'profile' => $profile,
            'gateway' => 'sub2api',
            'model_id' => $modelId,
            'ready' => $this->mediaExecution->hasCapabilityRoute($modelId, $capability),
            'captured_at' => date('Y-m-d H:i:s'),
        ];
    }

    public function public(array $snapshot): array
    {
        return $snapshot;
    }

    public function ready(array $snapshot, string $model): bool
    {
        return !empty($snapshot['ready']) && $this->direct->hasAvailableModels(
            $model,
            max(0, (int) ($snapshot['model_id'] ?? 0)) ?: null,
            'sub2api',
            $this->capability($snapshot)
        );
    }

    public function isCanvas(array $snapshot): bool
    {
        return false;
    }

    private function capability(array $snapshot): string
    {
        $capability = trim((string) ($snapshot['capability'] ?? ''));
        return in_array($capability, [AiCapability::IMAGE_GENERATION, AiCapability::IMAGE_EDIT], true)
            ? $capability
            : AiCapability::IMAGE_GENERATION;
    }
}
