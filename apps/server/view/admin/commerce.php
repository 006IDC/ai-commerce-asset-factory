<?php require __DIR__ . '/../partials/admin_header.php'; ?>
<?php
$counts = (array) ($commerce['counts'] ?? []);
$configuration = (array) ($commerce['configuration'] ?? []);
$publicationLabels = [
    'draft' => '草稿待预检',
    'preflight_failed' => '预检未通过',
    'ready_to_confirm' => '待确认上架',
    'submitting' => '正在提交',
    'result_unknown' => '等待平台核对',
    'submitted' => '平台已接收',
    'reviewing' => '平台审核中',
    'listed' => '已上架',
    'rejected' => '平台已驳回',
    'offline' => '已下架',
];
$badgeClass = static function (string $status): string {
    return match (commerce_status_tone($status)) {
        'success' => 'active',
        'danger' => 'failed',
        'warning' => 'pending',
        'info' => 'running',
        default => '',
    };
};
?>
<div class="page-actions">
    <div>
        <p class="eyebrow">经营控制面</p>
        <h2>抖店经营</h2>
        <p>查看店铺连接、数据同步、选品与 L2 上架状态。此页只读，不展示平台密钥或店铺令牌。</p>
    </div>
    <a class="button" href="/admin/commerce"><i data-lucide="refresh-cw"></i><span>刷新状态</span></a>
</div>

<?php if (!$moduleReady): ?>
<div class="notice warning" role="status"><i data-lucide="triangle-alert"></i><span><?= escape_html($moduleMessage) ?></span></div>
<?php endif; ?>

<section class="stats-grid admin-overview-stats panel-gap" aria-label="抖店经营摘要">
    <article class="stat <?= (int) ($counts['active_connections'] ?? 0) > 0 ? 'green' : 'amber' ?>"><small>正常店铺</small><strong><?= (int) ($counts['active_connections'] ?? 0) ?></strong><span>另有 <?= (int) ($counts['registered_sources'] ?? 0) ?> 个已登记数据来源</span></article>
    <article class="stat <?= (int) ($counts['queued_syncs'] ?? 0) > 0 ? 'blue' : '' ?>"><small>数据同步</small><strong><?= (int) ($counts['queued_syncs'] ?? 0) ?></strong><span>等待或处理中</span></article>
    <article class="stat <?= (int) ($counts['queued_selections'] ?? 0) > 0 ? 'blue' : '' ?>"><small>选品运行</small><strong><?= (int) ($counts['queued_selections'] ?? 0) ?></strong><span>等待或计算中</span></article>
    <article class="stat <?= (int) ($counts['publications_requiring_attention'] ?? 0) > 0 ? 'amber' : 'green' ?>"><small>上架异常</small><strong><?= (int) ($counts['publications_requiring_attention'] ?? 0) ?></strong><span>需预检、回读或修正</span></article>
</section>

<section class="panel panel-gap">
    <div class="panel-header"><div><h3>外部接入准备</h3><p>只显示是否已配置；真实值不进入页面、日志或任务载荷。</p></div><span class="badge <?= !empty($configuration['publishing_ready']) ? 'active' : 'pending' ?>"><?php if (!empty($configuration['publishing_ready'])): ?>可进入受控上架<?php elseif (!empty($configuration['preflight_ready'])): ?>预检可用，写入关闭<?php else: ?>外部条件未齐<?php endif; ?></span></div>
    <div class="table-wrap"><table class="data-table admin-responsive-table"><thead><tr><th>项目</th><th>用途</th><th>状态</th></tr></thead><tbody>
    <?php foreach ((array) ($commerce['configuration_items'] ?? []) as $item): ?><tr><td data-label="项目"><strong><?= escape_html((string) $item['label']) ?></strong></td><td data-label="用途"><?= escape_html((string) $item['scope']) ?></td><td data-label="状态"><span class="badge <?= !empty($item['ready']) ? 'active' : 'pending' ?>"><?= !empty($item['ready']) ? '已配置' : '待提供' ?></span></td></tr><?php endforeach; ?>
    <?php if (empty($commerce['configuration_items'])): ?><tr class="admin-responsive-empty"><td colspan="3">升级完成后显示配置状态。</td></tr><?php endif; ?>
    </tbody></table></div>
</section>

