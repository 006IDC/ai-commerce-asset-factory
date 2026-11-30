<?php

declare(strict_types=1);

namespace app\service\commerce;

use app\contract\CommerceHttpTransportInterface;
use InvalidArgumentException;

final class DouyinOpenApiClient
{
    private const GATEWAY = 'https://openapi-fxg.jinritemai.com';
    private const MAX_RESPONSE_BYTES = 2 * 1024 * 1024;

    public function __construct(
        private readonly DouyinRequestSigner $signer,
        private readonly DouyinResponseClassifier $classifier,
        private readonly CommerceHttpTransportInterface $transport,
    ) {
    }

    /**
     * @return array{ok:bool,error_code:?string,retryable:bool,result_unknown:bool,user_message:string,platform_code:?int,platform_sub_code:string,request_id:string,duration_ms:int,data:array}
     */
    public function call(
        string $appKey,
        string $appSecret,
        string $accessToken,
        string $method,
        array $parameters,
        bool $writeRequest,
        int $timestamp,
    ): array {
        $appKey = trim($appKey);
        $accessToken = trim($accessToken);
        $method = trim($method);
        if ($appKey === '' || $appSecret === '' || $accessToken === '' || $timestamp <= 0) {
            throw new InvalidArgumentException('抖店官方 API 调用参数不完整。');
        }
        if (preg_match('/^[A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)+$/', $method) !== 1) {
            throw new InvalidArgumentException('抖店官方 API 方法名无效。');
        }
        $body = $this->signer->canonicalJson($parameters);
        $query = [
            'method' => $method,
            'app_key' => $appKey,
            'access_token' => $accessToken,
            'timestamp' => (string) $timestamp,
            'v' => '2',
            'sign' => $this->signer->sign($appKey, $appSecret, $method, $timestamp, $parameters),
            'sign_method' => 'hmac-sha256',
        ];
        $path = '/' . str_replace('.', '/', $method);
        $url = self::GATEWAY . $path . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $transport = $this->transport->postJson(
            $url,
            ['Accept: application/json', 'Content-Type: application/json; charset=utf-8'],
            $body,
            5,
            20,
            self::MAX_RESPONSE_BYTES
        );
        $decoded = null;
        if (!$transport['response_too_large'] && trim($transport['body']) !== '') {
            $candidate = json_decode($transport['body'], true);
            $decoded = is_array($candidate) ? $candidate : null;
        }
        $classification = $this->classifier->classify(
            (int) $transport['http_status'],
            $decoded,
            $writeRequest,
            (bool) $transport['dispatch_attempted'],
            (bool) $transport['response_too_large']
        );
        $requestId = $this->requestId((array) $transport['headers'], $decoded);
        $data = [];
        if ($classification['ok'] && $decoded !== null) {
            $payload = $decoded['data'] ?? $decoded;
            $data = is_array($payload) ? $payload : [];
        }

        return $classification + [
            'request_id' => $requestId,
            'duration_ms' => max(0, (int) $transport['duration_ms']),
            'data' => $data,
        ];
    }

    private function requestId(array $headers, ?array $body): string
    {
        foreach (['x-tt-logid', 'x-request-id', 'request-id'] as $name) {
            $value = trim((string) ($headers[strtolower($name)] ?? ''));
            if ($value !== '') {
                return substr($value, 0, 190);
            }
        }
        foreach (['request_id', 'log_id'] as $name) {
            $value = trim((string) ($body[$name] ?? ''));
            if ($value !== '') {
                return substr($value, 0, 190);
            }
        }

        return '';
    }
}
