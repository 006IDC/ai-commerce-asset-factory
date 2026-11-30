<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title><?= escape_html($pageTitle) ?> - AI 电商素材工厂</title>
    <link rel="stylesheet" href="/static/design-tokens.css?v=20260828-1">
    <link rel="stylesheet" href="/static/app.css?v=20260829-6">
    <link rel="stylesheet" href="/static/merchant-studio.css?v=20261023-1">
    <?php if ($currentPath === '/workspace'): ?><link rel="stylesheet" href="/static/creation-home.css?v=20261023-1"><?php endif; ?>
    <?php if (str_starts_with($currentPath, '/workspace/commerce/')): ?><link rel="stylesheet" href="/static/commerce-workbench.css?v=20260830-5"><?php endif; ?>
    <?php if ($currentPath === '/workspace/generate'): ?><link rel="stylesheet" href="/static/product-launch-workbench.css?v=20261023-1"><?php endif; ?>
    <?php if ($currentPath === '/workspace/free-create'): ?><link rel="stylesheet" href="/static/free-create-workbench.css?v=20261023-1"><?php endif; ?>
    <?php if ($currentPath === '/workspace/video'): ?><link rel="stylesheet" href="/static/video-create.css?v=20261117-1"><?php endif; ?>
    <?php if (str_starts_with($currentPath, '/workspace/jobs')): ?><link rel="stylesheet" href="/static/task-records.css?v=20261023-1"><?php endif; ?>
    <script defer src="/static/vendor/lucide-0.468.0.min.js"></script>
    <script defer src="/static/console.js?v=20260828-1"></script>
    <script defer src="/static/commercial-select.js?v=20260828-5"></script>
    <script defer src="/static/experience.js?v=20260828-1"></script>
    <script defer src="/static/merchant-studio.js?v=20260828-5"></script>
    <?php if (str_starts_with($currentPath, '/workspace/commerce/')): ?><script defer src="/static/commerce-workbench.js?v=20260830-2"></script><?php endif; ?>
    <?php if ($currentPath === '/workspace/generate'): ?><script defer src="/static/product-suite-runtime.js?v=20261023-1"></script><?php endif; ?>
    <?php if ($currentPath === '/workspace/free-create'): ?><script defer src="/static/free-create-runtime.js?v=20261023-1"></script><script defer src="/static/free-create-chat-runtime.js?v=20260828-5"></script><?php endif; ?>
    <?php if ($currentPath === '/workspace/video'): ?><script defer src="/static/video-create.js?v=20261117-1"></script><?php endif; ?>
    <?php if (str_starts_with($currentPath, '/workspace/jobs')): ?><script defer src="/static/generation-workbench.js?v=20260828-5"></script><?php endif; ?>
