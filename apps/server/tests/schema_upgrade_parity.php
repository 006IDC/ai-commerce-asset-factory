<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$sourceDatabase = (string) ($argv[1] ?? '');
if ($sourceDatabase === '' || !is_file($sourceDatabase)) {
    throw new RuntimeException('Usage: php tests/schema_upgrade_parity.php /absolute/path/to/existing.sqlite');
}
$sourceRealPath = realpath($sourceDatabase);
if ($sourceRealPath === false) {
    throw new RuntimeException('The existing SQLite database could not be resolved.');
}

$temporaryDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR
    . 'asset-factory-schema-' . getmypid() . '-' . bin2hex(random_bytes(4));
if (!mkdir($temporaryDirectory, 0700, true) && !is_dir($temporaryDirectory)) {
    throw new RuntimeException('Unable to create the schema parity temporary directory.');
}
$upgradedDatabase = $temporaryDirectory . '/upgraded.sqlite';
$freshDatabase = $temporaryDirectory . '/fresh.sqlite';

$cleanup = static function () use ($temporaryDirectory): void {
    foreach (glob($temporaryDirectory . DIRECTORY_SEPARATOR . '*') ?: [] as $candidate) {
        if (is_file($candidate)) {
            @unlink($candidate);
        }
    }
    @rmdir($temporaryDirectory);
};
register_shutdown_function($cleanup);

