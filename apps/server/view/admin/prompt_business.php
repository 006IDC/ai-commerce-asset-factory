<?php require __DIR__ . '/../partials/admin_header.php'; ?>
<?php
$product = (array) $business['product'];
$visiblePrompts = (array) ($business['visible_prompts'] ?? []);
$selectedPrompt = (array) ($business['selected_prompt'] ?? []);
$selectedPromptId = (int) ($selectedPrompt['id'] ?? 0);
$content = trim((string) ($selectedPrompt['content'] ?? ''));
?>
<div class="page-actions">
    <div><p class="eyebrow">提示词模板</p><h2><?= escape_html((string) $product['display_name']) ?></h2><p>这里维护生成请求直接使用的完整提示词模板。</p></div>
</div>
<section class="prompt-management-workbench">
    <aside class="prompt-business-navigation" aria-label="提示词业务">
        <header><strong>业务模板</strong><small>选择要维护的生成业务</small></header>
        <form class="prompt-business-select" method="get" action="/admin/prompts">
            <label for="prompt-business-product">当前业务</label>
            <select class="input" id="prompt-business-product" name="product" data-web-select data-web-select-label="当前业务" onchange="this.form.requestSubmit()">
                <?php foreach ((array) ($data['businesses'] ?? []) as $businessItem): ?>
                <option value="<?= escape_html((string) $businessItem['code']) ?>" <?= (string) $businessItem['code'] === (string) $product['code'] ? 'selected' : '' ?>><?= escape_html((string) $businessItem['name']) ?> · <?= (int) $businessItem['prompt_count'] ?> 个模板</option>
                <?php endforeach; ?>
            </select>
        </form>
        <nav>
            <?php foreach ((array) ($data['businesses'] ?? []) as $businessItem): $isCurrent = (string) $businessItem['code'] === (string) $product['code']; ?>
            <a class="<?= $isCurrent ? 'active' : '' ?>" href="/admin/prompts?product=<?= rawurlencode((string) $businessItem['code']) ?>" <?= $isCurrent ? 'aria-current="page"' : '' ?>>
                <span><strong><?= escape_html((string) $businessItem['name']) ?></strong><small><?= (int) $businessItem['prompt_count'] ?> 个完整模板</small></span>
                <i data-lucide="chevron-right"></i>
            </a>
            <?php endforeach; ?>
        </nav>
    </aside>

    <div class="prompt-editor-workspace">
        <aside class="prompt-template-navigation" aria-label="<?= escape_html((string) $product['display_name']) ?>模板">
            <header><strong>完整模板</strong><small><?= count($visiblePrompts) ?> 个生成任务</small></header>
            <form class="prompt-template-select" method="get" action="/admin/prompts">
                <input type="hidden" name="product" value="<?= escape_html((string) $product['code']) ?>">
                <label for="prompt-template-id">当前模板</label>
                <select class="input" id="prompt-template-id" name="template" data-web-select data-web-select-label="当前模板" onchange="this.form.requestSubmit()">
                    <?php foreach ($visiblePrompts as $prompt): ?><option value="<?= (int) $prompt['id'] ?>" <?= (int) $prompt['id'] === $selectedPromptId ? 'selected' : '' ?>><?= escape_html((string) $prompt['name']) ?></option><?php endforeach; ?>
                </select>
            </form>
            <nav>
                <?php foreach ($visiblePrompts as $prompt): $isSelected = (int) $prompt['id'] === $selectedPromptId; ?>
                <a class="<?= $isSelected ? 'active' : '' ?>" href="/admin/prompts?product=<?= rawurlencode((string) $product['code']) ?>&amp;template=<?= (int) $prompt['id'] ?>" <?= $isSelected ? 'aria-current="page"' : '' ?>>
                    <span><strong><?= escape_html((string) $prompt['name']) ?></strong><small><?= escape_html((string) $prompt['impact_scope']) ?></small></span><i data-lucide="chevron-right"></i>
                </a>
                <?php endforeach; ?>
            </nav>
        </aside>

        <?php if ($selectedPrompt): ?>
        <article class="prompt-inline-editor" id="prompt-template-<?= $selectedPromptId ?>">
            <header>
                <div><strong><?= escape_html((string) $selectedPrompt['name']) ?></strong><small><?= escape_html(chinese_sentence((string) $selectedPrompt['display_description'])) ?> 影响范围：<?= escape_html(chinese_sentence((string) $selectedPrompt['impact_scope'])) ?></small></div>
                <span class="badge completed"><?= escape_html((string) $selectedPrompt['display_status']) ?></span>
            </header>
            <form method="post" action="/admin/prompts/core/<?= rawurlencode((string) $product['code']) ?>/<?= $selectedPromptId ?>" data-prompt-editor-form>
                <input type="hidden" name="_token" value="<?= escape_html((string) $csrfToken) ?>">
                <div class="prompt-editor-body">
                    <div class="prompt-content-heading"><label for="core-prompt-content">模板正文</label><span><?= mb_strlen($content) ?> / 20000</span></div>
                    <textarea class="input prompt-content-input" id="core-prompt-content" name="content" maxlength="20000" required data-prompt-editor-content><?= escape_html($content) ?></textarea>
                </div>
                <footer class="prompt-editor-actions">
                    <span class="prompt-save-state" data-prompt-save-state><i data-lucide="circle-check"></i><span>已保存</span></span>
                    <div><?php if (!empty($selectedPrompt['is_system']) && !empty($selectedPrompt['is_customized'])): ?><button class="button" type="submit" formaction="/admin/prompts/<?= $selectedPromptId ?>/restore" data-confirm-message="确认恢复系统默认提示词吗？">恢复默认</button><?php endif; ?><button class="button primary" type="submit">保存模板</button></div>
                </footer>
            </form>
        </article>
        <?php else: ?><div class="empty-state">当前业务没有可编辑的提示词模板。</div><?php endif; ?>
    </div>
</section>
<?php require __DIR__ . '/../partials/admin_footer.php'; ?>
