<?php require __DIR__ . '/../partials/merchant_header.php'; ?>
<?php
$pageUrl = static function (int $targetPage) use ($status, $type, $period): string {
    $query = array_filter([
        'status' => $status ?: null,
        'type' => $type ?: null,
        'period' => $period ?: null,
        'page' => $targetPage > 1 ? $targetPage : null,
    ], static fn (mixed $value): bool => $value !== null && $value !== '');
    return '/workspace/jobs' . ($query ? '?' . http_build_query($query) : '');
};
$hasFilters = $status !== '' || $type !== '' || $period !== '';
$filterCount = ($type !== '' ? 1 : 0) + ($period !== '' ? 1 : 0);
?>

<section class="task-page-intro" aria-label="页面说明">
    <p>查看图片、视频和创作进度。</p>
    <div class="task-create-actions"><a class="button" href="/workspace/free-create">自由创作</a><a class="button" href="/workspace/video">新建视频</a><a class="button primary" href="/workspace/generate" aria-label="新建商品套图"><i data-lucide="plus"></i><span>新建套图</span></a></div>
</section>

<nav class="task-center-tabs" aria-label="任务状态">
    <?php foreach ([
        '' => ['全部', $statusCounts['all']],
        'processing' => ['处理中', $statusCounts['processing']],
        'completed' => ['已完成', $statusCounts['completed']],
        'attention' => ['需处理', $statusCounts['attention']],
    ] as $value => [$label, $count]): ?>
        <?php $query = array_filter(['status' => $value ?: null, 'type' => $type ?: null, 'period' => $period ?: null]); ?>
        <a class="<?= $status === $value ? 'active' : '' ?>" href="/workspace/jobs<?= $query ? '?' . escape_html(http_build_query($query)) : '' ?>"><span><?= escape_html($label) ?></span><b><?= (int) $count ?></b></a>
    <?php endforeach; ?>
</nav>

<details class="task-filter-drawer" data-task-filter-drawer open>
    <summary><span><i data-lucide="sliders-horizontal"></i>筛选<?= $filterCount > 0 ? '（' . $filterCount . '）' : '' ?></span><i data-lucide="chevron-down"></i></summary>
    <form class="task-center-filters" method="get" action="/workspace/jobs">
        <?php if ($status !== ''): ?><input type="hidden" name="status" value="<?= escape_html($status) ?>"><?php endif; ?>
        <label><span>创作类型</span><select class="input" name="type" data-web-select data-web-select-label="创作类型"><option value="">全部类型</option><option value="suite" <?= $type === 'suite' ? 'selected' : '' ?>>商品套图</option><option value="free" <?= $type === 'free' ? 'selected' : '' ?>>自由创作</option><option value="video" <?= $type === 'video' ? 'selected' : '' ?>>视频创作</option><option value="legacy" <?= $type === 'legacy' ? 'selected' : '' ?>>历史结果</option></select></label>
        <label><span>创建时间</span><select class="input" name="period" data-web-select data-web-select-label="创建时间"><option value="">全部时间</option><option value="today" <?= $period === 'today' ? 'selected' : '' ?>>今天</option><option value="7d" <?= $period === '7d' ? 'selected' : '' ?>>最近 7 天</option><option value="30d" <?= $period === '30d' ? 'selected' : '' ?>>最近 30 天</option></select></label>
        <div class="task-filter-actions"><button class="button" type="submit"><i data-lucide="filter"></i><span>应用筛选</span></button><?php if ($hasFilters): ?><a class="button quiet" href="/workspace/jobs">重置</a><?php endif; ?></div>
    </form>
</details>

<?php if (!$jobs): ?>
    <section class="task-empty-card"><div class="empty-state compact"><i data-lucide="history"></i><strong><?= $hasFilters ? '没有符合条件的记录' : '还没有生成记录' ?></strong><span><?= $hasFilters ? '调整或重置筛选条件后再试。' : '创建商品套图或自由创作后，结果会出现在这里。' ?></span></div></section>
