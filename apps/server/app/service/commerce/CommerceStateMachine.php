<?php

declare(strict_types=1);

namespace app\service\commerce;

use DomainException;
use InvalidArgumentException;

final class CommerceStateMachine
{
    /** @var array<string,array<string,list<string>>> */
    private const TRANSITIONS = [
        'connection' => [
            'auth_pending' => ['active', 'error', 'revoked'],
            'active' => ['refresh_required', 'expired', 'permission_changed', 'revoked', 'error'],
            'refresh_required' => ['active', 'auth_pending', 'expired', 'permission_changed', 'revoked', 'error'],
            'expired' => ['auth_pending', 'revoked'],
            'permission_changed' => ['auth_pending', 'revoked', 'error'],
            'error' => ['auth_pending', 'revoked'],
            'revoked' => [],
        ],
        'sync' => [
            'queued' => ['running', 'failed'],
            'running' => ['completed', 'partial', 'failed'],
            'partial' => ['queued'],
            'failed' => ['queued'],
            'completed' => [],
        ],
        'selection_run' => [
            'queued' => ['running', 'failed'],
            'running' => ['queued', 'review_required', 'failed'],
            'review_required' => ['completed', 'failed'],
            'failed' => ['queued'],
            'completed' => [],
        ],
        'candidate' => [
            'discovered' => ['needs_supply', 'rejected'],
            'needs_supply' => ['supply_matched', 'rejected'],
            'supply_matched' => ['needs_supply', 'rejected'],
            'rejected' => [],
        ],
        'dossier' => [
            'draft' => ['needs_confirmation', 'rejected'],
            'needs_confirmation' => ['confirmed', 'draft', 'rejected'],
            'confirmed' => ['draft', 'rejected'],
            'rejected' => [],
        ],
        'publication' => [
            'draft' => ['preflight_failed', 'ready_to_confirm'],
            'preflight_failed' => ['draft'],
            'ready_to_confirm' => ['draft', 'submitting'],
            'submitting' => ['preflight_failed', 'submitted', 'result_unknown'],
            'result_unknown' => ['submitted', 'reviewing', 'listed', 'rejected', 'offline'],
            'submitted' => ['reviewing', 'listed', 'rejected', 'offline'],
            'reviewing' => ['listed', 'rejected', 'offline'],
            'listed' => ['offline'],
            'rejected' => ['draft'],
            'offline' => ['draft'],
        ],
    ];

    public function canTransition(string $aggregate, string $from, string $to): bool
    {
        if (!isset(self::TRANSITIONS[$aggregate])) {
            throw new InvalidArgumentException('未知电商状态聚合：' . $aggregate);
        }
        if (!array_key_exists($from, self::TRANSITIONS[$aggregate])) {
            throw new InvalidArgumentException("{$aggregate} 的当前状态无效：{$from}");
        }

        return $from === $to || in_array($to, self::TRANSITIONS[$aggregate][$from], true);
    }

    public function assertTransition(string $aggregate, string $from, string $to): void
    {
        if (!$this->canTransition($aggregate, $from, $to)) {
            throw new DomainException("不允许把 {$aggregate} 从 {$from} 变为 {$to}。");
        }
    }
}
