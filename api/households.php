<?php
/**
 * Households (FR-27): create and update households, assign residents, record the head.
 *
 *   GET    /api/households                             list, filter ?purok=&q=   (Personnel, Administrator)
 *   POST   /api/households                             create                    (Personnel)
 *   GET    /api/households/{id}                        one household with members (Personnel, Administrator)
 *   PATCH  /api/households/{id}                        number, purok, address, head (Personnel)
 *   POST   /api/households/{id}/members                { resident_id } assign     (Personnel)
 *   DELETE /api/households/{id}/members/{resident_id}  remove from household      (Personnel)
 */
declare(strict_types=1);

function household_out(array $h): array
{
    return [
        'household_id'     => (int) $h['household_id'],
        'household_number' => $h['household_number'],
        'purok'            => $h['purok'],
        'street_address'   => $h['street_address'],
        'head_resident_id' => $h['head_resident_id'] === null ? null : (int) $h['head_resident_id'],
        'head_name'        => $h['head_name'] ?? null,
        'member_count'     => isset($h['member_count']) ? (int) $h['member_count'] : null,
        'date_registered'  => iso_dt($h['date_registered']),
    ];
}

const HOUSEHOLD_SELECT = "
    SELECT h.*,
           CONCAT_WS(' ', hr.first_name, hr.last_name) AS head_name,
           (SELECT COUNT(*) FROM resident m WHERE m.household_id = h.household_id) AS member_count
      FROM household h
      LEFT JOIN resident hr ON hr.resident_id = h.head_resident_id";

function find_household(int $id): array
{
    $h = db_one(HOUSEHOLD_SELECT . ' WHERE h.household_id = ?', [$id]);
    if ($h === null) {
        fail(404, 'household_not_found', 'Household not found.');
    }
    return $h;
}

function household_number_taken(string $number, int $exceptId = 0): bool
{
    return (bool) db_one('SELECT 1 FROM household WHERE household_number = ? AND household_id <> ?', [$number, $exceptId]);
}

/** GET /api/households?purok=&q=&page=&per_page= */
function households_index(array $args): array
{
    require_role(RESIDENT_READERS);
    [$page, $per, $offset] = pagination();
    $where = ['1 = 1'];
    $params = [];
    if (($purok = query('purok')) !== null) {
        $where[] = 'h.purok = ?';
        $params[] = $purok;
    }
    if (($q = query('q')) !== null) {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $where[] = '(h.household_number LIKE ? OR h.street_address LIKE ? OR CONCAT_WS(\' \', hr.first_name, hr.last_name) LIKE ?)';
        array_push($params, $like, $like, $like);
    }
    $sqlWhere = implode(' AND ', $where);
    $total = (int) db_one(
        "SELECT COUNT(*) AS n FROM household h LEFT JOIN resident hr ON hr.resident_id = h.head_resident_id WHERE $sqlWhere",
        $params
    )['n'];
    $rows = db_all(HOUSEHOLD_SELECT . " WHERE $sqlWhere ORDER BY h.purok, h.household_number LIMIT $per OFFSET $offset", $params);
    return paged(array_map('household_out', $rows), $page, $per, $total);
}

/** GET /api/households/{id} */
function households_show(array $args): array
{
    require_role(RESIDENT_READERS);
    $h = find_household($args['id']);
    $members = db_all('SELECT * FROM resident WHERE household_id = ? ORDER BY last_name, first_name', [$h['household_id']]);
    return household_out($h) + [
        'members' => array_map(fn($r) => resident_out($r, false) + [
            'is_head' => (int) $r['resident_id'] === (int) $h['head_resident_id'],
        ], $members),
    ];
}

/** POST /api/households  { household_number, purok, street_address } */
function households_store(array $args): Response
{
    $accountId = require_role([ROLE_PERSONNEL]);
    $v = new Validator(request_body());
    $number = $v->string('household_number', 20);
    $purok = $v->string('purok', 50);
    $street = $v->string('street_address', 150);
    $v->check();
    if (household_number_taken($number)) {
        fail(409, 'duplicate_household_number', 'That household number is already used.',
            ['household_number' => 'That household number is already used.']);
    }

    $id = db_transaction(function () use ($number, $purok, $street, $accountId) {
        db_run('INSERT INTO household (household_number, purok, street_address) VALUES (?, ?, ?)', [$number, $purok, $street]);
        $id = (int) db()->lastInsertId();
        audit($accountId, 'CREATE_HOUSEHOLD', 'household', $id, "Household $number");
        return $id;
    });
    return new Response(201, household_out(find_household($id)));
}

