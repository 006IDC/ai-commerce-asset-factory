<?php require __DIR__ . '/../partials/admin_header.php'; ?>
<?php
$jobQuery = static function (array $changes = []) use ($status, $resultStatus, $merchantId, $keyword, $period, $sort, $attention, $queue): string {
    $query = array_filter(array_merge([
        'status' => $status ?: null, 'result' => $resultStatus ?: null, 'merchant_id' => $merchantId ?: null,
        'q' => $keyword ?: null, 'period' => $period ?: null, 'sort' => $sort !== 'latest' ? $sort : null,
        'attention' => $attention ? 1 : null, 'queue' => $queue ? 1 : null,
    ], $changes), static fn (mixed $value): bool => $value !== null && $value !== '');
    return '/admin/jobs' . ($query ? '?' . http_build_query($query) : '');
};
?>
<div class="page-actions"><div><h2>生成任务</h2><p>查看图片和视频的处理、结算与交付状态。</p></div></div>
<form class="filter-form" method="get" action="/admin/jobs">
    <input class="input" type="search" name="q" value="<?= escape_html($keyword) ?>" placeholder="任务编号、商户或商品">
    <select class="input" name="status"><option value="">全部状态</option><?php foreach (['queued'=>'等待中','running'=>'进行中','manual_review'=>'待核对','completed'=>'已完成','partial'=>'部分完成','failed'=>'失败','cancelled'=>'已取消'] as $value=>$label): ?><option value="<?= $value ?>" <?= $status===$value?'selected':'' ?>><?= $label ?></option><?php endforeach; ?></select>
    <select class="input" name="period"><option value="">全部时间</option><option value="24h" <?= $period==='24h'?'selected':'' ?>>24 小时</option><option value="7d" <?= $period==='7d'?'selected':'' ?>>7 天</option><option value="30d" <?= $period==='30d'?'selected':'' ?>>30 天</option></select>
    <button class="button primary" type="submit">筛选</button>
</form>
<section class="panel">
    <div class="table-wrap admin-job-list"><table class="data-table admin-job-table"><thead><tr><th>任务 / 商户</th><th>状态</th><th>结果 / 点数</th><th>时间</th><th>操作</th></tr></thead><tbody>
    <?php foreach ($jobs as $job):
        $legacy = empty($job['is_active_vertical_job']);
        $free = (string) ($job['platform'] ?? '') === 'free';
        $video = !empty($job['is_video_creation']);
        $videoReview = $video && $job['status'] === 'manual_review' && ($admin['role'] ?? '') === 'super_admin';
        $videoRequest = $videoReview ? (string) ($job['generation_items'][0]['request_id'] ?? '') : '';
        $canRetry = !$video && !$legacy && (in_array((string) $job['status'], ['failed','partial','result_missing','pending_gateway'], true) || (string) ($job['result_status'] ?? '') === 'missing');
    ?>
        <tr class="admin-job-row">
            <td class="admin-job-identity" data-label="任务与商户"><strong><?= escape_html((string) $job['job_no']) ?></strong><small><?= escape_html((string) $job['merchant_name']) ?><?= !empty($job['sku_name']) ? ' · ' . escape_html((string) $job['sku_name']) : '' ?></small><span><?= $video ? '视频创作' : ($legacy ? '历史任务' : ($free ? '自由创作' : '商品套图')) ?></span></td>
            <td class="admin-job-state" data-label="状态"><span class="badge <?= escape_html((string) $job['status']) ?>"><?= escape_html(job_status_label((string) $job['status'])) ?></span><?php if (!empty($job['error_message'])): ?><details class="admin-job-error"><summary>查看失败原因</summary><p><?= escape_html((string) $job['error_message']) ?></p></details><?php endif; ?></td>
            <td class="admin-job-result" data-label="结果与点数"><strong><?= (int) ($job['available_result_count'] ?? 0) ?>/<?= max(1,(int) ($job['expected_result_count'] ?? 0)) ?> <?= $video ? '个' : '张' ?></strong><small><?= escape_html((string) ($job['result_status_label'] ?? '')) ?> · 实扣 <?= number_format((int) $job['actual_credits']) ?> 点 · 预计 <?= number_format((int) $job['estimated_credits']) ?> 点</small></td>
            <td class="admin-job-time" data-label="时间"><strong><?= escape_html((string) $job['created_at']) ?></strong><small><?= escape_html((string) $job['duration_label']) ?></small></td>
            <td class="admin-job-action" data-label="操作">
                <?php if ($videoReview): ?>
                    <details>
                        <summary>核对视频</summary>
                        <p><?= escape_html($videoRequest) ?></p>
                        <?php if (str_starts_with($videoRequest, 'video-task:')): ?>
                            <form method="post" action="/admin/jobs/<?= (int) $job['id'] ?>/video-review">
                                <input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>">
                                <button class="button small" type="submit" name="action" value="resume">继续查询原任务</button>
                            </form>
                        <?php endif; ?>
                        <form method="post" action="/admin/jobs/<?= (int) $job['id'] ?>/video-review">
                            <input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>">
                            <label>核对依据<input class="input" name="evidence_note" maxlength="300" required></label>
                            <label><input type="checkbox" name="checked" value="1" required> 已确认本次无法交付</label>
                            <button class="button small" type="submit" name="action" value="refund">结束并退回点数</button>
                        </form>
                    </details>
                <?php elseif ($canRetry): ?>
                    <form method="post" action="/admin/jobs/<?= (int) $job['id'] ?>/retry"><input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>"><button class="button small" type="submit">重试失败图片</button></form>
                <?php else: ?><span>无需操作</span><?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$jobs): ?><tr class="admin-job-empty-row"><td colspan="5"><div class="empty-state">没有符合条件的生成任务</div></td></tr><?php endif; ?>
    </tbody></table></div>
</section>
<?php if ($totalPages > 1): ?><nav class="pagination"><a class="button small" href="<?= escape_html($jobQuery(['page'=>max(1,$page-1)])) ?>">上一页</a><span><?= $page ?> / <?= $totalPages ?></span><a class="button small" href="<?= escape_html($jobQuery(['page'=>min($totalPages,$page+1)])) ?>">下一页</a></nav><?php endif; ?>
<?php require __DIR__ . '/../partials/admin_footer.php'; ?>
