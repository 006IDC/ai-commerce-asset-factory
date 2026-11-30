<?php require __DIR__ . '/../partials/merchant_header.php'; ?>
<?php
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
?>
<div class="commerce-workbench">
    <section class="commerce-page-intro">
        <div><span class="commerce-eyebrow">逐商品上架</span><h2>预检通过后，由商家确认每一次提交</h2><p>每件商品都要由你确认后才会提交。店铺授权或商品资料发生变化、提交结果暂时无法确认时，系统会暂停自动提交，等待你核对。</p></div>
    </section>

    <?php if (!$dossiers): ?><section class="commerce-notice warning"><i data-lucide="shield-alert"></i><div><strong>先准备商品资料</strong><p>确认当前版本的商品资料和上架文案后，才能建立上架草稿。</p></div></section>
    <?php elseif (!$connections): ?><section class="commerce-notice warning"><i data-lucide="shield-alert"></i><div><strong>还需要店铺授权</strong><p>取得有效的抖店店铺授权后，才能建立上架草稿。你可以先整理商品资料。</p></div></section>
    <?php elseif (!($configuration['preflight_ready'] ?? false)): ?><section class="commerce-notice warning"><i data-lucide="shield-alert"></i><div><strong>平台预检暂不可用</strong><p>可以保存上架草稿，暂不能核对抖店的商品要求或提交上架。</p></div></section>
    <?php elseif (!($configuration['publishing_ready'] ?? false)): ?><section class="commerce-notice warning"><i data-lucide="pause-circle"></i><div><strong>平台预检可用，暂不能提交上架</strong><p>可以核对商品要求，暂不能提交商品上架。</p></div></section><?php endif; ?>

    <?php if ($dossiers && $connections): ?>
    <section class="commerce-panel commerce-listing-create">
        <header><div><span class="commerce-kicker">准备上架</span><h3>选择已确认资料与目标店铺</h3></div></header>
        <form method="post" action="/workspace/commerce/listings"><input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>"><input type="hidden" name="client_request_id" value="<?= escape_html($clientRequestId) ?>"><label><span>商品资料</span><select class="input" name="dossier_id" required data-web-select data-web-select-label="商品资料"><option value="">请选择</option><?php foreach ($dossiers as $dossier): ?><option value="<?= (int) $dossier['id'] ?>"><?= escape_html((string) $dossier['title']) ?> · 第 <?= (int) $dossier['version'] ?> 版</option><?php endforeach; ?></select></label><label><span>目标店铺</span><select class="input" name="connection_id" required data-web-select data-web-select-label="目标店铺"><option value="">请选择</option><?php foreach ($connections as $connection): ?><option value="<?= (int) $connection['id'] ?>"><?= escape_html((string) ($connection['shop_name'] ?: '已连接店铺')) ?></option><?php endforeach; ?></select></label><button class="button primary" type="submit"><i data-lucide="file-plus-2"></i><span>建立上架草稿</span></button></form>
    </section>
    <?php elseif (!$dossiers): ?><section class="commerce-inline-note"><i data-lucide="notebook-tabs"></i><span>先确认当前版本的商品资料和上架文案，才能建立上架草稿。</span><a href="/workspace/commerce/dossiers">查看商品资料</a></section>
    <?php else: ?><section class="commerce-inline-note"><i data-lucide="store"></i><span>建立上架草稿需要有效的抖店店铺授权。当前可先完成商品资料。</span><a href="/workspace/commerce/connections">查看店铺连接</a></section><?php endif; ?>

    <nav class="commerce-filter-tabs" aria-label="上架状态筛选"><a class="<?= $status === '' ? 'active' : '' ?>" href="/workspace/commerce/listings">全部</a><a class="<?= $status === 'ready_to_confirm' ? 'active' : '' ?>" href="/workspace/commerce/listings?status=ready_to_confirm">待确认</a><a class="<?= $status === 'reviewing' ? 'active' : '' ?>" href="/workspace/commerce/listings?status=reviewing">审核中</a><a class="<?= $status === 'listed' ? 'active' : '' ?>" href="/workspace/commerce/listings?status=listed">已上架</a><a class="<?= $status === 'result_unknown' ? 'active' : '' ?>" href="/workspace/commerce/listings?status=result_unknown">待核对</a></nav>

    <?php if ($publications): ?><div class="commerce-listing-list">
        <?php foreach ($publications as $publication): $payload = (array) ($publication['platform_payload'] ?? []); $listingCopy = (array) ($payload['listing_copy'] ?? []); ?>
        <article class="commerce-panel commerce-listing-card">
            <div class="commerce-listing-head"><div><span class="commerce-pill <?= escape_html(commerce_status_tone($publication['status'])) ?>"><?= escape_html($publicationLabels[(string) $publication['status']] ?? '上架状态待核对') ?></span><h3><?= escape_html((string) ($payload['title'] ?? '商品上架草稿')) ?></h3><p><?= escape_html((string) ($payload['category_ref'] ?? '类目待确认')) ?> · 商品资料第 <?= (int) $publication['dossier_version'] ?> 版</p></div><small>更新于 <?= escape_html((string) $publication['updated_at']) ?></small></div>
            <?php if ($listingCopy): ?><div class="commerce-listing-copy-summary"><div><small>对外标题</small><strong><?= escape_html((string) ($listingCopy['title'] ?? '—')) ?></strong></div><div><small>确认卖点</small><ul><?php foreach ((array) ($listingCopy['selling_points'] ?? []) as $point): ?><li><?= escape_html((string) $point) ?></li><?php endforeach; ?></ul></div></div><?php endif; ?>
            <?php if ($publication['last_error_message']): ?><div class="commerce-inline-note warning"><i data-lucide="circle-alert"></i><span><?= escape_html(merchant_operation_error($publication['last_error_message'], '平台处理未完成，请稍后重试。')) ?></span></div><?php endif; ?>
            <?php if (in_array((string) $publication['status'], ['draft', 'preflight_failed'], true)): ?><form class="commerce-listing-preflight" method="post" action="/workspace/commerce/listings/<?= (int) $publication['id'] ?>/preflight"><input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>"><div><strong><?= (string) $publication['status'] === 'preflight_failed' ? '修正后重新核对平台要求' : '核对类目、商品信息和店铺授权' ?></strong><small>预检只读取并校验当前草稿，不会提交商品。</small></div><button class="button" type="submit" <?= !($configuration['preflight_ready'] ?? false) ? 'disabled' : '' ?>><i data-lucide="shield-check"></i><span><?= (string) $publication['status'] === 'preflight_failed' ? '重新执行平台预检' : '执行平台预检' ?></span></button></form><?php endif; ?>
            <?php if ((string) $publication['status'] === 'ready_to_confirm'): ?><form class="commerce-publish-confirm" method="post" action="/workspace/commerce/listings/<?= (int) $publication['id'] ?>/confirm"><input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>"><label class="commerce-confirm-check"><input type="checkbox" name="explicit_action" value="1" required><span><strong>我已核对商品资料与本次平台预检</strong><small>确认后才会提交这一件商品，不会影响其他草稿。</small></span></label><button class="button" type="submit" <?= !($configuration['publishing_ready'] ?? false) ? 'disabled' : '' ?> data-confirm-title="确认提交这一件商品？" data-confirm-action="系统将使用当前已经确认的商品资料与平台预检结果，只提交这一件商品。提交后会继续回读审核状态。" data-confirm-label="确认上架">确认上架</button></form><?php endif; ?>
            <?php if ((string) $publication['status'] === 'result_unknown'): ?><div class="commerce-inline-note warning"><i data-lucide="search-check"></i><span>平台结果不明确，系统会使用原请求标识自动回读，不会盲目重试或重复提交。</span></div><?php endif; ?>
            <?php if ($publication['external_listing_id']): ?><div class="commerce-inline-note success"><i data-lucide="badge-check"></i><span>平台商品已回读，当前状态：<?= escape_html($publicationLabels[(string) $publication['status']] ?? '上架状态待核对') ?></span></div><?php endif; ?>
        </article>
        <?php endforeach; ?>
    </div><?php else: ?><section class="commerce-panel commerce-empty"><i data-lucide="send"></i><strong>当前筛选下没有上架记录</strong><p>建立上架草稿不会直接提交平台；完成动态预检后才会开放逐商品确认。</p></section><?php endif; ?>
</div>
<?php require __DIR__ . '/../partials/merchant_footer.php'; ?>
