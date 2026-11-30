<?php

declare(strict_types=1);

namespace app\service\commerce;

use DomainException;
use InvalidArgumentException;
use think\facade\Db;

final class CommerceAuthorizationSessionRepository
{
    public function __construct(private readonly CommerceStateMachine $states)
    {
    }

    public function begin(
        int $merchantId,
        int $merchantUserId,
        int $connectionId,
        string $now,
        string $expiresAt,
    ): array {
        if ($merchantId <= 0 || $merchantUserId <= 0 || $connectionId <= 0
            || strtotime($expiresAt) === false || strtotime($now) === false || strtotime($expiresAt) <= strtotime($now)) {
            throw new InvalidArgumentException('店铺授权会话参数或有效期无效。');
        }
        $userExists = Db::name('merchant_users')
            ->where('id', $merchantUserId)
            ->where('merchant_id', $merchantId)
            ->where('status', 'active')
            ->count() === 1;
        $connection = Db::name('commerce_shop_connections')
            ->where('id', $connectionId)
            ->where('merchant_id', $merchantId)
            ->find();
        if (!$userExists || !$connection || !in_array((string) $connection['status'], [
            'auth_pending',
            'refresh_required',
            'expired',
            'permission_changed',
            'error',
        ], true)) {
            throw new DomainException('当前用户和店铺连接不具备发起官方授权的条件。');
        }
        if ((string) $connection['status'] !== 'auth_pending') {
            $this->states->assertTransition('connection', (string) $connection['status'], 'auth_pending');
            Db::name('commerce_shop_connections')->where('id', $connectionId)->update([
                'status' => 'auth_pending',
                'updated_at' => $now,
            ]);
        }

        Db::name('commerce_authorization_sessions')
            ->where('merchant_id', $merchantId)
            ->where('merchant_user_id', $merchantUserId)
            ->where('connection_id', $connectionId)
            ->where('status', 'pending')
            ->update([
                'status' => 'cancelled',
                'updated_at' => $now,
            ]);

        $state = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $id = (int) Db::name('commerce_authorization_sessions')->insertGetId([
            'merchant_id' => $merchantId,
            'merchant_user_id' => $merchantUserId,
            'connection_id' => $connectionId,
            'state_hash' => hash('sha256', $state),
            'status' => 'pending',
            'expires_at' => $expiresAt,
            'consumed_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [
            'id' => $id,
            'connection_id' => $connectionId,
            'connection_ref' => (string) $connection['connection_ref'],
            'state' => $state,
            'expires_at' => $expiresAt,
        ];
    }

    public function consume(
        int $merchantId,
        int $merchantUserId,
        string $state,
        string $now,
    ): array {
        $state = trim($state);
        if ($state === '' || strlen($state) < 32 || strtotime($now) === false) {
            throw new InvalidArgumentException('官方授权回调 state 无效。');
        }

        return Db::transaction(function () use ($merchantId, $merchantUserId, $state, $now): array {
            $row = Db::name('commerce_authorization_sessions')
                ->where('state_hash', hash('sha256', $state))
                ->lock(true)
                ->find();
            if (!$row
                || (int) $row['merchant_id'] !== $merchantId
                || (int) $row['merchant_user_id'] !== $merchantUserId) {
                throw new DomainException('官方授权回调与当前 Studio 商户会话不匹配。');
            }
            if ((string) $row['status'] !== 'pending') {
                throw new DomainException('官方授权回调已经使用、取消或过期。');
            }
            if (strtotime((string) $row['expires_at']) <= strtotime($now)) {
                Db::name('commerce_authorization_sessions')->where('id', (int) $row['id'])->update([
                    'status' => 'expired',
                    'updated_at' => $now,
                ]);
                throw new DomainException('官方授权回调已经过期，请重新连接店铺。');
            }
            $connectionExists = Db::name('commerce_shop_connections')
                ->where('id', (int) $row['connection_id'])
                ->where('merchant_id', $merchantId)
                ->count() === 1;
            if (!$connectionExists) {
                throw new DomainException('官方授权回调关联的店铺连接不存在。');
            }
            Db::name('commerce_authorization_sessions')->where('id', (int) $row['id'])->update([
                'status' => 'consumed',
                'consumed_at' => $now,
                'updated_at' => $now,
            ]);

            return [
                'id' => (int) $row['id'],
                'merchant_id' => $merchantId,
                'merchant_user_id' => $merchantUserId,
                'connection_id' => (int) $row['connection_id'],
                'consumed_at' => $now,
            ];
        });
    }
}
