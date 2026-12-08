<?php
/**
 * Increment 4: backup and restoration (FR-45, NFR-11, TC-15).
 *
 * Runs last (zz_) and outside the per-test transaction: mysqldump and mysql use their own
 * connections, so they only see committed data, and a restore cannot run while a transaction
 * holds locks. Each test restores the demo state it started from.
 */
declare(strict_types=1);

/** Ends the runner's transaction so data is committed and visible to mysqldump. */
function outside_transaction(): void
{
    if (db()->inTransaction()) {
        db()->rollBack();
    }
}

return [

    'FR-45 the administrator makes a backup, sees it listed, and downloads it' => function () {
        outside_transaction();
        login_as('admin');
        $res = call('POST', '/api/backup');
        assert_status(201, $res);
        $name = $res->body['name'];
        assert_true((bool) preg_match(BACKUP_NAME_PATTERN, $name), $name);
        assert_true($res->body['size_bytes'] > 1000);
        assert_true(in_array($name, array_column(call('GET', '/api/backups')->body['items'], 'name'), true));

        $dl = call('GET', "/api/backups/$name");
        ob_start();
        @($dl->body)();
        $sql = ob_get_clean();
        assert_true((bool) preg_match('/^-- (MySQL|MariaDB) dump/', $sql), 'a mysqldump file');
        assert_true(str_contains($sql, 'CREATE TABLE `document_request`'));
        assert_true(last_audit('BACKUP_DATABASE') !== null);
        assert_status(404, call('GET', '/api/backups/..%2Fconfig%2Fconfig.php'), 'no path traversal');
    },

    'TC-15 restoring a backup brings back the data and keeps a safety copy of what was replaced' => function () {
        outside_transaction();
        login_as('admin');
        $name = call('POST', '/api/backup')->body['name'];

        // Change data after the backup.
        login_as('secretary');
        call('POST', '/api/announcements', ['title' => 'Added after the backup', 'content' => 'Should disappear after restore.']);
        assert_same(3, call('GET', '/api/announcements')->body['total']);

        login_as('admin');
        assert_status(422, call('POST', '/api/restore', ['backup' => $name]), 'needs the RESTORE confirmation');
        $res = call('POST', '/api/restore', ['backup' => $name, 'confirm' => 'RESTORE']);
        assert_status(200, $res);
        assert_same(false, $res->body['logged_out']);
        assert_true(str_ends_with($res->body['safety_backup'], '-pre-restore.sql'));

        assert_same(2, call('GET', '/api/announcements')->body['total'], 'data from the backup is back');
        assert_true(str_contains(last_audit('RESTORE_DATABASE')['details'], $name));
        assert_status(200, call('GET', '/api/me'), 'the system remains usable');
    },

    'restore refuses files that are not backups of this system' => function () {
        outside_transaction();
        login_as('admin');
        $bad = fake_upload("SELECT 'not a backup';\n", 'notes.sql');   // harmless even if a broken check let it through
        $res = call('POST', '/api/restore', ['confirm' => 'RESTORE'], ['backup_file' => $bad]);
        assert_status(422, $res);
        assert_same('invalid_backup', $res->body['error']);

        $partial = fake_upload("-- MariaDB dump 10.19\nCREATE TABLE `resident` (id int);\n", 'partial.sql');
        $res = call('POST', '/api/restore', ['confirm' => 'RESTORE'], ['backup_file' => $partial]);
        assert_same('invalid_backup', $res->body['error']);
        assert_true(str_contains($res->body['message'], 'audit_log'), 'names the missing tables');
        assert_status(404, call('POST', '/api/restore', ['backup' => 'not-a-backup.sql', 'confirm' => 'RESTORE']));
    },

    'an uploaded backup file can be restored' => function () {
        outside_transaction();
        login_as('admin');
        $name = call('POST', '/api/backup')->body['name'];
        $copy = fake_upload((string) file_get_contents(backup_path($name)), 'from-usb.sql');
        $res = call('POST', '/api/restore', ['confirm' => 'RESTORE'], ['backup_file' => $copy]);
        assert_status(200, $res);
        assert_true(str_ends_with($res->body['restored_from'], '-uploaded.sql'));
    },

    'only the administrator can back up or restore' => function () {
        outside_transaction();
        login_as('secretary');
        assert_status(403, call('POST', '/api/backup'));
        login_as('admin');
        $name = call('GET', '/api/backups')->body['items'][0]['name'];
        login_as('captain');
        assert_status(403, call('POST', '/api/restore', ['backup' => $name, 'confirm' => 'RESTORE']));
    },

    'NFR-11 the daily backup keeps only the newest copies' => function () {
        outside_transaction();
        $made = [];
        for ($i = 0; $i < 3; $i++) {
            $made[] = backup_database('daily');   // usually within the same second: daily, daily-x, daily-xx
        }
        $daily = fn() => array_column(array_filter(list_backups(), fn($b) => $b['label'] === 'daily'), 'name');
        assert_same(3, count($daily()), 'same-second copies keep the daily label');
        assert_same(1, prune_backups('daily', 2));
        assert_same(2, count($daily()));
        assert_true(in_array($made[2], $daily(), true), 'the newest is kept');
        assert_true(in_array('pre-restore', array_column(list_backups(), 'label'), true), 'other labels untouched');
    },
];
