<?php

declare(strict_types=1);

$root = dirname(__DIR__, 3);
foreach (['README.md', 'CONTRIBUTING.md', 'SECURITY.md', 'THIRD_PARTY_NOTICES.md', 'docs/repository-guide.md', 'docs/DEPLOYMENT.md', 'docs/CONFIGURATION.md', 'docs/ARCHITECTURE.md'] as $path) {
    $source = file_get_contents($root . '/' . $path);
    if (!is_string($source) || preg_match('//u', $source) !== 1 || preg_match('/^#\s+\S/mu', $source) !== 1) {
        throw new RuntimeException('Public engineering document is missing or invalid: ' . $path);
    }
    preg_match_all('/\[[^\]]*\]\(([^)]+)\)/u', $source, $matches);
    foreach ($matches[1] as $link) {
        $target = rawurldecode(explode('#', $link, 2)[0]);
        if ($target === '' || preg_match('~^[a-z][a-z0-9+.-]*:~i', $target) === 1) continue;
        $resolved = realpath(dirname($root . '/' . $path) . '/' . $target);
        if ($resolved === false || !str_starts_with($resolved, $root . DIRECTORY_SEPARATOR) || !is_file($resolved)) {
            throw new RuntimeException('Public technical link is invalid: ' . $path . ' -> ' . $target);
        }
    }
}
echo "engineering_process_contracts: ok\n";
