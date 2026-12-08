<?php
/**
 * Backup and restoration endpoints (FR-45, TC-15). Administrator only.
 *
 *   POST /api/backup                  make a backup now → { name, size_bytes, ... }
 *   GET  /api/backups                 list backups on the server
 *   GET  /api/backups/{name}          download one (.sql)
 *   POST /api/restore                 JSON { backup: "<name>", confirm: "RESTORE" }
 *                                     or multipart { backup_file: <.sql>, confirm: "RESTORE" }
 */
declare(strict_types=1);

/** POST /api/backup */
function backup_create(array $args): Response
{
    $adminId = require_role([ROLE_ADMIN]);
    $name = backup_database('manual');
    audit($adminId, 'BACKUP_DATABASE', 'audit_log', null, $name);
    $info = array_values(array_filter(list_backups(), fn($b) => $b['name'] === $name))[0];
    return new Response(201, $info + ['download_url' => '/api/backups/' . $name]);
}

/** GET /api/backups */
function backups_index(array $args): array
{
    require_role([ROLE_ADMIN]);
    return ['items' => array_map(fn($b) => $b + ['download_url' => '/api/backups/' . $b['name']], list_backups())];
}

/** GET /api/backups/{name} */
function backups_download(array $args): Response
{
    $adminId = require_role([ROLE_ADMIN]);
    $path = backup_path($args['name']);
    audit($adminId, 'DOWNLOAD_BACKUP', 'audit_log', null, $args['name']);
    return new Response(200, function () use ($path, $args) {
        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: attachment; filename="' . $args['name'] . '"');
        header('Cache-Control: private, no-store');
        readfile($path);
    });
}

/**
 * POST /api/restore — replaces ALL current data with the backup.
 * Requires confirm: "RESTORE". A pre-restore backup of the current data is taken first.
 * After restoring, accounts may differ from before, so the administrator should log in again.
 */
function backup_restore(array $args): array
{
    $adminId = require_role([ROLE_ADMIN]);
    $data = request_body();
    if (($data['confirm'] ?? '') !== 'RESTORE') {
        fail(422, 'confirmation_required', 'Type RESTORE to confirm. All current data will be replaced by the backup.',
            ['confirm' => 'Type RESTORE to confirm.']);
    }

    $upload = $_FILES['backup_file'] ?? null;
    if ($upload !== null && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if ($upload['error'] !== UPLOAD_ERR_OK) {
            fail(413, 'file_too_large', 'The backup file could not be uploaded. It may be larger than the server allows.');
        }
        // Keep a copy of the uploaded file next to the other backups, then restore from it.
        $name = sprintf('bidis-%s-uploaded.sql', date('Ymd-His'));
        $path = backup_dir() . '/' . $name;
        check_backup_file($upload['tmp_name']);
        $mover = config('uploads.mover', 'move_uploaded_file');
        if (!$mover($upload['tmp_name'], $path)) {
            fail(500, 'storage_failed', 'The uploaded backup could not be saved.');
        }
    } else {
        $name = is_string($data['backup'] ?? null) ? $data['backup'] : '';
        if ($name === '') {
            fail(422, 'invalid_field', 'Choose a backup to restore, or upload a backup file.', ['backup' => 'Required.']);
        }
        $path = backup_path($name);
    }

    if (db()->inTransaction()) {
        // The restore replaces tables from a separate connection; an open transaction here would block it.
        fail(500, 'restore_failed', 'Cannot restore while a database transaction is open.');
    }
    $safety = restore_database($path);

    // The restored data may not contain this account; record the event either way.
    $stillExists = db_one('SELECT 1 FROM user_account WHERE account_id = ?', [$adminId]) !== null;
    audit($stillExists ? $adminId : null, 'RESTORE_DATABASE', 'audit_log', null,
        "Restored from $name; previous data saved as $safety" . ($stillExists ? '' : "; by account #$adminId"));
    if (!$stillExists) {
        session_end();
    }

    return ['restored_from' => $name, 'safety_backup' => $safety, 'logged_out' => !$stillExists];
}
