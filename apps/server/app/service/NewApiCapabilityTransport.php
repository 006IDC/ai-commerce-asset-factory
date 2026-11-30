<?php

declare(strict_types=1);

namespace app\service;

use Throwable;
use think\facade\Db;

trait NewApiCapabilityTransport
{
    private function requestCapability(string $capability, array $payload, int $timeout = 120, ?string $administrativeModelOverride = null, array $context = []): array
    {
        $resolvedModelOverride = trim((string) ($context['resolved_model_override'] ?? ''));
        if ($resolvedModelOverride !== '') {
            $resolvedModelId = max(0, (int) ($context['resolved_model_id_override'] ?? 0)) ?: null;
            $fallbackModelId = max(0, (int) ($context['fallback_model_id_override'] ?? 0)) ?: null;
            $currentRoute = null;
            if ($resolvedModelId === null) {
                try {
                    $candidateRoute = $this->router->resolve(
                        $capability,
                        null,
                        isset($context['merchant_id']) ? (int) $context['merchant_id'] : null
                    );
                    if ((string) ($candidateRoute['resolvedModel'] ?? '') === $resolvedModelOverride) {
                        $currentRoute = $candidateRoute;
                        $resolvedModelId = max(0, (int) ($candidateRoute['resolvedModelId'] ?? 0)) ?: null;
                        if ($fallbackModelId === null) {
                            $fallbackModelId = max(0, (int) ($candidateRoute['fallbackModelId'] ?? 0)) ?: null;
                        }
                    }
                } catch (Throwable) {
                    $currentRoute = null;
                }
            }
            $resolvedGatewayOverride = trim((string) ($context['resolved_gateway_override'] ?? ''));
            $fallbackModelOverride = trim((string) ($context['fallback_model_override'] ?? ''));
            $fallbackGatewayOverride = trim((string) ($context['fallback_gateway_override'] ?? ''));
            $resolution = [
                'mode' => 'capability',
                'resolvedModel' => $resolvedModelOverride,
                'resolvedModelId' => $resolvedModelId,
                'resolvedGateway' => $resolvedGatewayOverride
                    ?: trim((string) ($currentRoute['resolvedGateway'] ?? ''))
                    ?: $this->gatewayForModel($resolvedModelId, $resolvedModelOverride),
                'fallbackModel' => $fallbackModelOverride
                    ?: trim((string) ($currentRoute['fallbackModel'] ?? '')),
                'fallbackModelId' => $fallbackModelId,
                'fallbackGateway' => $fallbackGatewayOverride
                    ?: trim((string) ($currentRoute['fallbackGateway'] ?? ''))
                    ?: $this->gatewayForModel(
                        $fallbackModelId,
                        $fallbackModelOverride ?: trim((string) ($currentRoute['fallbackModel'] ?? ''))
                    ),
            ];
        } elseif (trim((string) $administrativeModelOverride) !== '') {
            try {
                $resolution = $this->router->resolveAdministrativeModel(
                    $capability,
                    trim((string) $administrativeModelOverride)
                );
            } catch (Throwable $exception) {
                return ['ok' => false, 'message' => $exception->getMessage(), 'status' => 0];
            }
        } else {
            try {
                $resolution = $this->router->resolve(
                    $capability,
                    null,
                    isset($context['merchant_id']) ? (int) $context['merchant_id'] : null
                );
            } catch (Throwable $exception) {
                return ['ok' => false, 'message' => $exception->getMessage(), 'status' => 0];
            }
        }
        if (AiCapability::allowsUserSelection($capability)) {
            $resolution['fallbackModel'] = '';
            $resolution['fallbackModelId'] = null;
            $resolution['fallbackGateway'] = '';
        }
        $payload['model'] = $resolution['resolvedModel'];
        $successStatus = in_array((string) ($context['success_status'] ?? ''), ['success', 'fallback', 'review'], true)
            ? (string) $context['success_status']
            : 'success';
        $routeStartedAt = microtime(true);
        $result = $this->executeCapabilityTransport(
            $capability,
            $this->resolvedModelId($resolution, (string) $payload['model']),
            (string) ($resolution['resolvedGateway'] ?? 'sub2api'),
            $payload,
            $timeout,
            $successStatus,
            $context,
            'primary'
        );
        if (!$result['ok']
            && empty($context['disable_fallback'])
            && !AiCapability::allowsUserSelection($capability)
            && trim((string) ($resolution['fallbackModel'] ?? '')) !== '') {
            $fallbackTimeout = $timeout - (int) ceil(microtime(true) - $routeStartedAt);
            if ($fallbackTimeout < 10) {
                $result['message'] = (string) ($result['message'] ?? '主模型调用失败')
                    . '；备用模型未调用：本次能力调用已达总等待上限。';
                $result['routingRouteBudgetExhausted'] = true;
                return $result;
            }
            $payload['model'] = $resolution['fallbackModel'];
            $fallbackResult = $this->executeCapabilityTransport(
                $capability,
                isset($resolution['fallbackModelId']) ? (int) $resolution['fallbackModelId'] : null,
                (string) ($resolution['fallbackGateway'] ?? 'sub2api'),
                $payload,
                $fallbackTimeout,
                'fallback',
                $context,
                'fallback'
            );
            if ($fallbackResult['ok']) {
                $fallbackResult['model'] = $payload['model'];
                $fallbackResult['routingFallbackUsed'] = true;
                $fallbackResult['routingPrimaryError'] = $result['message'] ?? '';
                return $fallbackResult;
            }
            $result['message'] = (string) ($result['message'] ?? '主模型调用失败') . '；备用模型调用失败：' . (string) ($fallbackResult['message'] ?? '未知错误');
            $result['routingFallbackAttempted'] = true;
            $result['routingFallbackStatus'] = max(0, (int) ($fallbackResult['status'] ?? 0));
            $result['routingFallbackDispatchAmbiguous'] = !empty($fallbackResult['dispatchAmbiguous']);
        }
        if ($result['ok']) {
            $result['model'] = $payload['model'];
        }
        return $result;
    }

