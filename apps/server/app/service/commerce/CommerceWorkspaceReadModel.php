<?php

declare(strict_types=1);

namespace app\service\commerce;

use DomainException;
use think\facade\Db;

final class CommerceWorkspaceReadModel
{
    public function __construct(
        private readonly CommerceConnectionRepository $connections,
        private readonly CommercePlatformConfiguration $configuration,
    ) {
    }

    /** @return array<string,mixed> */
    public function dashboard(int $merchantId): array
    {
        $this->assertMerchant($merchantId);
        $connections = $this->connections->connections($merchantId, 20);
        $activeConnection = Db::name('commerce_shop_connections')
            ->where('merchant_id', $merchantId)
            ->where('platform', 'douyin')
            ->where('status', 'active')
            ->order('id', 'desc')
            ->field('id,shop_name')
            ->find();

        return [
            'configuration' => $this->configuration->status(),
            'connections' => $connections,
            'active_connection' => $activeConnection ?: null,
            'counts' => [
                'active_connections' => (int) Db::name('commerce_shop_connections')->where('merchant_id', $merchantId)->where('platform', 'douyin')->where('status', 'active')->count(),
                'registered_sources' => (int) Db::name('commerce_shop_connections')->where('merchant_id', $merchantId)->where('platform', 'merchant_file')->where('status', 'active')->count(),
                'active_plans' => $this->count('commerce_selection_plans', $merchantId, ['status' => 'active']),
                'candidates_to_review' => $this->countIn(
                    'commerce_selection_candidates',
                    $merchantId,
                    'status',
                    ['needs_supply', 'supply_matched']
                ),
                'dossiers_to_confirm' => $this->countIn(
                    'commerce_product_dossiers',
                    $merchantId,
                    'status',
                    ['draft', 'needs_confirmation']
                ),
                'publications_to_handle' => $this->countIn(
                    'commerce_listing_publications',
                    $merchantId,
                    'status',
                    ['preflight_failed', 'ready_to_confirm', 'result_unknown', 'rejected']
                ),
            ],
            'last_sync' => Db::name('commerce_sync_runs')
                ->where('merchant_id', $merchantId)
                ->order('id', 'desc')
                ->field('id,dataset,status,record_count,finished_at,updated_at,error_code,error_message')
                ->find(),
            'last_selection_run' => Db::name('commerce_selection_runs')
                ->where('merchant_id', $merchantId)
                ->order('id', 'desc')
                ->field('id,plan_id,status,candidate_count,finished_at,updated_at,error_code,error_message')
                ->find(),
            'recent_publications' => Db::name('commerce_listing_publications')
                ->where('merchant_id', $merchantId)
                ->order('id', 'desc')
                ->field('id,dossier_id,status,publish_mode,external_listing_id,last_error_message,updated_at')
                ->limit(5)
                ->select()
                ->toArray(),
        ];
    }

    /** @return array<string,int> */
    public function adminCounts(): array
    {
        return [
            'connections' => (int) Db::name('commerce_shop_connections')->count(),
            'active_connections' => (int) Db::name('commerce_shop_connections')->where('status', 'active')->where('platform', 'douyin')->count(),
            'registered_sources' => (int) Db::name('commerce_shop_connections')->where('status', 'active')->where('platform', 'merchant_file')->count(),
            'queued_syncs' => (int) Db::name('commerce_sync_runs')->whereIn('status', ['queued', 'running'])->count(),
            'queued_selections' => (int) Db::name('commerce_selection_runs')->whereIn('status', ['queued', 'running'])->count(),
            'pending_publications' => (int) Db::name('commerce_listing_publications')
                ->whereIn('status', ['submitting', 'result_unknown', 'reviewing'])
                ->count(),
        ];
    }

