<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$requestedTests = array_slice($argv, 1);
$tests = $requestedTests !== [] ? $requestedTests : [
    'security_regressions.php',
    'dependency_compatibility.php',
    'remote_media_url_guard.php',
    'release_frontend_dependencies.php',
    'visible_copy_contracts.php',
    'text_inference_protocol_contracts.php',
    'engineering_process_contracts.php',
    'vertical_focus_contracts.php',
    'vertical_focus_migration.php',
    'vertical_ui_contracts.php',
    'ui_layout_regressions.php',
    'prompt_snapshot_regression.php',
    'product_launch_billing_conservation.php',
    'content_safety_diagnostic.php',
    'content_safety_subprocess_regression.php',
    'generation_language_consistency.php',
    'job_result_consistency.php',
    'commerce_foundation_contracts.php',
    'commerce_merchant_file_import.php',
    'commerce_http_contracts.php',
    'commerce_ui_contracts.php',
    'commerce_admin_contracts.php',
    'commerce_worker_contracts.php',
    'commerce_worker_runtime.php',
    'video_generation_contracts.php',
    'extension_contracts.php',
];

$temporaryDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR
    . 'asset-factory-contracts-' . getmypid() . '-' . bin2hex(random_bytes(4));
if (!mkdir($temporaryDirectory, 0700, true) && !is_dir($temporaryDirectory)) {
    throw new RuntimeException('Unable to create the isolated contract-test directory.');
}
$cleanupDatabase = static function (string $databasePath): void {
    foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm'] as $candidate) {
        if (is_file($candidate)) {
            @unlink($candidate);
        }
    }
};
register_shutdown_function(static function () use ($temporaryDirectory): void {
    foreach (glob($temporaryDirectory . DIRECTORY_SEPARATOR . '*') ?: [] as $candidate) {
        if (is_file($candidate)) {
            @unlink($candidate);
        }
    }
    @rmdir($temporaryDirectory);
});
$baseEnvironment = getenv();
$baseEnvironment = is_array($baseEnvironment) ? $baseEnvironment : [];
$testKey = 'base64:' . base64_encode(str_repeat('t', 32));

$failed = [];
$completed = 0;
foreach ($tests as $test) {
    $test = basename((string) $test);
    $path = __DIR__ . DIRECTORY_SEPARATOR . $test;
    if (!is_file($path) || $test === basename(__FILE__)) {
        $failed[] = $test . ': test file does not exist';
        continue;
    }

    $databasePath = $temporaryDirectory . DIRECTORY_SEPARATOR
        . preg_replace('/[^a-z0-9_.-]+/i', '-', $test) . '.sqlite';
    $testEnvironment = array_merge($baseEnvironment, [
        'PHP_ENV_NAME' => 'testing',
        'PHP_DB_DRIVER' => 'sqlite',
        'PHP_DB_DATABASE' => $databasePath,
        'PHP_APP_DEBUG' => 'false',
        'PHP_APP_KEY' => $testKey,
        'PHP_ADMIN_EMAIL' => 'admin@example.test',
        'PHP_ADMIN_INITIAL_PASSWORD' => 'TestOnly!2026',
    ]);
    $prepareOutput = tempnam(sys_get_temp_dir(), 'asset-test-prepare-');
    if ($prepareOutput === false) {
        $failed[] = $test . ': unable to allocate database preparation output';
        continue;
    }
    $prepareProcess = proc_open(
        [PHP_BINARY, __DIR__ . '/support/prepare_isolated_database.php', $databasePath],
        [
            0 => ['pipe', 'r'],
            1 => ['file', $prepareOutput, 'w'],
            2 => ['file', $prepareOutput, 'a'],
        ],
        $preparePipes,
        $root,
        $testEnvironment
    );
    if (!is_resource($prepareProcess)) {
        @unlink($prepareOutput);
        $failed[] = $test . ': unable to prepare isolated database';
        continue;
    }
    if (isset($preparePipes[0]) && is_resource($preparePipes[0])) {
        fclose($preparePipes[0]);
    }
    $prepareExit = proc_close($prepareProcess);
    $prepareText = trim((string) file_get_contents($prepareOutput));
    @unlink($prepareOutput);
    if ($prepareExit !== 0 || !is_file($databasePath)) {
        $failed[] = sprintf(
            '%s: isolated database preparation failed with exit=%d%s',
            $test,
            $prepareExit,
            $prepareText !== '' ? ' output=' . $prepareText : ''
        );
        $cleanupDatabase($databasePath);
        continue;
    }

    $stdoutFile = tempnam(sys_get_temp_dir(), 'asset-test-stdout-');
    $stderrFile = tempnam(sys_get_temp_dir(), 'asset-test-stderr-');
    if ($stdoutFile === false || $stderrFile === false) {
        throw new RuntimeException('Unable to allocate contract-test output files.');
    }

    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, $path],
        [
            0 => ['pipe', 'r'],
            1 => ['file', $stdoutFile, 'w'],
            2 => ['file', $stderrFile, 'w'],
        ],
        $pipes,
        $root,
        $testEnvironment
    );
    if (!is_resource($process)) {
        @unlink($stdoutFile);
        @unlink($stderrFile);
        $failed[] = $test . ': unable to start PHP process';
        continue;
    }
    if (isset($pipes[0]) && is_resource($pipes[0])) {
        fclose($pipes[0]);
    }

    $exitCode = proc_close($process);
    $stdout = (string) file_get_contents($stdoutFile);
    $stderr = (string) file_get_contents($stderrFile);
    @unlink($stdoutFile);
    @unlink($stderrFile);
    $cleanupDatabase($databasePath);
    $output = trim($stdout . ($stderr !== '' ? PHP_EOL . $stderr : ''));

    echo PHP_EOL . '=== ' . $test . ' ===' . PHP_EOL;
    if ($output !== '') {
        echo $output . PHP_EOL;
    }

    $renderedException = preg_match(
        '/(?:^|\n)\s*(?:(?:PHP )?Fatal error:|Uncaught\s+(?:Throwable|Exception|Error)|Exception trace:|\[(?:[A-Za-z_\\\\][A-Za-z0-9_\\\\]*Exception)\])/',
        $output
    ) === 1;
    if ($exitCode !== 0 || $renderedException) {
        $failed[] = sprintf('%s: exit=%d rendered_exception=%s', $test, $exitCode, $renderedException ? 'yes' : 'no');
    } else {
        $completed++;
    }
}

if ($failed !== []) {
    fwrite(STDERR, PHP_EOL . "Contract test suite failed:\n- " . implode("\n- ", $failed) . PHP_EOL);
    exit(1);
}

echo PHP_EOL . sprintf(
    "Contract test suite completed successfully (%d/%d).\n",
    $completed,
    count($tests)
);
