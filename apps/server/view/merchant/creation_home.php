<?php require __DIR__ . '/../partials/merchant_header.php'; ?>
<div class="creation-home">
    <section class="creation-welcome">
        <div><p class="creation-eyebrow">你的创作空间</p><h2>好素材，从一件商品开始</h2><p>整理商品资料，创作一组图片。进度、作品和下载都在这里。</p></div>
        <a class="creation-text-link" href="/workspace/usage"><i data-lucide="coins"></i>可用点数 <strong><?= number_format((int) $merchant['credit_balance']) ?></strong></a>
    </section>
    <?php if (!$imageServiceConfigured): ?>
    <div class="creation-service-notice" role="status"><i data-lucide="info"></i><p><strong>图片生成暂时不可用</strong><span>你仍可以先保存商品资料；恢复后即可提交生成。</span></p></div>
    <?php endif; ?>
    <section class="creation-start-grid" aria-label="开始创作">
        <article class="creation-start-card is-primary"><span class="creation-card-icon"><i data-lucide="layers-3"></i></span><div><h3>为商品做一组套图</h3><p>确认商品信息，一次选择主图、场景图和卖点图。</p></div><a class="button primary" href="/workspace/generate"><span>开始做套图</span><i data-lucide="arrow-right"></i></a></article>
        <article class="creation-start-card"><span class="creation-card-icon"><i data-lucide="wand-sparkles"></i></span><div><h3>把想法变成图片</h3><p>用文字描述画面，添加参考图，在对话中继续创作。</p></div><a class="creation-text-link" href="/workspace/free-create">进入自由创作<i data-lucide="arrow-up-right"></i></a></article>
        <article class="creation-start-card"><span class="creation-card-icon"><i data-lucide="clapperboard"></i></span><div><h3>创作商品短视频</h3><p>写下画面和动作，或添加多张图片作为参考。</p></div><a class="creation-text-link" href="/workspace/video">开始创作视频<i data-lucide="arrow-up-right"></i></a></article>
    </section>
    <nav class="creation-overview" aria-label="创作概况">
        <a href="/workspace/jobs?status=processing"><i data-lucide="loader-circle"></i><span>处理中</span><strong><?= (int) $counts['processing'] ?></strong></a>
        <a href="/workspace/jobs?status=attention"><i data-lucide="circle-alert"></i><span>需处理</span><strong><?= (int) $counts['attention'] ?></strong></a>
        <a href="/workspace/generate"><i data-lucide="package"></i><span>已保存商品</span><strong><?= (int) $counts['products'] ?></strong></a>
    </nav>
    <section class="creation-recent" aria-labelledby="recent-creations-title">
        <header><div><h2 id="recent-creations-title">最近创作</h2><p>接着做，或查看已经完成的作品。</p></div><a class="creation-text-link" href="/workspace/jobs">全部作品<i data-lucide="arrow-right"></i></a></header>
        <?php if (!$recentJobs): ?>
        <div class="creation-empty"><i data-lucide="images"></i><h3>第一组作品，从这里开始</h3><p>上传商品参考图并保存资料，生成后的图片会留在「我的作品」。</p><a class="creation-text-link" href="/workspace/generate">准备第一个商品<i data-lucide="arrow-right"></i></a></div>
        <?php else: ?>
        <div class="creation-recent-grid">
            <?php foreach ($recentJobs as $job):
                $isFree = (string) ($job['platform'] ?? '') === 'free';
                $isVideo = !empty($job['is_video_creation']);
                $isLegacy = empty($job['is_active_vertical_job']);
                $subject = $isVideo ? (mb_substr(trim((string) ($job['task_brief'] ?? '')), 0, 70) ?: '视频创作') : ($isLegacy ? '历史作品' : ($isFree ? (trim((string) ($job['free_prompt'] ?? '')) ?: '自由创作') : (trim((string) ($job['sku_name'] ?? '')) ?: '商品套图')));
                $jobUrl = $isVideo ? '/workspace/jobs?type=video#job-' . (int) $job['id'] : ($isFree && !$isLegacy ? '/workspace/free-create?project_id=' . (int) $job['id'] : '/workspace/jobs#job-' . (int) $job['id']);
                $preview = (string) (($job['result_preview_urls'] ?? [])[0] ?? ''); ?>
            <a class="creation-recent-card" href="<?= escape_html($jobUrl) ?>">
                <div class="creation-recent-image"><?php if ($preview !== '' && !$isVideo): ?><img src="<?= escape_html($preview) ?>" alt="<?= escape_html($subject) ?>的结果预览" loading="lazy"><?php else: ?><i data-lucide="<?= $isVideo ? 'clapperboard' : (in_array((string) $job['status'], ['queued','pending_gateway','running'], true) ? 'loader-circle' : 'image') ?>"></i><span><?= escape_html((string) $job['result_status_label']) ?></span><?php endif; ?></div>
                <div class="creation-recent-copy"><span class="badge <?= escape_html((string) $job['status']) ?>"><?= escape_html(job_status_label((string) $job['status'])) ?></span><?php if ($isVideo): ?><span class="creation-recent-kind">视频创作</span><?php endif; ?><h3><?= escape_html($subject) ?></h3><p><?= (int) $job['available_result_count'] ?> <?= $isVideo ? '个视频' : '张结果' ?> · <?= escape_html((string) $job['created_at']) ?></p></div>
            </a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </section>
    <p class="creation-business-link">需要管理店铺上新？<a href="/workspace/commerce/overview">进入店铺经营<i data-lucide="arrow-up-right"></i></a></p>
</div>
<?php require __DIR__ . '/../partials/merchant_footer.php'; ?>
