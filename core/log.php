<?php
/**
 * Error log (NFR-12: log every error with the page and the action that caused it).
 * Writes to storage/logs/error.log, one line per entry.
 */
declare(strict_types=1);

function log_error(string $message, ?Throwable $e = null): void
{
    $dir = (string) config('paths.logs', APP_ROOT . '/storage/logs');
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }

    $page   = ($_SERVER['REQUEST_METHOD'] ?? 'CLI') . ' ' . ($_SERVER['REQUEST_URI'] ?? ($_SERVER['argv'][0] ?? ''));
    $user   = $_SESSION['account_id'] ?? '-';
    $line   = sprintf('[%s] %s user=%s %s', date('Y-m-d H:i:s'), $page, $user, $message);
    if ($e !== null) {
        $line .= sprintf(' | %s: %s at %s:%d', $e::class, $e->getMessage(), $e->getFile(), $e->getLine());
    }
    @file_put_contents($dir . '/error.log', $line . PHP_EOL, FILE_APPEND | LOCK_EX);
}
