<?php

declare(strict_types=1);

namespace app\service\commerce;

use InvalidArgumentException;
use RuntimeException;

/**
 * Safe, structured failure contract between an in-process platform adapter and Studio workers.
 * It deliberately carries no request payload, token, secret or raw provider response.
 */
final class CommercePlatformOperationException extends RuntimeException
{
    public function __construct(
        string $errorCode,
        string $safeMessage,
        private readonly bool $retryable = false,
        private readonly bool $resultUnknown = false,
        private readonly ?string $requestId = null,
    ) {
        $errorCode = trim($errorCode);
        $safeMessage = trim($safeMessage);
        if ($errorCode === ''
            || strlen($errorCode) > 60
            || preg_match('/\A[a-z0-9][a-z0-9_.:-]*\z/', $errorCode) !== 1
            || $safeMessage === '') {
            throw new InvalidArgumentException('平台异常缺少安全错误码或可展示说明。');
        }
        parent::__construct($safeMessage);
        $this->codeName = $errorCode;
    }

    private readonly string $codeName;

    public function errorCode(): string
    {
        return $this->codeName;
    }

    public function retryable(): bool
    {
        return $this->retryable;
    }

    public function resultUnknown(): bool
    {
        return $this->resultUnknown;
    }

    public function requestId(): ?string
    {
        $requestId = trim((string) $this->requestId);

        return $requestId !== '' ? $requestId : null;
    }
}
