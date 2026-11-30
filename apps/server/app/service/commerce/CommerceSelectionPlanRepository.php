<?php

declare(strict_types=1);

namespace app\service\commerce;

use app\support\Web;
use DomainException;
use InvalidArgumentException;
use think\facade\Db;

final class CommerceSelectionPlanRepository
{
    public function __construct(private readonly CommerceSelectionScorer $scorer)
    {
    }

    public function createVersion(
        int $merchantId,
        int $merchantUserId,
        int $connectionId,
        string $planRef,
        int $version,
        string $name,
        array $categoryRefs,
        array $dataSources,
        array $scoringPolicy,
        int $dailyCandidateLimit,
    ): array {
        $planRef = trim($planRef);
        $name = trim($name);
        if ($merchantId <= 0 || $merchantUserId <= 0 || $connectionId <= 0 || $version <= 0
            || $planRef === '' || strlen($planRef) > 64 || $name === '') {
            throw new InvalidArgumentException('选品计划版本参数不完整。');
        }
        $categoryRefs = $this->normalizedList($categoryRefs);
        $dataSources = $this->normalizedList($dataSources);
        if ($categoryRefs === [] || $dataSources === []) {
            throw new InvalidArgumentException('选品计划必须明确类目和合法数据源。');
        }
        if ($dailyCandidateLimit < 1 || $dailyCandidateLimit > 100) {
            throw new InvalidArgumentException('选品计划每日候选上限必须位于 1 到 100。');
        }
        $this->scorer->validatePolicy($scoringPolicy);
        $userExists = Db::name('merchant_users')
            ->where('id', $merchantUserId)
            ->where('merchant_id', $merchantId)
            ->where('status', 'active')
            ->count() === 1;
        $connection = Db::name('commerce_shop_connections')
            ->where('id', $connectionId)
            ->where('merchant_id', $merchantId)
            ->where('status', 'active')
            ->find();
        if (!$userExists || !$connection) {
            throw new DomainException('选品计划必须由当前商户用户绑定到有效店铺连接。');
        }

        $stored = [
            'merchant_id' => $merchantId,
            'connection_id' => $connectionId,
            'connection_epoch' => (int) $connection['connection_epoch'],
            'plan_ref' => $planRef,
            'version' => $version,
            'name' => mb_strimwidth($name, 0, 160, ''),
            'status' => 'draft',
            'category_refs_json' => CanonicalPayload::json($categoryRefs),
            'data_sources_json' => CanonicalPayload::json($dataSources),
            'scoring_policy_json' => CanonicalPayload::json($scoringPolicy),
            'daily_candidate_limit' => $dailyCandidateLimit,
            'created_by_user_id' => $merchantUserId,
        ];
        $existing = Db::name('commerce_selection_plans')
            ->where('merchant_id', $merchantId)
            ->where('plan_ref', $planRef)
            ->where('version', $version)
            ->find();
        if ($existing) {
            foreach (array_diff_key($stored, ['status' => true]) as $field => $value) {
                if ((string) ($existing[$field] ?? '') !== (string) $value) {
                    throw new DomainException('同一选品计划版本已经存在且内容不同，请创建新版本。');
                }
            }

            return $this->plan($merchantId, (int) $existing['id']);
        }

        $now = Web::now();
        $id = (int) Db::name('commerce_selection_plans')->insertGetId($stored + [
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->plan($merchantId, $id);
    }

    public function activate(int $merchantId, int $planId): array
    {
        return Db::transaction(function () use ($merchantId, $planId): array {
            $row = $this->owned($merchantId, $planId, true);
            $connectionActive = Db::name('commerce_shop_connections')
                ->where('id', (int) $row['connection_id'])
                ->where('merchant_id', $merchantId)
                ->where('status', 'active')
                ->where('connection_epoch', (int) $row['connection_epoch'])
                ->count() === 1;
            if (!$connectionActive) {
                throw new DomainException('店铺授权已经变化，请创建新的选品计划版本。');
            }
            Db::name('commerce_selection_plans')
                ->where('merchant_id', $merchantId)
                ->where('plan_ref', (string) $row['plan_ref'])
                ->where('status', 'active')
                ->where('id', '<>', $planId)
                ->update(['status' => 'paused', 'updated_at' => Web::now()]);
            Db::name('commerce_selection_plans')->where('id', $planId)->update([
                'status' => 'active',
                'updated_at' => Web::now(),
            ]);

            return $this->plan($merchantId, $planId);
        });
    }

    public function pause(int $merchantId, int $planId): array
    {
        $this->owned($merchantId, $planId);
        Db::name('commerce_selection_plans')->where('id', $planId)->update([
            'status' => 'paused',
            'updated_at' => Web::now(),
        ]);

        return $this->plan($merchantId, $planId);
    }

    public function plan(int $merchantId, int $planId): array
    {
        $row = $this->owned($merchantId, $planId);
        foreach (['category_refs', 'data_sources', 'scoring_policy'] as $field) {
            $decoded = json_decode((string) $row[$field . '_json'], true);
            $row[$field] = is_array($decoded) ? $decoded : [];
            unset($row[$field . '_json']);
        }

        return $row;
    }

    /** @return list<array> */
    public function plans(int $merchantId, int $limit = 100): array
    {
        $rows = Db::name('commerce_selection_plans')
            ->where('merchant_id', $merchantId)
            ->order('updated_at', 'desc')
            ->order('id', 'desc')
            ->limit(max(1, min(200, $limit)))
            ->select()
            ->toArray();

        return array_map(function (array $row): array {
            foreach (['category_refs', 'data_sources', 'scoring_policy'] as $field) {
                $decoded = json_decode((string) $row[$field . '_json'], true);
                $row[$field] = is_array($decoded) ? $decoded : [];
                unset($row[$field . '_json']);
            }

            return $row;
        }, $rows);
    }

    private function owned(int $merchantId, int $planId, bool $lock = false): array
    {
        $query = Db::name('commerce_selection_plans')->where('id', $planId)->where('merchant_id', $merchantId);
        if ($lock) {
            $query->lock(true);
        }
        $row = $query->find();
        if (!$row) {
            throw new DomainException('选品计划不存在或不属于当前商户。');
        }

        return $row;
    }

    /** @return list<string> */
    private function normalizedList(array $values): array
    {
        $values = array_values(array_unique(array_filter(array_map(
            static fn (mixed $value): string => trim((string) $value),
            $values
        ))));
        sort($values, SORT_STRING);

        return $values;
    }
}
