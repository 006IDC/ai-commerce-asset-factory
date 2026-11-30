<?php

declare(strict_types=1);

namespace app\service\commerce;

use app\support\Web;
use DomainException;
use InvalidArgumentException;
use think\facade\Db;

final class CommercePublicationRepository
{
    public function __construct(
        private readonly CommerceIdempotency $idempotency,
        private readonly CommerceEvidenceGuard $evidence,
        private readonly CommercePublishGate $gate,
        private readonly CommerceStateMachine $states,
        private readonly CommerceAuditSanitizer $sanitizer,
    ) {
    }

    public function createDraft(
        int $merchantId,
        int $connectionId,
        int $dossierId,
        string $publishMode,
        string $clientRequestId,
        array $platformPayload,
    ): array {
        $publishMode = trim($publishMode);
        $clientRequestId = trim($clientRequestId);
        if (!in_array($publishMode, ['draft', 'create', 'update'], true) || $clientRequestId === '') {
            throw new InvalidArgumentException('上架草稿模式或请求标识无效。');
        }
        $this->assertPayloadSafe($platformPayload);
        $connection = Db::name('commerce_shop_connections')
            ->where('id', $connectionId)
            ->where('merchant_id', $merchantId)
            ->where('status', 'active')
            ->where('platform', 'douyin')
            ->find();
        $dossier = Db::name('commerce_product_dossiers')
            ->where('id', $dossierId)
            ->where('merchant_id', $merchantId)
            ->where('status', 'confirmed')
            ->find();
        if (!$connection || !$dossier) {
            throw new DomainException('只有当前商户的有效店铺连接和已确认商品资料包可以建立上架草稿。');
        }
        $dossierPayload = $this->decodeDossier($dossier);
        $evidenceErrors = $this->evidence->dossierPublicationErrors($dossierPayload, []);
        if ($evidenceErrors !== []) {
            throw new DomainException('商品资料包未通过上架证据门禁：' . implode(', ', $evidenceErrors));
        }

        $payloadHash = CanonicalPayload::hash($platformPayload);
        $idempotencyKey = $this->idempotency->publishKey(
            $merchantId,
            $connectionId,
            (int) $connection['connection_epoch'],
            (int) $dossier['version'],
            $publishMode,
            $clientRequestId
        );
        $stored = [
            'merchant_id' => $merchantId,
            'connection_id' => $connectionId,
            'connection_epoch' => (int) $connection['connection_epoch'],
            'dossier_id' => $dossierId,
            'dossier_version' => (int) $dossier['version'],
            'publish_mode' => $publishMode,
            'automation_level' => 'L2',
            'status' => 'draft',
            'normalized_payload_hash' => $payloadHash,
            'client_request_id' => $clientRequestId,
            'idempotency_key' => $idempotencyKey,
            'preflight_json' => '{}',
            'confirmation_json' => '{}',
            'platform_payload_json' => CanonicalPayload::json($platformPayload),
            'platform_request_id' => null,
            'external_listing_id' => null,
            'attempts' => 0,
        ];
        $existing = Db::name('commerce_listing_publications')
            ->where('merchant_id', $merchantId)
            ->where('connection_id', $connectionId)
            ->where('client_request_id', $clientRequestId)
            ->find();
        if ($existing) {
            foreach (array_diff_key($stored, [
                'status' => true,
                'preflight_json' => true,
                'confirmation_json' => true,
                'platform_request_id' => true,
                'external_listing_id' => true,
                'attempts' => true,
            ]) as $field => $value) {
                if ((string) ($existing[$field] ?? '') !== (string) ($value ?? '')) {
                    throw new DomainException('相同上架请求标识对应了不同草稿，已拒绝覆盖。');
                }
            }

            return $this->publication($merchantId, (int) $existing['id']);
        }

        $now = Web::now();
        $id = (int) Db::name('commerce_listing_publications')->insertGetId($stored + [
            'available_at' => $now,
            'heartbeat_at' => null,
            'last_error_code' => null,
            'last_error_message' => null,
            'submitted_at' => null,
            'reconciled_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->appendEvent($merchantId, $id, 'draft_created', null, 'draft', null, [
            'dossier_version' => (int) $dossier['version'],
            'payload_hash' => $payloadHash,
        ], $now);

        return $this->publication($merchantId, $id);
    }

