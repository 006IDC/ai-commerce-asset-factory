<?php require __DIR__ . '/../partials/admin_header.php'; ?>
<div class="page-actions">
    <div><h2>配置状态</h2><p>查看哪些设置由系统管理、哪些需要人工确认，以及是否还有待清理项目。</p></div>
</div>
<section class="stats-grid panel-gap" aria-label="配置分类">
    <?php foreach ($configurationSummary as $label => $count): ?><article class="stat <?= $label === '待清理' ? 'amber' : ($label === '高级设置' ? 'blue' : 'green') ?>"><small><?= escape_html($label) ?></small><strong><?= (int) $count ?></strong><span>配置项</span></article><?php endforeach; ?>
</section>
<section class="panel panel-gap">
    <div class="panel-header"><div><h3>检查结果</h3><p>日常维护只需要关注“需要确认”和“待清理”；其他项目由系统自动管理。</p></div></div>
    <details class="asset-technical-meta"><summary>展开高级诊断信息</summary>
        <p>以下内容用于故障排查，只读展示且不会在此页面修改。当前值按数据库、环境变量、系统初始值的实际读取顺序展示，密钥始终使用掩码。</p>
        <div class="table-wrap"><table class="data-table admin-responsive-table"><thead><tr><th>配置项</th><th>使用位置</th><th>管理方式</th><th>当前来源</th><th>当前值</th><th>系统初始值</th><th>需要填写</th><th>调整时机</th><th>调整风险</th></tr></thead><tbody>
        <?php foreach ($rows as $row): ?><tr><td data-label="配置项"><code><?= escape_html((string) $row['key']) ?></code></td><td data-label="使用位置"><?= escape_html((string) $row['reader']) ?></td><td data-label="管理方式"><span class="badge"><?= escape_html(match ((string) $row['classification']) { '向导' => '需要确认', '专家' => '高级设置', '待清理' => '待清理', default => '自动管理' }) ?></span></td><td data-label="当前来源"><span class="badge <?= $row['source'] === '数据库' ? 'completed' : 'untracked' ?>"><?= escape_html((string) $row['source']) ?></span></td><td data-label="当前值"><code><?= escape_html(mb_strimwidth((string) $row['current_value'], 0, 60, '…')) ?></code></td><td data-label="系统初始值"><code><?= escape_html(mb_strimwidth((string) $row['default'], 0, 60, '…')) ?></code></td><td data-label="需要填写"><?= $row['missing'] ? '<span class="badge failed">缺失</span>' : ($row['required'] ? '是，已提供' : '否') ?></td><td data-label="调整时机"><?= escape_html((string) $row['change_frequency']) ?></td><td data-label="调整风险"><span class="badge <?= $row['risk'] === '高' ? 'failed' : '' ?>"><?= escape_html((string) $row['risk']) ?></span></td></tr><?php endforeach; ?>
        </tbody></table></div>
    </details>
</section>
<?php require __DIR__ . '/../partials/admin_footer.php'; ?>
