<?php

declare(strict_types=1);

namespace app\service;

final class NewApiClient
{
    use NewApiCapabilityTransport;
    use NewApiPromptSafety;
    use NewApiMediaFacade;

    private const SAFETY_VISION_TIMEOUT_SECONDS = 45;

    public function __construct(
        private readonly SystemSettings $settings,
        private readonly PromptTemplateService $prompts,
        private readonly ModelCapabilityRouter $router,
        private readonly AiModelCallRecorder $callRecorder,
        private readonly AiExecutionService $execution,
        private readonly TextInferenceGateway $textInference,
        private readonly AiMediaExecutionService $mediaExecution,
        private readonly Sub2ApiClient $sub2Api,
        private readonly AssetStorage $storage,
        private readonly StructuredOutputParser $structuredOutput
    )
    {
    }

    public function configuration(): array
    {
        $sub2ApiConfiguration = $this->mediaExecution->configuration();
        return [
            'configured' => !empty($sub2ApiConfiguration['configured']),
            'sub2ApiConfigured' => !empty($sub2ApiConfiguration['configured']),
            'sub2Api' => $sub2ApiConfiguration,
            'defaultModel' => $this->settings->get('default_image_model'),
            'imageEditMode' => $this->imageEditMode(),
            'imageEditEnabled' => $this->supportsImageEdit($this->settings->get('default_image_model')),
            'models' => $this->modelCatalog(),
        ];
    }

    public function defaultModel(): string
    {
        return $this->settings->get('default_image_model');
    }

    public function capabilityRoutingEnabledFor(?int $merchantId = null): bool
    {
        return $this->router->usesCapabilityRouting($merchantId);
    }

}
