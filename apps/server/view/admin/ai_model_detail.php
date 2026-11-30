<?php require __DIR__ . '/../partials/admin_header.php'; ?>
<?php
$sourceVisible = !empty($model['source_visible']);
$relations = array_values(array_filter(
    (array) ($model['capability_relations'] ?? []),
    static fn (array $row): bool => \app\service\AiCapability::exists((string) ($row['capability_code'] ?? ''))
));
?>
<div class="page-actions">
    <div>
        <p class="eyebrow">Sub2API 模型目录</p>
        <h2><?= escape_html((string) $model['display_name']) ?></h2>
        <div class="badge-row">
            <span class="badge <?= $sourceVisible ? 'completed' : 'disabled' ?>"><?= $sourceVisible ? '目录可见' : '已离开目录' ?></span>
            <span class="badge <?= (int) $model['enabled'] === 1 ? 'active' : 'disabled' ?>"><?= (int) $model['enabled'] === 1 ? '允许分配' : '暂停分配' ?></span>
        </div>
    </div>
    <a class="button" href="/admin/ai-settings?tab=pool"><i data-lucide="arrow-left"></i><span>返回模型池</span></a>
</div>

<section class="ai-model-detail-grid">
    <article class="panel">
        <div class="panel-header"><div><h3>业务信息</h3><p>这里只维护 Studio 内的展示与分配，不修改 Sub2API 上游账户。</p></div></div>
        <form method="post" action="/admin/ai-models/<?= (int) $model['id'] ?>" class="form-grid">
            <input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>">
            <label class="form-field"><span>模型名称</span><input class="input" name="display_name" maxlength="160" value="<?= escape_html((string) $model['display_name']) ?>" required></label>
            <label class="form-field"><span>提供方</span><input class="input" name="provider" maxlength="80" value="<?= escape_html((string) ($model['provider'] ?? '')) ?>"></label>
            <label class="form-field full"><span>业务说明</span><input class="input" name="merchant_description" maxlength="180" value="<?= escape_html((string) ($model['limits']['merchant_description'] ?? '')) ?>"></label>
            <label class="form-field"><span>最低套餐等级</span><input class="input" type="number" min="0" max="999" name="minimum_tier" value="<?= (int) ($model['limits']['minimum_tier'] ?? 0) ?>"></label>
            <label class="form-field"><span>显示顺序</span><input class="input" type="number" min="0" max="100000" name="sort_order" value="<?= (int) $model['sort_order'] ?>"></label>
            <label class="form-toggle full"><input type="checkbox" name="enabled" value="1" <?= (int) $model['enabled'] === 1 ? 'checked' : '' ?>><span>允许进入功能分配</span></label>
            <div class="button-row full"><button class="button primary" type="submit">保存业务信息</button></div>
        </form>
    </article>

    <article class="panel">
        <div class="panel-header"><div><h3>可分配能力</h3><p>当前垂直版只保留文本审核、图片审核、图片生成和参考图生成。</p></div></div>
        <div class="badge-row">
            <?php foreach ($relations as $relation): ?><span class="badge untracked"><?= escape_html(\app\service\AiCapability::label((string) $relation['capability_code'])) ?></span><?php endforeach; ?>
            <?php if (!$relations): ?><span class="muted">暂无可分配能力</span><?php endif; ?>
        </div>
        <p class="muted">真实安全检查在“安全设置”执行；生成链路通过一个受控业务样本验收。</p>
    </article>
</section>
<?php require __DIR__ . '/../partials/admin_footer.php'; ?>
