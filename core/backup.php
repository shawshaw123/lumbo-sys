<?php
/**
 * Database backup and restoration (FR-45, NFR-11, Table 2.8), shared by api/backup.php and tools/backup.php.
 *
 * Backups are mysqldump files in storage/backups (outside the web root), named
 *   bidis-YYYYMMDD-HHMMSS-<label>.sql      label: manual, daily, pre-restore, uploaded
 * The database password is passed in a temporary option file, never on the command line,
 * so it does not appear in the process list.
 *
 * Uploaded files (storage/uploads) are not in the SQL dump: copy that folder to the external drive too.
 */
declare(strict_types=1);

const BACKUP_NAME_PATTERN = '/^bidis-\d{8}-\d{6}-[a-z-]{1,20}\.sql$/';

function backup_dir(): string
{
    $dir = rtrim((string) config('paths.backups', APP_ROOT . '/storage/backups'), '/\\');
    if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
        throw new RuntimeException("Cannot create backup folder $dir");
    }
    return $dir;
}

/** Absolute path of a backup by name. Rejects anything that is not a plain backup file name. */
function backup_path(string $name): string
{
    if (!preg_match(BACKUP_NAME_PATTERN, $name)) {
        fail(404, 'backup_not_found', 'Backup not found.');
    }
    $path = backup_dir() . '/' . $name;
    if (!is_file($path)) {
        fail(404, 'backup_not_found', 'Backup not found.');
    }
    return $path;
}

/** Writes a temporary MySQL option file with the connection credentials. Caller deletes it. */
function mysql_option_file(): string
{
    $file = tempnam(sys_get_temp_dir(), 'bidis');
    $quote = fn($v) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $v) . '"';
    file_put_contents($file, "[client]\n"
        . 'host=' . $quote(config('db.host')) . "\n"
        . 'port=' . (int) config('db.port', 3306) . "\n"
        . 'user=' . $quote(config('db.user')) . "\n"
        . 'password=' . $quote(config('db.password')) . "\n");
    @chmod($file, 0600);
    return $file;
}

/**
 * Runs a MySQL client program without a shell.
 * @param resource|null $stdin file handle to feed as standard input
 * @return array{0:int, 1:string} exit code and error output
 */
function run_mysql_tool(array $command, $stdin = null): array
{
    $descriptors = [0 => $stdin ?? ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open($command, $descriptors, $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($proc)) {
        return [-1, 'Could not start ' . basename($command[0])];
    }
    if ($stdin === null) {
        fclose($pipes[0]);
    }
    stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($proc), trim($err)];
}

/**
 * Dumps the database to storage/backups and returns the file name.
 * Throws ApiException 500 backup_failed if mysqldump fails (the partial file is removed).
 */
function backup_database(string $label = 'manual'): string
{
    $base = sprintf('bidis-%s-%s', date('Ymd-His'), preg_replace('/[^a-z-]/', '', strtolower($label)) ?: 'manual');
    $name = "$base.sql";
    for ($n = 2; is_file(backup_dir() . '/' . $name); $n++) {   // two backups in the same second
        $name = "$base-" . str_repeat('x', $n - 1) . '.sql';      // labels allow letters and hyphens only
    }
    $path = backup_dir() . '/' . $name;

    $opt = mysql_option_file();
    try {
        [$code, $err] = run_mysql_tool([
            (string) config('paths.mysqldump', 'mysqldump'),
            '--defaults-extra-file=' . $opt,
            '--single-transaction',          // consistent snapshot without locking users out
            '--default-character-set=utf8mb4',
            '--add-drop-table',
            '--result-file=' . $path,
            (string) config('db.name'),
        ]);
    } finally {
        @unlink($opt);
    }
    if ($code !== 0 || !is_file($path) || filesize($path) === 0) {
        @unlink($path);
        log_error("Backup failed (exit $code): $err");
        fail(500, 'backup_failed', 'The backup could not be completed. Check that MySQL is running and the backup folder has free space.');
    }
    return $name;
}

/**
 * Checks that a file is a mysqldump of this system's database before anything is restored.
 * 422 invalid_backup otherwise.
 */
function check_backup_file(string $path): void
{
    $head = (string) file_get_contents($path, false, null, 0, 4096);
    if (!preg_match('/^-- (MySQL|MariaDB) dump/m', $head)) {
        fail(422, 'invalid_backup', 'This file is not a database backup made by this system.');
    }
    $fh = fopen($path, 'r');
    $found = [];
    while (($line = fgets($fh)) !== false) {
        if (preg_match('/^CREATE TABLE `(\w+)`/', $line, $m)) {
            $found[$m[1]] = true;
        }
    }
    fclose($fh);
    $required = ['household', 'resident', 'user_account', 'document_type', 'document_request',
                 'request_attachment', 'document_issuance', 'announcement', 'audit_log'];
    $missing = array_diff($required, array_keys($found));
    if ($missing) {
        fail(422, 'invalid_backup', 'This backup is incomplete. Missing tables: ' . implode(', ', $missing) . '.');
    }
}

/**
 * Replaces the database with a backup. A "pre-restore" backup of the current data is taken first,
 * so a wrong restore can be undone. Returns the name of that safety backup.
 */
function restore_database(string $path): string
{
    check_backup_file($path);
    $safety = backup_database('pre-restore');

    $opt = mysql_option_file();
    $in = fopen($path, 'r');
    try {
        [$code, $err] = run_mysql_tool([
            (string) config('paths.mysql', 'mysql'),
            '--defaults-extra-file=' . $opt,
            '--default-character-set=utf8mb4',
            (string) config('db.name'),
        ], $in);
    } finally {
        fclose($in);
        @unlink($opt);
    }
    if ($code !== 0) {
        log_error("Restore failed (exit $code): $err");
        fail(500, 'restore_failed', "The restoration failed. The data before the attempt is saved as $safety; restore that file to undo any partial change.");
    }
    return $safety;
}

/** Lists backups, newest first. */
function list_backups(): array
{
    $items = [];
    foreach (glob(backup_dir() . '/bidis-*.sql') ?: [] as $file) {
        $name = basename($file);
        if (!preg_match(BACKUP_NAME_PATTERN, $name)) {
            continue;
        }
        $items[] = [
            'name'       => $name,
            'size_bytes' => filesize($file),
            'created_at' => date('c', (int) filemtime($file)),
            // "-x", "-xx" mark same-second duplicates; they keep the label they were made with
            'label'      => preg_replace('/^bidis-\d{8}-\d{6}-|(-x+)?\.sql$/', '', $name),
        ];
    }
    usort($items, fn($a, $b) => strcmp($b['name'], $a['name']));
    return $items;
}

/** Keeps the newest $keep backups of one label and deletes older ones. Returns how many were deleted. */
function prune_backups(string $label, int $keep): int
{
    $deleted = 0;
    $same = array_values(array_filter(list_backups(), fn($b) => $b['label'] === $label));
    foreach (array_slice($same, $keep) as $old) {
        if (@unlink(backup_dir() . '/' . $old['name'])) {
            $deleted++;
        }
    }
    return $deleted;
}
