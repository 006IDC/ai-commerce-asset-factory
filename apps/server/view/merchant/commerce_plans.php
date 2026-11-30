<?php require __DIR__ . '/../partials/merchant_header.php'; ?>
<div class="commerce-workbench" data-commerce-plans>
    <section class="commerce-page-intro">
        <div><span class="commerce-eyebrow">选品规则</span><h2>先定义边界，再让系统找机会</h2><p>计划按版本保存。启用新版本不会改写历史候选，也不会绕过货源和资质核对。</p></div>
        <a class="button" href="/workspace/commerce/candidates"><i data-lucide="trending-up"></i><span>查看候选</span></a>
    </section>

    <?php if (!$connections): ?><section class="commerce-notice warning"><i data-lucide="store"></i><div><strong>还没有可用数据来源</strong><p>可以先导入有权使用的规范文件，或在官方能力验证完成后连接抖店。</p></div><a href="/workspace/commerce/connections">接入数据</a></section><?php endif; ?>

    <div class="commerce-plan-layout">
        <section class="commerce-panel commerce-plan-form-panel">
            <header><div><span class="commerce-kicker">建立计划</span><h3>类目、数据与候选上限</h3></div></header>
            <form method="post" action="/workspace/commerce/plans" data-submit-loading data-loading-message="正在保存计划版本...">
                <input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>">
                <input type="hidden" name="client_request_id" value="<?= escape_html($clientRequestId) ?>">
                <fieldset <?= !$connections ? 'disabled' : '' ?>>
                    <div class="commerce-form-grid two">
                        <label><span>绑定数据来源 <b>*</b></span><select class="input" name="connection_id" required data-web-select data-web-select-label="绑定数据来源"><option value="">请选择</option><?php foreach ($connections as $connection): ?><option value="<?= (int) $connection['id'] ?>"><?= escape_html((string) ($connection['shop_name'] ?: '已连接店铺')) ?><?= (string) ($connection['platform'] ?? '') === 'merchant_file' ? ' · 只读文件' : ' · 抖店' ?></option><?php endforeach; ?></select></label>
                        <label><span>计划名称 <b>*</b></span><input class="input" type="text" name="name" maxlength="160" required placeholder="例如：女装连衣裙每日机会"></label>
                    </div>
                    <?php if ($plans): ?><label><span>基于旧计划创建新版（可选）</span><select class="input" name="source_plan_id" data-web-select data-web-select-label="旧计划版本"><option value="0">建立全新计划</option><?php foreach ($plans as $plan): ?><option value="<?= (int) $plan['id'] ?>"><?= escape_html((string) $plan['name']) ?> · 第 <?= (int) $plan['version'] ?> 版</option><?php endforeach; ?></select><small>修改既有规则时请选择原计划，系统会保存为下一版。</small></label><?php endif; ?>

                    <div class="commerce-repeat-field" data-category-list>
                        <div class="commerce-field-heading"><span>目标类目 <b>*</b></span><button type="button" data-add-category><i data-lucide="plus"></i>添加类目</button></div>
                        <div data-category-rows><label class="commerce-inline-field"><span class="commerce-visually-hidden">目标类目</span><input class="input" type="text" name="category_refs[]" maxlength="190" required placeholder="填写已确认的平台类目标识或类目名称"><button type="button" data-remove-category aria-label="移除类目" disabled><i data-lucide="x"></i></button></label></div>
                        <small>首发建议只选择一个垂直类目，避免不同履约和资质规则混在一起。</small>
                    </div>

                    <fieldset class="commerce-choice-group"><legend>参与判断的数据 <b>*</b></legend>
                        <label><input type="checkbox" name="data_sources[]" value="shop_performance"><span><strong>店铺经营表现</strong><small>只有官方店铺连接同步后才有此数据</small></span></label>
                        <label><input type="checkbox" name="data_sources[]" value="category_opportunities" checked><span><strong>类目商品机会</strong><small>只接受官方或明确许可的数据</small></span></label>
                        <label><input type="checkbox" name="data_sources[]" value="industry_signals"><span><strong>行业趋势信号</strong><small>此项需要获授权的数据来源</small></span></label>
                    </fieldset>

                    <div class="commerce-form-grid two">
                        <label><span>每日最多保留</span><input class="input" type="number" name="daily_candidate_limit" min="1" max="100" value="10" required><small>超过上限的机会不会进入当日候选。</small></label>
                        <label><span>最低入选分</span><input class="input" type="number" name="minimum_score" min="0" max="100" step="1" value="60" required><small>不满足类目经营或数据授权条件的机会，不会入选。</small></label>
                    </div>

                    <details class="commerce-disclosure">
                        <summary><span><i data-lucide="sliders-horizontal"></i>评分侧重与必要条件</span><i data-lucide="chevron-down"></i></summary>
                        <div class="commerce-score-fields">
                            <label><span>市场需求</span><input type="hidden" name="feature_names[]" value="demand"><input class="input" type="number" name="feature_weights[]" min="0" step="0.05" value="0.45" required></label>
                            <label><span>竞争空间</span><input type="hidden" name="feature_names[]" value="competition_gap"><input class="input" type="number" name="feature_weights[]" min="0" step="0.05" value="0.25" required></label>
                            <label><span>店铺匹配度</span><input type="hidden" name="feature_names[]" value="store_fit"><input class="input" type="number" name="feature_weights[]" min="0" step="0.05" value="0.30" required></label>
                        </div>
                        <div class="commerce-gate-list"><label><input type="checkbox" name="required_gates[]" value="category_allowed" checked><span>类目允许经营</span></label><label><input type="checkbox" name="required_gates[]" value="data_authorized" checked><span>数据来源已获授权</span></label></div>
                    </details>

                    <button class="button primary commerce-form-submit" type="submit"><i data-lucide="save"></i><span>保存计划版本</span></button>
                </fieldset>
            </form>
        </section>

        <section class="commerce-panel commerce-plan-list-panel">
            <header><div><span class="commerce-kicker">已有计划</span><h3>版本与运行</h3></div><span><?= count($plans) ?> 个版本</span></header>
            <?php if ($plans): ?><div class="commerce-card-list">
                <?php foreach ($plans as $plan): ?>
                <article class="commerce-plan-card">
                    <div class="commerce-plan-card-head"><div><strong><?= escape_html((string) $plan['name']) ?></strong><small>第 <?= (int) $plan['version'] ?> 版 · 每日最多 <?= (int) $plan['daily_candidate_limit'] ?> 个</small></div><span class="commerce-pill <?= escape_html(commerce_status_tone($plan['status'])) ?>"><?= escape_html(commerce_status_label($plan['status'])) ?></span></div>
                    <div class="commerce-tag-row"><?php foreach ((array) $plan['category_refs'] as $category): ?><span><?= escape_html((string) $category) ?></span><?php endforeach; ?></div>
                    <p><?php foreach ((array) $plan['data_sources'] as $index => $source): ?><?= $index > 0 ? '、' : '' ?><?= escape_html(commerce_dataset_label($source)) ?><?php endforeach; ?></p>
                    <div class="commerce-card-actions">
                        <?php if ((string) $plan['status'] === 'active'): ?>
                        <form method="post" action="/workspace/commerce/plans/<?= (int) $plan['id'] ?>/run"><input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>"><button class="button" type="submit"><i data-lucide="play"></i>立即选品</button></form>
                        <form method="post" action="/workspace/commerce/plans/<?= (int) $plan['id'] ?>/pause"><input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>"><button class="button subtle" type="submit">暂停</button></form>
                        <?php else: ?><form method="post" action="/workspace/commerce/plans/<?= (int) $plan['id'] ?>/activate"><input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>"><button class="button" type="submit">启用这版</button></form><?php endif; ?>
                    </div>
                </article>
                <?php endforeach; ?>
            </div><?php else: ?><div class="commerce-empty"><i data-lucide="list-filter"></i><strong>还没有选品计划</strong><p>建立第一版后，先核对规则再启用。</p></div><?php endif; ?>

            <?php if ($runs): ?><div class="commerce-run-list"><h4>最近运行</h4><?php foreach (array_slice($runs, 0, 8) as $run): ?><div><span class="commerce-pill <?= escape_html(commerce_status_tone($run['status'])) ?>"><?= escape_html(commerce_status_label($run['status'])) ?></span><strong>形成 <?= (int) $run['candidate_count'] ?> 个候选</strong><small><?= escape_html((string) $run['updated_at']) ?></small></div><?php endforeach; ?></div><?php endif; ?>
        </section>
    </div>
</div>
<?php require __DIR__ . '/../partials/merchant_footer.php'; ?>
