<?php require __DIR__ . '/../partials/admin_header.php'; ?>
<div class="page-actions"><div><h2>商户侧定价</h2><p>只设置商品套图和自由创作的单张图片点数；上游成本由 Sub2API 管理。</p></div></div>
<section class="stats-grid"><article class="stat blue"><small>单张图片生成</small><strong><?= number_format((int) $configuration['imageGenerationCredits']) ?></strong><span>点数 / 张</span></article></section>
<section class="panel">
    <div class="panel-header"><div><h3>全局基础售价</h3><p>新任务在创建时锁定价格，后续修改不影响已提交任务。</p></div></div>
    <div class="panel-body"><form method="post" action="/admin/pricing/settings"><input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>"><div class="form-grid"><div class="form-field"><label for="image_generation_credits">每张图片生成费用</label><input class="input" id="image_generation_credits" name="image_generation_credits" type="number" min="0" max="1000000" step="1" value="<?= (int) $configuration['imageGenerationCredits'] ?>" required><small>商品套图和自由创作统一按实际图片张数计费。</small></div></div><div class="form-footer"><button class="button primary" type="submit">保存计费设置</button></div></form></div>
</section>
<?php require __DIR__ . '/../partials/admin_footer.php'; ?>
