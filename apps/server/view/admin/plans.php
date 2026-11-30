<?php require __DIR__ . '/../partials/admin_header.php'; ?>
<div class="page-actions">
    <div><h2>会员套餐</h2><p>统一管理功能权益、生成计费和店群经营规模。</p></div>
    <a class="button primary" href="/admin/plans/new"><i data-lucide="plus"></i><span>新建套餐</span></a>
</div>
<section class="stats-grid">
    <article class="stat blue"><small>套餐数量</small><strong><?= count($plans) ?></strong><span>包含已下架套餐</span></article>
    <article class="stat green"><small>在售套餐</small><strong><?= count(array_filter($plans, static fn (array $plan): bool => $plan['status'] === 'active')) ?></strong><span>商户端当前可购买</span></article>
    <article class="stat"><small>生效订阅</small><strong><?= array_sum(array_column($plans, 'active_subscription_count')) ?></strong><span>当前未到期</span></article>
</section>
<section class="panel">
    <div class="panel-header"><div><h3>套餐列表</h3><p>修改套餐只影响之后的购买，已经生效的订阅权益保持不变。</p></div></div>
    <div class="table-wrap"><table class="data-table admin-responsive-table"><thead><tr><th>套餐定位</th><th>周期 / 价格</th><th>核心权益</th><th>经营限额</th><th>订阅</th><th>状态</th><th>操作</th></tr></thead><tbody>
    <?php foreach ($plans as $plan): ?><tr>
        <td data-label="套餐定位"><strong><?= escape_html($plan['name']) ?></strong><small><?= escape_html($plan['audience_label'] ?: '未设置适用人群') ?></small><small class="code-value">L<?= (int) ($plan['tier_level'] ?? 1) ?> · <?= escape_html($plan['code']) ?></small></td>
        <td data-label="周期 / 价格"><?= (int) $plan['duration_days'] ?> 天<small><?= number_format((int) $plan['price_credits']) ?> 点数</small></td>
        <td data-label="核心权益"><small><?= (int) $plan['generation_unlimited'] === 1 ? '图片生成免点数' : '图片生成按次扣费' ?></small></td>
        <td data-label="经营限额"><small>日生成 <?= (int) $plan['daily_generation_limit'] > 0 ? number_format((int) $plan['daily_generation_limit']) . ' 张' : '跟随系统' ?></small><small>商品简报 <?= (int) ($plan['sku_limit'] ?? 0) > 0 ? number_format((int) $plan['sku_limit']) : '不额外限制' ?> · 单次 <?= (int) ($plan['batch_image_limit'] ?? 0) > 0 ? (int) $plan['batch_image_limit'] . ' 张' : '跟随系统' ?></small></td>
        <td data-label="订阅"><?= (int) $plan['active_subscription_count'] ?> 生效<small>累计 <?= (int) $plan['subscription_count'] ?></small></td>
        <td data-label="状态"><span class="badge <?= escape_html($plan['status']) ?>"><?= $plan['status'] === 'active' ? '在售' : '已下架' ?></span></td>
        <td data-label="操作"><div class="button-row"><a class="button small" href="/admin/plans/<?= (int) $plan['id'] ?>/edit">编辑</a><form method="post" action="/admin/plans/<?= (int) $plan['id'] ?>/status"><input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>"><button class="button small <?= $plan['status'] === 'active' ? 'danger' : 'primary' ?>" type="submit"><?= $plan['status'] === 'active' ? '下架' : '上架' ?></button></form><?php if ((int) $plan['subscription_count'] === 0): ?><form method="post" action="/admin/plans/<?= (int) $plan['id'] ?>/delete" data-confirm-message="确定永久删除该套餐吗？此操作不可恢复。"><input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>"><button class="button small danger" type="submit">删除</button></form><?php else: ?><button class="button small" type="button" disabled title="已有订阅记录的套餐只能下架，不能删除">已使用</button><?php endif; ?></div></td>
    </tr><?php endforeach; ?>
    <?php if (!$plans): ?><tr class="admin-responsive-empty"><td colspan="7"><div class="empty-state"><strong>还没有套餐</strong><span>先创建一个日套餐或月套餐。</span></div></td></tr><?php endif; ?>
    </tbody></table></div>
</section>
<?php require __DIR__ . '/../partials/admin_footer.php'; ?>
