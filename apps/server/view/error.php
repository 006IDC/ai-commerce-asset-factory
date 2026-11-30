<?php
$statusCode = isset($code) && is_numeric($code) ? (int) $code : 500;
$isNotFound = $statusCode === 404;
$pageHeading = $isNotFound ? '页面没有找到' : '页面暂时无法打开';
$pageCopy = $isNotFound
    ? '链接可能已失效或页面已移动，你可以返回首页继续使用。'
    : '这次请求没有成功，请稍后再试。已有数据不会因此丢失。';
?>
<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title><?= htmlspecialchars($pageHeading, ENT_QUOTES, 'UTF-8') ?> - AI 电商素材工厂</title>
    <link rel="stylesheet" href="/static/design-tokens.css?v=20260828-1">
    <link rel="stylesheet" href="/static/app.css?v=20260829-6">
    <style>
        html, body { min-height: 100%; }
        body { display: grid; min-height: 100dvh; margin: 0; place-items: center; padding: 24px; background: var(--ds-page, #f5f7fb); color: var(--ds-text, #151923); }
        .product-error-card { display: grid; width: min(100%, 520px); gap: 18px; padding: clamp(28px, 6vw, 44px); border: 1px solid var(--ds-border, #dce2ec); border-radius: 16px; background: #fff; box-shadow: var(--ds-shadow-md, 0 16px 38px rgba(15, 23, 42, .08)); }
        .product-error-brand { display: inline-flex; align-items: center; gap: 10px; color: var(--ds-text-secondary, #5e687a); font-weight: 600; }
        .product-error-brand b { display: grid; width: 38px; height: 38px; place-items: center; border-radius: 10px; background: var(--ds-primary, #3156d9); color: #fff; font-size: 13px; }
        .product-error-code { margin: 8px 0 0; color: var(--ds-primary, #3156d9); font-size: 12px; font-weight: 700; letter-spacing: .08em; }
        .product-error-card h1 { margin: 0; font-size: clamp(28px, 5vw, 36px); letter-spacing: -.035em; }
        .product-error-card p { margin: 0; color: var(--ds-text-secondary, #5e687a); line-height: 1.75; }
        .product-error-actions { display: flex; flex-wrap: wrap; gap: 10px; padding-top: 4px; }
        .product-error-actions a { display: inline-flex; min-width: 120px; min-height: 44px; align-items: center; justify-content: center; padding: 0 18px; border: 1px solid var(--ds-border, #dce2ec); border-radius: 10px; color: var(--ds-text, #151923); font-weight: 600; }
        .product-error-actions a:first-child { border-color: var(--ds-primary, #3156d9); background: var(--ds-primary, #3156d9); color: #fff; box-shadow: var(--ds-shadow-sm, 0 4px 12px rgba(15, 23, 42, .06)); }
        .product-error-actions a:focus-visible { outline: 3px solid rgba(49, 86, 217, .2); outline-offset: 2px; }
        @media (max-width: 480px) { .product-error-card { padding: 28px 22px; } .product-error-actions { display: grid; } .product-error-actions a { width: 100%; } }
    </style>
</head>
<body>
<main class="product-error-card">
    <div class="product-error-brand"><b>AI</b><span>AI 电商素材工厂</span></div>
    <div>
        <p class="product-error-code"><?= $isNotFound ? '404' : '请求未完成' ?></p>
        <h1><?= htmlspecialchars($pageHeading, ENT_QUOTES, 'UTF-8') ?></h1>
    </div>
    <p><?= htmlspecialchars($pageCopy, ENT_QUOTES, 'UTF-8') ?></p>
    <div class="product-error-actions">
        <a href="/">返回首页</a>
        <a href="/login">重新登录</a>
    </div>
</main>
</body>
</html>
