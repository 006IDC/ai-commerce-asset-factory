<?php require __DIR__ . '/../partials/merchant_header.php'; ?>
<div class="commerce-workbench">
    <section class="commerce-page-intro">
        <div><span class="commerce-eyebrow">供货依据</span><h2>只登记真实可履约的货源</h2><p>价格、库存、材质、资质、发货和售后都按版本保存；AI 生成内容不能作为货源事实。</p></div>
        <a class="button" href="/workspace/commerce/candidates"><i data-lucide="trending-up"></i><span>返回候选</span></a>
    </section>

    <div class="commerce-supply-layout">
        <section class="commerce-panel commerce-supply-form-panel">
            <header><div><span class="commerce-kicker">登记货源</span><h3>首发单规格资料</h3></div></header>
            <form method="post" action="/workspace/commerce/supplies" data-submit-loading data-loading-message="正在保存货源版本...">
                <input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>">
                <input type="hidden" name="client_request_id" value="<?= escape_html($clientRequestId) ?>">
                <div class="commerce-form-grid two"><label><span>商品名称 <b>*</b></span><input class="input" type="text" name="title" maxlength="240" required placeholder="按供货资料填写"></label><label><span>货源版本 <b>*</b></span><input class="input" type="text" name="supply_version" maxlength="120" required value="v1" placeholder="例如：2026-08-30"></label></div>
                <div class="commerce-form-grid two"><label><span>类目 <b>*</b></span><input class="input" type="text" name="category_ref" maxlength="190" required placeholder="必须与候选类目一致"></label><label><span>规格编号 <b>*</b></span><input class="input" type="text" name="sku_ref" maxlength="190" required placeholder="供应方 SKU 或商家编号"></label></div>
                <div class="commerce-form-grid two"><label><span>供货价（元） <b>*</b></span><input class="input" type="number" name="price" min="0" step="0.01" required inputmode="decimal"></label><label><span>可用库存 <b>*</b></span><input class="input" type="number" name="inventory" min="0" step="1" required inputmode="numeric"></label></div>
                <div class="commerce-form-grid two"><label><span>已确认材质 <b>*</b></span><input class="input" type="text" name="material" maxlength="300" required placeholder="不确定时不要猜测"></label><label><span>资质核对状态 <b>*</b></span><select class="input" name="qualification_status" required data-web-select data-web-select-label="资质核对状态"><option value="pending">待核对</option><option value="verified">已按当前类目要求核对</option><option value="not_required">已确认当前类目无需额外资质</option></select><small>这里记录商家对当前货源版本的核对结果；正式上架仍要经过平台预检。</small></label></div>
                <label><span>商品参考图 <b>*</b></span><input class="input" type="text" name="reference_url" inputmode="url" maxlength="1000" required placeholder="HTTPS 图片地址，或填写当前站内 /storage/... 路径"><small>必须拥有使用授权，商品主体、包装和文字应完整可见。</small></label>
                <div class="commerce-form-grid three"><label><span>运费模板 <b>*</b></span><input class="input" type="text" name="freight_template_ref" maxlength="190" required></label><label><span>发货地 <b>*</b></span><input class="input" type="text" name="ship_from" maxlength="190" required></label><label><span>售后规则 <b>*</b></span><input class="input" type="text" name="after_sales" maxlength="300" required></label></div>
                <label class="commerce-confirm-check"><input type="checkbox" name="usage_authorized" value="1" required><span><strong>我确认有权使用这张商品图</strong><small>图片授权将随货源版本保存；未确认时不能进入商品资料。</small></span></label>
                <button class="button primary commerce-form-submit" type="submit"><i data-lucide="save"></i><span>保存货源版本</span></button>
            </form>
        </section>

        <section class="commerce-panel commerce-supply-list-panel">
            <header><div><span class="commerce-kicker">货源库</span><h3>全部货源版本</h3></div><span><?= count($supplies) ?> 个</span></header>
            <div class="commerce-inline-note"><i data-lucide="shield-check"></i><span>只有活动且资质已核对，或商家确认无需额外资质的版本，才会出现在候选匹配中。</span></div>
            <?php if ($supplies): ?><div class="commerce-card-list">
            <?php foreach ($supplies as $supply): $sku = (array) (($supply['skus'][0] ?? [])); $image = (array) (($supply['images'][0] ?? [])); ?>
                <article class="commerce-supply-card">
                    <div class="commerce-supply-visual"><?php if (!empty($image['file_url'])): ?><img src="<?= escape_html((string) $image['file_url']) ?>" alt="<?= escape_html((string) $supply['title']) ?>"><?php else: ?><i data-lucide="image"></i><?php endif; ?></div>
                    <div class="commerce-supply-copy"><div><span class="commerce-pill <?= escape_html(commerce_status_tone($supply['status'])) ?>"><?= escape_html(commerce_status_label($supply['status'])) ?></span><span class="commerce-pill <?= escape_html(commerce_status_tone($supply['qualification_status'])) ?>"><?= escape_html(commerce_status_label($supply['qualification_status'])) ?></span></div><strong><?= escape_html((string) $supply['title']) ?></strong><small><?= escape_html((string) $supply['category_ref']) ?> · <?= escape_html((string) $supply['supply_version']) ?></small><dl><div><dt>价格</dt><dd>¥<?= number_format((float) ($sku['price'] ?? 0), 2) ?></dd></div><div><dt>库存</dt><dd><?= number_format((int) ($sku['inventory'] ?? 0)) ?></dd></div><div><dt>来源</dt><dd><?= escape_html(commerce_source_label($supply['source_type'])) ?></dd></div></dl></div>
                </article>
            <?php endforeach; ?></div><?php else: ?><div class="commerce-empty"><i data-lucide="package-check"></i><strong>还没有货源版本</strong><p>先登记一份可核验、可履约并拥有图片授权的货源。</p></div><?php endif; ?>
        </section>
    </div>
</div>
<?php require __DIR__ . '/../partials/merchant_footer.php'; ?>