    public function publicationForPreflight(int $merchantId, int $publicationId): array
    {
        $row = $this->owned($merchantId, $publicationId);
        if (!in_array((string) $row['status'], ['draft', 'preflight_failed'], true)) {
            throw new DomainException('当前上架草稿不在可预检状态。');
        }
        $this->assertPreflightDependencies($merchantId, $row);

        return $this->publication($merchantId, $publicationId);
    }

    public function recordPreflight(int $merchantId, int $publicationId, bool $passed, array $result): array
    {
        return Db::transaction(function () use ($merchantId, $publicationId, $passed, $result): array {
            $row = $this->owned($merchantId, $publicationId, true);
            $from = (string) $row['status'];
            if (!in_array($from, ['draft', 'preflight_failed'], true)) {
                throw new DomainException('当前上架草稿不在可预检状态。');
            }
            $to = $passed ? 'ready_to_confirm' : 'preflight_failed';
            if ($from === 'preflight_failed' && $passed) {
                $this->states->assertTransition('publication', $from, 'draft');
                $this->states->assertTransition('publication', 'draft', $to);
            } else {
                $this->states->assertTransition('publication', $from, $to);
            }
            $this->assertPreflightDependencies($merchantId, $row);
            $now = Web::now();
            $safeResult = $this->sanitizer->sanitize($result);
            [$errorCode, $errorMessage] = $passed
                ? [null, null]
                : $this->preflightFailure($safeResult);
            Db::name('commerce_listing_publications')->where('id', $publicationId)->update([
                'status' => $to,
                'preflight_json' => CanonicalPayload::json($safeResult),
                'last_error_code' => $errorCode,
                'last_error_message' => $errorMessage,
                'updated_at' => $now,
            ]);
            $this->appendEvent($merchantId, $publicationId, 'preflight_recorded', $from, $to, null, $safeResult, $now);

            return $this->publication($merchantId, $publicationId);
        });
    }

    public function confirmAndQueue(
        int $merchantId,
        int $publicationId,
        int $merchantUserId,
        string $confirmedAt,
        bool $explicitAction,
        ?string $availableAt = null,
    ): array {
        return Db::transaction(function () use (
            $merchantId,
            $publicationId,
            $merchantUserId,
            $confirmedAt,
            $explicitAction,
            $availableAt,
        ): array {
            $row = $this->owned($merchantId, $publicationId, true);
            $dossier = Db::name('commerce_product_dossiers')
                ->where('id', (int) $row['dossier_id'])
                ->where('merchant_id', $merchantId)
                ->find();
            $userExists = Db::name('merchant_users')
                ->where('id', $merchantUserId)
                ->where('merchant_id', $merchantId)
                ->where('status', 'active')
                ->count() === 1;
            $connectionActive = Db::name('commerce_shop_connections')
                ->where('id', (int) $row['connection_id'])
                ->where('merchant_id', $merchantId)
                ->where('status', 'active')
                ->where('platform', 'douyin')
                ->where('connection_epoch', (int) $row['connection_epoch'])
                ->count() === 1;
            if (!$dossier || !$userExists || !$connectionActive) {
                throw new DomainException('上架确认所需的用户、资料包或店铺连接已经失效。');
            }
            $confirmation = [
                'merchant_id' => $merchantId,
                'merchant_user_id' => $merchantUserId,
                'dossier_version' => (int) $row['dossier_version'],
                'normalized_payload_hash' => (string) $row['normalized_payload_hash'],
                'confirmed_at' => trim($confirmedAt),
                'explicit_action' => $explicitAction,
            ];
            $gateErrors = $this->gate->errors($row + [
                'dossier_status' => (string) $dossier['status'],
            ], $confirmation);
            if ($gateErrors !== []) {
                throw new DomainException('上架确认门禁未通过：' . implode(', ', $gateErrors));
            }
            $this->states->assertTransition('publication', (string) $row['status'], 'submitting');
            $now = Web::now();
            Db::name('commerce_listing_publications')->where('id', $publicationId)->update([
                'status' => 'submitting',
                'confirmation_json' => CanonicalPayload::json($confirmation),
                'available_at' => $availableAt ?? $now,
                'heartbeat_at' => null,
                'last_error_code' => null,
                'last_error_message' => null,
                'updated_at' => $now,
            ]);
            $this->appendEvent($merchantId, $publicationId, 'merchant_confirmed', (string) $row['status'], 'submitting', null, [
                'merchant_user_id' => $merchantUserId,
                'dossier_version' => (int) $row['dossier_version'],
                'payload_hash' => (string) $row['normalized_payload_hash'],
            ], $now);

            return $this->publication($merchantId, $publicationId);
        });
    }

