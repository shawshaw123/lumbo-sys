<?php
/**
 * Centralized Resident Database (FR-22 to FR-26).
 *
 *   GET   /api/residents                     search (Personnel, Administrator)
 *   POST  /api/residents                     create a walk-in record (Personnel)
 *   GET   /api/residents/{id}                one record with household and account (Personnel, Administrator)
 *   PATCH /api/residents/{id}                correct a record (Personnel)
 *   GET   /api/residents/{id}/duplicates     possible duplicates (Personnel)
 *   POST  /api/residents/{id}/verify         verify against the presented ID (Personnel)
 *   GET   /api/residents/{id}/id-file        view the ID uploaded at registration (Personnel)
 *   POST  /api/residents/merge               merge a duplicate into the record kept (Personnel)
 *
 * Officials never see individual resident records; they get purok totals from the reports (Table 2.7).
 */
declare(strict_types=1);

const RESIDENT_READERS = [ROLE_PERSONNEL, ROLE_ADMIN];

const SEX_VALUES          = ['Male', 'Female'];
const CIVIL_STATUS_VALUES = ['Single', 'Married', 'Widowed', 'Separated'];
const IDENTITY_FIELDS     = ['first_name', 'middle_name', 'last_name', 'suffix', 'birth_date'];

/**
 * Validates the personal fields of a resident.
 * With $partial, only the fields present in $data are checked (for PATCH).
 *
 * @param string[]|null $only limit to these fields (e.g. what a resident may edit on their own profile)
 * @return array<string,mixed> column => value, ready for INSERT/UPDATE
 */
function resident_fields(Validator $v, array $data, bool $partial = false, ?array $only = null): array
{
    $rules = [
        'first_name'     => fn() => $v->string('first_name', 60),
        'middle_name'    => fn() => $v->string('middle_name', 60, required: false),
        'last_name'      => fn() => $v->string('last_name', 60),
        'suffix'         => fn() => $v->string('suffix', 10, required: false),
        'sex'            => fn() => $v->enum('sex', SEX_VALUES),
        'birth_date'     => fn() => $v->date('birth_date', notFuture: true),
        'civil_status'   => fn() => $v->enum('civil_status', CIVIL_STATUS_VALUES),
        'contact_number' => fn() => $v->mobile('contact_number'),
        'email'          => fn() => $v->email('email'),
        'purok'          => fn() => $v->string('purok', 50),
        'street_address' => fn() => $v->string('street_address', 150),
        'id_type'        => fn() => $v->string('id_type', 50),
        'id_number'      => fn() => $v->string('id_number', 50),
    ];
    $out = [];
    foreach ($rules as $field => $rule) {
        if ($only !== null && !in_array($field, $only, true)) {
            continue;
        }
        if ($partial && !array_key_exists($field, $data)) {
            continue;
        }
        $out[$field] = $rule();
    }
    return $out;
}

/** Full display name: "Maria Santos Dela Cruz Jr." */
function resident_full_name(array $r): string
{
    return trim(preg_replace('/\s+/', ' ', "{$r['first_name']} {$r['middle_name']} {$r['last_name']} {$r['suffix']}"));
}

/** Short display name: "Maria S. Dela Cruz" */
function resident_short_name(array $r): string
{
    $mi = ($r['middle_name'] ?? '') !== '' ? mb_substr($r['middle_name'], 0, 1) . '. ' : '';
    return trim("{$r['first_name']} {$mi}{$r['last_name']}" . (($r['suffix'] ?? '') !== '' ? " {$r['suffix']}" : ''));
}

/**
 * Shapes a resident row for JSON.
 * $withId adds ID type, number and whether an ID file is on record (personnel and the resident themself).
 */
function resident_out(array $r, bool $withId = true): array
{
    $out = [
        'resident_id'         => (int) $r['resident_id'],
        'household_id'        => $r['household_id'] === null ? null : (int) $r['household_id'],
        'first_name'          => $r['first_name'],
        'middle_name'         => $r['middle_name'],
        'last_name'           => $r['last_name'],
        'suffix'              => $r['suffix'],
        'full_name'           => resident_full_name($r),
        'sex'                 => $r['sex'],
        'birth_date'          => $r['birth_date'],
        'civil_status'        => $r['civil_status'],
        'contact_number'      => $r['contact_number'],
        'email'               => $r['email'],
        'purok'               => $r['purok'],
        'street_address'      => $r['street_address'],
        'verification_status' => $r['verification_status'],
        'created_at'          => iso_dt($r['created_at']),
    ];
    if ($withId) {
        $out['id_type'] = $r['id_type'];
        $out['id_number'] = $r['id_number'];
        $out['has_id_file'] = !empty($r['id_file_path']);
    }
    return $out;
}

