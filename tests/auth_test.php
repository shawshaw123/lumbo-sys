<?php
/**
 * Increment 1: registration, log-in and lock, logout, /me, own profile and password.
 * Maps to planned test cases TC-01 to TC-04 (manuscript Table 2.12).
 */
declare(strict_types=1);

return [

    'TC-01 register creates an Unverified resident and an Active account, and logs in' => function () {
        $res = call('POST', '/api/register', registration_form(), ['id_file' => fake_upload(png_bytes(), 'my id.png')]);
        assert_status(201, $res);
        assert_same('Resident', $res->body['role']);
        assert_same('Unverified', $res->body['resident']['verification_status']);
        assert_same('09182223344', $res->body['resident']['contact_number'], 'mobile normalized');
        assert_same('pedro@example.com', $res->body['resident']['email'], 'email lowercased');
        assert_same('Pedro L. Garcia', $res->body['display_name']);
        assert_same(true, $res->body['resident']['has_id_file']);
        assert_same($res->body['account_id'], $_SESSION['account_id'], 'logged in after registering');

        $stored = db_one("SELECT id_file_path FROM resident WHERE first_name = 'Pedro'")['id_file_path'];
        assert_true(is_file(upload_path($stored)), 'ID file stored outside the web root');
        assert_true(last_audit('REGISTER') !== null);
        $hash = db_one("SELECT password_hash FROM user_account WHERE username = 'pedro'")['password_hash'];
        assert_true($hash !== 'Secret123' && password_verify('Secret123', $hash), 'password stored only as a hash');
    },

    'register reports every invalid field at once' => function () {
        $res = call('POST', '/api/register', registration_form([
            'sex' => 'X', 'birth_date' => '2999-01-01', 'contact_number' => '123', 'password' => 'short', 'privacy_consent' => 'false',
        ]), ['id_file' => fake_upload(png_bytes(), 'id.png')]);
        assert_status(422, $res);
        foreach (['sex', 'birth_date', 'contact_number', 'password', 'privacy_consent'] as $f) {
            assert_true(isset($res->body['fields'][$f]), "field $f flagged");
        }
    },

    'register requires the ID file and rejects unsupported types' => function () {
        assert_status(422, call('POST', '/api/register', registration_form()));
        assert_status(415, call('POST', '/api/register', registration_form(), ['id_file' => fake_upload('not an image', 'id.jpg')]));
    },

    'register refuses a taken username with 409 and stores no file' => function () {
        $before = count(glob(upload_dir() . '/*'));
        $res = call('POST', '/api/register', registration_form(['username' => 'maria']), ['id_file' => fake_upload(png_bytes(), 'id.png')]);
        assert_status(409, $res);
        assert_same('duplicate_username', $res->body['error']);
        assert_same($before, count(glob(upload_dir() . '/*')));
    },

    'TC-02 log in with correct credentials returns the role and starts a session' => function () {
        $res = call('POST', '/api/login', ['username' => 'secretary', 'password' => 'Password123!']);
        assert_status(200, $res);
        assert_same('Personnel', $res->body['role']);
        assert_same(null, $res->body['resident']);
        assert_same('Personnel', $_SESSION['role']);
        assert_true(db_one("SELECT last_login FROM user_account WHERE username = 'secretary'")['last_login'] !== null);
        assert_true(last_audit('LOGIN') !== null);
    },

    'a wrong password and an unknown username give the same 401 and are both audited' => function () {
        $a = call('POST', '/api/login', ['username' => 'maria', 'password' => 'wrong']);
        $b = call('POST', '/api/login', ['username' => 'nobody', 'password' => 'wrong']);
        assert_status(401, $a);
        assert_status(401, $b);
        assert_same($a->body, $b->body);
        assert_same(2, (int) db_one("SELECT COUNT(*) AS n FROM audit_log WHERE action = 'FAILED_LOGIN'")['n']);
    },

    'TC-03 five wrong passwords lock the account, even against the right password' => function () {
        for ($i = 1; $i <= 4; $i++) {
            assert_status(401, call('POST', '/api/login', ['username' => 'maria', 'password' => "wrong$i"]));
        }
        $fifth = call('POST', '/api/login', ['username' => 'maria', 'password' => 'wrong5']);
        assert_status(423, $fifth);
        assert_same('account_locked', $fifth->body['error']);
        $right = call('POST', '/api/login', ['username' => 'maria', 'password' => 'Password123!']);
        assert_status(423, $right);
        assert_same([], $_SESSION, 'no session for a locked account');
    },

    'a successful log-in resets the failure count' => function () {
        for ($i = 0; $i < 4; $i++) {
            call('POST', '/api/login', ['username' => 'maria', 'password' => 'wrong']);
        }
        assert_status(200, call('POST', '/api/login', ['username' => 'maria', 'password' => 'Password123!']));
        assert_status(401, call('POST', '/api/login', ['username' => 'maria', 'password' => 'wrong']));
    },

    'an administrator password reset unlocks the account' => function () {
        for ($i = 0; $i < 5; $i++) {
            call('POST', '/api/login', ['username' => 'maria', 'password' => 'wrong']);
        }
        $maria = (int) db_one("SELECT account_id FROM user_account WHERE username = 'maria'")['account_id'];
        login_as('admin');
        assert_status(200, call('POST', "/api/users/$maria/reset-password", ['temporary_password' => 'Temp12345']));
        $_SESSION = [];
        assert_status(200, call('POST', '/api/login', ['username' => 'maria', 'password' => 'Temp12345']));
    },

    'an inactive account cannot log in' => function () {
        db_run("UPDATE user_account SET account_status = 'Inactive' WHERE username = 'maria'");
        $res = call('POST', '/api/login', ['username' => 'maria', 'password' => 'Password123!']);
        assert_status(423, $res);
        assert_same('account_inactive', $res->body['error']);
    },

    'TC-04 a resident opening a personnel function is denied, logged out, and audited' => function () {
        login_as('maria');
        $res = call('GET', '/api/residents');
        assert_status(403, $res);
        assert_same([], $_SESSION);
        assert_true(last_audit('ACCESS_DENIED') !== null);
        assert_status(401, call('GET', '/api/me'), 'session really ended');
    },

    'GET /api/me returns 401 without a session and the account with one' => function () {
        assert_status(401, call('GET', '/api/me'));
        login_as('maria');
        $res = call('GET', '/api/me');
        assert_status(200, $res);
        assert_same('maria', $res->body['username']);
        assert_same('Verified', $res->body['resident']['verification_status']);
    },

    'logout ends the session and is audited' => function () {
        login_as('maria');
        assert_status(200, call('POST', '/api/logout'));
        assert_same([], $_SESSION);
        assert_true(last_audit('LOGOUT') !== null);
        assert_status(200, call('POST', '/api/logout'), 'logging out twice is fine');
    },

    'residents can update contact details without losing verification' => function () {
        login_as('maria');
        $res = call('PATCH', '/api/me/profile', ['contact_number' => '09991112222', 'street_address' => '150 Acacia St.']);
        assert_status(200, $res);
        assert_same('09991112222', $res->body['resident']['contact_number']);
        assert_same('Verified', $res->body['resident']['verification_status']);
        assert_same(false, $res->body['verification_reset']);
    },

    'FR-03 changing a name or birth date resets verification' => function () {
        login_as('maria');
        $res = call('PATCH', '/api/me/profile', ['last_name' => 'Santos']);
        assert_status(200, $res);
        assert_same('Unverified', $res->body['resident']['verification_status']);
        assert_same(true, $res->body['verification_reset']);
        assert_same('Maria S. Santos', $res->body['display_name'], 'display name follows the record');
    },

    'residents cannot change their own ID details or verification status' => function () {
        login_as('maria');
        $res = call('PATCH', '/api/me/profile', ['id_number' => 'X', 'verification_status' => 'Verified']);
        assert_status(200, $res);
        assert_same('1234-5678-9012-3456', $res->body['resident']['id_number']);
    },

    'staff cannot use the resident profile endpoint' => function () {
        login_as('secretary');
        assert_status(403, call('PATCH', '/api/me/profile', ['contact_number' => '09991112222']));
    },

    'changing your own password needs the current password' => function () {
        login_as('maria');
        $bad = call('POST', '/api/me/password', ['current_password' => 'nope', 'new_password' => 'NewPass123']);
        assert_status(422, $bad);
        assert_true(isset($bad->body['fields']['current_password']));
        assert_status(200, call('POST', '/api/me/password', ['current_password' => 'Password123!', 'new_password' => 'NewPass123']));
        $_SESSION = [];
        assert_status(200, call('POST', '/api/login', ['username' => 'maria', 'password' => 'NewPass123']));
    },
];