$quotedDestination = str_replace("'", "''", $upgradedDatabase);
$source = new PDO('sqlite:' . $sourceRealPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$source->exec("VACUUM INTO '{$quotedDestination}'");
unset($source);

$baseEnvironment = getenv();
$baseEnvironment = is_array($baseEnvironment) ? $baseEnvironment : [];
$environmentFor = static fn (string $database): array => array_merge($baseEnvironment, [
    'PHP_ENV_NAME' => 'testing',
    'PHP_DB_DRIVER' => 'sqlite',
    'PHP_DB_DATABASE' => $database,
    'PHP_APP_DEBUG' => 'false',
    'PHP_APP_KEY' => 'base64:' . base64_encode(str_repeat('t', 32)),
    'PHP_ADMIN_EMAIL' => 'admin@example.test',
    'PHP_ADMIN_INITIAL_PASSWORD' => 'TestOnly!2026',
]);
$run = static function (array $command, array $environment, string $label) use ($root): string {
    $stdout = tempnam(sys_get_temp_dir(), 'asset-schema-stdout-');
    $stderr = tempnam(sys_get_temp_dir(), 'asset-schema-stderr-');
    if ($stdout === false || $stderr === false) {
        throw new RuntimeException("Unable to allocate {$label} output files.");
    }
    $process = proc_open($command, [
        0 => ['pipe', 'r'],
        1 => ['file', $stdout, 'w'],
        2 => ['file', $stderr, 'w'],
    ], $pipes, $root, $environment);
    if (!is_resource($process)) {
        @unlink($stdout);
        @unlink($stderr);
        throw new RuntimeException("Unable to start {$label}.");
    }
    if (isset($pipes[0]) && is_resource($pipes[0])) {
        fclose($pipes[0]);
    }
    $exitCode = proc_close($process);
    $output = trim((string) file_get_contents($stdout) . "\n" . (string) file_get_contents($stderr));
    @unlink($stdout);
    @unlink($stderr);
    if ($exitCode !== 0 || preg_match('/fatal error|uncaught (?:throwable|exception|error)|exception trace/i', $output)) {
        throw new RuntimeException("{$label} failed with exit {$exitCode}:\n{$output}");
    }
    return $output;
};

$schemaSnapshot = static function (string $database): array {
    $pdo = new PDO('sqlite:' . $database, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $tables = $pdo->query(
        "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
    )->fetchAll(PDO::FETCH_COLUMN);
    $schema = [];
    foreach ($tables as $table) {
        $quoted = '"' . str_replace('"', '""', (string) $table) . '"';
        $columns = $pdo->query("PRAGMA table_info({$quoted})")->fetchAll(PDO::FETCH_ASSOC);
        $indexes = $pdo->query("PRAGMA index_list({$quoted})")->fetchAll(PDO::FETCH_ASSOC);
        $normalizedIndexes = [];
        foreach ($indexes as $index) {
            $indexName = (string) ($index['name'] ?? '');
            if (str_starts_with($indexName, 'sqlite_autoindex_')) {
                continue;
            }
            $indexQuoted = '"' . str_replace('"', '""', $indexName) . '"';
            $indexColumns = $pdo->query("PRAGMA index_info({$indexQuoted})")->fetchAll(PDO::FETCH_ASSOC);
            $normalizedIndexes[$indexName] = [
                'unique' => (int) ($index['unique'] ?? 0),
                'origin' => (string) ($index['origin'] ?? ''),
                'columns' => array_values(array_map(
                    static fn (array $column): string => (string) ($column['name'] ?? ''),
                    $indexColumns
                )),
            ];
        }
        ksort($normalizedIndexes, SORT_STRING);
        $normalizedColumns = [];
        foreach ($columns as $column) {
            $columnName = (string) ($column['name'] ?? '');
            $normalizedColumns[$columnName] = [
                'name' => (string) ($column['name'] ?? ''),
                'type' => preg_match('/^(?:BIG)?INT(?:EGER)?$/i', trim((string) ($column['type'] ?? '')))
                    ? 'INTEGER'
                    : strtoupper(trim((string) ($column['type'] ?? ''))),
                'notnull' => (int) ($column['notnull'] ?? 0),
                'pk' => (int) ($column['pk'] ?? 0),
            ];
        }
        ksort($normalizedColumns, SORT_STRING);
        $schema[(string) $table] = [
            'columns' => $normalizedColumns,
            'indexes' => $normalizedIndexes,
        ];
    }
    return $schema;
};

$seedSnapshot = static function (string $database): array {
    $pdo = new PDO('sqlite:' . $database, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $fetch = static function (PDO $pdo, string $sql): array {
        return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    };
    return [
        'prompt_templates' => $fetch(
            $pdo,
            'SELECT code,scene,platform,asset_type,is_system,is_default,status '
            . 'FROM prompt_templates WHERE is_system = 1 ORDER BY code'
        ),
        'schema_migrations' => $fetch(
            $pdo,
            'SELECT version,checksum FROM schema_migrations ORDER BY version'
        ),
    ];
};

$upgradeEnvironment = $environmentFor($upgradedDatabase);
$firstOutput = $run([PHP_BINARY, 'think', 'app:upgrade'], $upgradeEnvironment, 'first old-database upgrade');
$firstSchema = $schemaSnapshot($upgradedDatabase);
$firstSeeds = $seedSnapshot($upgradedDatabase);
$secondOutput = $run([PHP_BINARY, 'think', 'app:upgrade'], $upgradeEnvironment, 'second old-database upgrade');
$secondSchema = $schemaSnapshot($upgradedDatabase);
$secondSeeds = $seedSnapshot($upgradedDatabase);
if ($firstSchema !== $secondSchema || $firstSeeds !== $secondSeeds) {
    throw new RuntimeException('The second old-database upgrade changed schema, indexes, or canonical seed identities.');
}

$run(
    [PHP_BINARY, __DIR__ . '/support/prepare_isolated_database.php', $freshDatabase],
    $environmentFor($freshDatabase),
    'fresh database preparation'
);
$freshSchema = $schemaSnapshot($freshDatabase);
$freshSeeds = $seedSnapshot($freshDatabase);
if ($secondSchema !== $freshSchema) {
    $oldOnly = array_values(array_diff(array_keys($secondSchema), array_keys($freshSchema)));
    $freshOnly = array_values(array_diff(array_keys($freshSchema), array_keys($secondSchema)));
    $different = [];
    foreach (array_intersect(array_keys($secondSchema), array_keys($freshSchema)) as $table) {
        if ($secondSchema[$table] !== $freshSchema[$table]) {
            $different[] = $table;
        }
    }
    throw new RuntimeException(
        'Upgraded and fresh schemas differ. old_only=' . json_encode($oldOnly)
        . ' fresh_only=' . json_encode($freshOnly)
        . ' different=' . json_encode($different)
    );
}
if ($secondSeeds !== $freshSeeds) {
    throw new RuntimeException('Upgraded and fresh canonical seed identities differ.');
}
if (!str_contains($firstOutput, 'Database upgrade completed.')
    || !str_contains($secondOutput, 'Database upgrade completed.')) {
    throw new RuntimeException('Upgrade commands did not report successful completion.');
}

echo 'Schema upgrade parity completed successfully: '
    . count($secondSchema) . " tables, two idempotent upgrades, fresh schema and seeds matched.\n";