<section class="panel panel-gap">
    <div class="panel-header"><div><h3>店铺连接</h3><p>最近 20 个连接，仅显示业务识别信息和授权状态。</p></div></div>
    <div class="table-wrap"><table class="data-table admin-responsive-table"><thead><tr><th>商户</th><th>店铺</th><th>状态</th><th>有效期</th><th>最后同步</th></tr></thead><tbody>
    <?php foreach ((array) ($commerce['connections'] ?? []) as $row): ?><tr><td data-label="商户"><strong><?= escape_html((string) ($row['merchant_name'] ?: '商户 #' . (int) $row['merchant_id'])) ?></strong></td><td data-label="店铺"><strong><?= escape_html((string) ($row['shop_name'] ?: '待完成授权')) ?></strong><small><?= escape_html((string) ($row['external_shop_id'] ?: '尚未回传店铺标识')) ?></small></td><td data-label="状态"><span class="badge <?= $badgeClass((string) $row['status']) ?>"><?= escape_html(commerce_status_label((string) $row['status'])) ?></span></td><td data-label="有效期"><?= escape_html((string) ($row['expires_at'] ?: '—')) ?></td><td data-label="最后同步"><?= escape_html((string) ($row['last_synced_at'] ?: '尚未同步')) ?></td></tr><?php endforeach; ?>
    <?php if (empty($commerce['connections'])): ?><tr class="admin-responsive-empty"><td colspan="5">尚无店铺连接。</td></tr><?php endif; ?>
    </tbody></table></div>
</section>

<?php
$runSections = [
    ['title' => '数据同步', 'description' => '只读数据同步和检查点恢复状态。', 'rows' => (array) ($commerce['sync_runs'] ?? []), 'kind' => 'sync'],
    ['title' => '选品运行', 'description' => '使用不可变快照的确定性评分运行。', 'rows' => (array) ($commerce['selection_runs'] ?? []), 'kind' => 'selection'],
    ['title' => '上架与回读', 'description' => 'L2 逐商品确认、幂等提交和结果未知恢复。', 'rows' => (array) ($commerce['publications'] ?? []), 'kind' => 'publication'],
];
?>
<?php foreach ($runSections as $section): ?>
<section class="panel panel-gap">
    <div class="panel-header"><div><h3><?= escape_html($section['title']) ?></h3><p><?= escape_html($section['description']) ?></p></div></div>
    <div class="table-wrap"><table class="data-table admin-responsive-table"><thead><tr><th>商户</th><th>对象</th><th>状态</th><th>尝试</th><th>结果</th><th>更新</th></tr></thead><tbody>
    <?php foreach ($section['rows'] as $row): ?><tr>
        <td data-label="商户"><strong><?= escape_html((string) ($row['merchant_name'] ?: '商户 #' . (int) $row['merchant_id'])) ?></strong></td>
        <td data-label="对象"><?php if ($section['kind'] === 'sync'): ?><strong><?= escape_html(commerce_dataset_label((string) $row['dataset'])) ?></strong><small>同步 #<?= (int) $row['id'] ?></small><?php elseif ($section['kind'] === 'selection'): ?><strong>计划 #<?= (int) $row['plan_id'] ?></strong><small>版本 <?= (int) $row['plan_version'] ?> · 运行 #<?= (int) $row['id'] ?></small><?php else: ?><strong>资料 #<?= (int) $row['dossier_id'] ?></strong><small>版本 <?= (int) $row['dossier_version'] ?> · 上架 #<?= (int) $row['id'] ?></small><?php endif; ?></td>
        <td data-label="状态"><span class="badge <?= $badgeClass((string) $row['status']) ?>"><?= escape_html($section['kind'] === 'publication' ? ($publicationLabels[(string) $row['status']] ?? '上架状态待核对') : commerce_status_label((string) $row['status'])) ?></span></td>
        <td data-label="尝试"><?= (int) ($row['attempts'] ?? 0) ?></td>
        <td data-label="结果"><?php if ($section['kind'] === 'sync'): ?><?= (int) ($row['record_count'] ?? 0) ?> 条<?php elseif ($section['kind'] === 'selection'): ?><?= (int) ($row['candidate_count'] ?? 0) ?> 个候选<?php else: ?><?= escape_html((string) ($row['external_listing_id'] ?: ($row['last_error_message'] ?: '待平台结果'))) ?><?php endif; ?></td>
        <td data-label="更新"><?= escape_html((string) ($row['updated_at'] ?? '—')) ?></td>
    </tr><?php endforeach; ?>
    <?php if (empty($section['rows'])): ?><tr class="admin-responsive-empty"><td colspan="6">尚无相关运行记录。</td></tr><?php endif; ?>
    </tbody></table></div>
</section>
<?php endforeach; ?>

<section class="notice panel-gap"><i data-lucide="shield-check"></i><span><strong>当前发布边界</strong><br>未取得真实应用权限、测试店铺和用户单品确认前，系统不会向抖店执行写入。</span></section>
<?php require __DIR__ . '/../partials/admin_footer.php'; ?>