function find_resident(int $id): array
{
    $r = db_one('SELECT * FROM resident WHERE resident_id = ?', [$id]);
    if ($r === null) {
        fail(404, 'resident_not_found', 'Resident record not found.');
    }
    return $r;
}

/**
 * Records that look like the same person (FR-25): at least two of
 * same first and last name, same birth date, same street address and purok.
 * Name comparison ignores letter case (utf8mb4_unicode_ci).
 */
function find_duplicates(array $r, ?int $excludeId = null): array
{
    $rows = db_all(
        'SELECT r.*,
                ((r.first_name = ? AND r.last_name = ?) + (r.birth_date = ?) + (r.street_address = ? AND r.purok = ?)) AS score
           FROM resident r
          WHERE r.resident_id <> ?
            AND ((r.first_name = ? AND r.last_name = ?) + (r.birth_date = ?) + (r.street_address = ? AND r.purok = ?)) >= 2
          ORDER BY score DESC, r.resident_id
          LIMIT 20',
        [
            $r['first_name'], $r['last_name'], $r['birth_date'], $r['street_address'], $r['purok'],
            $excludeId ?? 0,
            $r['first_name'], $r['last_name'], $r['birth_date'], $r['street_address'], $r['purok'],
        ]
    );
    return array_map(fn($d) => resident_out($d, false) + ['match_score' => (int) $d['score']], $rows);
}

// --- Handlers -------------------------------------------------------------------

/**
 * GET /api/residents?q=&purok=&status=&household_id=&page=&per_page=
 * q matches name, contact number, or a request reference number (FR-23).
 */
function residents_index(array $args): array
{
    require_role(RESIDENT_READERS);
    [$page, $per, $offset] = pagination();

    $where = ['1 = 1'];
    $params = [];
    if (($q = query('q')) !== null) {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $digits = preg_replace('/\D/', '', $q);
        $where[] = "(CONCAT_WS(' ', r.first_name, r.middle_name, r.last_name, r.suffix) LIKE ?
                     OR CONCAT_WS(' ', r.first_name, r.last_name) LIKE ?
                     OR (? <> '' AND r.contact_number LIKE ?)
                     OR EXISTS (SELECT 1 FROM document_request dr WHERE dr.resident_id = r.resident_id AND dr.reference_number = ?))";
        array_push($params, $like, $like, $digits, '%' . $digits . '%', strtoupper($q));
    }
    if (($purok = query('purok')) !== null) {
        $where[] = 'r.purok = ?';
        $params[] = $purok;
    }
    if (($status = query('status')) !== null) {
        $where[] = 'r.verification_status = ?';
        $params[] = $status;
    }
    if (($hh = query('household_id')) !== null) {
        $where[] = 'r.household_id = ?';
        $params[] = (int) $hh;
    }
    $sqlWhere = implode(' AND ', $where);

    $total = (int) db_one("SELECT COUNT(*) AS n FROM resident r WHERE $sqlWhere", $params)['n'];
    $rows = db_all(
        "SELECT r.*, a.username
           FROM resident r LEFT JOIN user_account a ON a.resident_id = r.resident_id
          WHERE $sqlWhere
          ORDER BY r.last_name, r.first_name, r.resident_id
          LIMIT $per OFFSET $offset",
        $params
    );
    $items = array_map(fn($r) => resident_out($r, false) + ['username' => $r['username']], $rows);
    return paged($items, $page, $per, $total);
}

