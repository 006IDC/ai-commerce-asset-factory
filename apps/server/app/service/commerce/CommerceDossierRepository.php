<?php

declare(strict_types=1);

namespace app\service\commerce;

use app\support\Web;
use DomainException;
use InvalidArgumentException;
use think\facade\Db;

final class CommerceDossierRepository
{
    public function __construct(
        private readonly CommerceEvidenceGuard $guard,
        private readonly CommerceListingCopyGuard $copyGuard,
        private readonly CommerceStateMachine $states,
    ) {
    }

    public function createVersion(
        int $merchantId,
        int $candidateId,
        int $supplyItemId,
        int $version,
        array $pendingConfirmation,
    ): array {
        if ($merchantId <= 0 || $candidateId <= 0 || $supplyItemId <= 0 || $version <= 0) {
            throw new InvalidArgumentException('商品资料包版本参数无效。');
        }
        $candidate = Db::name('commerce_selection_candidates')
            ->where('id', $candidateId)
            ->where('merchant_id', $merchantId)
            ->where('status', 'supply_matched')
            ->find();
        $supply = Db::name('commerce_supply_items')
            ->where('id', $supplyItemId)
            ->where('merchant_id', $merchantId)
            ->where('status', 'active')
            ->whereIn('qualification_status', ['verified', 'not_required'])
            ->find();
        if (!$candidate || !$supply) {
            throw new DomainException('只有已匹配且资质已核验或无需资质的当前商户货源可以建立商品资料。');
        }
        if ((int) ($candidate['matched_supply_item_id'] ?? 0) !== $supplyItemId) {
            throw new DomainException('商品资料包必须使用候选已经确认匹配的货源版本。');
        }
        if ((string) $candidate['category_ref'] !== (string) $supply['category_ref']) {
            throw new DomainException('商品资料包的候选类目与货源类目不一致。');
        }
        $pendingConfirmation = array_values(array_unique(array_filter(array_map(
            static fn (mixed $path): string => trim((string) $path),
            $pendingConfirmation
        ))));
        sort($pendingConfirmation, SORT_STRING);

        $stored = [
            'merchant_id' => $merchantId,
            'candidate_id' => $candidateId,
            'supply_item_id' => $supplyItemId,
            'version' => $version,
            'status' => 'draft',
            'title' => (string) $supply['title'],
            'category_ref' => (string) $supply['category_ref'],
            'skus_json' => (string) $supply['skus_json'],
            'facts_json' => (string) $supply['facts_json'],
            'images_json' => (string) $supply['images_json'],
            'qualification_status' => (string) $supply['qualification_status'],
            'qualifications_json' => (string) $supply['qualifications_json'],
            'fulfillment_json' => (string) $supply['fulfillment_json'],
            'provenance_json' => (string) $supply['provenance_json'],
            'pending_confirmation_json' => CanonicalPayload::json($pendingConfirmation),
            'confirmed_by_user_id' => null,
            'confirmed_at' => null,
        ];
        $existing = Db::name('commerce_product_dossiers')
            ->where('merchant_id', $merchantId)
            ->where('candidate_id', $candidateId)
            ->where('version', $version)
            ->find();
        if ($existing) {
            foreach (array_diff_key($stored, [
                'status' => true,
                'pending_confirmation_json' => true,
                'confirmed_by_user_id' => true,
                'confirmed_at' => true,
            ]) as $field => $value) {
                if ((string) ($existing[$field] ?? '') !== (string) ($value ?? '')) {
                    throw new DomainException('同一商品资料包版本已经存在且内容不同，请创建新版本。');
                }
            }

            return $this->dossier($merchantId, (int) $existing['id']);
        }

        $now = Web::now();
        $id = (int) Db::name('commerce_product_dossiers')->insertGetId($stored + [
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->dossier($merchantId, $id);
    }

    public function requestConfirmation(int $merchantId, int $dossierId): array
    {
        return Db::transaction(function () use ($merchantId, $dossierId): array {
            $row = $this->owned($merchantId, $dossierId, true);
            $this->states->assertTransition('dossier', (string) $row['status'], 'needs_confirmation');
            $dossier = $this->decode($row);
            $errors = array_values(array_filter(
                $this->guard->dossierPublicationErrors($dossier, $dossier['pending_confirmation']),
                static fn (string $error): bool => $error !== 'pending_confirmation'
            ));
            if ($errors !== []) {
                throw new DomainException('商品资料包尚不具备确认条件：' . implode(', ', $errors));
            }
            $this->assertCurrentCopy($dossier, 'draft');
            Db::name('commerce_product_dossiers')->where('id', $dossierId)->update([
                'status' => 'needs_confirmation',
                'updated_at' => Web::now(),
            ]);

            return $this->dossier($merchantId, $dossierId);
        });
    }

    public function confirm(int $merchantId, int $dossierId, int $merchantUserId, string $confirmedAt): array
    {
        $confirmedAt = trim($confirmedAt);
        if ($confirmedAt === '') {
            throw new InvalidArgumentException('商品资料包确认时间不能为空。');
        }

        return Db::transaction(function () use ($merchantId, $dossierId, $merchantUserId, $confirmedAt): array {
            $row = $this->owned($merchantId, $dossierId, true);
            $userExists = Db::name('merchant_users')
                ->where('id', $merchantUserId)
                ->where('merchant_id', $merchantId)
                ->where('status', 'active')
                ->count() === 1;
            if (!$userExists) {
                throw new DomainException('只有当前商户的有效用户可以确认商品资料。');
            }
            $this->states->assertTransition('dossier', (string) $row['status'], 'confirmed');
            $dossier = $this->decode($row);
            $requiredFactPaths = $dossier['pending_confirmation'];
            $dossier['pending_confirmation'] = [];
            $errors = $this->guard->dossierPublicationErrors($dossier, $requiredFactPaths);
            if ($errors !== []) {
                throw new DomainException('商品资料包未通过硬事实与合法货源门禁：' . implode(', ', $errors));
            }
            $this->assertCurrentCopy($dossier, 'draft');
            Db::name('commerce_product_dossiers')->where('id', $dossierId)->update([
                'status' => 'confirmed',
                'copy_status' => 'confirmed',
                'pending_confirmation_json' => '[]',
                'confirmed_by_user_id' => $merchantUserId,
                'confirmed_at' => $confirmedAt,
                'copy_confirmed_at' => $confirmedAt,
                'updated_at' => Web::now(),
            ]);

            return $this->dossier($merchantId, $dossierId);
        });
    }

    public function dossier(int $merchantId, int $dossierId): array
    {
        return $this->decode($this->owned($merchantId, $dossierId));
    }

    /** @return list<array> */
    public function dossiers(int $merchantId, int $limit = 100): array
    {
        $rows = Db::name('commerce_product_dossiers')
            ->where('merchant_id', $merchantId)
            ->order('id', 'desc')
            ->limit(max(1, min(200, $limit)))
            ->select()
            ->toArray();

        return array_map(fn (array $row): array => $this->decode($row), $rows);
    }

    public function storeCopyDraft(
        int $merchantId,
        int $dossierId,
        int $merchantUserId,
        array $copy,
        array $provenance,
        array $metadata,
    ): array {
        return Db::transaction(function () use (
            $merchantId,
            $dossierId,
            $merchantUserId,
            $copy,
            $provenance,
            $metadata,
        ): array {
            $row = $this->owned($merchantId, $dossierId, true);
            if ((string) ($row['status'] ?? '') !== 'draft') {
                throw new DomainException('只有尚未提交最终确认的商品资料可以保存上架文案。');
            }
            $userExists = Db::name('merchant_users')
                ->where('id', $merchantUserId)
                ->where('merchant_id', $merchantId)
                ->where('status', 'active')
                ->count() === 1;
            if (!$userExists) {
                throw new DomainException('只有当前商户的有效用户可以保存上架文案。');
            }
            $dossier = $this->decode($row);
            $validated = $this->copyGuard->validateStored($copy, $provenance, $dossier);
            $sourceHash = trim((string) ($metadata['source_hash'] ?? ''));
            if ($sourceHash === '' || !hash_equals($this->copyGuard->sourceHash($dossier), $sourceHash)) {
                throw new DomainException('商品事实版本已经变化，请基于最新资料重新保存文案。');
            }
            Db::name('commerce_product_dossiers')->where('id', $dossierId)->update([
                'copy_status' => 'draft',
                'copy_version' => ((int) ($row['copy_version'] ?? 0)) + 1,
                'copy_payload_json' => CanonicalPayload::json($validated['copy']),
                'copy_provenance_json' => CanonicalPayload::json($validated['provenance']),
                'copy_source_hash' => $sourceHash,
                'copy_model' => $this->nullableText($metadata['model'] ?? null, 190),
                'copy_prompt_code' => $this->nullableText($metadata['prompt_code'] ?? null, 120),
                'copy_prompt_hash' => $this->nullableHash($metadata['prompt_hash'] ?? null),
                'copy_request_id' => $this->nullableText($metadata['request_id'] ?? null, 190),
                'copy_error_message' => null,
                'copy_updated_by_user_id' => $merchantUserId,
                'copy_generated_at' => $this->nullableText($metadata['generated_at'] ?? null, 30),
                'copy_confirmed_at' => null,
                'updated_at' => Web::now(),
            ]);

            return $this->dossier($merchantId, $dossierId);
        });
    }

    public function storeCopyFailure(int $merchantId, int $dossierId, string $message): void
    {
        Db::transaction(function () use ($merchantId, $dossierId): void {
            $row = $this->owned($merchantId, $dossierId, true);
            if ((string) ($row['status'] ?? '') !== 'draft') {
                return;
            }
            $current = (string) ($row['copy_status'] ?? 'not_started');
            Db::name('commerce_product_dossiers')->where('id', $dossierId)->update([
                'copy_status' => $current === 'draft' ? 'draft' : 'error',
                'copy_error_message' => 'AI 文案生成未完成，请稍后重试或手动填写。',
                'updated_at' => Web::now(),
            ]);
        });
    }

    private function owned(int $merchantId, int $dossierId, bool $lock = false): array
    {
        $query = Db::name('commerce_product_dossiers')
            ->where('id', $dossierId)
            ->where('merchant_id', $merchantId);
        if ($lock) {
            $query->lock(true);
        }
        $row = $query->find();
        if (!$row) {
            throw new DomainException('商品资料包不存在或不属于当前商户。');
        }

        return $row;
    }

    private function decode(array $row): array
    {
        foreach (['skus', 'facts', 'images', 'qualifications', 'fulfillment', 'provenance', 'pending_confirmation'] as $field) {
            $decoded = json_decode((string) $row[$field . '_json'], true);
            $row[$field] = is_array($decoded) ? $decoded : [];
            unset($row[$field . '_json']);
        }
        foreach (['copy_payload' => 'copy_payload_json', 'copy_provenance' => 'copy_provenance_json'] as $field => $column) {
            $decoded = json_decode((string) ($row[$column] ?? ''), true);
            $row[$field] = is_array($decoded) ? $decoded : [];
            unset($row[$column]);
        }
        $row['copy_status'] = (string) ($row['copy_status'] ?? 'not_started');
        $row['copy_version'] = (int) ($row['copy_version'] ?? 0);
        $supply = Db::name('commerce_supply_items')
            ->where('id', (int) $row['supply_item_id'])
            ->where('merchant_id', (int) $row['merchant_id'])
            ->find();
        if (!$supply) {
            throw new DomainException('商品资料包关联的货源已经缺失。');
        }
        $row['supply_ref'] = (string) $supply['supply_ref'];
        $row['supply_version'] = (string) $supply['supply_version'];

        return $row;
    }

    private function assertCurrentCopy(array $dossier, string $expectedStatus): void
    {
        if ((string) ($dossier['copy_status'] ?? '') !== $expectedStatus) {
            throw new DomainException('请先保存并核对完整的上架文案草稿。');
        }
        $sourceHash = trim((string) ($dossier['copy_source_hash'] ?? ''));
        if ($sourceHash === '' || !hash_equals($this->copyGuard->sourceHash($dossier), $sourceHash)) {
            throw new DomainException('上架文案不是基于当前商品事实版本，请重新保存。');
        }
        $this->copyGuard->validateStored(
            (array) ($dossier['copy_payload'] ?? []),
            (array) ($dossier['copy_provenance'] ?? []),
            $dossier
        );
    }

    private function nullableText(mixed $value, int $limit): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : mb_strimwidth($value, 0, $limit, '');
    }

    private function nullableHash(mixed $value): ?string
    {
        $value = strtolower(trim((string) ($value ?? '')));

        return preg_match('/^[a-f0-9]{64}$/', $value) === 1 ? $value : null;
    }
}
