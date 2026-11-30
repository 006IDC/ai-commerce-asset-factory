<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$read = static fn (string $path): string => (string) file_get_contents($root . '/' . $path);
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$tokens = $read('public/static/design-tokens.css');
foreach ([
    '--ds-nav: #101828',
    '--ds-bg: #f5f7fb',
    '--ds-surface: #ffffff',
    '--ds-text: #151923',
    '--ds-text-secondary: #5f6878',
    '--ds-border: #e1e6ef',
    '--ds-primary: #3156d9',
    '--ds-primary-hover: #2748bd',
    '--ds-primary-soft: #eef2ff',
    '--ds-radius-control: 10px',
    '--ds-radius-card: 12px',
    '--merchant-sidebar-width: 224px',
    '--merchant-canvas-sidebar-width: 72px',
    '--topbar-height: 64px',
    '--content-max: 1200px',
    'Inter, "SF Pro Text", "PingFang SC", "Noto Sans SC"',
] as $contract) {
    $assert(str_contains($tokens, $contract), "Canonical design token is missing {$contract}.");
}

foreach (['--page: var(--ds-bg)', '--brand: var(--ds-primary)', '--landing-accent: var(--ds-primary)', '--admin-teal: var(--ds-primary)'] as $alias) {
    $assert(str_contains($tokens, $alias), "Required design alias is missing {$alias}.");
}

$shells = [
    'view/partials/public_header.php' => ['landing.css'],
    'view/partials/merchant_header.php' => ['app.css', 'merchant-studio.css'],
    'view/partials/admin_header.php' => ['app.css', 'admin-shell.css'],
    'view/auth/login.php' => ['app.css', 'auth.css'],
    'view/auth/register.php' => ['app.css', 'auth.css'],
    'view/auth/forgot_password.php' => ['app.css', 'auth.css'],
    'view/admin_auth/login.php' => ['app.css', 'auth.css'],
];
foreach ($shells as $path => $assets) {
    $source = $read($path);
    $tokenPosition = strpos($source, '/static/design-tokens.css?v=');
    $assert($tokenPosition !== false, "{$path} does not load canonical design tokens.");
    foreach ($assets as $asset) {
        $assetPosition = strpos($source, '/static/' . $asset);
        $assert($assetPosition !== false && $tokenPosition < $assetPosition, "{$path} does not load tokens before {$asset}.");
    }
}

$styleFiles = [
    'design-tokens.css',
    'app.css',
    'auth.css',
    'landing.css',
    'merchant-studio.css',
    'product-launch-workbench.css',
    'free-create-workbench.css',
    'creative-editor-studio.css',
    'sku-catalog.css',
    'sku-workbench.css',
    'asset-library.css',
    'image-tools.css',
    'task-records.css',
    'admin-shell.css',
];
$allStyles = '';
foreach ($styleFiles as $stylesheet) {
    $source = $read('public/static/' . $stylesheet);
    $allStyles .= "\n" . $source;
    $assert(
        preg_match('/font-weight:\s*(?:540|550|560|580|650|680|750|800)\b/', $source) !== 1
            && preg_match('/font:\s*(?:750|800)\b/', $source) !== 1,
        "{$stylesheet} contains a non-system font weight."
    );
}
foreach (['#14b8a6', '#06b6d4', '#087c8f', '#055b69', '#2dd4bf', '#22d3ee', 'linear-gradient(', 'radial-gradient('] as $retired) {
    $assert(!str_contains(strtolower($allStyles), strtolower($retired)), "Current interface contains retired visual language: {$retired}.");
}

foreach (['experience.css', 'commercial-workbench.css'] as $retiredFile) {
    $assert(!is_file($root . '/public/static/' . $retiredFile), "Retired override sheet still exists: {$retiredFile}.");
}

$appCss = $read('public/static/app.css');
foreach ([':focus-visible', 'min-height: 44px', '@media (prefers-reduced-motion: reduce)'] as $baseContract) {
    $assert(str_contains($appCss, $baseContract), "Base UI contract is missing {$baseContract}.");
}
$authCss = $read('public/static/auth.css');
$assert(
    str_contains($authCss, '.auth-switch a { display: inline-flex; min-height: 44px;'),
    'Authentication account-switch links do not preserve a 44px touch target.'
);
$assert(substr_count($allStyles, 'object-fit: contain') >= 6, 'Product and generated image surfaces are not consistently protected from cropping.');

function tokenContrast(string $foreground, string $background): float
{
    $luminance = static function (string $hex): float {
        $hex = ltrim($hex, '#');
        $channels = array_map(static fn (int $offset): float => hexdec(substr($hex, $offset, 2)) / 255, [0, 2, 4]);
        $channels = array_map(static fn (float $value): float => $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4, $channels);
        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    };
    $first = $luminance($foreground);
    $second = $luminance($background);
    return (max($first, $second) + 0.05) / (min($first, $second) + 0.05);
}

foreach ([['#151923', '#ffffff'], ['#f7f9fc', '#101828'], ['#ffffff', '#3156d9']] as [$foreground, $background]) {
    $assert(tokenContrast($foreground, $background) >= 4.5, "Primary text contrast fails WCAG AA: {$foreground} on {$background}.");
}

echo "Enterprise design token contract tests completed successfully.\n";
