<?php require __DIR__ . '/partials/public_header.php'; ?>
<section class="landing-releases-page" aria-labelledby="public-releases-title">
    <div class="landing-container">
        <header class="landing-section-heading">
            <span class="landing-kicker">产品更新</span>
            <h1 id="public-releases-title">每次更新，都让商品创作更顺手</h1>
            <p>这里记录近期已经上线的功能改进。默认展示最近 6 次更新，也可以按类型查看历史变化。</p>
        </header>
        <nav class="landing-release-page-filters" aria-label="版本筛选">
            <?php foreach ($publicReleaseFilters as $value => $label): ?><a class="<?= $activeReleaseFilter === $value ? 'active' : '' ?>" href="/releases?filter=<?= rawurlencode((string) $value) ?>"><?= escape_html((string) $label) ?></a><?php endforeach; ?>
        </nav>
        <div class="landing-release-page-list">
            <?php foreach ($publicReleases as $release): ?>
            <article>
                <div class="landing-release-version"><b>v<?= escape_html((string) $release['version']) ?></b><?php if (!empty($release['milestone'])): ?><span>里程碑</span><?php endif; ?></div>
                <div><h2><?= escape_html((string) $release['public_title']) ?></h2><p><?= escape_html((string) $release['public_summary']) ?></p><ul><?php foreach ($release['highlights'] as $highlight): ?><li><?= escape_html((string) $highlight) ?></li><?php endforeach; ?></ul></div>
            </article>
            <?php endforeach; ?>
            <?php if (!$publicReleases): ?><div class="landing-empty-state"><div><strong>当前筛选没有版本记录</strong><p>请切换到“最近更新”查看当前产品变化。</p></div></div><?php endif; ?>
        </div>
    </div>
</section>
<?php require __DIR__ . '/partials/public_footer.php'; ?>
