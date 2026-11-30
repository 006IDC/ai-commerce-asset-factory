<?php

declare(strict_types=1);

$root = isset($argv[1]) ? rtrim((string) $argv[1], DIRECTORY_SEPARATOR) : dirname(__DIR__, 2);
$autoload = $root . '/vendor/autoload.php';
$appRoot = $root . '/app';

if (!is_file($autoload) || !is_dir($appRoot)) {
    fwrite(STDERR, "Release autoload verification requires vendor/autoload.php and app/.\n");
    exit(1);
}

require $autoload;

$declarationTokens = [T_CLASS, T_INTERFACE, T_TRAIT];
if (defined('T_ENUM')) {
    $declarationTokens[] = T_ENUM;
}

$symbols = [];
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($appRoot, FilesystemIterator::SKIP_DOTS)
);
foreach ($iterator as $file) {
    if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
        continue;
    }

    $source = file_get_contents($file->getPathname());
    if (!is_string($source)) {
        fwrite(STDERR, 'Unable to read first-party PHP source: ' . $file->getPathname() . "\n");
        exit(1);
    }

    $tokens = token_get_all($source);
    $previousSignificant = null;
    $count = count($tokens);
    $declaresSymbol = false;
    for ($index = 0; $index < $count; $index++) {
        $token = $tokens[$index];
        if (is_array($token) && in_array($token[0], $declarationTokens, true)) {
            if ($token[0] === T_CLASS && in_array($previousSignificant, [T_NEW, T_DOUBLE_COLON], true)) {
                continue;
            }
            $declaresSymbol = true;
            break;
        }

        if (is_array($token) && !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            $previousSignificant = $token[0];
        } elseif (!is_array($token) && trim($token) !== '') {
            $previousSignificant = $token;
        }
    }
    if ($declaresSymbol) {
        $relative = substr($file->getPathname(), strlen($appRoot) + 1, -4);
        $symbols[] = 'app\\' . str_replace(DIRECTORY_SEPARATOR, '\\', $relative);
    }
}

$missing = [];
foreach (array_values(array_unique($symbols)) as $symbol) {
    $loaded = class_exists($symbol, true)
        || interface_exists($symbol, true)
        || trait_exists($symbol, true)
        || (function_exists('enum_exists') && enum_exists($symbol, true));
    if (!$loaded) {
        $missing[] = $symbol;
    }
}

if ($missing !== []) {
    fwrite(STDERR, "First-party symbols missing from the release autoloader:\n- " . implode("\n- ", $missing) . "\n");
    exit(1);
}

echo sprintf("First-party release autoload verified (%d symbols).\n", count($symbols));
