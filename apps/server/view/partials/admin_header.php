<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="csrf-token" content="<?= escape_html((string) $csrfToken) ?>">
    <title><?= escape_html($pageTitle) ?> - AI 素材工厂管理后台</title>
    <link rel="stylesheet" href="/static/design-tokens.css?v=20260828-1">
    <link rel="stylesheet" href="/static/app.css?v=20260829-6">
    <link rel="stylesheet" href="/static/admin-shell.css?v=20260829-9">
    <?php foreach ((array) ($pageStyles ?? []) as $pageStyle): ?><link rel="stylesheet" href="<?= escape_html((string) $pageStyle) ?>"><?php endforeach; ?>
    <script defer src="/static/vendor/lucide-0.468.0.min.js"></script>
    <script defer src="/static/console.js?v=20260822-1"></script>
    <script defer src="/static/commercial-select.js?v=20260823-1"></script>
    <script defer src="/static/admin-shell.js?v=20260823-2"></script>
    <?php foreach ((array) ($pageScripts ?? []) as $pageScript): ?><script defer src="<?= escape_html((string) $pageScript) ?>"></script><?php endforeach; ?>
</head>
<body class="console-body admin-console-body admin-shell-body<?= !empty($bodyClass) ? ' ' . escape_html((string) $bodyClass) : '' ?>">
<a class="admin-skip-link" href="#main-content">跳到主要内容</a>
<?php
$taskReminder = (array) ($adminTaskReminder ?? ['available' => false, 'total' => 0, 'items' => []]);
$taskReminderAvailable = !empty($taskReminder['available']);
$taskReminderItems = (array) ($taskReminder['items'] ?? []);
$taskReminderCount = max(0, (int) ($taskReminder['total'] ?? 0));
?>
<div class="admin-shell-backdrop" data-admin-shell-backdrop hidden></div>
<div class="admin-shell">
    <aside class="admin-sidebar" aria-label="管理后台导航">
        <a class="admin-sidebar-brand" href="/admin">
            <span class="brand-mark">AI</span>
            <span><strong>AI 素材工厂</strong><small>管理控制台</small></span>
        </a>
        <nav class="admin-desktop-navigation">
            <?php foreach ((array) ($adminNavigation ?? []) as $group): ?>
                <section class="admin-nav-section">
                    <p><?= escape_html((string) $group['label']) ?></p>
                    <?php foreach ((array) $group['items'] as $item): ?>
                    <a class="<?= !empty($item['active']) ? 'active' : '' ?>" href="<?= escape_html((string) $item['href']) ?>" <?= !empty($item['active']) ? 'aria-current="page"' : '' ?>>
                        <i data-lucide="<?= escape_html((string) $item['icon']) ?>"></i>
                        <span><?= escape_html((string) $item['label']) ?></span>
                        <?php if (!empty($item['expert'])): ?><em>诊断</em><?php endif; ?>
                    </a>
                    <?php endforeach; ?>
                </section>
            <?php endforeach; ?>
        </nav>
        <a class="admin-sidebar-account" href="/admin/account">
            <span class="user-avatar"><?= escape_html(mb_substr((string) $admin['name'], 0, 1)) ?></span>
            <span><strong><?= escape_html((string) $admin['name']) ?></strong><small><?= escape_html(member_role_label((string) $admin['role'])) ?></small></span>
            <i data-lucide="settings"></i>
        </a>
    </aside>

    <div class="admin-shell-main">
        <header class="admin-topnav">
            <div class="admin-contextbar">
                <button class="admin-mobile-menu" type="button" data-admin-mobile-menu aria-label="打开导航" aria-expanded="false"><i data-lucide="menu"></i></button>
                <div class="admin-breadcrumbs"><?php foreach ((array) ($adminBreadcrumbs ?? []) as $index => $crumb): ?><?php $mobileCrumb = preg_replace('/\s*·.*$/u', '', (string) $crumb) ?: (string) $crumb; ?><?php if ($index > 0): ?><i data-lucide="chevron-right"></i><?php endif; ?><span data-mobile-label="<?= escape_html($mobileCrumb) ?>"><?= escape_html((string) $crumb) ?></span><?php endforeach; ?></div>
            </div>
            <div class="admin-topbar-actions">
                <a class="admin-command-search" href="/admin/object-search" aria-label="打开全局搜索"><i data-lucide="search"></i><span>搜索商户、任务、商品</span><kbd>⌘K</kbd></a>
                <form method="post" action="/admin/navigation/favorite"><input type="hidden" name="_token" value="<?= escape_html((string) $csrfToken) ?>"><input type="hidden" name="path" value="<?= escape_html((string) $currentPath) ?>"><input type="hidden" name="title" value="<?= escape_html((string) $pageTitle) ?>"><button class="admin-favorite-button" type="submit" aria-label="<?= !empty($adminCurrentFavorite) ? '取消收藏此页' : '收藏此页' ?>"><i data-lucide="<?= !empty($adminCurrentFavorite) ? 'star-off' : 'star' ?>"></i><span><?= !empty($adminCurrentFavorite) ? '已收藏' : '收藏' ?></span></button></form>
                <div class="admin-task-reminder" data-admin-task-reminder>
                    <button class="icon-button admin-task-reminder-toggle" type="button" data-admin-task-reminder-toggle aria-label="任务提醒" title="任务提醒" aria-haspopup="dialog" aria-expanded="false" aria-controls="admin-task-reminder-panel"><i data-lucide="bell"></i><?php if ($taskReminderCount > 0): ?><b><?= $taskReminderCount > 99 ? '99+' : $taskReminderCount ?></b><?php endif; ?></button>
                    <section class="admin-task-reminder-panel" id="admin-task-reminder-panel" data-admin-task-reminder-panel role="dialog" aria-modal="false" aria-labelledby="admin-task-reminder-title" hidden>
                        <header><div><strong id="admin-task-reminder-title" tabindex="-1">任务提醒</strong><small>需要管理员关注的业务事项</small></div><button class="icon-button" type="button" data-admin-task-reminder-close aria-label="关闭任务提醒"><i data-lucide="x"></i></button></header>
                        <div class="admin-task-reminder-list">
                            <?php if (!$taskReminderAvailable): ?>
                                <div class="admin-task-reminder-state error"><i data-lucide="circle-alert"></i><span><strong>任务提醒暂时无法读取</strong><small>你仍可以进入任务列表查看当前状态。</small></span></div>
                            <?php elseif (!$taskReminderItems): ?>
                                <div class="admin-task-reminder-state empty"><i data-lucide="circle-check"></i><span><strong>当前没有待处理事项</strong><small>新的提醒会显示在这里。</small></span></div>
                            <?php else: ?>
                                <?php foreach ($taskReminderItems as $todo): ?><a href="<?= escape_html((string) $todo['href']) ?>"><span><strong><?= escape_html((string) $todo['label']) ?></strong><small><?= escape_html((string) ($todo['detail'] ?? '')) ?></small></span><b><?= (int) $todo['count'] ?></b><i data-lucide="chevron-right"></i></a><?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                        <footer><a href="/admin/jobs"><span>查看全部任务</span><i data-lucide="arrow-right"></i></a></footer>
                    </section>
                </div>
                <details class="workspace-account-menu admin-account-menu" data-dismiss-on-outside>
                    <summary class="user-menu" aria-label="系统管理员账户菜单" title="账户菜单" aria-haspopup="menu" aria-expanded="false"><span class="user-avatar"><?= escape_html(mb_substr((string) $admin['name'], 0, 1)) ?></span><i data-lucide="chevron-down"></i></summary>
                    <div class="workspace-account-popover">
                        <a href="/admin/account"><i data-lucide="user-round-cog"></i><span>管理员账户</span></a>
                        <div class="admin-mobile-account-tools">
                            <a href="/admin/jobs?attention=1"><i data-lucide="bell"></i><span>任务提醒<?= $taskReminderCount > 0 ? '（' . ($taskReminderCount > 99 ? '99+' : $taskReminderCount) . '）' : '' ?></span></a>
                            <form method="post" action="/admin/navigation/favorite"><input type="hidden" name="_token" value="<?= escape_html((string) $csrfToken) ?>"><input type="hidden" name="path" value="<?= escape_html((string) $currentPath) ?>"><input type="hidden" name="title" value="<?= escape_html((string) $pageTitle) ?>"><button type="submit"><i data-lucide="<?= !empty($adminCurrentFavorite) ? 'star-off' : 'star' ?>"></i><span><?= !empty($adminCurrentFavorite) ? '取消收藏此页' : '收藏此页' ?></span></button></form>
                        </div>
                        <?php if (!empty($adminFavorites)): ?><div class="admin-account-shortcuts"><strong>收藏</strong><?php foreach ($adminFavorites as $item): ?><a href="<?= escape_html((string) $item['path']) ?>"><?= escape_html((string) $item['title']) ?></a><?php endforeach; ?></div><?php endif; ?>
                        <?php if (!empty($adminRecent)): ?><div class="admin-account-shortcuts"><strong>最近访问</strong><?php foreach ($adminRecent as $item): ?><a href="<?= escape_html((string) $item['path']) ?>"><?= escape_html((string) $item['title']) ?></a><?php endforeach; ?></div><?php endif; ?>
                        <form method="post" action="/admin/logout"><input type="hidden" name="_token" value="<?= escape_html((string) $csrfToken) ?>"><button class="logout-button" type="submit"><i data-lucide="log-out"></i><span>退出登录</span></button></form>
                    </div>
                </details>
            </div>
        </header>

        <aside class="admin-mobile-drawer" data-admin-mobile-drawer aria-hidden="true">
            <div class="admin-mobile-drawer-header"><a class="admin-sidebar-brand" href="/admin"><span class="brand-mark">AI</span><span><strong>AI 素材工厂</strong><small>管理控制台</small></span></a><button type="button" data-admin-mobile-close aria-label="关闭导航"><i data-lucide="x"></i></button></div>
            <nav class="admin-mobile-navigation" aria-label="移动端管理后台导航">
                <?php foreach ((array) ($adminNavigation ?? []) as $group): ?><section><p><?= escape_html((string) $group['label']) ?></p><?php foreach ((array) $group['items'] as $item): ?><a class="<?= !empty($item['active']) ? 'active' : '' ?>" href="<?= escape_html((string) $item['href']) ?>"><i data-lucide="<?= escape_html((string) $item['icon']) ?>"></i><span><?= escape_html((string) $item['label']) ?></span><?php if (!empty($item['expert'])): ?><em>诊断</em><?php endif; ?></a><?php endforeach; ?></section><?php endforeach; ?>
            </nav>
            <div class="admin-mobile-account"><a href="/admin/account"><span class="user-avatar"><?= escape_html(mb_substr((string) $admin['name'], 0, 1)) ?></span><span><strong><?= escape_html((string) $admin['name']) ?></strong><small><?= escape_html(member_role_label((string) $admin['role'])) ?></small></span></a></div>
        </aside>

        <main id="main-content" class="admin-shell-content" tabindex="-1">
            <?php if ($flashSuccess): ?><div class="flash success" role="status"><i data-lucide="circle-check"></i><span><?= escape_html($flashSuccess) ?></span></div><?php endif; ?>
            <?php if ($flashError): ?><div class="flash error" role="alert"><i data-lucide="circle-alert"></i><span><?= escape_html($flashError) ?></span></div><?php endif; ?>
