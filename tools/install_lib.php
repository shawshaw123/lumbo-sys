<?php
/**
 * Database installation helpers, shared by tools/install.php and tests/run.php.
 */
declare(strict_types=1);

/** Connects to the MySQL server without selecting a database. */
function server_pdo(): PDO
{
    $dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', config('db.host'), (int) config('db.port', 3306));
    return new PDO($dsn, (string) config('db.user'), (string) config('db.password'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
}

/** Splits a .sql file into statements. Statements end with ';' at the end of a line. */
function sql_statements(string $file): array
{
    $sql = file_get_contents($file);
    if ($sql === false) {
        throw new RuntimeException("Cannot read $file");
    }
    $lines = [];
    foreach (preg_split('/\R/', $sql) as $line) {
        if (preg_match('/^\s*--/', $line)) {
            continue; // whole-line comment
        }
        $lines[] = $line;
    }
    $parts = preg_split('/;\s*$/m', implode("\n", $lines));
    return array_values(array_filter(array_map('trim', $parts), fn($s) => $s !== ''));
}

function run_sql_file(PDO $pdo, string $file): void
{
    foreach (sql_statements($file) as $i => $stmt) {
        try {
            $pdo->exec($stmt);
        } catch (PDOException $e) {
            throw new RuntimeException(sprintf("%s, statement %d failed: %s\n%s", basename($file), $i + 1, $e->getMessage(), $stmt), 0, $e);
        }
    }
}

/** Names of the tables in a database. */
function existing_tables(PDO $server, string $dbName): array
{
    $q = $server->prepare('SELECT table_name FROM information_schema.tables WHERE table_schema = ?');
    $q->execute([$dbName]);
    return $q->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Creates the database (if needed) and loads schema.sql + seed.sql (+ demo.sql).
 * Refuses to touch a database that already has tables unless $fresh is true,
 * because schema.sql drops and recreates every table.
 */
function install_database(string $dbName, bool $demo, bool $fresh): void
{
    if (!preg_match('/^[A-Za-z0-9_]+$/', $dbName)) {
        throw new InvalidArgumentException("Invalid database name: $dbName");
    }
    $server = server_pdo();
    $server->exec("CREATE DATABASE IF NOT EXISTS `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    if (existing_tables($server, $dbName) && !$fresh) {
        throw new RuntimeException("Database '$dbName' already has tables. Re-run with --fresh to ERASE and rebuild it.");
    }

    $server->exec("USE `$dbName`");
    $server->exec("SET time_zone = '+08:00'");
    $sqlDir = APP_ROOT . '/sql';
    run_sql_file($server, "$sqlDir/schema.sql");
    run_sql_file($server, "$sqlDir/seed.sql");
    if ($demo) {
        run_sql_file($server, "$sqlDir/demo.sql");
    }
}

/** Creates the storage folders outside the web root. */
function ensure_storage(): void
{
    foreach (['paths.uploads', 'paths.backups', 'paths.logs'] as $key) {
        $dir = (string) config($key);
        if (!is_dir($dir)) {
            mkdir($dir, 0770, true);
        }
    }
}
