<?php

declare(strict_types=1);

namespace app\service\commerce;

use InvalidArgumentException;

/** Implements the v2 HMAC-SHA256 signing contract documented by Douyin Open Platform. */
final class DouyinRequestSigner
{
    public function canonicalJson(array $parameters): string
    {
        return CanonicalPayload::json($parameters);
    }

    public function sign(
        string $appKey,
        string $appSecret,
        string $method,
        int|string $timestamp,
        array $parameters,
        string $version = '2',
    ): string {
        $appKey = trim($appKey);
        $method = trim($method);
        $timestamp = trim((string) $timestamp);
        $version = trim($version);
        if ($appKey === '' || $appSecret === '' || $method === '' || $timestamp === '' || $version === '') {
            throw new InvalidArgumentException('抖店签名参数不完整。');
        }
        if (preg_match('/^[A-Za-z0-9._\/]+$/', $method) !== 1
            || str_contains($method, '..')
            || str_contains($method, '//')
            || str_starts_with($method, '/')
            || str_ends_with($method, '/')) {
            throw new InvalidArgumentException('抖店接口名称格式无效。');
        }

        $parameterPattern = 'app_key' . $appKey
            . 'method' . $method
            . 'param_json' . $this->canonicalJson($parameters)
            . 'timestamp' . $timestamp
            . 'v' . $version;
        $signingText = $appSecret . $parameterPattern . $appSecret;

        return hash_hmac('sha256', $signingText, $appSecret);
    }
}
