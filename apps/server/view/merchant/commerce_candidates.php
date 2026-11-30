<?php
$gateLabels = ['category_allowed' => '类目允许经营', 'data_authorized' => '数据来源已获授权', 'supply_eligible' => '存在合规供货条件'];
require __DIR__ . '/../partials/merchant_header.php';
?>
<div class="commerce-workbench">
    <section class="commerce-page-intro">
        <div><span class="commerce-eyebrow">机会审核</span><h2>排行只代表机会，不代表可以直接卖</h2><p>先看来源、时间窗和评分，再匹配同类目、资质已核对或商家确认无需额外资质的货源版本。系统不会把候选自动写成商品事实。</p></div>
        <a class="button" href="/workspace/commerce/supplies"><i data-lucide="package-check"></i><span>管理货源</span></a>
    </section>

    <nav class="commerce-filter-tabs" aria-label="候选状态筛选">
        <a class="<?= $status === '' ? 'active' : '' ?>" href="/workspace/commerce/candidates">全部</a>
        <a class="<?= $status === 'needs_supply' ? 'active' : '' ?>" href="/workspace/commerce/candidates?status=needs_supply">待匹配货源</a>
        <a class="<?= $status === 'supply_matched' ? 'active' : '' ?>" href="/workspace/commerce/candidates?status=supply_matched">已匹配</a>
        <a class="<?= $status === 'rejected' ? 'active' : '' ?>" href="/workspace/commerce/candidates?status=rejected">未入选</a>
    </nav>

    <?php if ($candidates): ?><div class="commerce-opportunity-grid">
        <?php foreach ($candidates as $candidate):
            $score = (array) ($candidate['score'] ?? []);
            $eligibleSupplies = array_values(array_filter($supplies, static fn (array $supply): bool => (string) $supply['category_ref'] === (string) $candidate['category_ref']));
        ?>
        <article class="commerce-opportunity-card">
            <header><div><span class="commerce-pill <?= escape_html(commerce_status_tone($candidate['status'])) ?>"><?= escape_html(commerce_status_label($candidate['status'])) ?></span><h3><?= escape_html((string) $candidate['title']) ?></h3><p><?= escape_html((string) $candidate['category_ref']) ?></p></div><div class="commerce-score"><strong><?= number_format((float) ($score['total_score'] ?? 0), 0) ?></strong><span>综合分</span></div></header>
            <dl class="commerce-evidence-summary"><div><dt>数据来源</dt><dd><?= escape_html(commerce_dataset_label($candidate['dataset'])) ?></dd></div><div><dt>统计时间</dt><dd><?= escape_html((string) $candidate['metric_from']) ?> 至 <?= escape_html((string) $candidate['metric_to']) ?></dd></div><div><dt>判断方法</dt><dd><?= escape_html((string) $candidate['methodology']) ?></dd></div></dl>
            <?php if (($score['gate_failures'] ?? []) !== []): ?><div class="commerce-gate-fail"><strong>未通过必要条件</strong><p><?php foreach ((array) $score['gate_failures'] as $index => $gate): ?><?= $index > 0 ? '、' : '' ?><?= escape_html($gateLabels[(string) $gate] ?? '必要条件未满足') ?><?php endforeach; ?></p></div><?php endif; ?>
            <?php if (in_array((string) $candidate['status'], ['needs_supply', 'supply_matched'], true)): ?>
                <?php if ((string) $candidate['status'] === 'supply_matched'): ?><div class="commerce-inline-note success"><i data-lucide="badge-check"></i><span>当前已匹配一个已核对货源版本。更新匹配只影响此后新建的商品资料，已有资料仍保留原版本。</span></div><?php endif; ?>
                <?php if ($eligibleSupplies): ?>
                    <form class="commerce-match-form" method="post" action="/workspace/commerce/candidates/<?= (int) $candidate['id'] ?>/match-supply">
                        <input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>">
                        <label>
                            <span><?= (string) $candidate['status'] === 'supply_matched' ? '更换货源版本' : '匹配已核对货源' ?></span>
                            <select class="input" name="supply_item_id" required data-web-select data-web-select-label="已核对货源">
                                <option value="">请选择</option>
                                <?php foreach ($eligibleSupplies as $supply): ?><option value="<?= (int) $supply['id'] ?>"<?= (int) ($candidate['matched_supply_item_id'] ?? 0) === (int) $supply['id'] ? ' selected' : '' ?>><?= escape_html((string) $supply['title']) ?> · <?= escape_html((string) $supply['supply_version']) ?></option><?php endforeach; ?>
                            </select>
                        </label>
                        <button class="button" type="submit"><?= (string) $candidate['status'] === 'supply_matched' ? '更新匹配' : '确认匹配' ?></button>
                    </form>
                <?php elseif ((string) $candidate['status'] === 'supply_matched'): ?><div class="commerce-inline-note warning"><i data-lucide="package-x"></i><span>当前货源版本已不可选。请先登记新的同类目已核对货源，再更新匹配。</span></div>
                <?php else: ?><div class="commerce-inline-note warning"><i data-lucide="package-x"></i><span>还没有同类目已核对货源，请先登记并完成资质核对。</span></div><?php endif; ?>
            <?php endif; ?>
        </article>
        <?php endforeach; ?>
    </div><?php else: ?><section class="commerce-panel commerce-empty"><i data-lucide="scan-search"></i><strong>当前筛选下没有候选机会</strong><p>完成合法数据同步并运行选品计划后，候选会连同来源和评分依据显示在这里。</p><a class="button" href="/workspace/commerce/plans">查看选品计划</a></section><?php endif; ?>
</div>
<?php require __DIR__ . '/../partials/merchant_footer.php'; ?>