    public function claimNext(string $now): ?array
    {
        return Db::transaction(function () use ($now): ?array {
            $row = Db::name('commerce_listing_publications')->alias('p')
                ->join('commerce_shop_connections c', 'c.id = p.connection_id')
                ->where('p.status', 'submitting')
                ->whereNull('p.heartbeat_at')
                ->where('p.available_at', '<=', $now)
                ->where('c.status', 'active')
                ->where('c.platform', 'douyin')
                ->whereColumn('c.connection_epoch', 'p.connection_epoch')
                ->order('p.id', 'asc')
                ->field('p.*')
                ->lock(true)
                ->find();
            if (!$row) {
                return null;
            }
            $affected = Db::name('commerce_listing_publications')
                ->where('id', (int) $row['id'])
                ->where('status', 'submitting')
                ->whereNull('heartbeat_at')
                ->update([
                    'attempts' => (int) $row['attempts'] + 1,
                    'heartbeat_at' => $now,
                    'updated_at' => $now,
                ]);
            if ($affected !== 1) {
                return null;
            }

            return $this->publication((int) $row['merchant_id'], (int) $row['id']);
        });
    }

    public function claimNextReconciliation(string $now): ?array
    {
        return Db::transaction(function () use ($now): ?array {
            $row = Db::name('commerce_listing_publications')->alias('p')
                ->join('commerce_shop_connections c', 'c.id = p.connection_id')
                ->whereIn('p.status', ['result_unknown', 'submitted', 'reviewing'])
                ->whereNull('p.heartbeat_at')
                ->where('p.available_at', '<=', $now)
                ->where('c.status', 'active')
                ->where('c.platform', 'douyin')
                ->order('p.available_at', 'asc')
                ->order('p.id', 'asc')
                ->field('p.*')
                ->lock(true)
                ->find();
            if (!$row) {
                return null;
            }
            $affected = Db::name('commerce_listing_publications')
                ->where('id', (int) $row['id'])
                ->whereIn('status', ['result_unknown', 'submitted', 'reviewing'])
                ->whereNull('heartbeat_at')
                ->update([
                    'heartbeat_at' => $now,
                    'updated_at' => $now,
                ]);
            if ($affected !== 1) {
                return null;
            }

            return $this->publication((int) $row['merchant_id'], (int) $row['id']);
        });
    }

    public function markSubmitted(
        int $merchantId,
        int $publicationId,
        string $platformRequestId,
        ?string $externalListingId,
        string $now,
    ): array {
        return $this->transitionFromSubmitting(
            $merchantId,
            $publicationId,
            'submitted',
            'platform_submitted',
            $platformRequestId,
            $externalListingId,
            null,
            null,
            $now
        );
    }

    public function markResultUnknown(
        int $merchantId,
        int $publicationId,
        ?string $platformRequestId,
        string $safeMessage,
        string $now,
    ): array {
        return $this->transitionFromSubmitting(
            $merchantId,
            $publicationId,
            'result_unknown',
            'platform_result_unknown',
            $platformRequestId,
            null,
            'result_unknown',
            $safeMessage,
            $now
        );
    }

