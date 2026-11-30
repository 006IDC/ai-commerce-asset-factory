<?php

declare(strict_types=1);

namespace app\service\commerce;

use app\service\SecretCipher;
use InvalidArgumentException;

final class CommerceCredentialVault
{
    private const TOKEN_KINDS = ['access_token', 'refresh_token'];

    public function __construct(private readonly SecretCipher $cipher)
    {
    }

    /** @return array{ciphertext:string,fingerprint:string} */
    public function seal(int $merchantId, int $connectionId, string $kind, string $token): array
    {
        $token = trim($token);
        if ($token === '') {
            throw new InvalidArgumentException('店铺授权令牌不能为空。');
        }
        $context = $this->context($merchantId, $connectionId, $kind);

        return [
            'ciphertext' => $this->cipher->encryptScoped($token, $context),
            'fingerprint' => $this->cipher->fingerprint($token, $context),
        ];
    }

    public function open(int $merchantId, int $connectionId, string $kind, string $ciphertext): string
    {
        return $this->cipher->decryptScoped($ciphertext, $this->context($merchantId, $connectionId, $kind));
    }

    private function context(int $merchantId, int $connectionId, string $kind): string
    {
        if ($merchantId <= 0 || $connectionId <= 0) {
            throw new InvalidArgumentException('店铺授权令牌需要有效的商户和连接标识。');
        }
        $kind = trim($kind);
        if (!in_array($kind, self::TOKEN_KINDS, true)) {
            throw new InvalidArgumentException('不支持的店铺授权令牌类型。');
        }

        return "commerce:merchant:{$merchantId}:connection:{$connectionId}:{$kind}";
    }
}
