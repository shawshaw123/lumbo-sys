<?php
/**
 * Accounts of the logged-in user (FR-01 to FR-03, Listing 2.3).
 *
 *   POST  /api/register        public, multipart/form-data (personal details + id_file)
 *   POST  /api/login           public  { username, password }
 *   POST  /api/logout
 *   GET   /api/me              the logged-in account (and resident record for residents)
 *   PATCH /api/me/profile      residents update their own details
 *   POST  /api/me/password     any user changes their own password
 */
declare(strict_types=1);

/** A bcrypt hash of a random string. Verified against when the username does not exist, so the
 *  response time does not reveal which usernames exist. */
const DUMMY_HASH = '$2y$10$lhx1OaOOSyr3JMgWnTmiMOeTmdIw4eRoCSaM0XPAKT3DzIgjjoxSe';

/** Fields a resident may change on their own profile. Identity fields reset verification (FR-03). */
const SELF_EDITABLE = ['first_name', 'middle_name', 'last_name', 'suffix', 'birth_date', 'civil_status',
                       'contact_number', 'email', 'purok', 'street_address'];

/** The logged-in user as returned by /me, /login and /register. */
function me_payload(int $accountId): array
{
    $a = db_one('SELECT * FROM user_account WHERE account_id = ?', [$accountId]);
    $resident = $a['resident_id'] === null ? null : find_resident((int) $a['resident_id']);
    return [
        'account_id'     => (int) $a['account_id'],
        'username'       => $a['username'],
        'display_name'   => $a['display_name'],
        'role'           => $a['role'],
        'account_status' => $a['account_status'],
        'last_login'     => iso_dt($a['last_login']),
        'resident'       => $resident === null ? null : resident_out($resident),
    ];
}

/** Audit actions after which failed log-ins start counting from zero again. */
const LOCK_RESET_ACTIONS = ['LOGIN', 'REGISTER', 'CREATE_USER', 'RESET_PASSWORD', 'CHANGE_PASSWORD'];

/**
 * Failed log-ins since the last successful log-in or password reset (counted from the audit log,
 * Listing 2.3). Five or more means the account is locked until the administrator resets the password.
 * Uses audit-log order rather than timestamps, so events in the same second are counted correctly.
 */
function failed_login_count(array $account): int
{
    $marks = implode(', ', array_fill(0, count(LOCK_RESET_ACTIONS), '?'));
    return (int) db_one(
        "SELECT COUNT(*) AS n FROM audit_log
          WHERE table_affected = 'user_account' AND record_id = ? AND action = 'FAILED_LOGIN'
            AND log_id > COALESCE((SELECT MAX(log_id) FROM audit_log
                                    WHERE table_affected = 'user_account' AND record_id = ? AND action IN ($marks)), 0)",
        [$account['account_id'], $account['account_id'], ...LOCK_RESET_ACTIONS]
    )['n'];
}

/**
 * POST /api/register  (multipart/form-data)
 * Fields: first_name, middle_name, last_name, suffix, sex, birth_date, civil_status, contact_number,
 *         email, purok, street_address, id_type, id_number, username, password, privacy_consent=true,
 *         id_file (JPG/PNG/PDF, max 5 MB).
 * Creates an Unverified resident record and an Active Resident account, then logs the user in.
 */
function auth_register(array $args): Response
{
    $data = request_body();
    $v = new Validator($data);
    $fields = resident_fields($v, $data);
    $username = $v->username('username');
    $password = $v->password('password');
    if (!$v->bool('privacy_consent')) {
        $v->error('privacy_consent', 'You must agree to the collection of your personal data to register.');
    }
    $v->check();

    $file = check_upload($_FILES['id_file'] ?? null, 'id_file', MIME_DOCUMENT);

    if (db_one('SELECT 1 FROM user_account WHERE username = ?', [$username])) {
        fail(409, 'duplicate_username', 'That username is already taken.', ['username' => 'That username is already taken.']);
    }

    $stored = store_upload($file);
    try {
        $accountId = db_transaction(function () use ($fields, $username, $password, $stored, $file) {
            $fields['id_file_path'] = $stored;
            $fields['id_file_type'] = $file['mime'];
            $cols = implode(', ', array_keys($fields));
            $marks = implode(', ', array_fill(0, count($fields), '?'));
            db_run("INSERT INTO resident ($cols) VALUES ($marks)", array_values($fields));
            $residentId = (int) db()->lastInsertId();

            db_run(
                "INSERT INTO user_account (resident_id, username, password_hash, role, display_name, last_login)
                 VALUES (?, ?, ?, 'Resident', ?, NOW())",
                [$residentId, $username, password_hash($password, PASSWORD_DEFAULT), resident_short_name($fields)]
            );
            $accountId = (int) db()->lastInsertId();
            audit($accountId, 'REGISTER', 'user_account', $accountId, "Resident #$residentId registered online");
            return $accountId;
        });
    } catch (Throwable $e) {
        @unlink(upload_path($stored));
        if ($e instanceof PDOException && $e->getCode() === '23000') {
            fail(409, 'duplicate_username', 'That username is already taken.', ['username' => 'That username is already taken.']);
        }
        throw $e;
    }

    session_login(['account_id' => $accountId, 'role' => ROLE_RESIDENT]);
    return new Response(201, me_payload($accountId));
}

