<?php

declare(strict_types=1);

namespace app\service\commerce;

final class CommerceAuditSanitizer
{
    private const SENSITIVE_KEY_PARTS = [
        'access_token',
        'refresh_token',
        'app_secret',
        'client_secret',
        'authorization',
        'ciphertext',
        'password',
        'signature',
        'sign',
    ];

    public function sanitize(array $payload): array
    {
        $sanitized = [];
        foreach ($payload as $key => $value) {
            $keyText = strtolower((string) $key);
            if ($this->sensitiveKey($keyText)) {
                $sanitized[$key] = '[REDACTED]';
                continue;
            }
            if (is_array($value)) {
                $sanitized[$key] = $this->sanitize($value);
                continue;
            }
            if (is_string($value)) {
                $sanitized[$key] = $this->sanitizeText($value);
                continue;
            }
            $sanitized[$key] = $value;
        }

        return $sanitized;
    }

    private function sensitiveKey(string $key): bool
    {
        foreach (self::SENSITIVE_KEY_PARTS as $part) {
            if ($key === $part || str_ends_with($key, '_' . $part)) {
                return true;
            }
        }

        return false;
    }

    private function sanitizeText(string $value): string
    {
        $value = preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/-]+=*/i', 'Bearer [REDACTED]', $value) ?? $value;
        $value = preg_replace(
            '/([?&](?:access_token|refresh_token|app_secret|sign)=)[^&\s]*/i',
            '$1[REDACTED]',
            $value
        ) ?? $value;

        return strlen($value) <= 2000 ? $value : substr($value, 0, 2000) . '…';
    }
}