/** GET /api/residents/{id} */
function residents_show(array $args): array
{
    require_role(RESIDENT_READERS);
    $r = find_resident($args['id']);
    $household = $r['household_id'] === null ? null : db_one(
        'SELECT household_id, household_number, purok, street_address, head_resident_id FROM household WHERE household_id = ?',
        [$r['household_id']]
    );
    $account = db_one('SELECT account_id, username, account_status, last_login FROM user_account WHERE resident_id = ?', [$r['resident_id']]);
    $requests = (int) db_one('SELECT COUNT(*) AS n FROM document_request WHERE resident_id = ?', [$r['resident_id']])['n'];

    return resident_out($r) + [
        'household'     => $household === null ? null : [
            'household_id'     => (int) $household['household_id'],
            'household_number' => $household['household_number'],
            'purok'            => $household['purok'],
            'street_address'   => $household['street_address'],
            'is_head'          => (int) $household['head_resident_id'] === (int) $r['resident_id'],
        ],
        'account'       => $account === null ? null : [
            'account_id'     => (int) $account['account_id'],
            'username'       => $account['username'],
            'account_status' => $account['account_status'],
            'last_login'     => iso_dt($account['last_login']),
        ],
        'request_count' => $requests,
    ];
}

/** POST /api/residents — walk-in applicant without an online account (FR-22). Starts Unverified. */
function residents_store(array $args): Response
{
    $accountId = require_role([ROLE_PERSONNEL]);
    $data = request_body();
    $v = new Validator($data);
    $fields = resident_fields($v, $data);
    $v->check();

    $cols = implode(', ', array_keys($fields));
    $marks = implode(', ', array_fill(0, count($fields), '?'));
    $id = db_transaction(function () use ($fields, $cols, $marks, $accountId) {
        db_run("INSERT INTO resident ($cols) VALUES ($marks)", array_values($fields));
        $id = (int) db()->lastInsertId();
        audit($accountId, 'CREATE_RESIDENT', 'resident', $id, 'Walk-in record for ' . resident_short_name($fields));
        return $id;
    });

    $r = find_resident($id);
    return new Response(201, resident_out($r) + ['possible_duplicates' => find_duplicates($r, $id)]);
}

/** PATCH /api/residents/{id} — personnel correction of any personal field. */
function residents_update(array $args): array
{
    $accountId = require_role([ROLE_PERSONNEL]);
    $r = find_resident($args['id']);
    $data = request_body();
    $v = new Validator($data);
    $fields = resident_fields($v, $data, partial: true);
    $v->check();

    $changed = array_filter($fields, fn($value, $col) => (string) $value !== (string) $r[$col], ARRAY_FILTER_USE_BOTH);
    if ($changed) {
        $set = implode(', ', array_map(fn($c) => "$c = ?", array_keys($changed)));
        db_transaction(function () use ($set, $changed, $r, $accountId) {
            db_run("UPDATE resident SET $set WHERE resident_id = ?", [...array_values($changed), $r['resident_id']]);
            sync_display_name((int) $r['resident_id']);
            audit($accountId, 'UPDATE_RESIDENT', 'resident', (int) $r['resident_id'], 'Changed: ' . implode(', ', array_keys($changed)));
        });
    }
    return resident_out(find_resident($args['id']));
}

/** Keeps a resident account's display name in step with the resident's name. */
function sync_display_name(int $residentId): void
{
    $r = find_resident($residentId);
    db_run('UPDATE user_account SET display_name = ? WHERE resident_id = ?', [resident_short_name($r), $residentId]);
}

/** GET /api/residents/{id}/duplicates */
function residents_duplicates(array $args): array
{
    require_role([ROLE_PERSONNEL]);
    $r = find_resident($args['id']);
    return ['items' => find_duplicates($r, (int) $r['resident_id'])];
}

/**
 * POST /api/residents/{id}/verify  { result: "Verified"|"Unverified", id_checked: true, confirm_not_duplicate?: true }
 * Verifying requires that the personnel checked the presented ID. If the record looks like another
 * resident's, the first attempt returns 409 with the matches; merge them, or resend with
 * confirm_not_duplicate: true.
 */
function residents_verify(array $args): array
{
    $accountId = require_role([ROLE_PERSONNEL]);
    $r = find_resident($args['id']);
    $data = request_body();
    $v = new Validator($data);
    $result = $v->enum('result', ['Verified', 'Unverified']);
    $idChecked = $v->bool('id_checked');
    $confirm = $v->bool('confirm_not_duplicate');
    if ($result === 'Verified' && !$idChecked) {
        $v->error('id_checked', 'Confirm that you checked the identification presented.');
    }
    $v->check();

    if ($result === 'Verified' && !$confirm) {
        $dupes = find_duplicates($r, (int) $r['resident_id']);
        if ($dupes) {
            fail(409, 'possible_duplicate',
                'This record looks like another resident record. Merge them, or confirm that they are different people.',
                [], ['duplicates' => $dupes]);
        }
    }

    db_transaction(function () use ($r, $result, $accountId) {
        db_run('UPDATE resident SET verification_status = ? WHERE resident_id = ?', [$result, $r['resident_id']]);
        audit($accountId, $result === 'Verified' ? 'VERIFY_RESIDENT' : 'UNVERIFY_RESIDENT', 'resident', (int) $r['resident_id'],
            $result === 'Verified' ? 'Identity checked against ' . $r['id_type'] : 'Verification withdrawn');
    });
    return ['resident_id' => (int) $r['resident_id'], 'verification_status' => $result];
}

