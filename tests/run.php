<?php
/**
 * Test runner. Plain PHP, no Composer needed.
 *
 *   php tests/run.php            run every tests/*_test.php
 *   php tests/run.php router     run only files whose name contains "router"
 *
 * The runner rebuilds the test database (config test_db.name, default bidis_test) with demo data
 * before running, so tests never touch the development database.
 * Each test file returns an array of  'description' => function (): void { ... }.
 */
declare(strict_types=1);

require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/../tools/install_lib.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/../api/index.php';   // defines api_handle(); does not dispatch under CLI

$testDb = (string) config('test_db.name', 'bidis_test');
if ($testDb === (string) config('db.name')) {
    fwrite(STDERR, "test_db.name must differ from db.name\n");
    exit(1);
}
config_set('db.name', $testDb);
config_set('paths.uploads', sys_get_temp_dir() . '/bidis_test_uploads');
config_set('paths.logs', sys_get_temp_dir() . '/bidis_test_logs');
config_set('paths.backups', sys_get_temp_dir() . '/bidis_test_backups');
config_set('uploads.mover', 'rename');   // fake uploads are plain temp files, not real HTTP uploads
foreach (glob(config('paths.backups') . '/*.sql') ?: [] as $old) {   // each run starts with no backups
    unlink($old);
}
install_database($testDb, demo: true, fresh: true);
ensure_storage();

$filter = $argv[1] ?? '';
$files = glob(__DIR__ . '/*_test.php');
$passed = $failed = 0;

foreach ($files as $file) {
    if ($filter !== '' && !str_contains(basename($file), $filter)) {
        continue;
    }
    $tests = require $file;
    echo basename($file) . PHP_EOL;
    foreach ($tests as $name => $fn) {
        reset_request_state();
        db()->beginTransaction();             // every test runs in a transaction that is rolled back
        try {
            $fn();
            echo "  \033[32mPASS\033[0m $name" . PHP_EOL;
            $passed++;
        } catch (Throwable $e) {
            echo "  \033[31mFAIL\033[0m $name" . PHP_EOL;
            echo '       ' . $e::class . ': ' . $e->getMessage() . PHP_EOL;
            echo '       at ' . basename($e->getFile()) . ':' . $e->getLine() . PHP_EOL;
            $failed++;
        } finally {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
        }
    }
}

echo PHP_EOL . "$passed passed, $failed failed" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