</head>
<body class="console-body merchant-studio-body" data-csrf-token="<?= escape_html((string) $csrfToken) ?>" data-merchant-studio>
<a class="merchant-skip-link" href="#main-content">跳到主要内容</a>
<div class="merchant-studio-shell">
    <aside class="merchant-project-sidebar" aria-label="商家工作台导航">
        <a class="merchant-sidebar-brand" href="/workspace" aria-label="AI 电商素材工厂创作工作台">
            <span class="brand-mark">AI</span>
            <span class="merchant-brand-copy"><strong>AI 电商素材工厂</strong><small>让商品素材更好做</small></span>
        </a>
        <nav class="merchant-mode-nav" aria-label="创作空间">
            <small class="merchant-nav-label">创作空间</small>
            <?php foreach ([
                '/workspace' => ['layout-dashboard', '创作工作台'],
                '/workspace/generate' => ['layers-3', '商品套图'],
                '/workspace/free-create' => ['wand-sparkles', '自由创作'],
                '/workspace/video' => ['clapperboard', '视频创作'],
                '/workspace/jobs' => ['images', '我的作品'],
            ] as $navUrl => [$navIcon, $navLabel]): $navActive = $navUrl === '/workspace/jobs' ? str_starts_with($currentPath, $navUrl) : $currentPath === $navUrl; ?>
            <a class="<?= $navActive ? 'active' : '' ?>" href="<?= $navUrl ?>" title="<?= $navLabel ?>" <?= $navActive ? 'aria-current="page"' : '' ?>><i data-lucide="<?= $navIcon ?>"></i><span><?= $navLabel ?></span><?php if ($navUrl === '/workspace/jobs' && $merchantFailedJobCount > 0): ?><b aria-label="<?= min(99, (int) $merchantFailedJobCount) ?> 条记录需要处理"><?= min(99, (int) $merchantFailedJobCount) ?></b><?php endif; ?></a>
            <?php endforeach; ?>
        </nav>
        <details class="merchant-business-menu" <?= str_starts_with($currentPath, '/workspace/commerce/') ? 'open' : '' ?>>
            <summary title="店铺经营"><i data-lucide="store"></i><span>店铺经营</span><i data-lucide="chevron-down"></i></summary>
            <nav class="merchant-mode-nav" aria-label="店铺经营">
                <?php foreach ([
                    'overview' => ['chart-no-axes-combined', '经营总览'],
                    'connections' => ['store', '店铺连接'],
                    'plans' => ['list-filter', '选品计划'],
                    'candidates' => ['trending-up', '候选机会'],
                    'supplies' => ['package-check', '合法货源'],
                    'dossiers' => ['notebook-tabs', '商品资料'],
                    'listings' => ['send', '上架工作台'],
                ] as $navPath => [$navIcon, $navLabel]): $navUrl = '/workspace/commerce/' . $navPath; ?>
                <a class="<?= $currentPath === $navUrl ? 'active' : '' ?>" href="<?= $navUrl ?>" title="<?= $navLabel ?>" <?= $currentPath === $navUrl ? 'aria-current="page"' : '' ?>><i data-lucide="<?= $navIcon ?>"></i><span><?= $navLabel ?></span></a>
                <?php endforeach; ?>
            </nav>
        </details>
        <div class="merchant-sidebar-account">
            <span><?= escape_html((string) ($merchant['name'] ?? '商家账户')) ?></span>
            <small><?= escape_html($workspacePlanName) ?> · <?= number_format((int) ($merchant['credit_balance'] ?? 0)) ?> 点</small>
        </div>
    </aside>
    <div class="merchant-stage">
        <header class="merchant-topbar">
            <div class="merchant-topbar-heading"><h1><?= escape_html($pageTitle) ?></h1></div>
            <div class="merchant-topbar-tools">
                <a class="merchant-credit-link" href="/workspace/usage" aria-label="查看点数与用量"><i data-lucide="coins"></i><span><?= number_format((int) ($merchant['credit_balance'] ?? 0)) ?> 点</span></a>
                <details class="merchant-account-menu" data-account-menu>
                    <summary aria-label="打开账户菜单" aria-haspopup="menu">
                        <span class="merchant-account-avatar" aria-hidden="true"><?= escape_html(mb_substr((string) ($merchant['name'] ?? '商'), 0, 1)) ?></span>
                        <span class="merchant-account-name"><?= escape_html((string) ($merchant['name'] ?? '商家账户')) ?></span>
                        <i data-lucide="chevron-down"></i>
                    </summary>
                    <div class="merchant-account-popover" role="menu">
                        <div class="merchant-account-popover-head"><strong><?= escape_html((string) ($merchant['name'] ?? '商家账户')) ?></strong><small><?= escape_html($workspacePlanName) ?></small></div>
                        <a href="/workspace/usage" role="menuitem"><i data-lucide="coins"></i><span>点数与用量</span></a>
                        <a href="/workspace/plans" role="menuitem"><i data-lucide="badge-check"></i><span>套餐</span></a>
                        <a href="/workspace/account" role="menuitem"><i data-lucide="settings"></i><span>账户设置</span></a>
                        <form method="post" action="/logout">
                            <input type="hidden" name="_token" value="<?= escape_html($csrfToken) ?>">
                            <button type="submit" role="menuitem"><i data-lucide="log-out"></i><span>退出登录</span></button>
                        </form>
                    </div>
                </details>
            </div>
        </header>
        <main class="merchant-main" id="main-content" tabindex="-1">
            <?php if (str_starts_with($currentPath, '/workspace/commerce/')): ?>
            <nav class="merchant-commerce-links" aria-label="经营功能导航">
                <?php foreach (['overview'=>'总览','connections'=>'店铺','plans'=>'选品','candidates'=>'机会','supplies'=>'货源','dossiers'=>'资料','listings'=>'上架'] as $section => $sectionLabel): $sectionUrl='/workspace/commerce/'.$section; ?>
                <a href="<?= $sectionUrl ?>" <?= $currentPath === $sectionUrl ? 'aria-current="page"' : '' ?>><?= $sectionLabel ?></a>
                <?php endforeach; ?>
            </nav>
            <p class="merchant-commerce-swipe-hint">左右滑动查看更多经营功能</p>
            <?php endif; ?>
            <?php if ($flashSuccess): ?><div class="flash success" role="status"><?= escape_html($flashSuccess) ?></div><?php endif; ?>
            <?php if ($flashError): ?><div class="flash error" role="alert"><?= escape_html($flashError) ?></div><?php endif; ?>