/** PATCH /api/households/{id}  { household_number?, purok?, street_address?, head_resident_id? (null to clear) } */
function households_update(array $args): array
{
    $accountId = require_role([ROLE_PERSONNEL]);
    $h = find_household($args['id']);
    $data = request_body();
    $v = new Validator($data);
    $changes = [];
    if (array_key_exists('household_number', $data)) {
        $changes['household_number'] = $v->string('household_number', 20);
    }
    if (array_key_exists('purok', $data)) {
        $changes['purok'] = $v->string('purok', 50);
    }
    if (array_key_exists('street_address', $data)) {
        $changes['street_address'] = $v->string('street_address', 150);
    }
    if (array_key_exists('head_resident_id', $data)) {
        $changes['head_resident_id'] = $data['head_resident_id'] === null ? null : $v->int('head_resident_id', min: 1);
    }
    $v->check();

    if (isset($changes['household_number']) && household_number_taken($changes['household_number'], (int) $h['household_id'])) {
        fail(409, 'duplicate_household_number', 'That household number is already used.',
            ['household_number' => 'That household number is already used.']);
    }
    if (($changes['head_resident_id'] ?? null) !== null) {
        $member = db_one('SELECT household_id FROM resident WHERE resident_id = ?', [$changes['head_resident_id']]);
        if ($member === null || (int) $member['household_id'] !== (int) $h['household_id']) {
            fail(422, 'invalid_field', 'The head of the household must be a member of the household.',
                ['head_resident_id' => 'Assign this resident to the household first.']);
        }
    }

    if ($changes) {
        $set = implode(', ', array_map(fn($c) => "$c = ?", array_keys($changes)));
        db_transaction(function () use ($set, $changes, $h, $accountId) {
            db_run("UPDATE household SET $set WHERE household_id = ?", [...array_values($changes), $h['household_id']]);
            audit($accountId, 'UPDATE_HOUSEHOLD', 'household', (int) $h['household_id'], 'Changed: ' . implode(', ', array_keys($changes)));
        });
    }
    return household_out(find_household($args['id']));
}

/** POST /api/households/{id}/members  { resident_id } — moves the resident into this household. */
function households_add_member(array $args): array
{
    $accountId = require_role([ROLE_PERSONNEL]);
    $h = find_household($args['id']);
    $v = new Validator(request_body());
    $residentId = $v->int('resident_id', min: 1);
    $v->check();
    $r = find_resident($residentId);

    db_transaction(function () use ($h, $r, $accountId) {
        // Leaving a previous household also gives up being its head.
        if ($r['household_id'] !== null) {
            db_run('UPDATE household SET head_resident_id = NULL WHERE household_id = ? AND head_resident_id = ?',
                [$r['household_id'], $r['resident_id']]);
        }
        db_run('UPDATE resident SET household_id = ? WHERE resident_id = ?', [$h['household_id'], $r['resident_id']]);
        audit($accountId, 'ASSIGN_HOUSEHOLD', 'resident', (int) $r['resident_id'], "Assigned to household {$h['household_number']}");
    });
    return households_show(['id' => (int) $h['household_id']]);
}

/** DELETE /api/households/{id}/members/{resident_id} */
function households_remove_member(array $args): array
{
    $accountId = require_role([ROLE_PERSONNEL]);
    $h = find_household($args['id']);
    $r = find_resident($args['resident_id']);
    if ((int) $r['household_id'] !== (int) $h['household_id']) {
        fail(404, 'not_a_member', 'This resident is not a member of the household.');
    }
    db_transaction(function () use ($h, $r, $accountId) {
        db_run('UPDATE household SET head_resident_id = NULL WHERE household_id = ? AND head_resident_id = ?',
            [$h['household_id'], $r['resident_id']]);
        db_run('UPDATE resident SET household_id = NULL WHERE resident_id = ?', [$r['resident_id']]);
        audit($accountId, 'REMOVE_FROM_HOUSEHOLD', 'resident', (int) $r['resident_id'], "Removed from household {$h['household_number']}");
    });
    return households_show(['id' => (int) $h['household_id']]);
}