/** GET /api/residents/{id}/id-file — streams the ID uploaded at registration (personnel only, Table 2.7). */
function residents_id_file(array $args): Response
{
    $accountId = require_role([ROLE_PERSONNEL]);
    $r = find_resident($args['id']);
    if (empty($r['id_file_path'])) {
        fail(404, 'file_missing', 'No identification file is on record for this resident.');
    }
    audit($accountId, 'VIEW_ID_FILE', 'resident', (int) $r['resident_id']);
    $ext = MIME_EXTENSION[$r['id_file_type']] ?? 'bin';
    return file_response(upload_path($r['id_file_path']), $r['id_file_type'], "resident-{$r['resident_id']}-id.$ext");
}

/**
 * POST /api/residents/merge  { keep_id, merge_id }  (FR-26)
 * Moves the requests, account, and household role of merge_id onto keep_id, then deletes merge_id.
 * Not mergeable (409) when both records have an online account.
 */
function residents_merge(array $args): array
{
    $accountId = require_role([ROLE_PERSONNEL]);
    $v = new Validator(request_body());
    $keepId = $v->int('keep_id', min: 1);
    $mergeId = $v->int('merge_id', min: 1);
    $v->check();
    if ($keepId === $mergeId) {
        fail(409, 'not_mergeable', 'Choose two different records.');
    }

    return db_transaction(function () use ($keepId, $mergeId, $accountId) {
        // Lock both rows so two clerks cannot merge the same records at once.
        $rows = db_all('SELECT * FROM resident WHERE resident_id IN (?, ?) FOR UPDATE', [$keepId, $mergeId]);
        $byId = array_column($rows, null, 'resident_id');
        if (!isset($byId[$keepId], $byId[$mergeId])) {
            fail(404, 'resident_not_found', 'One of the records no longer exists.');
        }
        $keep = $byId[$keepId];
        $merge = $byId[$mergeId];

        $keepAcc = db_one('SELECT account_id FROM user_account WHERE resident_id = ?', [$keepId]);
        $mergeAcc = db_one('SELECT account_id FROM user_account WHERE resident_id = ?', [$mergeId]);
        if ($keepAcc && $mergeAcc) {
            fail(409, 'not_mergeable', 'Both records have an online account. Deactivate one account first, then merge.');
        }

        $moved = db_run('UPDATE document_request SET resident_id = ? WHERE resident_id = ?', [$keepId, $mergeId])->rowCount();
        if ($mergeAcc) {
            db_run('UPDATE user_account SET resident_id = ? WHERE account_id = ?', [$keepId, $mergeAcc['account_id']]);
        }
        db_run('UPDATE household SET head_resident_id = ? WHERE head_resident_id = ?', [$keepId, $mergeId]);
        if ($keep['household_id'] === null && $merge['household_id'] !== null) {
            db_run('UPDATE resident SET household_id = ? WHERE resident_id = ?', [$merge['household_id'], $keepId]);
        }
        if (empty($keep['id_file_path']) && !empty($merge['id_file_path'])) {
            db_run('UPDATE resident SET id_file_path = ?, id_file_type = ? WHERE resident_id = ?',
                [$merge['id_file_path'], $merge['id_file_type'], $keepId]);
        }
        db_run('DELETE FROM resident WHERE resident_id = ?', [$mergeId]);
        sync_display_name($keepId);

        audit($accountId, 'MERGE_RESIDENT', 'resident', $keepId,
            sprintf('Merged #%d (%s) into #%d; %d request(s) moved', $mergeId, resident_short_name($merge), $keepId, $moved));

        return ['resident_id' => $keepId, 'records_merged' => 1, 'requests_moved' => $moved];
    });
}