    public function markSubmissionRejected(
        int $merchantId,
        int $publicationId,
        string $errorCode,
        string $safeMessage,
        ?string $platformRequestId,
        string $now,
    ): array {
        $errorCode = trim($errorCode);
        if ($errorCode === ''
            || strlen($errorCode) > 60
            || preg_match('/\A[a-z0-9][a-z0-9_.:-]*\z/', $errorCode) !== 1) {
            throw new InvalidArgumentException('平台拒绝错误码无效。');
        }

        return $this->transitionFromSubmitting(
            $merchantId,
            $publicationId,
            'preflight_failed',
            'platform_submission_rejected',
            $platformRequestId,
            null,
            $errorCode,
            $safeMessage,
            $now
        );
    }

    public function reconcile(
        int $merchantId,
        int $publicationId,
        string $toStatus,
        ?string $platformRequestId,
        ?string $externalListingId,
        array $details,
        string $now,
        ?string $nextCheckAt = null,
    ): array {
        if (!in_array($toStatus, ['submitted', 'reviewing', 'listed', 'rejected', 'offline'], true)) {
            throw new InvalidArgumentException('平台回读状态无效。');
        }

        return Db::transaction(function () use (
            $merchantId,
            $publicationId,
            $toStatus,
            $platformRequestId,
            $externalListingId,
            $details,
            $now,
            $nextCheckAt,
        ): array {
            $row = $this->owned($merchantId, $publicationId, true);
            $from = (string) $row['status'];
            $this->states->assertTransition('publication', $from, $toStatus);
            $safeDetails = $this->sanitizer->sanitize($details);
            Db::name('commerce_listing_publications')->where('id', $publicationId)->update([
                'status' => $toStatus,
                'platform_request_id' => $platformRequestId ?: ($row['platform_request_id'] ?? null),
                'external_listing_id' => $externalListingId ?: ($row['external_listing_id'] ?? null),
                'available_at' => $nextCheckAt ?? $now,
                'heartbeat_at' => null,
                'last_error_code' => $toStatus === 'rejected' ? 'platform_rejected' : null,
                'last_error_message' => $toStatus === 'rejected' ? '平台审核未通过，请查看安全回读详情。' : null,
                'submitted_at' => in_array($toStatus, ['submitted', 'reviewing', 'listed'], true)
                    ? ($row['submitted_at'] ?: $now)
                    : $row['submitted_at'],
                'reconciled_at' => $now,
                'updated_at' => $now,
            ]);
            $this->appendEvent($merchantId, $publicationId, 'platform_reconciled', $from, $toStatus, $platformRequestId, $safeDetails, $now);

            return $this->publication($merchantId, $publicationId);
        });
    }

    public function deferReconciliation(
        int $merchantId,
        int $publicationId,
        string $availableAt,
        array $details,
        string $now,
    ): array {
        return Db::transaction(function () use (
            $merchantId,
            $publicationId,
            $availableAt,
            $details,
            $now,
        ): array {
            $row = $this->owned($merchantId, $publicationId, true);
            $status = (string) $row['status'];
            if (!in_array($status, ['result_unknown', 'submitted', 'reviewing'], true)
                || empty($row['heartbeat_at'])) {
                throw new DomainException('只有已领取的平台回读任务可以延迟下一次查询。');
            }
            $safeDetails = $this->sanitizer->sanitize($details);
            Db::name('commerce_listing_publications')->where('id', $publicationId)->update([
                'available_at' => $availableAt,
                'heartbeat_at' => null,
                'reconciled_at' => $now,
                'updated_at' => $now,
            ]);
            $this->appendEvent(
                $merchantId,
                $publicationId,
                'platform_reconciliation_deferred',
                $status,
                $status,
                $row['platform_request_id'] !== null ? (string) $row['platform_request_id'] : null,
                $safeDetails + ['next_check_at' => $availableAt],
                $now
            );

            return $this->publication($merchantId, $publicationId);
        });
    }

