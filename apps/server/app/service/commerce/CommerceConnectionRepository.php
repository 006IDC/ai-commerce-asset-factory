<?php

declare(strict_types=1);

namespace app\service\commerce;

use app\support\Web;
use DomainException;
use InvalidArgumentException;
use think\facade\Db;

final class CommerceConnectionRepository
{
    public function __construct(
        private readonly CommerceCredentialVault $vault,
        private readonly CommerceStateMachine $states,
        private readonly CommerceAuditSanitizer $sanitizer,
    ) {
    }

    public function begin(int $merchantId, string $clientRequestId): array
    {
        $this->assertActiveMerchant($merchantId);
        $clientRequestId = trim($clientRequestId);
        if ($clientRequestId === '') {
            throw new InvalidArgumentException('连接店铺请求标识不能为空。');
        }
        $connectionRef = 'dyc_' . substr(hash('sha256', $merchantId . "\0" . $clientRequestId), 0, 40);
        $existing = Db::name('commerce_shop_connections')
            ->where('merchant_id', $merchantId)
            ->where('connection_ref', $connectionRef)
            ->find();
        if ($existing) {
            return $this->safeRow($existing);
        }

        $now = Web::now();
        Db::name('commerce_shop_connections')->insert([
            'merchant_id' => $merchantId,
            'connection_ref' => $connectionRef,
            'platform' => 'douyin',
            'external_shop_id' => null,
            'shop_name' => null,
            'status' => 'auth_pending',
            'scopes_json' => '[]',
            'access_token_ciphertext' => null,
            'refresh_token_ciphertext' => null,
            'token_fingerprint' => null,
            'connection_epoch' => 0,
            'expires_at' => null,
            'last_synced_at' => null,
            'last_error_code' => null,
            'last_error_message' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->connectionByRef($merchantId, $connectionRef);
    }

    /**
     * Returns the merchant-owned, read-only source used for normalized files.
     * It is deliberately not a Douyin authorization and never carries tokens.
     */
    public function merchantFileSource(int $merchantId): array
    {
        $this->assertActiveMerchant($merchantId);
        $connectionRef = 'mfile_' . substr(hash('sha256', 'merchant-file\0' . $merchantId), 0, 40);
        $existing = Db::name('commerce_shop_connections')
            ->where('merchant_id', $merchantId)
            ->where('connection_ref', $connectionRef)
            ->find();
        if ($existing) {
            if ((string) $existing['platform'] !== 'merchant_file'
                || (string) $existing['status'] !== 'active'
                || trim((string) ($existing['access_token_ciphertext'] ?? '')) !== ''
                || trim((string) ($existing['refresh_token_ciphertext'] ?? '')) !== '') {
                throw new DomainException('商家授权文件数据源状态异常，请联系管理员核对。');
            }

            return $this->safeRow($existing);
        }

        $now = Web::now();
        Db::name('commerce_shop_connections')->insert([
            'merchant_id' => $merchantId,
            'connection_ref' => $connectionRef,
            'platform' => 'merchant_file',
            'external_shop_id' => null,
            'shop_name' => '商家授权文件',
            'status' => 'active',
            'scopes_json' => CanonicalPayload::json(['selection.read']),
            'access_token_ciphertext' => null,
            'refresh_token_ciphertext' => null,
            'token_fingerprint' => null,
            'connection_epoch' => 1,
            'expires_at' => null,
            'last_synced_at' => null,
            'last_error_code' => null,
            'last_error_message' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->connectionByRef($merchantId, $connectionRef);
    }

    public function activate(
        int $merchantId,
        int $connectionId,
        string $externalShopId,
        string $shopName,
        array $scopes,
        string $accessToken,
        ?string $refreshToken,
        string $expiresAt,
    ): array {
        $externalShopId = trim($externalShopId);
        $shopName = trim($shopName);
        if ($externalShopId === ''
            || $shopName === ''
            || strtotime($expiresAt) === false
            || strtotime($expiresAt) <= time()) {
            throw new InvalidArgumentException('店铺授权回执缺少店铺、名称或有效期。');
        }

        return Db::transaction(function () use (
            $merchantId,
            $connectionId,
            $externalShopId,
            $shopName,
            $scopes,
            $accessToken,
            $refreshToken,
            $expiresAt,
        ): array {
            $row = $this->ownedConnection($merchantId, $connectionId, true);
            $boundShopId = trim((string) ($row['external_shop_id'] ?? ''));
            if ($boundShopId !== '' && !hash_equals($boundShopId, $externalShopId)) {
                throw new DomainException('当前连接已经绑定另一家店铺。更换店铺必须新建连接，不能覆盖历史发布归属。');
            }
            $this->states->assertTransition('connection', (string) $row['status'], 'active');
            $access = $this->vault->seal($merchantId, $connectionId, 'access_token', $accessToken);
            $refreshCiphertext = null;
            if ($refreshToken !== null && trim($refreshToken) !== '') {
                $refreshCiphertext = $this->vault->seal($merchantId, $connectionId, 'refresh_token', $refreshToken)['ciphertext'];
            }
            $normalizedScopes = array_values(array_unique(array_filter(array_map(
                static fn (mixed $scope): string => trim((string) $scope),
                $scopes
            ))));
            sort($normalizedScopes, SORT_STRING);
            Db::name('commerce_shop_connections')->where('id', $connectionId)->update([
                'external_shop_id' => $externalShopId,
                'shop_name' => $shopName,
                'status' => 'active',
                'scopes_json' => CanonicalPayload::json($normalizedScopes),
                'access_token_ciphertext' => $access['ciphertext'],
                'refresh_token_ciphertext' => $refreshCiphertext,
                'token_fingerprint' => $access['fingerprint'],
                'connection_epoch' => (int) $row['connection_epoch'] + 1,
                'expires_at' => $expiresAt,
                'last_error_code' => null,
                'last_error_message' => null,
                'updated_at' => Web::now(),
            ]);

            return $this->connection($merchantId, $connectionId);
        });
    }

    public function revoke(int $merchantId, int $connectionId): array
    {
        return Db::transaction(function () use ($merchantId, $connectionId): array {
            $row = $this->ownedConnection($merchantId, $connectionId, true);
            $this->states->assertTransition('connection', (string) $row['status'], 'revoked');
            Db::name('commerce_shop_connections')->where('id', $connectionId)->update([
                'status' => 'revoked',
                'access_token_ciphertext' => null,
                'refresh_token_ciphertext' => null,
                'token_fingerprint' => null,
                'expires_at' => null,
                'connection_epoch' => (int) $row['connection_epoch'] + 1,
                'updated_at' => Web::now(),
            ]);

            return $this->connection($merchantId, $connectionId);
        });
    }

    public function markAuthorizationIssue(
        int $merchantId,
        int $connectionId,
        string $status,
        string $errorCode,
        string $safeMessage,
    ): array {
        $status = trim($status);
        $errorCode = trim($errorCode);
        if (!in_array($status, ['refresh_required', 'expired', 'permission_changed'], true)
            || $errorCode === ''
            || strlen($errorCode) > 60
            || preg_match('/\A[a-z0-9][a-z0-9_.:-]*\z/', $errorCode) !== 1) {
            throw new InvalidArgumentException('店铺授权异常状态或错误码无效。');
        }

        return Db::transaction(function () use (
            $merchantId,
            $connectionId,
            $status,
            $errorCode,
            $safeMessage,
        ): array {
            $row = $this->ownedConnection($merchantId, $connectionId, true);
            if ((string) $row['platform'] !== 'douyin') {
                throw new DomainException('只有抖店连接可以归约官方授权状态。');
            }
            $this->states->assertTransition('connection', (string) $row['status'], $status);
            $safe = $this->sanitizer->sanitize(['message' => trim($safeMessage)]);
            $message = trim((string) ($safe['message'] ?? '')) ?: '店铺授权状态已变化，请重新连接。';
            $invalidateEpoch = (string) $row['status'] !== $status
                && in_array($status, ['expired', 'permission_changed'], true);
            $updates = [
                'status' => $status,
                'last_error_code' => $errorCode,
                'last_error_message' => $message,
                'updated_at' => Web::now(),
            ];
            if ($invalidateEpoch) {
                $updates += [
                    'access_token_ciphertext' => null,
                    'refresh_token_ciphertext' => null,
                    'token_fingerprint' => null,
                    'expires_at' => null,
                    'connection_epoch' => (int) $row['connection_epoch'] + 1,
                ];
            }
            Db::name('commerce_shop_connections')->where('id', $connectionId)->update($updates);

            return $this->connection($merchantId, $connectionId);
        });
    }

    public function refreshAuthorization(
        int $merchantId,
        int $connectionId,
        array $scopes,
        string $accessToken,
        ?string $refreshToken,
        string $expiresAt,
    ): array {
        if (trim($accessToken) === ''
            || strtotime($expiresAt) === false
            || strtotime($expiresAt) <= time()) {
            throw new InvalidArgumentException('刷新店铺授权缺少有效令牌或有效期。');
        }

        return Db::transaction(function () use (
            $merchantId,
            $connectionId,
            $scopes,
            $accessToken,
            $refreshToken,
            $expiresAt,
        ): array {
            $row = $this->ownedConnection($merchantId, $connectionId, true);
            if ((string) $row['platform'] !== 'douyin'
                || !in_array((string) $row['status'], ['active', 'refresh_required'], true)) {
                throw new DomainException('当前店铺连接不能直接刷新授权，请重新完成官方授权。');
            }
            $normalizedScopes = $this->normalizeScopes($scopes);
            $currentScopes = json_decode((string) ($row['scopes_json'] ?? '[]'), true);
            $currentScopes = $this->normalizeScopes(is_array($currentScopes) ? $currentScopes : []);
            if ($normalizedScopes !== $currentScopes) {
                throw new DomainException('刷新后的权限范围发生变化，请重新完成官方授权。');
            }
            $this->states->assertTransition('connection', (string) $row['status'], 'active');
            $access = $this->vault->seal($merchantId, $connectionId, 'access_token', $accessToken);
            $refreshCiphertext = $row['refresh_token_ciphertext'] ?? null;
            if ($refreshToken !== null && trim($refreshToken) !== '') {
                $refreshCiphertext = $this->vault->seal(
                    $merchantId,
                    $connectionId,
                    'refresh_token',
                    $refreshToken
                )['ciphertext'];
            }
            if (!is_string($refreshCiphertext) || !str_starts_with($refreshCiphertext, 'enc:v2:')) {
                throw new DomainException('店铺授权缺少可用的刷新凭据，请重新完成官方授权。');
            }
            Db::name('commerce_shop_connections')->where('id', $connectionId)->update([
                'status' => 'active',
                'scopes_json' => CanonicalPayload::json($normalizedScopes),
                'access_token_ciphertext' => $access['ciphertext'],
                'refresh_token_ciphertext' => $refreshCiphertext,
                'token_fingerprint' => $access['fingerprint'],
                'expires_at' => $expiresAt,
                'last_error_code' => null,
                'last_error_message' => null,
                'updated_at' => Web::now(),
            ]);

            return $this->connection($merchantId, $connectionId);
        });
    }

    public function expireDueConnections(string $now): int
    {
        $timestamp = strtotime($now);
        if ($timestamp === false) {
            throw new InvalidArgumentException('店铺授权到期扫描时间无效。');
        }
        $rows = Db::name('commerce_shop_connections')
            ->where('platform', 'douyin')
            ->whereIn('status', ['active', 'refresh_required'])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $now)
            ->order('id', 'asc')
            ->field('id,merchant_id')
            ->select()
            ->toArray();
        $expired = 0;
        foreach ($rows as $row) {
            try {
                $this->markAuthorizationIssue(
                    (int) $row['merchant_id'],
                    (int) $row['id'],
                    'expired',
                    'authorization_expired',
                    '店铺授权已过期，请重新连接店铺。'
                );
                $expired++;
            } catch (DomainException) {
                // A concurrent refresh, reauthorization or revoke won the row lock.
            }
        }

        return $expired;
    }

    public function connection(int $merchantId, int $connectionId): array
    {
        return $this->safeRow($this->ownedConnection($merchantId, $connectionId));
    }

    /** @return list<array> */
    public function connections(int $merchantId, int $limit = 50): array
    {
        $this->assertActiveMerchant($merchantId);
        $rows = Db::name('commerce_shop_connections')
            ->where('merchant_id', $merchantId)
            ->order('id', 'desc')
            ->limit(max(1, min(100, $limit)))
            ->select()
            ->toArray();

        return array_map(fn (array $row): array => $this->safeRow($row), $rows);
    }

    public function accessToken(int $merchantId, int $connectionId): string
    {
        $row = $this->ownedConnection($merchantId, $connectionId);
        if ((string) $row['status'] !== 'active' || (string) $row['platform'] !== 'douyin') {
            throw new DomainException('店铺连接当前不可用。');
        }
        $expiresAt = strtotime((string) ($row['expires_at'] ?? ''));
        if ($expiresAt === false || $expiresAt <= time()) {
            throw new DomainException('店铺授权已经过期，请重新连接店铺。');
        }
        $ciphertext = trim((string) ($row['access_token_ciphertext'] ?? ''));
        if (!str_starts_with($ciphertext, 'enc:v2:')) {
            throw new DomainException('店铺授权令牌未按当前安全格式保存。');
        }

        return $this->vault->open($merchantId, $connectionId, 'access_token', $ciphertext);
    }

    private function connectionByRef(int $merchantId, string $connectionRef): array
    {
        $row = Db::name('commerce_shop_connections')
            ->where('merchant_id', $merchantId)
            ->where('connection_ref', $connectionRef)
            ->find();
        if (!$row) {
            throw new DomainException('店铺连接创建失败。');
        }

        return $this->safeRow($row);
    }

    private function ownedConnection(int $merchantId, int $connectionId, bool $lock = false): array
    {
        if ($merchantId <= 0 || $connectionId <= 0) {
            throw new InvalidArgumentException('商户和店铺连接标识无效。');
        }
        $query = Db::name('commerce_shop_connections')
            ->where('id', $connectionId)
            ->where('merchant_id', $merchantId);
        if ($lock) {
            $query->lock(true);
        }
        $row = $query->find();
        if (!$row) {
            throw new DomainException('店铺连接不存在或不属于当前商户。');
        }

        return $row;
    }

    private function assertActiveMerchant(int $merchantId): void
    {
        if ($merchantId <= 0 || Db::name('merchants')->where('id', $merchantId)->where('status', 'active')->count() !== 1) {
            throw new DomainException('当前商户不可用。');
        }
    }

    /** @return list<string> */
    private function normalizeScopes(array $scopes): array
    {
        $normalized = array_values(array_unique(array_filter(array_map(
            static fn (mixed $scope): string => trim((string) $scope),
            $scopes
        ))));
        sort($normalized, SORT_STRING);

        return $normalized;
    }

    private function safeRow(array $row): array
    {
        unset($row['access_token_ciphertext'], $row['refresh_token_ciphertext'], $row['token_fingerprint']);
        $scopes = json_decode((string) ($row['scopes_json'] ?? '[]'), true);
        $row['scopes'] = is_array($scopes) ? array_values($scopes) : [];
        unset($row['scopes_json']);

        return $row;
    }
}
