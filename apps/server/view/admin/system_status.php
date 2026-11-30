<?php require __DIR__ . '/../partials/admin_header.php'; ?>
<div class="page-actions">
    <div>
        <p class="eyebrow">系统</p>
        <h2>系统状态</h2>
        <p>用业务影响说明各组件状态；需要工程排查时再进入高级页面。</p>
    </div>
    <a class="button" href="/admin/system-status"><i data-lucide="refresh-cw"></i><span>重新检查</span></a>
</div>
<section class="stats-grid">
    <article class="stat green"><small>运行正常</small><strong><?= (int)$data['healthy'] ?></strong><span>核心与辅助服务</span></article>
    <article class="stat <?= (int)$data['attention'] > 0 ? 'amber' : '' ?>"><small>需要处理</small><strong><?= (int)$data['attention'] ?></strong><span>会影响部分业务</span></article>
    <article class="stat"><small>检查时间</small><strong class="stat-time"><?= escape_html((string)$data['checked_at']) ?></strong><span>页面打开时实时检查</span></article>
</section>
<section class="system-status-grid">
    <?php foreach ($data['services'] as $service): ?>
        <article class="panel system-status-card <?= escape_html((string)$service['status']) ?>">
            <header class="system-status-card-header">
                <span class="system-status-card-icon" aria-hidden="true"><i data-lucide="<?= (string)$service['status'] === 'ready' ? 'circle-check' : ((string)$service['status'] === 'disabled' ? 'circle-minus' : 'triangle-alert') ?>"></i></span>
                <div class="system-status-card-heading">
                    <h3><?= escape_html((string)$service['name']) ?></h3>
                    <strong><?= escape_html((string)$service['label']) ?></strong>
                </div>
            </header>
            <p class="system-status-card-message"><?= escape_html((string)$service['message']) ?></p>
            <div class="system-status-card-impact"><small>业务影响</small><span><?= escape_html((string)$service['impact']) ?></span></div>
            <?php if ($service['href']): ?><footer class="system-status-card-footer"><a class="button small" href="<?= escape_html((string)$service['href']) ?>"><?= escape_html((string) ($service['action_label'] ?? '查看配置')) ?></a></footer><?php endif; ?>
        </article>
    <?php endforeach; ?>
</section>
<details class="panel system-status-diagnostics">
    <summary class="system-status-diagnostics-summary">
        <span class="system-status-diagnostics-copy"><strong>高级诊断</strong><small>运行状态、配置检查和操作记录，仅在排查故障时使用</small></span>
        <i class="system-status-diagnostics-chevron" data-lucide="chevron-down" aria-hidden="true"></i>
    </summary>
    <div class="system-status-diagnostics-actions"><a class="button" href="/admin/worker">运行组件</a><a class="button" href="/admin/configuration-audit">配置状态</a><a class="button" href="/admin/audit">操作日志</a></div>
</details>
<?php require __DIR__ . '/../partials/admin_footer.php'; ?>