    public function recoverStaleReconciliations(string $staleBefore, string $availableAt): int
    {
        $rows = Db::name('commerce_listing_publications')
            ->whereIn('status', ['result_unknown', 'submitted', 'reviewing'])
            ->whereNotNull('heartbeat_at')
            ->where('heartbeat_at', '<', $staleBefore)
            ->order('id', 'asc')
            ->select()
            ->toArray();
        $recovered = 0;
        foreach ($rows as $row) {
            $affected = Db::name('commerce_listing_publications')
                ->where('id', (int) $row['id'])
                ->whereIn('status', ['result_unknown', 'submitted', 'reviewing'])
                ->whereNotNull('heartbeat_at')
                ->where('heartbeat_at', '<', $staleBefore)
                ->update([
                    'available_at' => $availableAt,
                    'heartbeat_at' => null,
                    'updated_at' => $availableAt,
                ]);
            if ($affected !== 1) {
                continue;
            }
            $this->appendEvent(
                (int) $row['merchant_id'],
                (int) $row['id'],
                'platform_reconciliation_recovered',
                (string) $row['status'],
                (string) $row['status'],
                $row['platform_request_id'] !== null ? (string) $row['platform_request_id'] : null,
                ['next_check_at' => $availableAt],
                $availableAt
            );
            $recovered++;
        }

        return $recovered;
    }

    public function recoverStale(string $staleBefore, string $now): int
    {
        $rows = Db::name('commerce_listing_publications')
            ->where('status', 'submitting')
            ->whereNotNull('heartbeat_at')
            ->where('heartbeat_at', '<', $staleBefore)
            ->order('id', 'asc')
            ->select()
            ->toArray();
        $recovered = 0;
        foreach ($rows as $row) {
            try {
                $this->markResultUnknown(
                    (int) $row['merchant_id'],
                    (int) $row['id'],
                    $row['platform_request_id'] !== null ? (string) $row['platform_request_id'] : null,
                    '发布 Worker 中断，提交结果未知，必须先向平台回读，不得自动重试。',
                    $now
                );
                $recovered++;
            } catch (DomainException) {
                // Another worker reconciled the row after the stale scan.
            }
        }

        return $recovered;
    }

    public function invalidateObsoleteEpochs(string $now): int
    {
        $rows = Db::name('commerce_listing_publications')
            ->where('status', 'submitting')
            ->order('id', 'asc')
            ->select()
            ->toArray();
        $invalidated = 0;
        foreach ($rows as $row) {
            $connection = Db::name('commerce_shop_connections')->where('id', (int) $row['connection_id'])->find();
            if ($connection
                && (string) $connection['status'] === 'active'
                && (int) $connection['connection_epoch'] === (int) $row['connection_epoch']) {
                continue;
            }
            $hasStarted = (int) $row['attempts'] > 0 || $row['heartbeat_at'] !== null;
            if ($hasStarted) {
                try {
                    $this->markResultUnknown(
                        (int) $row['merchant_id'],
                        (int) $row['id'],
                        $row['platform_request_id'] !== null ? (string) $row['platform_request_id'] : null,
                        '店铺授权变化时发布任务已经开始，结果必须先向平台回读。',
                        $now
                    );
                    $invalidated++;
                } catch (DomainException) {
                    // Another worker reconciled the row after the scan.
                }
                continue;
            }
            $affected = Db::name('commerce_listing_publications')
                ->where('id', (int) $row['id'])
                ->where('status', 'submitting')
                ->where('attempts', 0)
                ->whereNull('heartbeat_at')
                ->update([
                    'status' => 'preflight_failed',
                    'last_error_code' => 'authorization_changed',
                    'last_error_message' => '店铺授权已撤销、过期或换绑，请重新预检并确认。',
                    'updated_at' => $now,
                ]);
            if ($affected === 1) {
                $this->appendEvent(
                    (int) $row['merchant_id'],
                    (int) $row['id'],
                    'authorization_invalidated',
                    'submitting',
                    'preflight_failed',
                    null,
                    ['error_code' => 'authorization_changed'],
                    $now
                );
                $invalidated++;
            }
        }

        return $invalidated;
    }

