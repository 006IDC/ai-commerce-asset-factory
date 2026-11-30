<?php

declare(strict_types=1);

namespace app\service\commerce;

use app\contract\CommerceHttpTransportInterface;
use InvalidArgumentException;

final class DouyinCurlTransport implements CommerceHttpTransportInterface
{
    private const OFFICIAL_HOST = 'openapi-fxg.jinritemai.com';

    public function postJson(
        string $url,
        array $headers,
        string $body,
        int $connectTimeoutSeconds,
        int $totalTimeoutSeconds,
        int $maxResponseBytes,
    ): array {
        $this->assertOfficialUrl($url);
        if ($connectTimeoutSeconds < 1 || $totalTimeoutSeconds < $connectTimeoutSeconds || $maxResponseBytes < 1024) {
            throw new InvalidArgumentException('抖店 HTTP 安全边界参数无效。');
        }

        $responseHeaders = [];
        $responseBody = '';
        $responseTooLarge = false;
        $curl = curl_init($url);
        if ($curl === false) {
            return [
                'http_status' => 0,
                'headers' => [],
                'body' => '',
                'dispatch_attempted' => false,
                'response_too_large' => false,
                'duration_ms' => 0,
            ];
        }
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => $connectTimeoutSeconds,
            CURLOPT_TIMEOUT => $totalTimeoutSeconds,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders): int {
                $separator = strpos($line, ':');
                if ($separator !== false) {
                    $name = strtolower(trim(substr($line, 0, $separator)));
                    $value = trim(substr($line, $separator + 1));
                    if ($name !== '') {
                        $responseHeaders[$name] = $value;
                    }
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (
                &$responseBody,
                &$responseTooLarge,
                $maxResponseBytes,
            ): int {
                if (strlen($responseBody) + strlen($chunk) > $maxResponseBytes) {
                    $responseTooLarge = true;
                    return 0;
                }
                $responseBody .= $chunk;

                return strlen($chunk);
            },
        ]);
        $started = microtime(true);
        $ok = curl_exec($curl);
        $httpStatus = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $durationMs = (int) round((microtime(true) - $started) * 1000);
        if ($ok === false && !$responseTooLarge) {
            $responseBody = '';
        }

        return [
            'http_status' => $httpStatus,
            'headers' => $responseHeaders,
            'body' => $responseBody,
            'dispatch_attempted' => true,
            'response_too_large' => $responseTooLarge,
            'duration_ms' => $durationMs,
        ];
    }

    private function assertOfficialUrl(string $url): void
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false
            || strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https'
            || strtolower((string) parse_url($url, PHP_URL_HOST)) !== self::OFFICIAL_HOST
            || parse_url($url, PHP_URL_USER) !== null
            || parse_url($url, PHP_URL_PASS) !== null
            || parse_url($url, PHP_URL_PORT) !== null) {
            throw new InvalidArgumentException('抖店客户端只允许访问固定官方 HTTPS 网关。');
        }
    }
}
