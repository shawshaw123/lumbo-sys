<?php
/**
 * Increment 1: resident records (FR-22 to FR-26) and households (FR-27).
 */
declare(strict_types=1);

function resident_id_of(string $firstName): int
{
    return (int) db_one('SELECT resident_id FROM resident WHERE first_name = ? ORDER BY resident_id LIMIT 1', [$firstName])['resident_id'];
}

/** Walk-in form for a second "Maria Dela Cruz" (same name and birth date as the demo record). */
function maria_twin(array $overrides = []): array
{
    return array_merge([
        'first_name' => 'maria', 'last_name' => 'dela cruz', 'sex' => 'Female', 'birth_date' => '1996-05-14',
        'civil_status' => 'Single', 'contact_number' => '09170001111', 'purok' => 'Purok 3 - Mabuhay',
        'street_address' => 'Somewhere else', 'id_type' => 'Postal ID', 'id_number' => 'P-1',
    ], $overrides);
}

return [

    'FR-22 personnel create a walk-in record, which starts Unverified and shows possible duplicates' => function () {
        login_as('secretary');
        $res = call('POST', '/api/residents', maria_twin());
        assert_status(201, $res);
        assert_same('Unverified', $res->body['verification_status']);
        assert_same(1, count($res->body['possible_duplicates']));
        assert_same(resident_id_of('Maria'), $res->body['possible_duplicates'][0]['resident_id']);
        assert_true(last_audit('CREATE_RESIDENT') !== null);
    },

    'officials and residents cannot open resident records' => function () {
        login_as('captain');
        assert_status(403, call('GET', '/api/residents'));
    },

    'FR-23 search by name, contact number, and purok' => function () {
        login_as('secretary');
        assert_same(1, call('GET', '/api/residents?q=dela%20cruz')->body['total']);
        assert_same(1, call('GET', '/api/residents?q=Maria%20Dela')->body['total']);
        assert_same(1, call('GET', '/api/residents?q=0917-555')->body['total']);
        assert_same(1, call('GET', '/api/residents?purok=Purok%201%20-%20Maligaya')->body['total']);
        assert_same(1, call('GET', '/api/residents?status=Unverified')->body['total']);
    },

    'FR-23 search by request reference number' => function () {
        $maria = resident_id_of('Maria');
        db_run("INSERT INTO document_request (reference_number, resident_id, document_type_id, purpose) VALUES ('BL-2026-000077', ?, 1, 'Work')", [$maria]);
        login_as('secretary');
        $res = call('GET', '/api/residents?q=bl-2026-000077');
        assert_same(1, $res->body['total']);
        assert_same($maria, $res->body['items'][0]['resident_id']);
    },

    'list results hide ID details; the single record shows them with household and account' => function () {
        login_as('secretary');
        $item = call('GET', '/api/residents?q=maria')->body['items'][0];
        assert_true(!array_key_exists('id_number', $item));
        $one = call('GET', '/api/residents/' . resident_id_of('Maria'))->body;
        assert_same('1234-5678-9012-3456', $one['id_number']);
        assert_same('HH-0001', $one['household']['household_number']);
        assert_same(true, $one['household']['is_head']);
        assert_same('maria', $one['account']['username']);
    },

    'FR-24 verifying requires confirming that the ID was checked' => function () {
        login_as('secretary');
        $juan = resident_id_of('Juan');
        $res = call('POST', "/api/residents/$juan/verify", ['result' => 'Verified']);
        assert_status(422, $res);
        assert_true(isset($res->body['fields']['id_checked']));
        $ok = call('POST', "/api/residents/$juan/verify", ['result' => 'Verified', 'id_checked' => true]);
        assert_status(200, $ok);
        assert_same('Verified', $ok->body['verification_status']);
        assert_true(last_audit('VERIFY_RESIDENT') !== null);
    },

    'verifying a likely duplicate returns 409 with the matches until confirmed' => function () {
        login_as('secretary');
        $twin = call('POST', '/api/residents', maria_twin())->body['resident_id'];
        $res = call('POST', "/api/residents/$twin/verify", ['result' => 'Verified', 'id_checked' => true]);
        assert_status(409, $res);
        assert_same('possible_duplicate', $res->body['error']);
        assert_same(resident_id_of('Maria'), $res->body['duplicates'][0]['resident_id']);
        assert_status(200, call('POST', "/api/residents/$twin/verify",
            ['result' => 'Verified', 'id_checked' => true, 'confirm_not_duplicate' => true]));
    },

    'FR-25 records sharing only one of name, birth date, address are not duplicates' => function () {
        login_as('secretary');
        $other = call('POST', '/api/residents', maria_twin(['birth_date' => '2000-01-01']))->body;
        assert_same([], $other['possible_duplicates']);
    },

    'FR-26 merge moves requests and the account onto the record kept' => function () {
        login_as('secretary');
        $maria = resident_id_of('Maria');
        $twin = call('POST', '/api/residents', maria_twin())->body['resident_id'];
        db_run("INSERT INTO document_request (reference_number, resident_id, document_type_id, purpose) VALUES ('BL-2026-000088', ?, 2, 'Bank')", [$twin]);
        db_run("INSERT INTO document_request (reference_number, resident_id, document_type_id, purpose) VALUES ('BL-2026-000089', ?, 1, 'Work')", [$maria]);

        // Keep the walk-in record; Maria's online account and request move to it.
        $res = call('POST', '/api/residents/merge', ['keep_id' => $twin, 'merge_id' => $maria]);
        assert_status(200, $res);
        assert_same(1, $res->body['requests_moved']);
        assert_same(null, db_one('SELECT 1 FROM resident WHERE resident_id = ?', [$maria]), 'merged record removed');
        assert_same($twin, (int) db_one("SELECT resident_id FROM user_account WHERE username = 'maria'")['resident_id']);
        assert_same(2, (int) db_one('SELECT COUNT(*) AS n FROM document_request WHERE resident_id = ?', [$twin])['n']);
        assert_same($twin, (int) db_one("SELECT head_resident_id FROM household WHERE household_number = 'HH-0001'")['head_resident_id'],
            'household head moved');
        assert_true(last_audit('MERGE_RESIDENT') !== null);
    },

    'records that both have accounts cannot be merged' => function () {
        login_as('secretary');
        $res = call('POST', '/api/residents/merge', ['keep_id' => resident_id_of('Maria'), 'merge_id' => resident_id_of('Juan')]);
        assert_status(409, $res);
        assert_same('not_mergeable', $res->body['error']);
        assert_status(409, call('POST', '/api/residents/merge', ['keep_id' => 1, 'merge_id' => 1]));
    },

    'personnel can correct a record; the account name follows' => function () {
        login_as('secretary');
        $juan = resident_id_of('Juan');
        $res = call('PATCH', "/api/residents/$juan", ['suffix' => 'Jr.', 'contact_number' => '0918 555 0000']);
        assert_status(200, $res);
        assert_same('Juan Perez Reyes Jr.', $res->body['full_name']);
        assert_same('Juan P. Reyes Jr.', db_one("SELECT display_name FROM user_account WHERE username = 'juan'")['display_name']);
    },

    'the registration ID file is served to personnel only' => function () {
        $reg = call('POST', '/api/register', registration_form(), ['id_file' => fake_upload(png_bytes(), 'id.png')]);
        $rid = $reg->body['resident']['resident_id'];
        assert_status(403, call('GET', "/api/residents/$rid/id-file"), 'the resident themself is not staff');

        login_as('secretary');
        $res = call('GET', "/api/residents/$rid/id-file");
        assert_status(200, $res);
        assert_true($res->body instanceof Closure, 'streams the file');
        ob_start();
        @($res->body)();
        assert_same(png_bytes(), ob_get_clean());
        assert_status(404, call('GET', '/api/residents/' . resident_id_of('Juan') . '/id-file'), 'no file on record');
    },

    // --- Households -------------------------------------------------------------

    'FR-27 create a household, assign members, and set the head' => function () {
        login_as('secretary');
        $h = call('POST', '/api/households', ['household_number' => 'HH-0002', 'purok' => 'Purok 1 - Maligaya', 'street_address' => '7 Narra St.']);
        assert_status(201, $h);
        $hid = $h->body['household_id'];
        $juan = resident_id_of('Juan');

        assert_status(422, call('PATCH', "/api/households/$hid", ['head_resident_id' => $juan]), 'head must be a member first');
        $withMember = call('POST', "/api/households/$hid/members", ['resident_id' => $juan]);
        assert_status(200, $withMember);
        assert_same(1, count($withMember->body['members']));

        $head = call('PATCH', "/api/households/$hid", ['head_resident_id' => $juan]);
        assert_same($juan, $head->body['head_resident_id']);
        assert_same('Juan Reyes', $head->body['head_name']);
    },

    'household numbers are unique' => function () {
        login_as('secretary');
        $res = call('POST', '/api/households', ['household_number' => 'HH-0001', 'purok' => 'P', 'street_address' => 'S']);
        assert_status(409, $res);
    },

    'moving the head to another household clears the old head' => function () {
        login_as('secretary');
        $maria = resident_id_of('Maria');
        $hid = call('POST', '/api/households', ['household_number' => 'HH-0003', 'purok' => 'P', 'street_address' => 'S'])->body['household_id'];
        call('POST', "/api/households/$hid/members", ['resident_id' => $maria]);
        assert_same(null, db_one("SELECT head_resident_id FROM household WHERE household_number = 'HH-0001'")['head_resident_id']);
    },

    'removing a member also clears them as head' => function () {
        login_as('secretary');
        $old = (int) db_one("SELECT household_id FROM household WHERE household_number = 'HH-0001'")['household_id'];
        $res = call('DELETE', "/api/households/$old/members/" . resident_id_of('Maria'));
        assert_status(200, $res);
        assert_same([], $res->body['members']);
        assert_same(null, $res->body['head_resident_id']);
    },

    'list households with member counts' => function () {
        login_as('secretary');
        $res = call('GET', '/api/households?q=Acacia');
        assert_same(1, $res->body['total']);
        assert_same(1, $res->body['items'][0]['member_count']);
        assert_same('Maria Dela Cruz', $res->body['items'][0]['head_name']);
    },
];
