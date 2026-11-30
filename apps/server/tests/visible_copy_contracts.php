<?php

declare(strict_types=1);

use app\service\VisibleCopy;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require_once $root . '/app/common.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$read = static fn (string $path): string => (string) file_get_contents($root . '/' . $path);

foreach (['SQLSTATE[HY000]: database connection failed', '邮件发送失败：SMTP Error: 535 authentication failed', '平台预检失败：upstream_error'] as $rawError) {
    $visible = VisibleCopy::merchantOperationError($rawError, '操作暂未完成，请稍后重试。');
    $assert($visible === '操作暂未完成，请稍后重试。', 'Technical failure reached a public or merchant response.');
}
$assert(VisibleCopy::merchantOperationError('该邮箱已经注册。') === '该邮箱已经注册。', 'Business guidance was hidden by technical error mapping.');
$auth = $read('app/controller/Auth.php');
$assert(!str_contains($auth, ', $exception->getMessage(),') && !str_contains($auth, "'message' => \$exception->getMessage()"), 'Public authentication still returns raw exception messages.');

$copySources = [
    'view/merchant/creation_home.php',
    'view/merchant/product_launch.php',
    'view/merchant/free_create.php',
    'view/merchant/commerce_connections.php',
    'view/merchant/commerce_listings.php',
    'view/merchant/usage.php',
    'view/merchant/commerce_dossiers.php',
    'view/merchant/commerce_dashboard.php',
    'view/merchant/plans.php',
    'app/service/ProductFeedbackService.php',
    'app/service/PlanService.php',
];
foreach ($copySources as $source) {
    $content = $read($source);
    foreach (['请联系管理员', '图片服务', '积分', '冻结旧任务', '先预留点数', '字段来源', '账号、Token'] as $retiredCopy) {
        $assert(!str_contains($content, $retiredCopy), "Retired merchant wording in {$source}: {$retiredCopy}");
    }
}
$listings = $read('view/merchant/commerce_listings.php');
$assert(str_contains($listings, 'elseif (!$dossiers)') && str_contains($listings, '查看店铺连接'), 'Listings have no action when a confirmed dossier has no shop connection.');
$assert(str_contains($listings, 'merchant_operation_error($publication[\'last_error_message\']'), 'Platform preflight diagnostics bypass visible copy mapping.');

foreach (['view/partials/public_header.php', 'view/partials/admin_header.php', 'view/auth/login.php', 'view/auth/register.php', 'view/auth/forgot_password.php', 'view/admin_auth/login.php', 'view/install/index.php', 'view/install/locked.php'] as $source) {
    $assert(str_contains($read($source), '/static/vendor/lucide-0.468.0.min.js'), "Local icons are missing in {$source}.");
}
$assert(is_file($root . '/public/static/vendor/lucide-0.468.0.min.js'), 'Local Lucide asset is missing.');
$assert(str_contains($read('view/partials/admin_header.php'), 'href="#main-content"'), 'Administrator skip link is missing.');

echo "Audience-visible copy contracts completed successfully.\n";