    public function publication(int $merchantId, int $publicationId): array
    {
        $row = $this->owned($merchantId, $publicationId);
        foreach (['preflight', 'confirmation', 'platform_payload'] as $field) {
            $decoded = json_decode((string) $row[$field . '_json'], true);
            $row[$field] = is_array($decoded) ? $decoded : [];
            unset($row[$field . '_json']);
        }

        return $row;
    }

    /** @return list<array> */
    public function publications(int $merchantId, ?string $status = null, int $limit = 100): array
    {
        $query = Db::name('commerce_listing_publications')->where('merchant_id', $merchantId);
        $status = trim((string) $status);
        if ($status !== '') {
            $query->where('status', $status);
        }
        $rows = $query->order('id', 'desc')->limit(max(1, min(200, $limit)))->select()->toArray();
        foreach ($rows as &$row) {
            foreach (['preflight', 'confirmation', 'platform_payload'] as $field) {
                $decoded = json_decode((string) $row[$field . '_json'], true);
                $row[$field] = is_array($decoded) ? $decoded : [];
                unset($row[$field . '_json']);
            }
        }
        unset($row);

        return $rows;
    }

    /** @return list<array> */
    public function events(int $merchantId, int $publicationId): array
    {
        $this->owned($merchantId, $publicationId);
        $rows = Db::name('commerce_publication_events')
            ->where('publication_id', $publicationId)
            ->where('merchant_id', $merchantId)
            ->order('id', 'asc')
            ->select()
            ->toArray();
        foreach ($rows as &$row) {
            $details = json_decode((string) $row['details_json'], true);
            $row['details'] = is_array($details) ? $details : [];
            unset($row['details_json']);
        }
        unset($row);

        return $rows;
    }

    private function transitionFromSubmitting(
        int $merchantId,
        int $publicationId,
        string $toStatus,
        string $eventType,
        ?string $platformRequestId,
        ?string $externalListingId,
        ?string $errorCode,
        ?string $safeMessage,
        string $now,
    ): array {
        return Db::transaction(function () use (
            $merchantId,
            $publicationId,
            $toStatus,
            $eventType,
            $platformRequestId,
            $externalListingId,
            $errorCode,
            $safeMessage,
            $now,
        ): array {
            $row = $this->owned($merchantId, $publicationId, true);
            $from = (string) $row['status'];
            $this->states->assertTransition('publication', $from, $toStatus);
            if ($from !== 'submitting') {
                throw new DomainException('只有已被 Worker 领取的发布任务可以归约提交结果。');
            }
            Db::name('commerce_listing_publications')->where('id', $publicationId)->update([
                'status' => $toStatus,
                'platform_request_id' => $platformRequestId,
                'external_listing_id' => $externalListingId,
                'heartbeat_at' => null,
                'last_error_code' => $errorCode,
                'last_error_message' => $safeMessage === null
                    ? null
                    : (string) ($this->sanitizer->sanitize(['message' => $safeMessage])['message'] ?? ''),
                'submitted_at' => $toStatus === 'submitted' ? $now : null,
                'reconciled_at' => $toStatus === 'result_unknown' ? $now : null,
                'updated_at' => $now,
            ]);
            $this->appendEvent($merchantId, $publicationId, $eventType, $from, $toStatus, $platformRequestId, [
                'external_listing_id' => $externalListingId,
                'error_code' => $errorCode,
                'message' => $safeMessage,
            ], $now);

            return $this->publication($merchantId, $publicationId);
        });
    }

    private function owned(int $merchantId, int $publicationId, bool $lock = false): array
    {
        $query = Db::name('commerce_listing_publications')
            ->where('id', $publicationId)
            ->where('merchant_id', $merchantId);
        if ($lock) {
            $query->lock(true);
        }
        $row = $query->find();
        if (!$row) {
            throw new DomainException('上架任务不存在或不属于当前商户。');
        }

        return $row;
    }

