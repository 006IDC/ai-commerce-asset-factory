<?php require __DIR__ . '/partials/public_header.php'; ?>
<section class="landing-hero" id="create" aria-labelledby="landing-hero-title">
    <div class="landing-container landing-hero-layout">
        <div class="landing-hero-copy">
            <span class="landing-kicker"><i data-lucide="sparkles" aria-hidden="true"></i> AI 商品套图</span>
            <h1 id="landing-hero-title">从已确认商品资料，直接得到一组电商图片</h1>
            <p>填写真实商品事实并上传 1–6 张参考图，一次创作主图、卖点图、场景图、生活方式图、细节图或功能图。</p>
            <div class="landing-hero-points" aria-label="产品特点">
                <span><i data-lucide="check" aria-hidden="true"></i>硬事实只使用你已经确认的商品资料</span>
                <span><i data-lucide="check" aria-hidden="true"></i>同一份商品简报可以持续复用和修改</span>
                <span><i data-lucide="check" aria-hidden="true"></i>按实际成功图片结算，任务和结果随时可查</span>
            </div>
            <div class="landing-secondary-path">
                <a class="landing-button secondary" href="<?= !empty($signedIn) ? '/workspace/free-create' : '/login?return_to=%2Fworkspace%2Ffree-create' ?>"><i data-lucide="wand-sparkles" aria-hidden="true"></i>进入自由创作</a>
                <span>也可以直接用文字或参考图创作单张图片</span>
            </div>
        </div>

        <form class="landing-create-console" data-guest-creation-console novalidate>
            <div class="landing-console-heading">
                <div><span class="landing-console-status"><i></i>商品套图</span><strong>添加商品参考图</strong><small>第一张作为主参考，其他图片补充侧面、细节与包装。</small></div>
                <span class="landing-console-limit">最多 6 张商品图</span>
            </div>

            <div class="landing-reference-zone" data-guest-upload-zone>
                <input id="guest-product-images" type="file" accept="image/jpeg,image/png,image/webp" multiple data-guest-image-input required>
                <label for="guest-product-images" data-guest-upload-empty>
                    <i data-lucide="image-plus" aria-hidden="true"></i>
                    <span><strong>上传商品图</strong><small>点击、拖放或粘贴 JPEG / PNG / WebP，建议包含正面与细节</small></span>
                </label>
                <div class="landing-reference-list" data-guest-upload-previews hidden aria-label="商品图片预览"></div>
            </div>

            <div class="landing-prompt-field">
                <label for="guest-brief">这次的创作要求 <span>可选</span></label>
                <textarea id="guest-brief" rows="3" maxlength="1200" data-guest-brief placeholder="例如：面向通勤新人，重点突出轻便和收纳，整体简洁高级。也可以留空，交给 AI 自动规划。"></textarea>
                <div>
                    <button type="button" data-guest-local-helper><i data-lucide="wand-sparkles" aria-hidden="true"></i><span>帮我补充</span></button>
                    <span><b data-guest-brief-count>0</b>/1200</span>
                </div>
            </div>

            <div class="landing-create-settings">
                <label><span>销售平台</span><select data-guest-platform><option value="douyin">抖音</option><option value="taobao">淘宝 / 天猫</option><option value="amazon">Amazon</option><option value="shopee">Shopee</option><option value="general">通用电商</option></select></label>
                <label><span>画面语言</span><select data-guest-language><option value="zh-CN">简体中文</option><option value="zh-TW">繁体中文</option><option value="en-US">English</option></select></label>
            </div>

            <div class="landing-console-message" data-guest-message aria-live="polite">请先添加至少一张清晰的商品图片。</div>
            <div class="landing-console-submit">
                <small>注册后需重新选择图片；创作要求、平台和语言会带入工作台。</small>
                <button class="landing-button primary" type="submit" disabled data-guest-submit><span>开始商品套图</span><i data-lucide="arrow-right" aria-hidden="true"></i></button>
            </div>
        </form>
    </div>
    <div class="landing-container landing-example-row" aria-label="上新需求示例">
        <span>常用上新方向</span>
        <?php foreach ([
            '生成适合抖音的高点击商品主图',
            '制作一套简洁高级的上架图',
            '突出商品材质、细节和核心卖点',
            '生成适合欧美用户的生活方式场景图',
        ] as $example): ?><button type="button" data-guest-example="<?= escape_html($example) ?>"><?= escape_html($example) ?></button><?php endforeach; ?>
    </div>
</section>

<section class="landing-workflow" id="workflow" aria-labelledby="landing-workflow-title">
    <div class="landing-container">
        <header class="landing-section-heading">
            <span class="landing-kicker">真实工作流程</span>
            <h2 id="landing-workflow-title">上传一次，持续生产同一件商品的视觉资产</h2>
            <p>只保留创作所需的必要步骤：商品简报、参考图、套图设置、生成结果。</p>
        </header>
        <ol class="landing-workflow-list">
            <li><b>01</b><span><strong>确认商品事实</strong><small>填写商品名称、类目、真实特征和已确认卖点。</small></span></li>
            <li><b>02</b><span><strong>上传参考图</strong><small>上传 1–6 张主体、包装、侧面或细节图，主体始终完整显示。</small></span></li>
            <li><b>03</b><span><strong>选择套图类型</strong><small>按需选择主图、卖点图、场景图、生活方式图、细节图和功能图。</small></span></li>
            <li><b>04</b><span><strong>查看与下载</strong><small>在生成记录中查看进度、失败原因、点数结算和完整结果。</small></span></li>
        </ol>
    </div>
