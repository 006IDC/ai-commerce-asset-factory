<?php
$briefReferences = [];
if ($selectedBrief) {
    if (trim((string) ($selectedBrief['source_image_path'] ?? '')) !== '') {
        $briefReferences[] = [
            'url' => (string) $selectedBrief['source_image_path'],
            'backup_url' => (string) ($selectedBrief['source_image_backup_path'] ?? ''),
        ];
    }
    foreach (decode_json_list($selectedBrief['reference_images_json'] ?? '[]') as $record) {
        if (is_array($record) && trim((string) ($record['url'] ?? '')) !== '') {
            $briefReferences[] = $record;
        }
    }
}
$briefDraft = $briefDraft ?? [];
$selectedSellingPoints = (string) ($briefDraft['selling_points'] ?? ($selectedBrief ? implode("\n", decode_json_list($selectedBrief['selling_points'] ?? '[]')) : ''));
$defaultSelectedTypes = array_slice(['main', 'secondary', 'scene', 'feature'], 0, min(4, (int) $batchImageLimit));
$initialSuiteCount = count($defaultSelectedTypes);
$preferredRatio = (string) ($selectedBrief['preferred_image_ratio'] ?? '1:1');
$preferredRatio = isset($ratios[$preferredRatio]) ? $preferredRatio : '1:1';
$defaultPlatform = array_key_exists('douyin', $platforms) ? 'douyin' : (string) array_key_first($platforms);
$defaultLanguage = (string) array_key_first($languages);
require __DIR__ . '/../partials/merchant_header.php';
?>

<section class="suite-intro" aria-label="页面说明">
    <p>先保存商品资料，再选择图片类型与规格。每次生成前都能核对点数。</p>
    <a href="/workspace/jobs?type=suite" aria-label="查看商品套图生成记录"><i data-lucide="history"></i><span>我的作品</span></a>
</section>

<ol class="suite-progress" aria-label="套图步骤">
    <li class="<?= $selectedBrief ? 'is-done' : 'is-current' ?>"><span>1</span>商品资料</li>
    <li class="<?= $selectedBrief ? 'is-current' : '' ?>"><span>2</span>套图规格</li>
    <li><span>3</span>确认生成</li>
