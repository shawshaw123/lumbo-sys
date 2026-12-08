<?php
/**
 * db() returns the shared PDO connection.
 * Real prepared statements only (no emulation), exceptions on error, utf8mb4.
 * Requires: config db.host, db.port, db.name, db.user, db.password.
 */
declare(strict_types=1);

function db(): PDO
{
    static $pdo = null;
    static $dsnUsed = null;

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        config('db.host'),
        (int) config('db.port', 3306),
        config('db.name'),
    );

    // Reconnect if a test switched databases.
    if ($pdo === null || $dsnUsed !== $dsn) {
        $pdo = new PDO($dsn, (string) config('db.user'), (string) config('db.password'), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        $pdo->exec("SET time_zone = '+08:00'");
        // Same strictness as a default MySQL 8 install, even on XAMPP's MariaDB:
        // invalid ENUM values, bad dates, and too-long strings are errors, not silent truncation.
        $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,"
            . "ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION,ONLY_FULL_GROUP_BY'");
        $dsnUsed = $dsn;
    }
    return $pdo;
}

/**
 * Runs $fn inside a transaction and returns its result. Rolls back and rethrows on any error.
 * Nested calls reuse the outer transaction.
 */
function db_transaction(callable $fn): mixed
{
    $pdo = db();
    if ($pdo->inTransaction()) {
        return $fn($pdo);
    }
    $pdo->beginTransaction();
    try {
        $result = $fn($pdo);
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** Prepares and executes a statement in one step. */
function db_run(string $sql, array $params = []): PDOStatement
{
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

/** Returns the first row, or null. */
function db_one(string $sql, array $params = []): ?array
{
    $row = db_run($sql, $params)->fetch();
    return $row === false ? null : $row;
}

/** Returns all rows. */
function db_all(string $sql, array $params = []): array
{
    return db_run($sql, $params)->fetchAll();
}
