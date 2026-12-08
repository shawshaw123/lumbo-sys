<?php
/**
 * Increment 0: the schema enforces the rules of Table 2.2 at the database level.
 */
declare(strict_types=1);

/** Inserts a minimal request for Maria and returns its id. */
function insert_request(string $ref, array $overrides = []): int
{
    $maria = (int) db_one("SELECT resident_id FROM resident WHERE first_name = 'Maria'")['resident_id'];
    $row = array_merge([
        'reference_number' => $ref,
        'resident_id'      => $maria,
        'document_type_id' => 1,
        'purpose'          => 'Employment',
    ], $overrides);
    $cols = implode(', ', array_keys($row));
    $marks = implode(', ', array_fill(0, count($row), '?'));
    db_run("INSERT INTO document_request ($cols) VALUES ($marks)", array_values($row));
    return (int) db()->lastInsertId();
}

return [

    'all nine tables exist' => function () {
        $tables = db_all('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY t');
        assert_same([
            'announcement', 'audit_log', 'document_issuance', 'document_request', 'document_type',
            'household', 'request_attachment', 'resident', 'user_account',
        ], array_column($tables, 't'));
    },

    'seed loads the five document types with valid requirement lists' => function () {
        $types = db_all('SELECT document_name, requirements, requires_photo FROM document_type');
        assert_same(5, count($types));
        foreach ($types as $t) {
            $req = json_decode($t['requirements'], true, flags: JSON_THROW_ON_ERROR);
            assert_true(count($req) >= 1, "{$t['document_name']} has requirements");
            $hasPhoto = in_array('photo', array_column($req, 'key'), true);
            assert_same((bool) $t['requires_photo'], $hasPhoto, "{$t['document_name']} photo flag matches requirements");
        }
    },

    'request status only accepts the eight defined values' => function () {
        insert_request('BL-2026-900001', ['status' => 'Ready for Pickup']);
        assert_db_rejects(fn() => insert_request('BL-2026-900002', ['status' => 'Done']));
    },

    'reference numbers are unique' => function () {
        insert_request('BL-2026-900003');
        assert_db_rejects(fn() => insert_request('BL-2026-900003'));
    },

    'a request must belong to an existing resident and document type' => function () {
        assert_db_rejects(fn() => insert_request('BL-2026-900004', ['resident_id' => 999999]));
        assert_db_rejects(fn() => insert_request('BL-2026-900005', ['document_type_id' => 999999]));
    },

    'an urgent request must carry a reason' => function () {
        assert_db_rejects(fn() => insert_request('BL-2026-900006', ['is_urgent' => 1]));
        insert_request('BL-2026-900007', ['is_urgent' => 1, 'urgency_reason' => 'Hospital admission today']);
    },

    'a request has at most one issuance and control numbers are unique' => function () {
        $a = insert_request('BL-2026-900008');
        $b = insert_request('BL-2026-900009');
        $staff = (int) db_one("SELECT account_id FROM user_account WHERE username = 'secretary'")['account_id'];
        db_run('INSERT INTO document_issuance (request_id, control_number, generated_by) VALUES (?, ?, ?)', [$a, 'BC-2026-000001', $staff]);
        assert_db_rejects(fn() => db_run('INSERT INTO document_issuance (request_id, control_number, generated_by) VALUES (?, ?, ?)', [$a, 'BC-2026-000002', $staff]));
        assert_db_rejects(fn() => db_run('INSERT INTO document_issuance (request_id, control_number, generated_by) VALUES (?, ?, ?)', [$b, 'BC-2026-000001', $staff]));
    },

    'attachments accept only JPG, PNG, or PDF' => function () {
        $id = insert_request('BL-2026-900010');
        db_run("INSERT INTO request_attachment (request_id, requirement, original_filename, stored_path, file_type)
                VALUES (?, 'valid_id', 'id.pdf', 'x.pdf', 'application/pdf')", [$id]);
        assert_db_rejects(fn() => db_run("INSERT INTO request_attachment (request_id, requirement, original_filename, stored_path, file_type)
                VALUES (?, 'valid_id', 'a.exe', 'x.exe', 'application/x-msdownload')", [$id]));
    },

    'contact numbers must be 11 digits starting with 09' => function () {
        assert_db_rejects(fn() => db_run(
            "INSERT INTO resident (first_name, last_name, sex, birth_date, civil_status, contact_number, purok, street_address, id_type, id_number)
             VALUES ('A', 'B', 'Male', '1990-01-01', 'Single', '0917-555-0192', 'Purok 1', 'St', 'ID', '1')"));
    },

    'usernames are unique and a resident owns at most one account' => function () {
        $maria = (int) db_one("SELECT resident_id FROM resident WHERE first_name = 'Maria'")['resident_id'];
        assert_db_rejects(fn() => db_run("INSERT INTO user_account (username, password_hash, role, display_name) VALUES ('maria', 'x', 'Resident', 'X')"));
        assert_db_rejects(fn() => db_run("INSERT INTO user_account (resident_id, username, password_hash, role, display_name) VALUES (?, 'maria2', 'x', 'Resident', 'X')", [$maria]));
    },

    'document fees cannot be negative and processing days must be at least one' => function () {
        assert_db_rejects(fn() => db_run("UPDATE document_type SET fee = -1 WHERE document_type_id = 1"));
        assert_db_rejects(fn() => db_run("UPDATE document_type SET processing_days = 0 WHERE document_type_id = 1"));
    },

    'demo password hashes verify' => function () {
        $hash = db_one("SELECT password_hash FROM user_account WHERE username = 'admin'")['password_hash'];
        assert_true(password_verify('Password123!', $hash));
    },
];