</section>

<section class="landing-proof">
    <div class="landing-container landing-proof-grid">
        <article><i data-lucide="badge-check" aria-hidden="true"></i><strong>商品事实可控</strong><p>不从图片猜测参数、功效、认证或价格，避免把未确认信息带入画面。</p></article>
        <article><i data-lucide="layers-3" aria-hidden="true"></i><strong>整套内容直接生成</strong><p>每张图使用同一份商品资料和用户要求，分别完成主图、卖点、场景与细节表达。</p></article>
        <article><i data-lucide="shield-check" aria-hidden="true"></i><strong>结果与费用都清楚</strong><p>没有获得可用图片会明确说明原因；失败图片不计费，已预扣点数自动退回。</p></article>
    </div>
</section>

<section class="landing-pricing" id="pricing" aria-labelledby="landing-pricing-title">
    <div class="landing-container">
        <header class="landing-section-heading">
            <span class="landing-kicker">计费说明</span>
            <h2 id="landing-pricing-title">生成费用按成功结果结算</h2>
            <p>提交前展示预计点数，按实际成功结果结算；失败或未完成部分遵循现有退款规则。</p>
        </header>
        <?php if (!empty($publicPlans)): ?>
        <div class="landing-plan-grid">
            <?php foreach ($publicPlans as $plan): ?>
            <article class="landing-plan-card">
                <div><strong><?= escape_html((string) $plan['name']) ?></strong><p><?= escape_html((string) ($plan['audience_label'] ?: $plan['description'] ?: '适合持续商品创作')) ?></p></div>
                <div class="landing-plan-price"><b><?= number_format((int) $plan['price_credits']) ?></b><span>点 / <?= max(1, (int) $plan['duration_days']) ?> 天</span></div>
                <a class="landing-button secondary" href="/register?return_to=<?= rawurlencode('/workspace/plans') ?>">注册后查看</a>
            </article>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="landing-billing-principles" aria-label="生成计费原则">
            <article><i data-lucide="calculator" aria-hidden="true"></i><div><strong>提交前可见</strong><p>选好图片类型和数量后，页面会先显示预计点数。</p></div></article>
            <article><i data-lucide="badge-check" aria-hidden="true"></i><div><strong>按成功结果结算</strong><p>生成成功的结果才完成结算，未完成部分按现有规则退回。</p></div></article>
            <article><i data-lucide="wallet-cards" aria-hidden="true"></i><div><strong>账户内查看真实价格</strong><p>套餐、可用点数和各生成功能价格以当前账户展示为准。</p></div></article>
        </div>
        <div class="landing-billing-action"><p>不会在未展示预计消耗时直接开始付费生成。</p><a class="landing-button secondary" href="/login?return_to=%2Fworkspace%2Fplans">登录查看账户价格</a></div>
        <?php endif; ?>
    </div>
</section>

<section class="landing-release-band" aria-labelledby="landing-release-title">
    <div class="landing-container">
        <div>
            <span class="landing-kicker">持续发布</span>
            <h2 id="landing-release-title">当前版本 v<?= escape_html((string) $publicVersion) ?></h2>
            <p>持续完善商品套图、自由创作和生成记录体验，已发布变化会记录在版本历程中。</p>
        </div>
        <a class="landing-button secondary" href="/releases" data-release-drawer-open>查看版本历程</a>
    </div>
</section>

<dialog class="landing-release-drawer" data-release-drawer aria-labelledby="release-drawer-title">
    <div class="landing-release-drawer-header">
        <div><span class="landing-kicker">版本历程</span><h2 id="release-drawer-title">产品持续演进记录</h2><p>版本号优先，按创作工作流与管理可靠性筛选。</p></div>
        <button type="button" data-release-drawer-close aria-label="关闭版本历程"><i data-lucide="x" aria-hidden="true"></i></button>
    </div>
    <div class="landing-release-filters" role="group" aria-label="版本筛选">
        <?php foreach ($publicReleaseFilters as $value => $label): ?><button type="button" data-release-filter="<?= escape_html((string) $value) ?>" aria-pressed="<?= $value === 'latest' ? 'true' : 'false' ?>"><?= escape_html((string) $label) ?></button><?php endforeach; ?>
    </div>
    <div class="landing-release-list" data-release-list>
        <?php foreach ($publicReleases as $index => $release): ?>
        <article data-release-category="<?= escape_html((string) $release['category']) ?>" data-release-milestone="<?= !empty($release['milestone']) ? '1' : '0' ?>" data-release-latest="<?= $index < 6 ? '1' : '0' ?>"<?= $index >= 6 ? ' hidden' : '' ?>>
            <div><b>v<?= escape_html((string) $release['version']) ?></b><?php if (!empty($release['milestone'])): ?><span>里程碑</span><?php endif; ?></div>
            <h3><?= escape_html((string) $release['public_title']) ?></h3>
            <p><?= escape_html((string) $release['public_summary']) ?></p>
            <ul><?php foreach ($release['highlights'] as $highlight): ?><li><?= escape_html((string) $highlight) ?></li><?php endforeach; ?></ul>
        </article>
        <?php endforeach; ?>
    </div>
    <div class="landing-release-drawer-footer"><a href="/releases">打开完整版本页</a><button class="landing-button secondary" type="button" data-release-drawer-close>关闭</button></div>
</dialog>
<?php require __DIR__ . '/partials/public_footer.php'; ?>
