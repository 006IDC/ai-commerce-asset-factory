<?php
$configuration = (array) ($commerce['configuration'] ?? []);
$counts = (array) ($commerce['counts'] ?? []);
$activeConnection = $commerce['active_connection'] ?? null;
$nextAction = $activeConnection
    ? (((int) ($counts['active_plans'] ?? 0) > 0)
        ? (((int) ($counts['candidates_to_review'] ?? 0) > 0)
            ? ['核对候选机会', '先匹配合法货源，再建立可确认的商品资料。', '/workspace/commerce/candidates', '查看候选']
            : ['查看选品计划', '确认同步数据与计划状态，按需发起一次选品。', '/workspace/commerce/plans', '查看计划'])
        : ['建立首个选品计划', '明确类目、数据来源和候选上限后再启用。', '/workspace/commerce/plans', '创建计划'])
    : ['连接抖店店铺', 'Studio 账户和店铺授权彼此独立，先完成官方店铺授权。', '/workspace/commerce/connections', '查看连接条件'];
require __DIR__ . '/../partials/merchant_header.php';
?>
<div class="commerce-workbench">
    <section class="commerce-hero">
        <div><span class="commerce-eyebrow">经营工作台</span><h2>从经营信号到可确认上架</h2><p>数据只形成选品机会；合法货源、商品事实和每次上架都要经过明确确认。</p></div>
        <a class="button primary" href="<?= escape_html($nextAction[2]) ?>"><span><?= escape_html($nextAction[3]) ?></span><i data-lucide="arrow-right"></i></a>
    </section>

    <?php if (!($configuration['authorization_ready'] ?? false)): ?>
    <section class="commerce-notice warning" role="status">
        <i data-lucide="shield-alert"></i><div><strong>抖店正式授权尚未开放</strong><p>当前可以整理选品计划、货源和商品资料；取得店铺授权后才能建立上架草稿。</p></div>
        <a href="/workspace/commerce/connections">查看缺少什么</a>
    </section>
    <?php endif; ?>

    <section class="commerce-metrics" aria-label="待办概况">
        <a href="/workspace/commerce/connections"><span>已连接店铺</span><strong><?= number_format((int) ($counts['active_connections'] ?? 0)) ?></strong><small>只统计当前有效授权</small></a>
        <a href="/workspace/commerce/connections"><span>已登记数据来源</span><strong><?= number_format((int) ($counts['registered_sources'] ?? 0)) ?></strong><small>导入文件不代表店铺授权</small></a>
        <a href="/workspace/commerce/plans"><span>运行中计划</span><strong><?= number_format((int) ($counts['active_plans'] ?? 0)) ?></strong><small>计划按版本保存</small></a>
        <a href="/workspace/commerce/candidates"><span>待处理机会</span><strong><?= number_format((int) ($counts['candidates_to_review'] ?? 0)) ?></strong><small>尚未自动变成商品</small></a>
        <a href="/workspace/commerce/dossiers"><span>待确认资料</span><strong><?= number_format((int) ($counts['dossiers_to_confirm'] ?? 0)) ?></strong><small>确认后才能生成和上架</small></a>
    </section>

    <div class="commerce-dashboard-grid">
        <section class="commerce-panel commerce-next-action">
            <header><div><span class="commerce-kicker">下一步</span><h3><?= escape_html($nextAction[0]) ?></h3></div><span class="commerce-step-mark">01</span></header>
            <p><?= escape_html($nextAction[1]) ?></p>
            <a class="button" href="<?= escape_html($nextAction[2]) ?>"><?= escape_html($nextAction[3]) ?></a>
        </section>

        <section class="commerce-panel">
            <header><div><span class="commerce-kicker">完整链路</span><h3>每一步都有明确责任</h3></div></header>
            <ol class="commerce-pipeline">
                <li class="<?= $activeConnection ? 'done' : 'current' ?>"><span>1</span><div><strong>连接店铺</strong><small>独立官方授权</small></div></li>
                <li class="<?= (int) ($counts['active_plans'] ?? 0) > 0 ? 'done' : ($activeConnection ? 'current' : '') ?>"><span>2</span><div><strong>同步与选品</strong><small>只读数据和来源证据</small></div></li>
                <li class="<?= (int) ($counts['candidates_to_review'] ?? 0) > 0 ? 'current' : '' ?>"><span>3</span><div><strong>货源与资料</strong><small>事实、资质和图片授权</small></div></li>
                <li class="<?= (int) ($counts['publications_to_handle'] ?? 0) > 0 ? 'current' : '' ?>"><span>4</span><div><strong>套图与上架</strong><small>逐商品确认后提交</small></div></li>
            </ol>
        </section>
    </div>

    <section class="commerce-panel commerce-activity">
        <header><div><span class="commerce-kicker">最近状态</span><h3>同步、选品与上架</h3></div></header>
        <div class="commerce-activity-grid">
            <article><i data-lucide="database"></i><div><span>最近同步</span><?php if ($commerce['last_sync']): ?><strong><?= escape_html(commerce_dataset_label($commerce['last_sync']['dataset'])) ?></strong><small><?= escape_html(commerce_status_label($commerce['last_sync']['status'])) ?> · <?= number_format((int) $commerce['last_sync']['record_count']) ?> 条</small><?php else: ?><strong>还没有同步记录</strong><small>完成店铺授权后才能读取数据</small><?php endif; ?></div></article>
            <article><i data-lucide="scan-search"></i><div><span>最近选品</span><?php if ($commerce['last_selection_run']): ?><strong><?= escape_html(commerce_status_label($commerce['last_selection_run']['status'])) ?></strong><small>形成 <?= number_format((int) $commerce['last_selection_run']['candidate_count']) ?> 个候选</small><?php else: ?><strong>还没有选品记录</strong><small>启用计划并完成数据同步后开始</small><?php endif; ?></div></article>
            <article><i data-lucide="send"></i><div><span>上架待办</span><strong><?= number_format((int) ($counts['publications_to_handle'] ?? 0)) ?> 项</strong><small>真实平台提交始终需要逐商品确认</small></div></article>
        </div>
    </section>
</div>
<?php require __DIR__ . '/../partials/merchant_footer.php'; ?>