    private function executeCapabilityTransport(
        string $capability,
        ?int $modelId,
        string $gateway,
        array $payload,
        int $timeout,
        string $successStatus,
        array $context,
        string $routeRole,
        bool $deferSuccessfulRecord = false
    ): array {
        if (in_array($capability, [AiCapability::SAFETY_TEXT, AiCapability::SAFETY_VISION], true)
            && $this->textInference->selectedFor($capability)) {
            $startedAt = date('Y-m-d H:i:s');
            $result = $this->textInference->request($capability, $payload, $timeout);
            $recordContext = array_merge($context, [
                'payload' => ['model' => $this->textInference->modelFor($capability)],
                'attempt_no' => 1,
                'route_role' => $routeRole,
                'protocol' => (string) ($result['protocol'] ?? 'text_gateway'),
                'started_at' => $startedAt,
                'finished_at' => date('Y-m-d H:i:s'),
            ]);
            if (!empty($result['ok']) && $deferSuccessfulRecord) {
                $result['_deferred_call'] = [
                    'capability' => $capability,
                    'modelId' => null,
                    'durationMs' => max(0, (int) ($result['durationMs'] ?? 0)),
                    'status' => $successStatus,
                    'context' => $recordContext,
                ];
            } else {
                $this->callRecorder->record(
                    $capability,
                    null,
                    $result,
                    max(0, (int) ($result['durationMs'] ?? 0)),
                    !empty($result['ok']) ? $successStatus : 'failed',
                    $recordContext
                );
            }
            return $result;
        }
        $native = $this->execution->request(
            $capability,
            $modelId,
            'POST',
            '/v1/chat/completions',
            $payload,
            $timeout,
            [],
            $context
        );
        if (!empty($native['handled'])) {
            $deferred = null;
            foreach ((array) ($native['nativeAttempts'] ?? []) as $attempt) {
                $attemptResult = is_array($attempt['result'] ?? null) ? $attempt['result'] : [];
                $attemptOk = !empty($attemptResult['ok']);
                $recordContext = array_merge($context, [
                    'payload' => $payload,
                    'attempt_no' => (int) ($attempt['attemptNo'] ?? 1),
                    'route_role' => (string) ($attempt['routeRole'] ?? $this->nativeRouteRole($routeRole)),
                    'protocol' => (string) ($attempt['protocol'] ?? 'chat'),
                    'started_at' => (string) ($attempt['startedAt'] ?? ''),
                    'finished_at' => (string) ($attempt['finishedAt'] ?? ''),
                ]);
                if ($attemptOk && $deferSuccessfulRecord) {
                    $deferred = [
                        'capability' => $capability,
                        'modelId' => $modelId,
                        'durationMs' => max(0, (int) ($attempt['durationMs'] ?? 0)),
                        'status' => $successStatus,
                        'context' => $recordContext,
                    ];
                    continue;
                }
                $this->callRecorder->record(
                    $capability,
                    $modelId,
                    $attemptResult,
                    max(0, (int) ($attempt['durationMs'] ?? 0)),
                    $attemptOk ? $successStatus : 'failed',
                    $recordContext
                );
            }
            unset($native['nativeAttempts']);
            if (!empty($native['ok'])) {
                if ($deferred !== null) {
                    $native['_deferred_call'] = $deferred;
                }
                return $native;
            }
            return $native;
        }

        return [
            'ok' => false,
            'message' => '当前能力未进入 Sub2API 共享网关，任务未发送。',
            'status' => 503,
            'retryAfter' => 5,
        ];
    }

