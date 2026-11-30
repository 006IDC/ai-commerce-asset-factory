        </main>
    </div>
</div>
<?php if (str_starts_with($currentPath, '/workspace/commerce/')): ?>
    <?php require __DIR__ . '/commerce_confirm_dialog.php'; ?>
<?php endif; ?>
<nav class="merchant-mobile-nav" aria-label="移动端主要导航">
    <?php foreach ([
        '/workspace' => ['layout-dashboard', '工作台', $currentPath === '/workspace'],
        '/workspace/generate' => ['layers-3', '套图', $currentPath === '/workspace/generate'],
        '/workspace/free-create' => ['wand-sparkles', '自由创作', $currentPath === '/workspace/free-create'],
        '/workspace/jobs' => ['images', '作品', str_starts_with($currentPath, '/workspace/jobs')],
        '/workspace/commerce/overview' => ['store', '经营', str_starts_with($currentPath, '/workspace/commerce/')],
    ] as $navUrl => [$navIcon, $navLabel, $navActive]): ?>
    <a class="<?= $navActive ? 'active' : '' ?>" href="<?= $navUrl ?>" <?= $navActive ? 'aria-current="page"' : '' ?>><i data-lucide="<?= $navIcon ?>"></i><span><?= $navLabel ?></span><?php if ($navUrl === '/workspace/jobs' && $merchantFailedJobCount > 0): ?><b aria-label="<?= min(99, (int) $merchantFailedJobCount) ?> 条记录需要处理"><?= min(99, (int) $merchantFailedJobCount) ?></b><?php endif; ?></a>
    <?php endforeach; ?>
</nav>
</body>
</html>
