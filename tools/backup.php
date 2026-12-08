<?php
/**
 * Daily database backup (NFR-11). Schedule it in Windows Task Scheduler for the end of each working day:
 *
 *   Program:   C:\xampp\php\php.exe
 *   Arguments: "D:\path\to\lumbo-sys\tools\backup.php"
 *
 * Keeps the newest 30 daily backups. Copy storage/backups and storage/uploads to the external drive.
 * Exit code 0 on success, 1 on failure (Task Scheduler shows the result).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../core/bootstrap.php';

try {
    $name = backup_database('daily');
    audit(null, 'BACKUP_DATABASE', 'audit_log', null, "$name (scheduled)");
    $pruned = prune_backups('daily', (int) config('backups.keep_daily', 30));
    echo "Backup saved: storage/backups/$name" . ($pruned ? " ($pruned old daily backup(s) removed)" : '') . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'Backup failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