    private function recordDeferredTransport(array $result, bool $valid, string $validationError = ''): void
    {
        $deferred = is_array($result['_deferred_call'] ?? null) ? $result['_deferred_call'] : null;
        if ($deferred === null) {
            return;
        }
        unset($result['_deferred_call']);
        if (!$valid) {
            $result['ok'] = false;
            $result['message'] = $validationError !== '' ? $validationError : '模型返回结果无法识别。';
        }
        $this->callRecorder->record(
            (string) ($deferred['capability'] ?? ''),
            isset($deferred['modelId']) ? (int) $deferred['modelId'] : null,
            $result,
            max(0, (int) ($deferred['durationMs'] ?? 0)),
            $valid ? (string) ($deferred['status'] ?? 'success') : 'failed',
            is_array($deferred['context'] ?? null) ? $deferred['context'] : []
        );
    }

    private function nativeRouteRole(string $routeRole): string
    {
        return $routeRole === 'fallback' ? 'native_model_fallback' : 'native_primary';
    }

    private function resolvedModelId(array $resolution, string $model): ?int
    {
        if ($model === (string) ($resolution['resolvedModel'] ?? '') && (int) ($resolution['resolvedModelId'] ?? 0) > 0) {
            return (int) $resolution['resolvedModelId'];
        }
        if ($model === (string) ($resolution['fallbackModel'] ?? '') && (int) ($resolution['fallbackModelId'] ?? 0) > 0) {
            return (int) $resolution['fallbackModelId'];
        }
        return null;
    }

    private function gatewayForModel(?int $modelId, string $model): string
    {
        if ($modelId !== null && $modelId > 0) {
            $gateway = trim((string) Db::name('ai_models')->where('id', $modelId)->value('gateway'));
            if ($gateway !== '') {
                return $gateway;
            }
        }

        return 'sub2api';
    }

    private function modelResolution(int $modelId, string $model): array
    {
        return [
            'resolvedModelId' => $modelId > 0 ? $modelId : null,
            'resolvedModel' => trim($model),
            'resolvedGateway' => $this->gatewayForModel($modelId > 0 ? $modelId : null, $model),
        ];
    }

    private function modelForCapability(string $capability, ?int $merchantId = null): string
    {
        try {
            return (string) $this->router->resolve($capability, null, $merchantId)['resolvedModel'];
        } catch (Throwable) {
            return '';
        }
    }
}