    /** @return array<string,mixed> */
    public function adminDashboard(): array
    {
        $configuration = $this->configuration->status();

        return [
            'configuration' => $configuration,
            'counts' => $this->adminCounts() + [
                'connections_requiring_attention' => (int) Db::name('commerce_shop_connections')
                    ->whereIn('status', [
                        'auth_pending',
                        'refresh_required',
                        'expired',
                        'permission_changed',
                        'error',
                    ])
                    ->count(),
                'publications_requiring_attention' => (int) Db::name('commerce_listing_publications')
                    ->whereIn('status', ['preflight_failed', 'result_unknown', 'rejected'])
                    ->count(),
            ],
            'configuration_items' => [
                ['label' => '工具型应用类型', 'ready' => (string) $configuration['application_type'] === 'tool', 'scope' => '应用登记类型'],
                ['label' => '工具型应用资格核验', 'ready' => (bool) $configuration['tool_application_verified'], 'scope' => '独立核验，不由应用类型自动推定'],
                ['label' => '应用标识', 'ready' => (bool) $configuration['app_key_configured'], 'scope' => '平台请求签名'],
                ['label' => '应用密钥', 'ready' => (bool) $configuration['app_secret_configured'], 'scope' => '服务端签名，值始终隐藏'],
                ['label' => 'HTTPS 授权回调', 'ready' => (bool) $configuration['redirect_uri_configured'], 'scope' => '店铺授权回执'],
                ['label' => '官方授权入口', 'ready' => (bool) $configuration['authorization_entry_configured'], 'scope' => '仅接受官方 HTTPS 地址'],
                ['label' => '店铺只读连接器', 'ready' => (bool) $configuration['shop_data_adapter_ready'], 'scope' => '取得真实权限后内置 Studio'],
                ['label' => '商品发布连接器', 'ready' => (bool) $configuration['listing_adapter_ready'], 'scope' => '完成测试店预检后内置 Studio'],
                ['label' => '平台动态预检', 'ready' => (bool) $configuration['preflight_ready'], 'scope' => '读取核对当前草稿，不执行上架'],
                ['label' => 'AI 上架文案模型', 'ready' => (bool) $configuration['listing_copy_model_configured'], 'scope' => '通过现有 Sub2API 起草，可手动填写替代'],
                ['label' => '平台写入开关', 'ready' => (bool) $configuration['platform_writes_enabled'], 'scope' => 'L2 逐商品确认后提交'],
            ],
            'connections' => Db::name('commerce_shop_connections')->alias('c')
                ->leftJoin('merchants m', 'm.id = c.merchant_id')
                ->field('c.id,c.merchant_id,m.name AS merchant_name,c.platform,c.external_shop_id,c.shop_name,c.status,c.expires_at,c.last_synced_at,c.last_error_code,c.updated_at')
                ->order('c.id', 'desc')
                ->limit(20)
                ->select()
                ->toArray(),
            'sync_runs' => Db::name('commerce_sync_runs')->alias('r')
                ->leftJoin('merchants m', 'm.id = r.merchant_id')
                ->field('r.id,r.merchant_id,m.name AS merchant_name,r.dataset,r.status,r.attempts,r.record_count,r.error_code,r.error_message,r.updated_at')
                ->order('r.id', 'desc')
                ->limit(20)
                ->select()
                ->toArray(),
            'selection_runs' => Db::name('commerce_selection_runs')->alias('r')
                ->leftJoin('merchants m', 'm.id = r.merchant_id')
                ->field('r.id,r.merchant_id,m.name AS merchant_name,r.plan_id,r.plan_version,r.status,r.attempts,r.candidate_count,r.error_code,r.error_message,r.updated_at')
                ->order('r.id', 'desc')
                ->limit(20)
                ->select()
                ->toArray(),
            'publications' => Db::name('commerce_listing_publications')->alias('p')
                ->leftJoin('merchants m', 'm.id = p.merchant_id')
                ->field('p.id,p.merchant_id,m.name AS merchant_name,p.dossier_id,p.dossier_version,p.publish_mode,p.automation_level,p.status,p.attempts,p.external_listing_id,p.last_error_code,p.last_error_message,p.updated_at')
                ->order('p.id', 'desc')
                ->limit(20)
                ->select()
                ->toArray(),
        ];
    }

    private function assertMerchant(int $merchantId): void
    {
        if ($merchantId <= 0
            || Db::name('merchants')->where('id', $merchantId)->where('status', 'active')->count() !== 1) {
            throw new DomainException('当前商户不可用。');
        }
    }

    private function count(string $table, int $merchantId, array $conditions): int
    {
        $query = Db::name($table)->where('merchant_id', $merchantId);
        foreach ($conditions as $field => $value) {
            $query->where((string) $field, $value);
        }

        return (int) $query->count();
    }

    private function countIn(string $table, int $merchantId, string $field, array $values): int
    {
        return (int) Db::name($table)
            ->where('merchant_id', $merchantId)
            ->whereIn($field, $values)
            ->count();
    }
}