<?php else: ?>
    <section class="task-record-list" aria-label="生成记录列表">
    <?php foreach ($jobs as $job):
        $isFree = (string) ($job['platform'] ?? '') === 'free';
        $isVideo = !empty($job['is_video_creation']);
        $unit = $isVideo ? '个' : '张';
        $isLegacy = empty($job['is_active_vertical_job']);
        $available = (int) ($job['available_result_count'] ?? 0);
        $expected = max(1, (int) ($job['expected_result_count'] ?? 0));
        $percent = (int) floor(min($available, $expected) * 100 / $expected);
        $needsAttention = in_array((string) $job['status'], ['failed', 'partial', 'result_missing'], true) || (string) ($job['result_status'] ?? '') === 'missing';
        $canRetry = !$isLegacy && !$isVideo && $needsAttention && (string) ($job['safety_status'] ?? '') !== 'blocked';
        $assets = (array) ($job['result_assets'] ?? []);
        $title = $isVideo ? '视频创作' : ($isLegacy ? '历史生成结果' : ($isFree ? '自由创作' : '商品套图'));
        $subject = $isVideo ? mb_strimwidth((string) $job['task_brief'], 0, 130, '…')
            : ($isFree ? (trim((string) ($job['free_prompt'] ?? '')) ?: '自由创作') : (trim((string) ($job['sku_name'] ?? '')) ?: '未命名商品'));
    ?>
        <article class="task-record-card" id="job-<?= (int) $job['id'] ?>" data-job-id="<?= (int) $job['id'] ?>" data-job-status-value="<?= escape_html((string) $job['status']) ?>">
            <header class="task-record-summary">
                <div><span class="task-record-type"><?= escape_html($title) ?></span><h2><?= escape_html($subject) ?></h2><p><?= escape_html((string) $job['created_at']) ?></p></div>
                <span class="badge <?= escape_html((string) $job['status']) ?>"><?= escape_html(job_status_label((string) $job['status'])) ?></span>
            </header>

            <?php if (in_array((string) $job['status'], ['queued', 'pending_gateway', 'running'], true)): ?>
                <div class="task-record-progress"><div><span><?= escape_html((string) ($job['progress_message'] ?: '正在后台处理')) ?></span><b><?= $available ?>/<?= $expected ?></b></div><div class="job-progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $percent ?>"><span style="width:<?= $percent ?>%"></span></div></div>
            <?php elseif ((string) $job['status'] === 'manual_review'): ?>
                <div class="task-record-alert"><i data-lucide="circle-alert"></i><div><strong>结果待核对</strong><span>请稍后回来查看。</span></div></div>
            <?php elseif ($isVideo && $needsAttention): ?>
                <div class="task-record-alert"><i data-lucide="circle-alert"></i><div><strong>本次没有可用视频</strong><span><?= escape_html((string) ($job['error_message'] ?: '请回到视频创作再试。')) ?></span></div></div>
            <?php elseif ($needsAttention): ?>
                <div class="task-record-alert"><i data-lucide="circle-alert"></i><div><strong><?= $available > 0 ? "已产出 {$available}/{$expected} 张可用图片" : '本次没有产出可用图片' ?></strong><span><?= escape_html((string) ($job['error_message'] ?: '生成服务未能完整返回结果。')) ?></span></div></div>
            <?php else: ?>
                <p class="task-record-success"><i data-lucide="circle-check"></i><span><?= $available ?> <?= $unit ?>结果可下载</span></p>
            <?php endif; ?>

            <?php if ($assets): ?>
            <div class="task-result-grid">
                <?php foreach ($assets as $asset): ?>
                <?php if (($asset['media_type'] ?? '') === 'video'): ?>
                    <div class="task-video-result">
                        <video controls playsinline preload="none" src="/workspace/assets/<?= (int) $asset['id'] ?>/video" aria-label="生成的视频"></video>
                        <a class="task-result-caption" href="/workspace/assets/<?= (int) $asset['id'] ?>/download"><small>商品短视频</small><em><i data-lucide="download"></i>下载视频</em></a>
                    </div>
                    <?php continue; ?>
                <?php endif; ?>
                <a href="/workspace/assets/<?= (int) $asset['id'] ?>/download" title="下载<?= escape_html(asset_type_label((string) $asset['asset_type'])) ?>">
                    <?php $preview = (string) ($asset['file_url'] ?? ''); ?>
                    <span class="task-result-media"><?php if ($preview !== ''): ?><img src="<?= escape_html($preview) ?>" alt="<?= escape_html(asset_type_label((string) $asset['asset_type'])) ?>" loading="lazy"><?php else: ?><i data-lucide="file-down"></i><?php endif; ?></span>
                    <span class="task-result-caption"><small><?= escape_html(asset_type_label((string) $asset['asset_type'])) ?></small><em><i data-lucide="download"></i>下载</em></span>
                </a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <footer class="task-record-footer">
                <details class="task-record-details">
                    <summary><span>任务详情</span><i data-lucide="chevron-down"></i></summary>
                    <dl><div><dt>实际点数</dt><dd><?= number_format((int) $job['actual_credits']) ?> 点</dd></div><div><dt>处理耗时</dt><dd><?= escape_html((string) $job['duration_label']) ?></dd></div><div><dt>结果数量</dt><dd><?= $available ?>/<?= $expected ?> <?= $unit ?></dd></div></dl>
                </details>
                <div class="task-record-actions">
                    <?php if (count($assets) > 1): ?><form method="post" action="/workspace/assets/download-zip"><input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>"><?php foreach ($assets as $asset): ?><input type="hidden" name="asset_ids[]" value="<?= (int) $asset['id'] ?>"><?php endforeach; ?><button class="button small" type="submit"><i data-lucide="download"></i><span>打包下载</span></button></form><?php endif; ?>
                    <?php if ($isFree && $needsAttention): ?><a class="button small" href="/workspace/free-create?project_id=<?= (int) $job['id'] ?>"><i data-lucide="message-square-more"></i><span>回到对话继续</span></a><?php endif; ?>
                    <?php if ($isVideo && $needsAttention && (string) ($job['safety_status'] ?? '') !== 'blocked'): ?><a class="button small" href="/workspace/video?from=<?= (int) $job['id'] ?>">修改后再生成</a><?php endif; ?>
                    <?php if ($canRetry): ?><form method="post" action="/workspace/jobs/<?= (int) $job['id'] ?>/retry" data-submit-loading><input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>"><button class="button small" type="submit"><i data-lucide="rotate-cw"></i><span><?= $available > 0 ? '补齐缺失图片' : '重新生成' ?></span></button></form><?php elseif (!empty($job['can_cancel'])): ?><form method="post" action="/workspace/jobs/<?= (int) $job['id'] ?>/cancel" data-confirm-message="确定取消这个任务吗？"><input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>"><button class="button small" type="submit"><i data-lucide="square"></i><span>取消任务</span></button></form><?php endif; ?>
                </div>
            </footer>
        </article>
    <?php endforeach; ?>
    </section>
    <?php if ($totalPages > 1): ?><nav class="pagination" aria-label="任务分页"><a class="button small" href="<?= escape_html($pageUrl(max(1, $page - 1))) ?>" <?= $page <= 1 ? 'aria-disabled="true"' : '' ?>>上一页</a><span>第 <?= $page ?> / <?= $totalPages ?> 页</span><a class="button small" href="<?= escape_html($pageUrl(min($totalPages, $page + 1))) ?>" <?= $page >= $totalPages ? 'aria-disabled="true"' : '' ?>>下一页</a></nav><?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/../partials/merchant_footer.php'; ?>
