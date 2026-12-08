<?php
/**
 * Increment 1: user management (FR-40 to FR-42).
 */
declare(strict_types=1);

function account_id(string $username): int
{
    return (int) db_one('SELECT account_id FROM user_account WHERE username = ?', [$username])['account_id'];
}

return [

    'only the administrator can manage accounts' => function () {
        login_as('secretary');
        assert_status(403, call('GET', '/api/users'));
        login_as('captain');
        assert_status(403, call('POST', '/api/users', []));
    },

    'list accounts with filters, without password hashes' => function () {
        login_as('admin');
        $res = call('GET', '/api/users?role=Resident');
        assert_status(200, $res);
        assert_same(2, $res->body['total']);
        assert_true(!array_key_exists('password_hash', $res->body['items'][0]));
        assert_same(1, call('GET', '/api/users?q=secre')->body['total']);
    },

    'FR-40 create a personnel account with a temporary password' => function () {
        login_as('admin');
        $res = call('POST', '/api/users', [
            'username' => 'clerk1', 'role' => 'Personnel', 'display_name' => 'Ana Clerk', 'temporary_password' => 'Welcome123',
        ]);
        assert_status(201, $res);
        assert_same('Personnel', $res->body['role']);
        assert_same(false, $res->body['is_locked']);
        $_SESSION = [];
        assert_status(200, call('POST', '/api/login', ['username' => 'clerk1', 'password' => 'Welcome123']));
    },

    'a Resident account must link to a resident record that has no account yet' => function () {
        login_as('admin');
        assert_status(422, call('POST', '/api/users', ['username' => 'newres1', 'role' => 'Resident', 'temporary_password' => 'Welcome123']));
        $maria = (int) db_one("SELECT resident_id FROM resident WHERE first_name = 'Maria'")['resident_id'];
        $res = call('POST', '/api/users', ['username' => 'newres2', 'role' => 'Resident', 'temporary_password' => 'Welcome123', 'resident_id' => $maria]);
        assert_status(409, $res);
        assert_same('resident_has_account', $res->body['error']);
    },

    'an account for a walk-in resident takes its name from the record' => function () {
        db_run("INSERT INTO resident (first_name, last_name, sex, birth_date, civil_status, contact_number, purok, street_address, id_type, id_number)
                VALUES ('Lorna', 'Villanueva', 'Female', '1970-03-03', 'Widowed', '09170000001', 'Purok 4', '1 Ipil St.', 'Senior ID', 'S-1')");
        $rid = (int) db()->lastInsertId();
        login_as('admin');
        $res = call('POST', '/api/users', ['username' => 'lorna', 'role' => 'Resident', 'temporary_password' => 'Welcome123', 'resident_id' => $rid]);
        assert_status(201, $res);
        assert_same('Lorna Villanueva', $res->body['display_name']);
    },

    'duplicate usernames are refused with 409' => function () {
        login_as('admin');
        $res = call('POST', '/api/users', ['username' => 'captain', 'role' => 'Official', 'display_name' => 'X', 'temporary_password' => 'Welcome123']);
        assert_status(409, $res);
        assert_same('duplicate_username', $res->body['error']);
    },

    'FR-41 deactivate an account without deleting it; it can no longer log in' => function () {
        login_as('admin');
        $id = account_id('secretary');
        $res = call('PATCH', "/api/users/$id", ['account_status' => 'Inactive']);
        assert_status(200, $res);
        assert_same('Inactive', $res->body['account_status']);
        assert_true(last_audit('DEACTIVATE_USER') !== null);
        $_SESSION = [];
        assert_status(423, call('POST', '/api/login', ['username' => 'secretary', 'password' => 'Password123!']));
    },

    'an administrator cannot demote or deactivate themself' => function () {
        $me = login_as('admin');
        assert_status(409, call('PATCH', "/api/users/$me", ['account_status' => 'Inactive']));
        assert_status(409, call('PATCH', "/api/users/$me", ['role' => 'Personnel']));
        assert_status(200, call('PATCH', "/api/users/$me", ['display_name' => 'Carlo Navarro']));
    },

    'a staff account without a resident record cannot become a Resident' => function () {
        login_as('admin');
        assert_status(422, call('PATCH', '/api/users/' . account_id('captain'), ['role' => 'Resident']));
    },

    'the user list shows locked accounts' => function () {
        for ($i = 0; $i < 5; $i++) {
            call('POST', '/api/login', ['username' => 'juan', 'password' => 'wrong']);
        }
        login_as('admin');
        $items = call('GET', '/api/users?q=juan')->body['items'];
        assert_same(true, $items[0]['is_locked']);
    },
];
