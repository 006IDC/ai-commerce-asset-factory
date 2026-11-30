<?php

declare(strict_types=1);

use app\support\Installer;
use app\support\Web;
use think\App;
use think\facade\Db;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$databasePath = (string) ($argv[1] ?? '');
$temporaryRoot = rtrim((string) realpath(sys_get_temp_dir()), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
$databaseDirectory = $databasePath !== '' ? realpath(dirname($databasePath)) : false;
if ($databasePath === ''
    || $databaseDirectory === false
    || !str_starts_with(rtrim($databaseDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR, $temporaryRoot)
    || !str_ends_with($databasePath, '.sqlite')) {
    throw new RuntimeException('The isolated test database must be a new SQLite file under the system temporary directory.');
}
foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm'] as $candidate) {
    if (is_file($candidate) && !unlink($candidate)) {
        throw new RuntimeException('Unable to clear an earlier isolated test database file.');
    }
}

putenv('PHP_ENV_NAME=testing');
putenv('PHP_DB_DRIVER=sqlite');
putenv('PHP_DB_DATABASE=' . $databasePath);
putenv('PHP_APP_DEBUG=false');
putenv('PHP_APP_KEY=base64:' . base64_encode(str_repeat('t', 32)));
putenv('PHP_ADMIN_EMAIL=admin@example.test');
putenv('PHP_ADMIN_INITIAL_PASSWORD=TestOnly!2026');

$root = dirname(__DIR__, 2);
$schema = (string) file_get_contents($root . '/database/schema.sqlite.sql');
if ($schema === '') {
    throw new RuntimeException('The SQLite baseline schema is empty.');
}
$pdo = new PDO('sqlite:' . $databasePath);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec($schema);
unset($pdo);

$app = (new App($root))->initialize();
$app->make(Installer::class)->initializeApplication();
$now = Web::now();
$adminId = (int) Db::name('admin_users')->insertGetId([
    'name' => '测试管理员',
    'email' => 'admin@example.test',
    'password_hash' => password_hash('TestOnly!2026', PASSWORD_DEFAULT),
    'role' => 'super_admin',
    'status' => 'active',
    'created_at' => $now,
    'updated_at' => $now,
]);
$merchantId = (int) Db::name('merchants')->insertGetId([
    'name' => '测试商户',
    'slug' => 'test-merchant',
    'status' => 'active',
    'plan_code' => 'trial',
    'credit_balance' => 100000,
    'created_at' => $now,
    'updated_at' => $now,
]);
$merchantUserId = (int) Db::name('merchant_users')->insertGetId([
    'merchant_id' => $merchantId,
    'name' => '测试商户',
    'email' => 'merchant@example.test',
    'password_hash' => password_hash('TestOnly!2026', PASSWORD_DEFAULT),
    'role' => 'owner',
    'status' => 'active',
    'created_at' => $now,
    'updated_at' => $now,
]);
Db::name('merchants')->where('id', $merchantId)->update(['owner_user_id' => $merchantUserId]);
Db::name('admin_onboarding_progress')->insert([
    'admin_id' => $adminId,
    'status' => 'completed',
    'current_step' => 'complete',
    'step_state_json' => '{}',
    'started_at' => $now,
    'completed_at' => $now,
    'created_at' => $now,
    'updated_at' => $now,
]);

echo "Isolated SQLite test database prepared.\n";
