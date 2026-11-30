<?php require __DIR__ . '/../partials/merchant_header.php'; ?>
<div class="commerce-workbench">
    <section class="commerce-page-intro">
        <div><span class="commerce-eyebrow">数据接入</span><h2>连接官方店铺，或导入有权使用的选品数据</h2><p>登录 Studio 不等于授权抖店。官方授权与商家文件是两条独立来源，文件数据不能用于平台发布。</p></div>
    </section>

    <div class="commerce-split commerce-split--connection">
        <section class="commerce-panel commerce-connection-readiness">
            <header><div><span class="commerce-kicker">授权条件</span><h3><?= ($configuration['authorization_ready'] ?? false) ? '等待开通店铺连接' : '店铺连接暂未开放' ?></h3></div><span class="commerce-pill <?= ($configuration['authorization_ready'] ?? false) ? 'success' : 'warning' ?>"><?= ($configuration['authorization_ready'] ?? false) ? '待开通' : '尚未开放' ?></span></header>
            <?php if (!($configuration['authorization_ready'] ?? false)): ?>
                <p>店铺连接暂未开放，请稍后再查看开通状态。你可以先导入有权使用的选品数据。</p>
            <?php else: ?>
                <p>店铺连接尚未开放。当前可先导入有权使用的选品数据；开通后可在这里连接店铺。</p>
                <div class="commerce-inline-note"><i data-lucide="badge-check"></i><span>连接店铺不会自动提交商品；每件商品仍需你确认上架。</span></div>
            <?php endif; ?>
        </section>
        <aside class="commerce-panel commerce-boundary-card">
            <span class="commerce-kicker">安全边界</span><h3>授权后系统可以做什么</h3>
            <ul><li>读取已获许可的店铺经营数据</li><li>按计划生成有来源的候选机会</li><li>店铺授权失效后，使用该店铺数据的任务会暂停；重新授权后再继续。</li><li>每个商品仍由商家最终确认上架</li></ul>
        </aside>
    </div>

    <section class="commerce-panel commerce-import-panel">
        <header><div><span class="commerce-kicker">文件导入</span><h3>导入商家授权的选品数据</h3></div><span class="commerce-pill neutral">只读</span></header>
        <div class="commerce-import-layout">
            <form method="post" action="/workspace/commerce/connections/import-selection-data" enctype="multipart/form-data" data-submit-loading data-loading-message="正在校验并导入数据...">
                <input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>">
                <label><span>数据来源说明 <b>*</b></span><input class="input" type="text" name="source_label" maxlength="160" required placeholder="例如：商家有权使用的类目机会整理数据"><small>写清数据来自哪里，不要填写账号、密码、授权密钥等敏感信息。</small></label>
                <label><span>统计与评分口径 <b>*</b></span><textarea class="input" name="methodology" maxlength="500" rows="3" required placeholder="说明需求、竞争空间和店铺匹配度三项评分如何得到"></textarea></label>
                <label class="commerce-file-field"><span>Studio 规范 CSV <b>*</b></span><input class="input" type="file" name="selection_file" accept=".csv,text/csv" required><small>UTF-8 编码，最多 2MB、200 条；原文件不会长期保存。</small></label>
                <label class="commerce-consent"><input type="checkbox" name="authorization_confirmed" value="1" required><span>我确认有权使用并交由 Studio 处理这份数据，且评分和时间范围真实可追溯。</span></label>
                <div class="commerce-form-actions"><a class="button subtle" href="/workspace/commerce/connections/selection-template"><i data-lucide="download"></i>下载空白模板</a><button class="button primary" type="submit"><i data-lucide="file-up"></i>校验并导入</button></div>
            </form>
            <aside class="commerce-import-guide">
                <strong>模板填写规则</strong>
                <ol><li>逐行确认类目是否可经营，只填写“是”或“否”。</li><li>三项评分均填写 0–100。</li><li>时间使用北京时间，例如 2026-08-30 10:00:00。</li><li>每个记录编号在文件内唯一。</li><li>导入后仍需建立选品计划并人工核对候选。</li></ol>
                <p>文件仅用于选品，不会自动读取抖店罗盘数据，也不会建立店铺授权。</p>
            </aside>
        </div>
        <?php if ($fileImports): ?><div class="commerce-import-history"><h4>最近导入</h4><?php foreach ($fileImports as $import): ?><div><span class="commerce-pill <?= escape_html(commerce_status_tone($import['status'])) ?>"><?= escape_html(commerce_status_label($import['status'])) ?></span><strong><?= escape_html((string) $import['source_label']) ?></strong><small><?= (int) $import['record_count'] ?> 条 · <?= escape_html((string) ($import['finished_at'] ?: $import['created_at'])) ?></small></div><?php endforeach; ?></div><?php endif; ?>
    </section>

    <section class="commerce-panel commerce-record-section">
        <header><div><span class="commerce-kicker">已登记来源</span><h3>连接与数据源状态</h3></div><span><?= count($connections) ?> 个</span></header>
        <?php if ($connections): ?>
        <div class="commerce-card-list">
            <?php foreach ($connections as $connection): ?>
            <article class="commerce-record-card">
                <?php
                    $isFileSource = (string) ($connection['platform'] ?? '') === 'merchant_file';
                    $connectionStatus = (string) ($connection['status'] ?? '');
                    $connectionHint = match ($connectionStatus) {
                        'refresh_required' => '授权即将到期，刷新完成前已暂停新任务',
                        'expired' => '授权已过期，请重新连接店铺',
                        'permission_changed' => '店铺权限已变化，请重新核验并授权',
                        'revoked' => '连接已解除，不再同步或提交商品',
                        'error' => '连接异常，请重新检查授权',
                        default => $connection['last_synced_at']
                            ? ($isFileSource ? '最近导入 ' : '最近同步 ') . (string) $connection['last_synced_at']
                            : '尚未完成数据同步',
                    };
                ?>
                <div class="commerce-record-main"><span class="commerce-record-icon"><i data-lucide="<?= $isFileSource ? 'file-spreadsheet' : 'store' ?>"></i></span><div><strong><?= escape_html((string) ($connection['shop_name'] ?: '待完成授权的店铺')) ?></strong><small><?= $isFileSource ? '商家授权文件 · 仅用于选品' : '抖音电商' . ($connection['external_shop_id'] ? ' · 店铺尾号 ' . escape_html(substr((string) $connection['external_shop_id'], -4)) : '') ?></small></div></div>
                <div class="commerce-record-meta"><span class="commerce-pill <?= escape_html(commerce_status_tone($connectionStatus)) ?>"><?= escape_html(commerce_status_label($connectionStatus)) ?></span><small><?= escape_html($connectionHint) ?></small></div>
            </article>
            <?php endforeach; ?>
        </div>
        <?php else: ?><div class="commerce-empty"><i data-lucide="store"></i><strong>还没有数据来源</strong><p>可以先导入有权使用的规范文件；连接抖店功能暂未开放。</p></div><?php endif; ?>
    </section>
</div>
<?php require __DIR__ . '/../partials/merchant_footer.php'; ?>
