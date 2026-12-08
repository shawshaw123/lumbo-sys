<?php
/**
 * Increment 0: router, validation, uploads, auth guard, audit writer, front controller.
 */
declare(strict_types=1);

return [

    // --- Router ---------------------------------------------------------------

    'router passes int and string path params' => function () {
        $r = new Router();
        $r->patch('/requests/{id:int}/status', fn($a) => $a);
        $r->get('/requests/{reference}', fn($a) => $a);
        assert_same(['id' => 42], $r->dispatch('PATCH', '/requests/42/status')->body);
        assert_same(['reference' => 'BL-2026-000001'], $r->dispatch('GET', '/requests/BL-2026-000001')->body);
    },

    'router returns 404 for unknown path and 405 for wrong method' => function () {
        $r = new Router();
        $r->get('/health', fn() => []);
        assert_api_error(404, 'not_found', fn() => $r->match('GET', '/nope'));
        assert_api_error(405, 'method_not_allowed', fn() => $r->match('POST', '/health'));
    },

    'router {id:int} does not match non-digits' => function () {
        $r = new Router();
        $r->get('/users/{id:int}', fn() => []);
        assert_api_error(404, 'not_found', fn() => $r->match('GET', '/users/abc'));
    },

    'api_path works with and without a virtual host' => function () {
        assert_same('/requests/5', api_path('/api/requests/5?x=1'));
        assert_same('/me', api_path('/lumbo-sys/public/api/me'));
        assert_same('/', api_path('/api/'));
        assert_same('/', api_path('/api'));
    },

    // --- Validator --------------------------------------------------------------

    'validator normalizes mobile numbers' => function () {
        $v = new Validator(['a' => '0917-555-0192', 'b' => '+63 917 555 0192', 'c' => '12345']);
        assert_same('09175550192', $v->mobile('a'));
        assert_same('09175550192', $v->mobile('b'));
        assert_same(null, $v->mobile('c'));
        assert_true(isset($v->errors()['c']));
    },

    'validator rejects future birth dates and bad dates' => function () {
        $v = new Validator(['f' => date('Y-m-d', strtotime('+1 day')), 'bad' => '2026-02-30', 'ok' => '1990-01-31']);
        assert_same(null, $v->date('f', notFuture: true));
        assert_same(null, $v->date('bad'));
        assert_same('1990-01-31', $v->date('ok', notFuture: true));
        assert_same(['f', 'bad'], array_keys($v->errors()));
    },

    'validator check() throws 422 listing every failed field' => function () {
        $v = new Validator(['sex' => 'X', 'first_name' => '  ']);
        $v->string('first_name', 60);
        $v->enum('sex', ['Male', 'Female']);
        $v->string('optional', 10, required: false);
        $e = assert_api_error(422, 'invalid_field', fn() => $v->check());
        assert_same(['first_name', 'sex'], array_keys($e->fields));
    },

    'validator password needs 8+ chars with a letter and a digit' => function () {
        $v = new Validator(['a' => 'short1', 'b' => 'longbutnodigit', 'c' => 'Password123!']);
        assert_same(null, $v->password('a'));
        assert_same(null, $v->password('b'));
        assert_same('Password123!', $v->password('c'));
    },

    // --- Uploads ----------------------------------------------------------------

    'upload accepts a real PNG by content' => function () {
        $f = check_upload(fake_upload(png_bytes(), 'photo.png'), 'photo', MIME_PHOTO);
        assert_same('image/png', $f['mime']);
        assert_same('photo.png', $f['name']);
    },

    'upload rejects a text file renamed to .jpg with 415' => function () {
        assert_api_error(415, 'unsupported_file_type',
            fn() => check_upload(fake_upload('<?php echo 1;', 'evil.jpg'), 'valid_id'));
    },

    'upload rejects a PDF where only photos are allowed' => function () {
        assert_api_error(415, 'unsupported_file_type',
            fn() => check_upload(fake_upload("%PDF-1.4\n%âãÏÓ\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF", 'x.pdf'), 'photo', MIME_PHOTO));
    },

    'upload rejects files over the size limit with 413' => function () {
        $old = config('uploads.max_bytes');
        config_set('uploads.max_bytes', 10);
        try {
            assert_api_error(413, 'file_too_large', fn() => check_upload(fake_upload(png_bytes(), 'p.png'), 'photo'));
        } finally {
            config_set('uploads.max_bytes', $old);
        }
    },

    'upload reports a missing file with 422 naming the field' => function () {
        $e = assert_api_error(422, 'missing_requirement', fn() => check_upload(null, 'photo'));
        assert_true(isset($e->fields['photo']));
    },

    'store_upload saves under a random name inside the uploads folder' => function () {
        $checked = check_upload(fake_upload(png_bytes(), '../../etc/passwd.png'), 'photo', MIME_PHOTO);
        $stored = store_upload($checked, 'rename');
        assert_true((bool) preg_match('/^[a-f0-9]{32}\.png$/', $stored), "unexpected name $stored");
        assert_true(is_file(upload_path($stored)));
        assert_same('passwd.png', $checked['name'], 'original name is reduced to its base name');
        unlink(upload_path($stored));
    },

    'upload_path refuses path traversal' => function () {
        try {
            upload_path('../config/config.php');
        } catch (RuntimeException) {
            return;
        }
        throw new AssertionFailed('upload_path accepted a traversal path');
    },

    // --- Auth guard -------------------------------------------------------------

    'require_role without a session gives 401' => function () {
        assert_api_error(401, 'no_session', fn() => require_role(ALL_ROLES));
    },

    'require_role allows a permitted role and returns the account id' => function () {
        $id = login_as('secretary');
        assert_same($id, require_role([ROLE_PERSONNEL, ROLE_ADMIN]));
    },

    'require_role denies another role, audits ACCESS_DENIED, and ends the session' => function () {
        $id = login_as('maria');
        assert_api_error(403, 'role_not_allowed', fn() => require_role([ROLE_PERSONNEL]));
        assert_same([], $_SESSION, 'session cleared');
        $row = db_one("SELECT * FROM audit_log WHERE action = 'ACCESS_DENIED' AND account_id = ? ORDER BY log_id DESC", [$id]);
        assert_true($row !== null, 'ACCESS_DENIED row written');
        assert_same('127.0.0.1', $row['ip_address']);
    },

    'session idle for more than 20 minutes gives 401' => function () {
        login_as('maria');
        $_SESSION['last_seen'] = time() - 21 * 60;
        $e = assert_api_error(401, 'no_session', fn() => require_login());
        assert_true(str_contains($e->getMessage(), '20 minutes'));
    },

    'a deactivated account loses access on its next request' => function () {
        $id = login_as('maria');
        db_run("UPDATE user_account SET account_status = 'Inactive' WHERE account_id = ?", [$id]);
        assert_api_error(401, 'no_session', fn() => require_login());
    },

    'current_account joins the resident verification status' => function () {
        login_as('juan');
        $acc = current_account();
        assert_same('Unverified', $acc['verification_status']);
        login_as('admin');
        assert_same(null, current_account()['verification_status']);
    },

    // --- Audit ------------------------------------------------------------------

    'audit writes account, action, record, details, and ip' => function () {
        $_SERVER['REMOTE_ADDR'] = '192.168.1.20';
        audit(null, 'FAILED_LOGIN', 'user_account', null, str_repeat('x', 300));
        $row = db_one('SELECT * FROM audit_log ORDER BY log_id DESC LIMIT 1');
        assert_same('FAILED_LOGIN', $row['action']);
        assert_same(null, $row['account_id']);
        assert_same('192.168.1.20', $row['ip_address']);
        assert_same(255, mb_strlen($row['details']), 'details truncated to 255');
    },

    // --- Front controller -------------------------------------------------------

    'GET /api/health reports the database as reachable' => function () {
        $res = api_handle('GET', '/api/health');
        assert_same(true, $res->body['checks']['database']);
    },

    'unknown endpoints return the standard JSON error shape' => function () {
        $res = api_handle('GET', '/api/does-not-exist');
        assert_same(404, $res->status);
        assert_same(['error', 'message'], array_keys($res->body));
    },
];
