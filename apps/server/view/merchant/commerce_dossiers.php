<?php require __DIR__ . '/../partials/merchant_header.php'; ?>
<?php
$copyLabels = [
    'not_started' => '文案未准备',
    'draft' => '文案待确认',
    'confirmed' => '文案已确认',
    'error' => '生成未完成',
];
$dossierLabels = [
    'draft' => '资料编辑中',
    'needs_confirmation' => '待最终确认',
    'confirmed' => '资料已确认',
];
?>
<div class="commerce-workbench">
    <section class="commerce-page-intro">
        <div><span class="commerce-eyebrow">商品资料与上架文案</span><h2>先核对硬事实，再确认对外表达</h2><p>商品事实来自已确认货源；标题、卖点、介绍和规格文案必须逐项核对后，才能进入上架。</p></div>
        <a class="button" href="/workspace/commerce/supplies"><i data-lucide="package-check"></i><span>核对货源</span></a>
    </section>

    <?php if ($matchedCandidates): ?>
    <section class="commerce-panel commerce-create-dossier">
        <header><div><span class="commerce-kicker">建立资料</span><h3>选择已经匹配货源的候选</h3></div></header>
        <form method="post" action="/workspace/commerce/dossiers"><input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>"><label><span>候选商品</span><select class="input" name="candidate_id" required data-web-select data-web-select-label="候选商品"><option value="">请选择</option><?php foreach ($matchedCandidates as $candidate): ?><option value="<?= (int) $candidate['id'] ?>"><?= escape_html((string) $candidate['title']) ?> · <?= escape_html((string) $candidate['category_ref']) ?></option><?php endforeach; ?></select></label><button class="button primary" type="submit"><i data-lucide="file-plus-2"></i><span>建立商品资料</span></button></form>
    </section>
    <?php endif; ?>

    <?php if ($dossiers): ?><div class="commerce-dossier-list">
        <?php foreach ($dossiers as $dossier):
            $sku = (array) (($dossier['skus'][0] ?? []));
            $image = (array) (($dossier['images'][0] ?? []));
            $copy = (array) ($dossier['copy_payload'] ?? []);
            $copyStatus = (string) ($dossier['copy_status'] ?? 'not_started');
            $copyEditable = (string) $dossier['status'] === 'draft';
        ?>
        <article class="commerce-panel commerce-dossier-card">
            <div class="commerce-dossier-head">
                <div class="commerce-dossier-product"><?php if (!empty($image['file_url'])): ?><img src="<?= escape_html((string) $image['file_url']) ?>" alt="<?= escape_html((string) $dossier['title']) ?>"><?php else: ?><span><i data-lucide="image"></i></span><?php endif; ?><div><div><span class="commerce-pill <?= escape_html(commerce_status_tone($dossier['status'])) ?>"><?= escape_html($dossierLabels[(string) $dossier['status']] ?? '资料待处理') ?></span><span class="commerce-pill <?= escape_html(commerce_status_tone($copyStatus)) ?>"><?= escape_html($copyLabels[$copyStatus] ?? '文案待核对') ?></span><small>第 <?= (int) $dossier['version'] ?> 版</small></div><h3><?= escape_html((string) $dossier['title']) ?></h3><p><?= escape_html((string) $dossier['category_ref']) ?></p></div></div>
                <div class="commerce-dossier-actions">
                    <?php if ($copyEditable): ?><form method="post" action="/workspace/commerce/dossiers/<?= (int) $dossier['id'] ?>/generate-copy"><input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>"><button class="button" type="submit" <?= empty($copyConfiguration['configured']) ? 'disabled aria-disabled="true"' : '' ?>><i data-lucide="sparkles"></i><span>AI 起草文案</span></button></form><?php endif; ?>
                    <?php if ((string) $dossier['status'] === 'confirmed'): ?><form method="post" action="/workspace/generate/from-dossier/<?= (int) $dossier['id'] ?>"><input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>"><button class="button" type="submit"><i data-lucide="layers-3"></i><span>进入商品套图</span></button></form><?php endif; ?>
                </div>
            </div>

            <section class="commerce-dossier-section" aria-labelledby="facts-<?= (int) $dossier['id'] ?>">
                <header><div><span class="commerce-section-index">01</span><div><h4 id="facts-<?= (int) $dossier['id'] ?>">已确认商品事实</h4><p>这些内容决定文案和图片的事实边界，AI 不会补写未知参数。</p></div></div><span class="commerce-source-count"><?= number_format(count((array) $dossier['provenance'])) ?> 个来源记录</span></header>
                <dl class="commerce-dossier-facts"><div><dt>规格编号</dt><dd><?= escape_html((string) ($sku['sku_ref'] ?? '待确认')) ?></dd></div><div><dt>价格</dt><dd>¥<?= number_format((float) ($sku['price'] ?? 0), 2) ?></dd></div><div><dt>库存</dt><dd><?= number_format((int) ($sku['inventory'] ?? 0)) ?></dd></div><div><dt>材质</dt><dd><?= escape_html((string) ($dossier['facts']['material'] ?? '待确认')) ?></dd></div><div><dt>资质</dt><dd><?= escape_html(commerce_status_label($dossier['qualification_status'])) ?></dd></div><div><dt>货源版本</dt><dd><?= escape_html((string) $dossier['supply_version']) ?></dd></div></dl>
                <details class="commerce-disclosure commerce-dossier-details"><summary><span>查看履约信息与资料来源</span><i data-lucide="chevron-down"></i></summary><div><p><strong>发货地：</strong><?= escape_html((string) ($dossier['fulfillment']['ship_from'] ?? '待确认')) ?></p><p><strong>售后：</strong><?= escape_html((string) ($dossier['fulfillment']['after_sales'] ?? '待确认')) ?></p><p><strong>来源记录：</strong><?= number_format(count((array) $dossier['provenance'])) ?> 条资料；上架文案只使用这些已确认信息。</p></div></details>
            </section>

            <section class="commerce-dossier-section commerce-copy-section" aria-labelledby="copy-<?= (int) $dossier['id'] ?>">
                <header><div><span class="commerce-section-index">02</span><div><h4 id="copy-<?= (int) $dossier['id'] ?>">上架文案草稿</h4><p><?= $copyEditable ? '可使用 AI 起草，也可直接填写；保存后仍需提交并最终确认。' : '这是随当前商品资料版本一起确认的对外文案。' ?></p></div></div><?php if ((int) ($dossier['copy_version'] ?? 0) > 0): ?><span class="commerce-source-count">文案第 <?= (int) $dossier['copy_version'] ?> 版</span><?php endif; ?></header>

                <?php if ($copyEditable && empty($copyConfiguration['configured'])): ?><div class="commerce-inline-note"><i data-lucide="info"></i><span>AI 起草暂未配置，但不影响手动填写和保存。</span></div><?php endif; ?>
                <?php if (!empty($dossier['copy_error_message'])): ?><div class="commerce-inline-note warning"><i data-lucide="circle-alert"></i><span><?= escape_html((string) $dossier['copy_error_message']) ?></span></div><?php endif; ?>

                <?php if ($copyEditable): ?>
                <form class="commerce-copy-form" method="post" action="/workspace/commerce/dossiers/<?= (int) $dossier['id'] ?>/copy">
                    <input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>">
                    <div class="commerce-form-grid two"><label><span>商品标题 <em>*</em></span><input class="input" name="title" maxlength="60" value="<?= escape_html((string) ($copy['title'] ?? $dossier['title'])) ?>" required></label><label><span>短标题 <em>*</em></span><input class="input" name="short_title" maxlength="30" value="<?= escape_html((string) ($copy['short_title'] ?? $dossier['title'])) ?>" required></label></div>
                    <label><span>商家推荐语 <em>*</em></span><textarea class="input" name="merchant_recommendation" maxlength="120" rows="2" required><?= escape_html((string) ($copy['merchant_recommendation'] ?? '')) ?></textarea></label>
                    <label><span>商品卖点 <em>*</em><small>每行一条，1 至 5 条</small></span><textarea class="input" name="selling_points" rows="4" required><?= escape_html(implode("\n", (array) ($copy['selling_points'] ?? []))) ?></textarea></label>
                    <div class="commerce-form-grid two"><label><span>商品介绍 <em>*</em></span><textarea class="input" name="product_introduction" maxlength="500" rows="5" required><?= escape_html((string) ($copy['product_introduction'] ?? '')) ?></textarea></label><label><span>规格草稿 <em>*</em></span><textarea class="input" name="specification_draft" maxlength="1000" rows="5" required><?= escape_html((string) ($copy['specification_draft'] ?? '')) ?></textarea></label></div>
                    <label><span>详情描述 <em>*</em></span><textarea class="input" name="detail_description" maxlength="3000" rows="7" required><?= escape_html((string) ($copy['detail_description'] ?? '')) ?></textarea></label>
                    <div class="commerce-form-actions"><p><i data-lucide="shield-check"></i><span>保存时会核对价格、规格等数字是否与已确认的商品资料一致。</span></p><button class="button" type="submit"><i data-lucide="save"></i><span>保存文案草稿</span></button></div>
                </form>
                <?php elseif ($copy): ?>
                <div class="commerce-copy-preview"><div><small>商品标题</small><strong><?= escape_html((string) ($copy['title'] ?? '—')) ?></strong></div><div><small>短标题</small><strong><?= escape_html((string) ($copy['short_title'] ?? '—')) ?></strong></div><div class="wide"><small>商家推荐语</small><p><?= nl2br(escape_html((string) ($copy['merchant_recommendation'] ?? '—'))) ?></p></div><div class="wide"><small>商品卖点</small><ul><?php foreach ((array) ($copy['selling_points'] ?? []) as $point): ?><li><?= escape_html((string) $point) ?></li><?php endforeach; ?></ul></div><div class="wide"><small>商品介绍</small><p><?= nl2br(escape_html((string) ($copy['product_introduction'] ?? '—'))) ?></p></div><div class="wide"><small>详情描述</small><p><?= nl2br(escape_html((string) ($copy['detail_description'] ?? '—'))) ?></p></div><div class="wide"><small>规格草稿</small><p><?= nl2br(escape_html((string) ($copy['specification_draft'] ?? '—'))) ?></p></div></div>
                <?php else: ?><div class="commerce-inline-note warning"><i data-lucide="file-warning"></i><span>这是一版历史资料，尚未附带完整上架文案；可以继续进入套图，但不能新建上架草稿。</span></div><?php endif; ?>
            </section>

            <footer class="commerce-dossier-footer">
                <?php if ((string) $dossier['status'] === 'draft'): ?><div><strong>下一步：提交最终确认</strong><p>需先保存完整文案；提交后内容将只读，等待你最终确认。</p></div><form method="post" action="/workspace/commerce/dossiers/<?= (int) $dossier['id'] ?>/request-confirmation"><input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>"><button class="button" type="submit" <?= $copyStatus !== 'draft' ? 'disabled aria-disabled="true"' : '' ?>>提交最终确认</button></form><?php endif; ?>
                <?php if ((string) $dossier['status'] === 'needs_confirmation'): ?><div><strong>请完成最后一次人工核对</strong><p>确认后，商品事实与文案会共同用于套图和上架准备。</p></div><form method="post" action="/workspace/commerce/dossiers/<?= (int) $dossier['id'] ?>/confirm"><input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>"><button class="button" type="submit" data-confirm-title="确认这版商品资料？" data-confirm-action="确认后，第 <?= (int) $dossier['version'] ?> 版商品事实与上架文案会共同确定，用于商品套图和后续上架准备。" data-confirm-label="确认这版资料">确认这版资料</button></form><?php endif; ?>
                <?php if ((string) $dossier['status'] === 'confirmed'): ?><div><strong>资料已确认</strong><p><?= $copyStatus === 'confirmed' ? '事实和文案均已确认，可以进入套图或上架准备。' : '历史资料可进入套图；补建新版本和完整文案后才可上架。' ?></p></div><?php endif; ?>
            </footer>
        </article>
        <?php endforeach; ?>
    </div><?php else: ?><section class="commerce-panel commerce-empty"><i data-lucide="notebook-tabs"></i><strong>还没有商品资料</strong><p>先在候选机会中匹配同类目合法货源，再建立第一版商品资料。</p><a class="button" href="/workspace/commerce/candidates">查看候选机会</a></section><?php endif; ?>
</div>
<?php require __DIR__ . '/../partials/merchant_footer.php'; ?>