</ol>
<?php if (!$generationAvailable): ?><div class="creation-service-banner" role="status"><i data-lucide="info"></i><p><strong>图片生成暂不可用。</strong> 你可以先保存商品资料，稍后再提交生成。</p></div><?php endif; ?>
<div class="suite-workbench">
    <div class="suite-flow">
        <section class="suite-step suite-product-step <?= $selectedBrief ? 'is-complete' : 'is-current' ?>" aria-labelledby="suite-step-product-title" data-brief-section>
            <header class="suite-step-heading">
                <span class="suite-step-number">1</span>
                <div><h2 id="suite-step-product-title">准备商品</h2><p>上传参考图，并填写已经确认的商品资料。</p></div>
                <?php if ($selectedBrief): ?><button class="suite-edit-button" type="button" data-brief-edit><i data-lucide="pencil"></i><span>编辑</span></button><?php endif; ?>
            </header>

                <?php if ($briefs): ?>
                <label class="suite-brief-switcher"><span>当前商品</span>
                    <select class="input" data-web-select data-web-select-label="当前商品" data-brief-switch>
                        <option value="new" <?= !$selectedBrief ? 'selected' : '' ?>>新建商品</option>
                        <?php foreach ($briefs as $brief): ?>
                            <option value="<?= (int) $brief['id'] ?>" <?= (int) $brief['id'] === $selectedBriefId ? 'selected' : '' ?>><?= escape_html((string) $brief['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <?php endif; ?>
            <?php if ($selectedBrief): ?>
            <div class="suite-product-complete" data-brief-complete <?= $briefDraft ? 'hidden' : '' ?>>
                <img src="<?= escape_html((string) $selectedBrief['source_image_path']) ?>" data-fallback="<?= escape_html((string) ($selectedBrief['source_image_backup_path'] ?? '')) ?>" alt="<?= escape_html((string) $selectedBrief['name']) ?>">
                <div><strong><?= escape_html((string) $selectedBrief['name']) ?></strong><span><?= escape_html((string) $selectedBrief['category']) ?> · <?= count($briefReferences) ?> 张参考图</span></div>
                <span class="suite-complete-mark"><i data-lucide="check"></i>已保存</span>
            </div>
            <?php endif; ?>

            <div class="suite-product-editor" data-brief-editor <?= $selectedBrief && !$briefDraft ? 'hidden' : '' ?>>


                <?php if ($briefDraft): ?><p class="suite-draft-notice" role="status">上次未保存的文字已保留；新增参考图请重新选择。</p><?php endif; ?>
                <form method="post" action="/workspace/generate/brief" enctype="multipart/form-data" data-brief-form data-restored-draft="<?= $briefDraft ? '1' : '0' ?>" data-submit-loading data-loading-message="正在保存商品资料...">
                    <input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>">
                    <input type="hidden" name="brief_id" value="<?= (int) $selectedBriefId ?>">

                    <div class="suite-reference-area" data-reference-area data-saved-reference-count="<?= count($briefReferences) ?>">
                        <div class="suite-field-heading"><span>商品参考图 <b>*</b></span><small>1–6 张，主体、包装和文字需完整可见</small></div>
                        <?php if ($briefReferences): ?>
                        <div class="suite-reference-grid" data-existing-reference-grid>
                            <?php foreach ($briefReferences as $index => $reference): ?>
                            <div class="suite-reference-card" data-existing-reference>
                                <img src="<?= escape_html((string) $reference['url']) ?>" data-fallback="<?= escape_html((string) ($reference['backup_url'] ?? '')) ?>" alt="已保存商品参考图 <?= $index + 1 ?>">
                                <input class="suite-visually-hidden" type="checkbox" name="remove_reference_indexes[]" value="<?= $index ?>" data-existing-reference-remove>
                                <button type="button" data-existing-reference-toggle aria-pressed="false" aria-label="移除已保存参考图 <?= $index + 1 ?>"><i data-lucide="x"></i></button>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                        <div class="suite-reference-preview" data-reference-preview aria-live="polite"></div>
                        <label class="suite-reference-upload" data-reference-dropzone>
                            <input type="file" name="reference_images[]" accept="image/jpeg,image/png,image/webp" multiple data-reference-input>
                            <span class="suite-upload-icon"><i data-lucide="image-plus"></i></span>
                            <span><strong><?= $briefReferences ? '添加参考图' : '选择商品参考图' ?></strong><small>JPG、PNG 或 WebP，单张不超过 24MB</small></span>
                        </label>
                        <output class="suite-file-summary" data-reference-summary><?= $briefReferences ? '已保存 ' . count($briefReferences) . ' 张' : '尚未选择图片' ?></output>
                    </div>

                    <div class="form-grid two suite-product-fields">
                        <label><span>商品名称 <b>*</b></span><input class="input" type="text" name="name" required minlength="2" maxlength="160" value="<?= escape_html((string) ($briefDraft['name'] ?? $selectedBrief['name'] ?? '')) ?>" placeholder="例如：米白色便携榨汁杯"></label>
                        <label><span>商品类目</span><input class="input" type="text" name="category" maxlength="100" value="<?= escape_html((string) ($briefDraft['category'] ?? $selectedBrief['category'] ?? '')) ?>" placeholder="例如：厨房小家电"></label>
                    </div>
                    <label class="suite-facts-field"><span>已确认商品事实 <b>*</b></span><textarea class="input" name="confirmed_facts" required maxlength="4000" rows="4" placeholder="例如：杯体容量、已确认材质、颜色、结构、包装和功能。不确定的内容不要填写。"><?= escape_html((string) ($briefDraft['confirmed_facts'] ?? $selectedBrief['product_description'] ?? '')) ?></textarea><small>这是生成图片的事实边界，系统不会补写未知参数、材质或功效。</small></label>

                    <details class="suite-optional" <?= $selectedSellingPoints !== '' ? 'open' : '' ?>>
                        <summary><span><i data-lucide="plus-circle"></i>希望突出的真实卖点（可选）</span><i data-lucide="chevron-down"></i></summary>
                        <label><span class="suite-visually-hidden">希望突出的真实卖点</span><textarea class="input" name="selling_points" maxlength="1600" rows="3" placeholder="每行一个卖点，只填写真实且可以确认的内容。"><?= escape_html($selectedSellingPoints) ?></textarea></label>
                    </details>

                    <div class="suite-save-row">
                        <button class="button <?= $selectedBrief ? '' : 'primary' ?>" type="submit"><i data-lucide="save"></i><span>保存并继续</span></button>
                        <small>保存商品资料不会生成图片，也不会扣除点数。</small>
                    </div>
                </form>
            </div>
        </section>

        <?php if ($selectedBrief): ?>
        <section class="suite-step suite-settings-step <?= $selectedBrief ? 'is-current' : 'is-locked' ?>" aria-labelledby="suite-step-settings-title">
            <header class="suite-step-heading">
                <span class="suite-step-number">2</span>
                <div><h2 id="suite-step-settings-title" tabindex="-1">选择套图</h2><p>选择投放规格和本次要生成的图片。</p></div>
            </header>

            <?php if (!$selectedBrief): ?>
                <div class="suite-step-locked"><i data-lucide="lock-keyhole"></i><span>先保存商品资料，再选择套图内容。</span></div>
            <?php else: ?>
            <form id="suite-generation-form" method="post" action="/workspace/generate" data-suite-form data-unit-price="<?= (int) $unitPrice ?>" data-batch-limit="<?= (int) $batchImageLimit ?>" data-generation-available="<?= $generationAvailable ? '1' : '0' ?>" data-submit-loading data-loading-message="正在提交商品套图...">
                <input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>">
                <input type="hidden" name="brief_id" value="<?= (int) $selectedBriefId ?>">
                <input type="hidden" name="client_submission_id" value="" data-submission-id>

                <fieldset class="suite-target-fields">
                    <legend>用途与规格</legend>
                    <div class="form-grid three">
                        <label><span>投放平台</span><select class="input" name="platform" data-web-select data-web-select-label="投放平台" data-suite-platform><?php foreach ($platforms as $value => $label): ?><option value="<?= escape_html($value) ?>" <?= $value === $defaultPlatform ? 'selected' : '' ?>><?= escape_html($label) ?></option><?php endforeach; ?></select></label>
                        <label><span>画面语言</span><select class="input" name="language" data-web-select data-web-select-label="画面语言" data-suite-language><?php foreach ($languages as $value => $label): ?><option value="<?= escape_html($value) ?>" <?= $value === $defaultLanguage ? 'selected' : '' ?>><?= escape_html($label) ?></option><?php endforeach; ?></select></label>
                        <label><span>统一画幅</span><select class="input" name="image_ratio" data-web-select data-web-select-label="统一画幅" data-suite-ratio><?php foreach ($ratios as $value => $option): if (!in_array($value, ['1:1', '4:5', '3:4', '16:9', '9:16'], true)) { continue; } ?><option value="<?= escape_html($value) ?>" <?= $preferredRatio === $value ? 'selected' : '' ?>><?= escape_html((string) $option['label']) ?> · <?= (int) $option['width'] ?>×<?= (int) $option['height'] ?></option><?php endforeach; ?></select></label>
                    </div>
                </fieldset>

                <fieldset class="suite-type-fieldset">
                    <legend>要生成哪些图片</legend>
                    <div class="suite-type-list">
                        <?php foreach ($suiteAssetTypes as $type => $option): $selected = in_array($type, $defaultSelectedTypes, true); ?>
                        <div class="suite-type-row <?= $selected ? 'is-selected' : '' ?>" data-suite-type>
                            <label class="suite-type-choice">
                                <input type="checkbox" name="asset_types[]" value="<?= escape_html($type) ?>" <?= $selected ? 'checked' : '' ?> data-suite-type-check>
                                <span><strong><?= escape_html((string) $option['label']) ?></strong><small><?= escape_html((string) $option['hint']) ?></small></span>
                            </label>
                            <div class="suite-quantity-stepper" aria-label="<?= escape_html((string) $option['label']) ?>张数">
                                <button type="button" data-suite-quantity-decrease aria-label="减少<?= escape_html((string) $option['label']) ?>张数"><i data-lucide="minus"></i></button>
                                <input type="hidden" name="asset_quantities[<?= escape_html($type) ?>]" value="1" data-suite-quantity data-min="1" data-max="4">
                                <output data-suite-quantity-output>1</output>
                                <button type="button" data-suite-quantity-increase aria-label="增加<?= escape_html((string) $option['label']) ?>张数"><i data-lucide="plus"></i></button>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <p class="suite-limit-note" id="suite-limit-note" data-suite-limit-note>单次最多生成 <?= (int) $batchImageLimit ?> 张；如超过限制，请减少图片类型或张数。</p>
                </fieldset>

                <label class="suite-task-brief"><span>本次补充要求（可选）</span><textarea class="input" name="task_brief" maxlength="1200" rows="4" placeholder="例如：整体使用低饱和暖色背景，主图不加文字，场景图突出便携使用。"></textarea><small>这里只写本次创意方向，不要重复商品事实。</small></label>
            </form>
            <?php endif; ?>
        </section>
        <?php endif; ?>
    </div>

    <?php if ($selectedBrief): ?>
    <aside class="suite-generation-summary <?= !$selectedBrief ? 'is-locked' : (!$generationAvailable ? 'is-unavailable' : '') ?>" aria-labelledby="suite-summary-title">
        <div class="suite-summary-heading"><span class="suite-step-number">3</span><div><h2 id="suite-summary-title">确认生成</h2><p>核对本次任务后提交</p></div></div>
        <?php if ($selectedBrief): ?>
        <div class="suite-summary-product">
            <img src="<?= escape_html((string) $selectedBrief['source_image_path']) ?>" data-fallback="<?= escape_html((string) ($selectedBrief['source_image_backup_path'] ?? '')) ?>" alt="<?= escape_html((string) $selectedBrief['name']) ?>">
            <div><small>当前商品</small><strong><?= escape_html((string) $selectedBrief['name']) ?></strong></div>
        </div>
        <dl class="suite-summary-specs">
            <div><dt>平台</dt><dd data-summary-platform><?= escape_html((string) ($platforms[$defaultPlatform] ?? '')) ?></dd></div>
            <div><dt>语言</dt><dd data-summary-language><?= escape_html((string) ($languages[$defaultLanguage] ?? '')) ?></dd></div>
            <div><dt>画幅</dt><dd data-summary-ratio><?= escape_html((string) ($ratios[$preferredRatio]['label'] ?? $preferredRatio)) ?></dd></div>
        </dl>
        <div class="suite-summary-types"><span>已选图片</span><strong data-summary-types><?= escape_html(implode('、', array_map(static fn (string $type): string => (string) ($suiteAssetTypes[$type]['label'] ?? $type), $defaultSelectedTypes))) ?></strong></div>
        <div class="suite-summary-credits">
            <div><span>预计消耗</span><strong><b data-suite-cost><?= $initialSuiteCount * (int) $unitPrice ?></b> 点</strong></div>
            <small>当前可用 <?= number_format((int) ($merchant['credit_balance'] ?? 0)) ?> 点</small>
        </div>
        <p class="suite-submit-reason" id="suite-submit-reason" data-suite-submit-reason role="status"><?= $generationAvailable ? '实际只按成功结果结算。' : '图片生成暂不可用，请稍后再试。' ?></p>
        <button class="button primary suite-submit-button" type="submit" form="suite-generation-form" data-suite-submit aria-describedby="suite-submit-reason" <?= $generationAvailable ? '' : 'disabled' ?>><i data-lucide="sparkles"></i><span data-suite-submit-label>生成 <?= $initialSuiteCount ?> 张图片</span></button>
        <span class="suite-mobile-total"><strong data-suite-count><?= $initialSuiteCount ?></strong> 张 · <b data-suite-mobile-cost><?= $initialSuiteCount * (int) $unitPrice ?></b> 点</span>
        <?php else: ?>
        <div class="suite-summary-empty"><i data-lucide="package-plus"></i><span>保存商品资料后，这里会显示本次生成内容和点数。</span></div>
        <p class="suite-submit-reason">请先完成第 1 步。</p>
        <button class="button suite-submit-button" type="button" disabled><i data-lucide="sparkles"></i><span>先保存商品资料</span></button>
        <?php endif; ?>
    </aside>
    <?php else: ?>
    <aside class="suite-start-guide" aria-label="准备提示"><span class="suite-guide-icon"><i data-lucide="package-check"></i></span><h2>存好资料，下次接着做</h2><p>商品参考图和确认的信息会保留，之后可以直接复用。</p><ol><li><strong>上传参考图</strong><span>主体清楚，包装与文字完整。</span></li><li><strong>填写商品事实</strong><span>只写已确认的材质、规格与功能。</span></li><li><strong>选择套图并核对费用</strong><span>保存资料不会生成图片或扣点。</span></li></ol></aside>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../partials/merchant_footer.php'; ?>
