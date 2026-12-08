<?php
/**
 * User and Access Management (FR-40 to FR-42). Administrator only.
 *
 *   GET   /api/users                          list, filter ?role=&status=&q=
 *   POST  /api/users                          create an account with a temporary password
 *   PATCH /api/users/{id}                     change display name, role, or Active/Inactive
 *   POST  /api/users/{id}/reset-password      set a temporary password (also unlocks the account)
 *
 * Accounts are never deleted, so their transaction history stays intact (FR-41).
 */
declare(strict_types=1);

function user_out(array $a): array
{
    return [
        'account_id'     => (int) $a['account_id'],
        'username'       => $a['username'],
        'display_name'   => $a['display_name'],
        'role'           => $a['role'],
        'account_status' => $a['account_status'],
        'resident_id'    => $a['resident_id'] === null ? null : (int) $a['resident_id'],
        'last_login'     => iso_dt($a['last_login']),
        'is_locked'      => failed_login_count($a) >= MAX_FAILED_LOGINS,
    ];
}

function find_user(int $id): array
{
    $a = db_one('SELECT * FROM user_account WHERE account_id = ?', [$id]);
    if ($a === null) {
        fail(404, 'user_not_found', 'Account not found.');
    }
    return $a;
}

/** GET /api/users?role=&status=&q=&page=&per_page= */
function users_index(array $args): array
{
    require_role([ROLE_ADMIN]);
    [$page, $per, $offset] = pagination();
    $where = ['1 = 1'];
    $params = [];
    if (($role = query('role')) !== null) {
        $where[] = 'role = ?';
        $params[] = $role;
    }
    if (($status = query('status')) !== null) {
        $where[] = 'account_status = ?';
        $params[] = $status;
    }
    if (($q = query('q')) !== null) {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $where[] = '(username LIKE ? OR display_name LIKE ?)';
        array_push($params, $like, $like);
    }
    $sqlWhere = implode(' AND ', $where);
    $total = (int) db_one("SELECT COUNT(*) AS n FROM user_account WHERE $sqlWhere", $params)['n'];
    $rows = db_all("SELECT * FROM user_account WHERE $sqlWhere ORDER BY role, display_name LIMIT $per OFFSET $offset", $params);
    return paged(array_map('user_out', $rows), $page, $per, $total);
}

/**
 * POST /api/users  { username, role, temporary_password, display_name?, resident_id? }
 * A Resident account must be linked to an existing resident record without an account
 * (e.g. a walk-in record); its display name comes from that record.
 * Staff accounts need a display_name and may optionally link to their own resident record.
 */
function users_store(array $args): Response
{
    $adminId = require_role([ROLE_ADMIN]);
    $data = request_body();
    $v = new Validator($data);
    $username = $v->username('username');
    $role = $v->enum('role', ALL_ROLES);
    $password = $v->password('temporary_password');
    $residentId = $v->int('resident_id', required: $role === ROLE_RESIDENT, min: 1);
    $displayName = $v->string('display_name', 120, required: $role !== ROLE_RESIDENT && $residentId === null);
    $v->check();

    if ($residentId !== null) {
        $r = find_resident($residentId);
        if (db_one('SELECT 1 FROM user_account WHERE resident_id = ?', [$residentId])) {
            fail(409, 'resident_has_account', 'This resident already has an account.', ['resident_id' => 'This resident already has an account.']);
        }
        $displayName ??= resident_short_name($r);
    }
    if (db_one('SELECT 1 FROM user_account WHERE username = ?', [$username])) {
        fail(409, 'duplicate_username', 'That username is already taken.', ['username' => 'That username is already taken.']);
    }

    $id = db_transaction(function () use ($residentId, $username, $password, $role, $displayName, $adminId) {
        db_run(
            'INSERT INTO user_account (resident_id, username, password_hash, role, display_name, password_changed_at)
             VALUES (?, ?, ?, ?, ?, NOW())',
            [$residentId, $username, password_hash($password, PASSWORD_DEFAULT), $role, $displayName]
        );
        $id = (int) db()->lastInsertId();
        audit($adminId, 'CREATE_USER', 'user_account', $id, "Created $role account '$username'");
        return $id;
    });
    return new Response(201, user_out(find_user($id)));
}

/**
 * PATCH /api/users/{id}  { display_name?, role?, account_status? }
 * An administrator cannot change their own role or deactivate themself (409), so the system
 * always keeps at least one working administrator.
 */
function users_update(array $args): array
{
    $adminId = require_role([ROLE_ADMIN]);
    $a = find_user($args['id']);
    $data = request_body();
    $v = new Validator($data);
    $changes = [];
    if (array_key_exists('display_name', $data)) {
        $changes['display_name'] = $v->string('display_name', 120);
    }
    if (array_key_exists('role', $data)) {
        $changes['role'] = $v->enum('role', ALL_ROLES);
    }
    if (array_key_exists('account_status', $data)) {
        $changes['account_status'] = $v->enum('account_status', ['Active', 'Inactive']);
    }
    $v->check();

    $changes = array_filter($changes, fn($value, $col) => $value !== $a[$col], ARRAY_FILTER_USE_BOTH);
    if (!$changes) {
        return user_out($a);
    }
    if ((int) $a['account_id'] === $adminId && (isset($changes['role']) || isset($changes['account_status']))) {
        fail(409, 'cannot_modify_self', 'You cannot change your own role or deactivate your own account.');
    }
    if (($changes['role'] ?? null) === ROLE_RESIDENT && $a['resident_id'] === null) {
        fail(422, 'invalid_field', 'Only an account linked to a resident record can have the Resident role.',
            ['role' => 'This account is not linked to a resident record.']);
    }

    $set = implode(', ', array_map(fn($c) => "$c = ?", array_keys($changes)));
    db_transaction(function () use ($set, $changes, $a, $adminId) {
        db_run("UPDATE user_account SET $set WHERE account_id = ?", [...array_values($changes), $a['account_id']]);
        $parts = [];
        foreach ($changes as $col => $value) {
            $parts[] = "$col: {$a[$col]} -> $value";
        }
        $action = match (true) {
            ($changes['account_status'] ?? null) === 'Inactive' => 'DEACTIVATE_USER',
            ($changes['account_status'] ?? null) === 'Active'   => 'ACTIVATE_USER',
            isset($changes['role'])                             => 'CHANGE_ROLE',
            default                                             => 'UPDATE_USER',
        };
        audit($adminId, $action, 'user_account', (int) $a['account_id'], implode('; ', $parts));
    });
    return user_out(find_user($args['id']));
}

/** POST /api/users/{id}/reset-password  { temporary_password }  — also clears the 5-failure lock. */
function users_reset_password(array $args): array
{
    $adminId = require_role([ROLE_ADMIN]);
    $a = find_user($args['id']);
    $v = new Validator(request_body());
    $password = $v->password('temporary_password');
    $v->check();

    db_transaction(function () use ($a, $password, $adminId) {
        db_run('UPDATE user_account SET password_hash = ?, password_changed_at = NOW() WHERE account_id = ?',
            [password_hash($password, PASSWORD_DEFAULT), $a['account_id']]);
        audit($adminId, 'RESET_PASSWORD', 'user_account', (int) $a['account_id'], "Password reset for '{$a['username']}'");
    });
    return user_out(find_user($args['id']));
}