/**
 * POST /api/login  { username, password }
 * 401 invalid_credentials · 423 account_locked (5 failures) · 423 account_inactive
 */
function auth_login(array $args): array
{
    $data = request_body();
    $username = is_string($data['username'] ?? null) ? trim($data['username']) : '';
    $password = is_string($data['password'] ?? null) ? $data['password'] : '';
    if ($username === '' || $password === '') {
        fail(422, 'invalid_field', 'Enter your username and password.', array_filter([
            'username' => $username === '' ? 'This field is required.' : null,
            'password' => $password === '' ? 'This field is required.' : null,
        ]));
    }

    $a = db_one('SELECT * FROM user_account WHERE username = ?', [$username]);
    if ($a === null) {
        password_verify($password, DUMMY_HASH);
        audit(null, 'FAILED_LOGIN', 'user_account', null, 'Unknown username: ' . mb_substr($username, 0, 50));
        fail(401, 'invalid_credentials', 'Incorrect username or password.');
    }
    $id = (int) $a['account_id'];

    if ($a['account_status'] !== 'Active') {
        audit($id, 'LOGIN_REFUSED', 'user_account', $id, 'Account inactive');
        fail(423, 'account_inactive', 'This account has been deactivated. Please contact the barangay office.');
    }
    if (failed_login_count($a) >= MAX_FAILED_LOGINS) {
        audit($id, 'LOGIN_REFUSED', 'user_account', $id, 'Account locked');
        fail(423, 'account_locked', 'This account is locked after 5 failed log-in attempts. Ask the System Administrator to reset your password.');
    }
    if (!password_verify($password, $a['password_hash'])) {
        audit(null, 'FAILED_LOGIN', 'user_account', $id);
        if (failed_login_count($a) >= MAX_FAILED_LOGINS) {
            fail(423, 'account_locked', 'This account is now locked after 5 failed log-in attempts. Ask the System Administrator to reset your password.');
        }
        fail(401, 'invalid_credentials', 'Incorrect username or password.');
    }

    if (password_needs_rehash($a['password_hash'], PASSWORD_DEFAULT)) {
        db_run('UPDATE user_account SET password_hash = ? WHERE account_id = ?', [password_hash($password, PASSWORD_DEFAULT), $id]);
    }
    db_run('UPDATE user_account SET last_login = NOW() WHERE account_id = ?', [$id]);
    audit($id, 'LOGIN', 'user_account', $id);
    session_login($a);
    return me_payload($id);
}

/** POST /api/logout — always succeeds. */
function auth_logout(array $args): array
{
    $id = current_account_id();
    if ($id !== null) {
        audit($id, 'LOGOUT', 'user_account', $id);
    }
    session_end();
    return ['logged_out' => true];
}

/** GET /api/me — 401 when not logged in. Frontend calls this on every page load to restore the session. */
function auth_me(array $args): array
{
    return me_payload(require_login());
}

/**
 * PATCH /api/me/profile  (Resident)  any of SELF_EDITABLE
 * Changing a name or the birth date sets the record back to Unverified until personnel check it again (FR-03).
 */
function auth_update_profile(array $args): array
{
    $accountId = require_role([ROLE_RESIDENT]);
    $residentId = (int) db_one('SELECT resident_id FROM user_account WHERE account_id = ?', [$accountId])['resident_id'];
    $r = find_resident($residentId);

    $data = request_body();
    $v = new Validator($data);
    $fields = resident_fields($v, $data, partial: true, only: SELF_EDITABLE);
    $v->check();

    $changed = array_filter($fields, fn($value, $col) => (string) $value !== (string) $r[$col], ARRAY_FILTER_USE_BOTH);
    $identityChanged = (bool) array_intersect(array_keys($changed), IDENTITY_FIELDS);

    if ($changed) {
        if ($identityChanged) {
            $changed['verification_status'] = 'Unverified';
        }
        $set = implode(', ', array_map(fn($c) => "$c = ?", array_keys($changed)));
        db_transaction(function () use ($set, $changed, $residentId, $accountId, $identityChanged) {
            db_run("UPDATE resident SET $set WHERE resident_id = ?", [...array_values($changed), $residentId]);
            sync_display_name($residentId);
            audit($accountId, 'UPDATE_PROFILE', 'resident', $residentId,
                'Changed: ' . implode(', ', array_diff(array_keys($changed), ['verification_status']))
                . ($identityChanged ? ' (needs re-verification)' : ''));
        });
    }

    return me_payload($accountId) + ['verification_reset' => $identityChanged];
}

/** POST /api/me/password  { current_password, new_password } */
function auth_change_password(array $args): array
{
    $accountId = require_login();
    $data = request_body();
    $v = new Validator($data);
    $new = $v->password('new_password');
    $current = is_string($data['current_password'] ?? null) ? $data['current_password'] : '';
    $hash = db_one('SELECT password_hash FROM user_account WHERE account_id = ?', [$accountId])['password_hash'];
    if (!password_verify($current, $hash)) {
        $v->error('current_password', 'Your current password is incorrect.');
    }
    $v->check();

    db_run('UPDATE user_account SET password_hash = ?, password_changed_at = NOW() WHERE account_id = ?',
        [password_hash($new, PASSWORD_DEFAULT), $accountId]);
    audit($accountId, 'CHANGE_PASSWORD', 'user_account', $accountId);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    return ['password_changed' => true];
}