    private function assertPreflightDependencies(int $merchantId, array $publication): void
    {
        $connectionActive = Db::name('commerce_shop_connections')
            ->where('id', (int) $publication['connection_id'])
            ->where('merchant_id', $merchantId)
            ->where('status', 'active')
            ->where('platform', 'douyin')
            ->where('connection_epoch', (int) $publication['connection_epoch'])
            ->count() === 1;
        $dossierConfirmed = Db::name('commerce_product_dossiers')
            ->where('id', (int) $publication['dossier_id'])
            ->where('merchant_id', $merchantId)
            ->where('status', 'confirmed')
            ->where('version', (int) $publication['dossier_version'])
            ->count() === 1;
        if (!$connectionActive || !$dossierConfirmed) {
            throw new DomainException('店铺授权或商品资料版本已变化，请用当前版本重新建立上架草稿。');
        }
    }

    /** @return array{0:string,1:string} */
    private function preflightFailure(array $safeResult): array
    {
        $errors = is_array($safeResult['errors'] ?? null) ? $safeResult['errors'] : [];
        $first = is_array($errors[0] ?? null) ? $errors[0] : [];
        $errorCode = trim((string) ($safeResult['error_code'] ?? ($first['code'] ?? 'preflight_failed')));
        if ($errorCode === ''
            || strlen($errorCode) > 60
            || preg_match('/\A[a-z0-9][a-z0-9_.:-]*\z/', $errorCode) !== 1) {
            $errorCode = 'preflight_failed';
        }
        $message = trim((string) ($safeResult['message'] ?? ($first['message'] ?? '')));
        if ($message === '') {
            $message = '平台预检未通过，请根据提示修正草稿。';
        }

        return [$errorCode, $message];
    }

    private function decodeDossier(array $row): array
    {
        foreach (['skus', 'facts', 'images', 'qualifications', 'fulfillment', 'provenance', 'pending_confirmation'] as $field) {
            $decoded = json_decode((string) $row[$field . '_json'], true);
            $row[$field] = is_array($decoded) ? $decoded : [];
        }
        $supply = Db::name('commerce_supply_items')
            ->where('id', (int) $row['supply_item_id'])
            ->where('merchant_id', (int) $row['merchant_id'])
            ->find();
        if (!$supply) {
            throw new DomainException('商品资料包关联的合法货源不存在。');
        }
        $row['supply_ref'] = (string) $supply['supply_ref'];
        $row['supply_version'] = (string) $supply['supply_version'];

        return $row;
    }

    private function appendEvent(
        int $merchantId,
        int $publicationId,
        string $eventType,
        ?string $fromStatus,
        string $toStatus,
        ?string $platformRequestId,
        array $details,
        string $createdAt,
    ): void {
        $details = $this->sanitizer->sanitize($details);
        $eventKey = CanonicalPayload::hash([
            'merchant_id' => $merchantId,
            'publication_id' => $publicationId,
            'event_type' => $eventType,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'platform_request_id' => $platformRequestId,
            'details' => $details,
        ]);
        if (Db::name('commerce_publication_events')->where('event_key', $eventKey)->count() === 1) {
            return;
        }
        Db::name('commerce_publication_events')->insert([
            'merchant_id' => $merchantId,
            'publication_id' => $publicationId,
            'event_key' => $eventKey,
            'event_type' => $eventType,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'platform_request_id' => $platformRequestId,
            'details_json' => CanonicalPayload::json($details),
            'created_at' => $createdAt,
        ]);
    }

    private function assertPayloadSafe(array $payload): void
    {
        foreach ($payload as $key => $value) {
            $key = strtolower((string) $key);
            foreach (['access_token', 'refresh_token', 'app_secret', 'client_secret', 'authorization', 'password', 'ciphertext'] as $sensitive) {
                if ($key === $sensitive || str_ends_with($key, '_' . $sensitive)) {
                    throw new InvalidArgumentException('上架业务载荷不得包含令牌、密钥或密码。');
                }
            }
            if (is_array($value)) {
                $this->assertPayloadSafe($value);
            } elseif (is_string($value)
                && (preg_match('/\bBearer\s+[A-Za-z0-9._~+\/-]+=*/i', $value) === 1
                    || preg_match('/[?&](?:access_token|refresh_token|app_secret)=/i', $value) === 1)) {
                throw new InvalidArgumentException('上架业务载荷包含疑似敏感认证信息。');
            }
        }
    }
}
