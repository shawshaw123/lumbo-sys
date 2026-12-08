<?php
/**
 * Creates the database and loads the schema and seed data.
 *
 *   php tools/install.php              first install (fails if the database already has tables)
 *   php tools/install.php --demo       also load demo accounts (development only)
 *   php tools/install.php --fresh      ERASE all tables and rebuild (development only)
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/install_lib.php';

$args  = array_slice($argv, 1);
$demo  = in_array('--demo', $args, true);
$fresh = in_array('--fresh', $args, true);
$name  = (string) config('db.name');

try {
    install_database($name, $demo, $fresh);
    ensure_storage();
} catch (Throwable $e) {
    fwrite(STDERR, 'Install failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

echo "Database '$name' installed" . ($demo ? ' with demo accounts (password: Password123!)' : '') . '.' . PHP_EOL;
