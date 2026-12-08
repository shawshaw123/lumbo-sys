<?php
/**
 * Document requests: the core transaction (FR-05 to FR-21, Listings 2.4 and 2.5, Fig. 2.17).
 *
 *   POST  /api/requests                       Resident submits (multipart: document_type_id, purpose, attachments[key])
 *   GET   /api/requests                       Resident: own history.  Staff: the queue (filters below)
 *   GET   /api/requests/{reference}           Owner or staff: details, attachments, status history
 *   POST  /api/requests/{id}/attachments      Owner replaces a file while the request is Returned
 *   POST  /api/requests/{id}/resubmit         Owner sends a Returned request back (optional new purpose/files)
 *   PATCH /api/requests/{id}/status           Personnel moves the request along the workflow
 *   PATCH /api/requests/{id}/urgent           Personnel marks / unmarks urgent with a reason
 *   GET   /api/attachments/{id}               Owner or Personnel views an attachment
 *
 * Workflow (Fig. 2.17):
 *   Submitted -> Under Review -> Approved -> For Printing -> Ready for Pickup -> Released
 *                            \-> Returned -> (resubmit) -> Submitted
 *                            \-> Rejected (final)
 * Approved -> For Printing happens only by generating the document, and Ready for Pickup -> Released only
 * by recording the release (api/documents.php), because each of those steps writes an issuance record.
 */
declare(strict_types=1);

const STATUS_SUBMITTED    = 'Submitted';
const STATUS_UNDER_REVIEW = 'Under Review';
const STATUS_APPROVED     = 'Approved';
const STATUS_FOR_PRINTING = 'For Printing';
const STATUS_READY        = 'Ready for Pickup';
const STATUS_RELEASED     = 'Released';
const STATUS_RETURNED     = 'Returned';
const STATUS_REJECTED     = 'Rejected';

const ALL_STATUSES   = [STATUS_SUBMITTED, STATUS_UNDER_REVIEW, STATUS_APPROVED, STATUS_FOR_PRINTING,
                        STATUS_READY, STATUS_RELEASED, STATUS_RETURNED, STATUS_REJECTED];
const FINAL_STATUSES = [STATUS_RELEASED, STATUS_REJECTED];
const OPEN_STATUSES  = [STATUS_SUBMITTED, STATUS_UNDER_REVIEW, STATUS_APPROVED, STATUS_FOR_PRINTING,
                        STATUS_READY, STATUS_RETURNED];

/** Every transition allowed in the workflow (Listing 2.5). */
const TRANSITIONS = [
    STATUS_SUBMITTED    => [STATUS_UNDER_REVIEW],
    STATUS_UNDER_REVIEW => [STATUS_APPROVED, STATUS_RETURNED, STATUS_REJECTED],
    STATUS_RETURNED     => [STATUS_SUBMITTED],
    STATUS_APPROVED     => [STATUS_FOR_PRINTING],
    STATUS_FOR_PRINTING => [STATUS_READY],
    STATUS_READY        => [STATUS_RELEASED],
];

/** Transitions personnel may make through PATCH /status. The others have their own endpoints. */
const MANUAL_TRANSITIONS = [
    STATUS_SUBMITTED    => [STATUS_UNDER_REVIEW],
    STATUS_UNDER_REVIEW => [STATUS_APPROVED, STATUS_RETURNED, STATUS_REJECTED],
    STATUS_FOR_PRINTING => [STATUS_READY],
];

/** Plain-language meaning of each status, shown to residents (FR-11, NFR-16). */
const STATUS_DESCRIPTIONS = [
    STATUS_SUBMITTED    => 'We received your request. It is waiting for the barangay staff to check it.',
    STATUS_UNDER_REVIEW => 'The barangay staff are checking your details and the files you attached.',
    STATUS_APPROVED     => 'Your request was approved. Your document will be prepared next.',
    STATUS_FOR_PRINTING => 'Your document is being printed and signed.',
    STATUS_READY        => 'Your document is ready. Claim it at the barangay hall with your reference number and a valid ID. Pay any fee at the cashier.',
    STATUS_RELEASED     => 'Your document was released. This request is complete.',
    STATUS_RETURNED     => 'Your request needs a correction. Read the remarks, fix it, and send it again.',
    STATUS_REJECTED     => 'Your request was not approved. Read the remarks. You may submit a new request.',
];

// --- Helpers ------------------------------------------------------------------------

/** Adds working days (Monday to Friday) to a date. Holidays are not counted out. */
function add_working_days(DateTimeImmutable $start, int $days): DateTimeImmutable
{
    $d = $start;
    while ($days > 0) {
        $d = $d->modify('+1 day');
        if ((int) $d->format('N') <= 5) {
            $days--;
        }
    }
    return $d;
}

/**
 * Due date and how close the request is to it (FR-15), for open requests:
 *   is_near_due  the due date is today or the next working day
 *   is_overdue   the due date has passed
 */
function request_due(array $r, ?DateTimeImmutable $today = null): array
{
    $due = add_working_days(new DateTimeImmutable(substr($r['date_submitted'], 0, 10)), (int) $r['processing_days'])->format('Y-m-d');
    $open = !in_array($r['status'], FINAL_STATUSES, true);
    $today ??= new DateTimeImmutable('today');
    $todayStr = $today->format('Y-m-d');
    $nextWorkday = add_working_days($today, 1)->format('Y-m-d');
    return [
        'due_date'    => $due,
        'is_overdue'  => $open && $todayStr > $due,
        'is_near_due' => $open && $todayStr <= $due && $due <= $nextWorkday,
    ];
}

const REQUEST_SELECT = "
    SELECT dr.*, dt.document_name, dt.fee, dt.processing_days, dt.requirements,
           r.first_name, r.middle_name, r.last_name, r.suffix, r.purok, r.verification_status,
           pa.display_name AS processed_by_name,
           di.control_number, di.issuance_id, di.date_released, di.received_by
      FROM document_request dr
      JOIN document_type dt ON dt.document_type_id = dr.document_type_id
      JOIN resident r       ON r.resident_id = dr.resident_id
      LEFT JOIN user_account pa      ON pa.account_id = dr.processed_by
      LEFT JOIN document_issuance di ON di.request_id = dr.request_id";

/** Shapes a request row for JSON. Staff also see who processed it. */
function request_out(array $r, bool $forStaff): array
{
    $out = [
        'request_id'         => (int) $r['request_id'],
        'reference_number'   => $r['reference_number'],
        'document_type_id'   => (int) $r['document_type_id'],
        'document_name'      => $r['document_name'],
        'fee'                => (float) $r['fee'],
        'processing_days'    => (int) $r['processing_days'],
        'purpose'            => $r['purpose'],
        'status'             => $r['status'],
        'status_description' => STATUS_DESCRIPTIONS[$r['status']],
        'remarks'            => $r['remarks'],
        'is_urgent'          => (bool) $r['is_urgent'],
        'date_submitted'     => iso_dt($r['date_submitted']),
        'date_processed'     => iso_dt($r['date_processed']),
        'control_number'     => $r['control_number'],
        'date_released'      => iso_dt($r['date_released']),
    ] + request_due($r);

    if ($forStaff) {
        $out += [
            'resident_id'         => (int) $r['resident_id'],
            'resident_name'       => resident_short_name($r),
            'purok'               => $r['purok'],
            'verification_status' => $r['verification_status'],
            'urgency_reason'      => $r['urgency_reason'],
            'processed_by_name'   => $r['processed_by_name'],
            'issuance_id'         => $r['issuance_id'] === null ? null : (int) $r['issuance_id'],
            'received_by'         => $r['received_by'],
        ];
    }
    return $out;
}

/** Resident id of the logged-in resident account. */
function my_resident_id(int $accountId): int
{
    return (int) db_one('SELECT resident_id FROM user_account WHERE account_id = ?', [$accountId])['resident_id'];
}

/** Loads a request by id and checks the caller may see it: its owner, or staff. 404 hides other residents' requests. */
function load_request_for(int $requestId, int $accountId): array
{
    $r = db_one(REQUEST_SELECT . ' WHERE dr.request_id = ?', [$requestId]);
    if ($r === null || (current_role() === ROLE_RESIDENT && (int) $r['resident_id'] !== my_resident_id($accountId))) {
        fail(404, 'request_not_found', 'Request not found.');
    }
    return $r;
}

/**
 * Checks the uploaded files against the requirements of a document type.
 * Missing requirements fail with 422 naming each one (FR-06, FR-07). Extra files are ignored.
 * With $onlyPresent, missing files are allowed (used when replacing some files on resubmission).
 *
 * @return array<string, array> requirement key => checked upload
 */
function check_requirement_files(array $requirements, array $files, bool $onlyPresent = false): array
{
    $checked = [];
    $missing = [];
    foreach ($requirements as $req) {
        $file = $files[$req['key']] ?? null;
        if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            if (!$onlyPresent) {
                $missing["attachments[{$req['key']}]"] = "Attach: {$req['label']}.";
            }
            continue;
        }
        $checked[$req['key']] = check_upload($file, "attachments[{$req['key']}]", $req['mimes']);
    }
    if ($missing) {
        fail(422, 'missing_requirement', 'Some required files are missing: ' . implode(' ', $missing), $missing);
    }
    return $checked;
}

/**
 * Stores checked files for a request, replacing any earlier file for the same requirement.
 * Call inside a transaction. $storedNames collects new files (delete them if the transaction fails);
 * $replaced collects old files (delete them only after the transaction commits).
 */
function save_attachments(int $requestId, array $checked, array &$storedNames, array &$replaced = []): void
{
    foreach ($checked as $key => $file) {
        $old = db_all('SELECT attachment_id, stored_path FROM request_attachment WHERE request_id = ? AND requirement = ?', [$requestId, $key]);
        $stored = store_upload($file);
        $storedNames[] = $stored;
        db_run('INSERT INTO request_attachment (request_id, requirement, original_filename, stored_path, file_type) VALUES (?, ?, ?, ?, ?)',
            [$requestId, $key, $file['name'], $stored, $file['mime']]);
        foreach ($old as $o) {
            db_run('DELETE FROM request_attachment WHERE attachment_id = ?', [$o['attachment_id']]);
            $replaced[] = $o['stored_path'];
        }
    }
}

/** Deletes stored files (new files after a failed transaction, or replaced files after a successful one). */
function discard_files(array $storedNames): void
{
    foreach ($storedNames as $s) {
        @unlink(upload_path($s));
    }
}

/** Status history from the audit trail (the manuscript keeps no separate history table). */
function request_history(int $requestId, bool $forStaff): array
{
    $rows = db_all(
        "SELECT al.action, al.details, al.date_time, ua.display_name, ua.role
           FROM audit_log al
           LEFT JOIN user_account ua ON ua.account_id = al.account_id
          WHERE al.table_affected = 'document_request' AND al.record_id = ?
            AND (al.action IN ('SUBMIT_REQUEST', 'RESUBMIT_REQUEST')
                 OR al.action LIKE 'STATUS\\_%'" . ($forStaff ? " OR al.action IN ('MARK_URGENT', 'UNMARK_URGENT', 'REPLACE_ATTACHMENT')" : '') . ")
          ORDER BY al.log_id",
        [$requestId]
    );
    return array_map(function ($h) use ($forStaff) {
        $status = match (true) {
            in_array($h['action'], ['SUBMIT_REQUEST', 'RESUBMIT_REQUEST'], true) => STATUS_SUBMITTED,
            str_starts_with($h['action'], 'STATUS_')                              => ucwords(strtolower(str_replace('_', ' ', substr($h['action'], 7)))),
            default                                                               => null,
        };
        if ($status === 'Ready For Pickup') {
            $status = STATUS_READY;
        }
        $item = ['action' => $h['action'], 'status' => $status, 'date_time' => iso_dt($h['date_time'])];
        if ($forStaff) {
            $item['by'] = $h['display_name'];
            $item['details'] = $h['details'];
        }
        return $item;
    }, $rows);
}

function attachment_out(array $a): array
{
    return [
        'attachment_id'     => (int) $a['attachment_id'],
        'requirement'       => $a['requirement'],
        'original_filename' => $a['original_filename'],
        'file_type'         => $a['file_type'],
        'uploaded_at'       => iso_dt($a['uploaded_at']),
        'url'               => '/api/attachments/' . $a['attachment_id'],
    ];
}

// --- Handlers ------------------------------------------------------------------------

/**
 * POST /api/requests  (multipart/form-data)
 * Fields: document_type_id, purpose, attachments[<requirement key>] for each requirement of the type.
 * 403 account_not_eligible · 410 document_type_not_offered · 409 pending_duplicate · 422 · 413 · 415
 */
function requests_store(array $args): Response
{
    $accountId = require_role([ROLE_RESIDENT]);
    $data = request_body();
    $v = new Validator($data);
    $typeId = $v->int('document_type_id', min: 1);
    $purpose = $v->string('purpose', 255);
    $v->check();

    $me = db_one('SELECT r.resident_id, r.verification_status FROM user_account a JOIN resident r ON r.resident_id = a.resident_id WHERE a.account_id = ?', [$accountId]);
    if ($me === null || $me['verification_status'] !== 'Verified') {
        fail(403, 'account_not_eligible',
            'Your resident record is not yet verified. Visit the barangay hall with a valid ID, or wait for the staff to verify your registration.');
    }
    $type = db_one('SELECT * FROM document_type WHERE document_type_id = ?', [$typeId]);
    if ($type === null || !$type['is_offered']) {
        fail(410, 'document_type_not_offered', 'This document is not offered at the moment.');
    }
    $checked = check_requirement_files(json_decode($type['requirements'], true), normalize_files($_FILES['attachments'] ?? null));

    $stored = [];
    try {
        $result = db_transaction(function () use ($me, $typeId, $type, $purpose, $checked, $accountId, &$stored) {
            // Lock the resident row so two submissions at the same moment cannot both pass the duplicate check.
            db_run('SELECT resident_id FROM resident WHERE resident_id = ? FOR UPDATE', [$me['resident_id']]);
            $dupe = db_one(
                'SELECT reference_number, status FROM document_request
                  WHERE resident_id = ? AND document_type_id = ? AND status NOT IN (?, ?)',
                [$me['resident_id'], $typeId, STATUS_RELEASED, STATUS_REJECTED]
            );
            if ($dupe) {
                fail(409, 'pending_duplicate',
                    "You already have a {$type['document_name']} request in progress ({$dupe['reference_number']}, {$dupe['status']}).",
                    [], ['existing_reference_number' => $dupe['reference_number']]);
            }

            // The reference number is built from the new id: BL-YYYY-NNNNNN.
            db_run('INSERT INTO document_request (reference_number, resident_id, document_type_id, purpose) VALUES (?, ?, ?, ?)',
                ['TMP-' . bin2hex(random_bytes(8)), $me['resident_id'], $typeId, $purpose]);
            $id = (int) db()->lastInsertId();
            $ref = sprintf('BL-%s-%06d', date('Y'), $id);
            db_run('UPDATE document_request SET reference_number = ? WHERE request_id = ?', [$ref, $id]);

            save_attachments($id, $checked, $stored);
            audit($accountId, 'SUBMIT_REQUEST', 'document_request', $id, "$ref {$type['document_name']}");
            return ['request_id' => $id, 'reference_number' => $ref];
        });
    } catch (Throwable $e) {
        discard_files($stored);
        throw $e;
    }

    $r = load_request_for($result['request_id'], $accountId);
    return new Response(201, request_out($r, false));
}

/**
 * GET /api/requests
 * Residents get their own requests, newest first (FR-12).
 * Staff get the queue (FR-14, FR-15): urgent first, then oldest first.
 *   ?status=Submitted,Under Review   (default: all open statuses; "all" for every status)
 *   ?document_type_id=  ?date_from=YYYY-MM-DD  ?date_to=  ?q= (reference or resident name)  ?urgent=1
 */
function requests_index(array $args): array
{
    $accountId = require_role(ALL_ROLES);
    [$page, $per, $offset] = pagination();
    $forStaff = current_role() !== ROLE_RESIDENT;

    $where = [];
    $params = [];
    if (!$forStaff) {
        $where[] = 'dr.resident_id = ?';
        $params[] = my_resident_id($accountId);
    }

    $status = query('status');
    if ($status === null && $forStaff) {
        $statuses = OPEN_STATUSES;
    } elseif ($status === null || $status === 'all') {
        $statuses = ALL_STATUSES;
    } else {
        $statuses = array_values(array_intersect(ALL_STATUSES, array_map('trim', explode(',', $status))));
        if (!$statuses) {
            fail(422, 'invalid_field', 'Unknown status filter.', ['status' => 'Use one or more of: ' . implode(', ', ALL_STATUSES)]);
        }
    }
    $where[] = 'dr.status IN (' . implode(', ', array_fill(0, count($statuses), '?')) . ')';
    array_push($params, ...$statuses);

    if (($t = query('document_type_id')) !== null) {
        $where[] = 'dr.document_type_id = ?';
        $params[] = (int) $t;
    }
    $v = new Validator($_GET);
    $from = $v->date('date_from', required: false);
    $to = $v->date('date_to', required: false);
    if ($from !== null && $to !== null && $to < $from) {
        $v->error('date_to', 'The end date cannot be earlier than the start date.');
    }
    $v->check();
    if ($from !== null) {
        $where[] = 'dr.date_submitted >= ?';
        $params[] = "$from 00:00:00";
    }
    if ($to !== null) {
        $where[] = 'dr.date_submitted <= ?';
        $params[] = "$to 23:59:59";
    }
    if ($forStaff && ($q = query('q')) !== null) {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $where[] = "(dr.reference_number = ? OR CONCAT_WS(' ', r.first_name, r.last_name) LIKE ? OR CONCAT_WS(' ', r.first_name, r.middle_name, r.last_name) LIKE ?)";
        array_push($params, strtoupper($q), $like, $like);
    }
    if ($forStaff && query('urgent') === '1') {
        $where[] = 'dr.is_urgent = 1';
    }

    $sqlWhere = implode(' AND ', $where);
    $order = $forStaff ? 'dr.is_urgent DESC, dr.date_submitted ASC, dr.request_id ASC' : 'dr.date_submitted DESC, dr.request_id DESC';
    $total = (int) db_one(
        "SELECT COUNT(*) AS n FROM document_request dr JOIN resident r ON r.resident_id = dr.resident_id WHERE $sqlWhere", $params
    )['n'];
    $rows = db_all(REQUEST_SELECT . " WHERE $sqlWhere ORDER BY $order LIMIT $per OFFSET $offset", $params);
    return paged(array_map(fn($r) => request_out($r, $forStaff), $rows), $page, $per, $total);
}

/** GET /api/requests/{reference} — details, requirements, attachments, and status history. */
function requests_show(array $args): array
{
    $accountId = require_role(ALL_ROLES);
    $r = db_one(REQUEST_SELECT . ' WHERE dr.reference_number = ?', [strtoupper($args['reference'])]);
    $role = current_role();
    if ($r === null || ($role === ROLE_RESIDENT && (int) $r['resident_id'] !== my_resident_id($accountId))) {
        fail(404, 'request_not_found', 'No request with that reference number.');
    }
    $forStaff = $role !== ROLE_RESIDENT;
    $out = request_out($r, $forStaff) + [
        'requirements' => json_decode($r['requirements'], true),
        'history'      => request_history((int) $r['request_id'], $forStaff),
    ];
    // Attachments hold identity documents: only the owner and personnel see them (Table 2.7).
    if (in_array($role, [ROLE_RESIDENT, ROLE_PERSONNEL], true)) {
        $out['attachments'] = array_map('attachment_out',
            db_all('SELECT * FROM request_attachment WHERE request_id = ? ORDER BY requirement, attachment_id', [$r['request_id']]));
    }
    return $out;
}

/** GET /api/attachments/{id} — owner or personnel. */
function attachments_show(array $args): Response
{
    $accountId = require_role([ROLE_RESIDENT, ROLE_PERSONNEL]);
    $a = db_one('SELECT ra.*, dr.resident_id, dr.reference_number FROM request_attachment ra
                   JOIN document_request dr ON dr.request_id = ra.request_id WHERE ra.attachment_id = ?', [$args['id']]);
    if ($a === null || (current_role() === ROLE_RESIDENT && (int) $a['resident_id'] !== my_resident_id($accountId))) {
        fail(404, 'attachment_not_found', 'Attachment not found.');
    }
    if (current_role() === ROLE_PERSONNEL) {
        audit($accountId, 'VIEW_ATTACHMENT', 'document_request', (int) $a['request_id'], "{$a['reference_number']} {$a['requirement']}");
    }
    return file_response(upload_path($a['stored_path']), $a['file_type'], $a['original_filename']);
}

/**
 * POST /api/requests/{id}/attachments  (multipart: attachments[<key>])
 * The owner replaces one or more files while the request is Returned (Table 2.9).
 */
function requests_add_attachments(array $args): array
{
    $accountId = require_role([ROLE_RESIDENT]);
    $r = load_request_for($args['id'], $accountId);
    if ($r['status'] !== STATUS_RETURNED) {
        fail(409, 'request_locked', 'Files can be changed only while the request is Returned to you.');
    }
    $checked = check_requirement_files(json_decode($r['requirements'], true), normalize_files($_FILES['attachments'] ?? null), onlyPresent: true);
    if (!$checked) {
        fail(422, 'missing_requirement', 'Attach at least one file.', ['attachments' => 'Attach at least one file.']);
    }
    $stored = $replaced = [];
    try {
        db_transaction(function () use ($r, $checked, $accountId, &$stored, &$replaced) {
            save_attachments((int) $r['request_id'], $checked, $stored, $replaced);
            audit($accountId, 'REPLACE_ATTACHMENT', 'document_request', (int) $r['request_id'], 'Replaced: ' . implode(', ', array_keys($checked)));
        });
    } catch (Throwable $e) {
        discard_files($stored);
        throw $e;
    }
    discard_files($replaced);
    return requests_show(['reference' => $r['reference_number']]);
}

/**
 * POST /api/requests/{id}/resubmit  (JSON or multipart: purpose?, attachments[<key>]?)
 * Sends a Returned request back to the queue as Submitted (FR-10). Rejected requests are final.
 */
function requests_resubmit(array $args): array
{
    $accountId = require_role([ROLE_RESIDENT]);
    $r = load_request_for($args['id'], $accountId);
    if ($r['status'] !== STATUS_RETURNED) {
        fail(409, 'not_returned', $r['status'] === STATUS_REJECTED
            ? 'A rejected request cannot be sent again. Please submit a new request.'
            : 'Only a request returned to you can be sent again.');
    }
    $data = request_body();
    $v = new Validator($data);
    $purpose = array_key_exists('purpose', $data) ? $v->string('purpose', 255) : $r['purpose'];
    $v->check();
    $checked = check_requirement_files(json_decode($r['requirements'], true), normalize_files($_FILES['attachments'] ?? null), onlyPresent: true);

    $stored = $replaced = [];
    try {
        db_transaction(function () use ($r, $purpose, $checked, $accountId, &$stored, &$replaced) {
            $current = db_one('SELECT status FROM document_request WHERE request_id = ? FOR UPDATE', [$r['request_id']])['status'];
            if ($current !== STATUS_RETURNED) {
                fail(409, 'not_returned', 'This request was already sent again.');
            }
            save_attachments((int) $r['request_id'], $checked, $stored, $replaced);
            db_run('UPDATE document_request SET status = ?, purpose = ?, remarks = NULL WHERE request_id = ?',
                [STATUS_SUBMITTED, $purpose, $r['request_id']]);
            audit($accountId, 'RESUBMIT_REQUEST', 'document_request', (int) $r['request_id'],
                $checked ? 'Replaced: ' . implode(', ', array_keys($checked)) : null);
        });
    } catch (Throwable $e) {
        discard_files($stored);
        throw $e;
    }
    discard_files($replaced);
    return requests_show(['reference' => $r['reference_number']]);
}

/**
 * Moves a request to a new status inside a transaction, enforcing the workflow (Listing 2.5).
 * Shared with document generation and release (Increment 3).
 * 409 already_final · 422 status_not_allowed · 422 remarks_required
 */
function change_status(int $requestId, string $new, ?string $remarks, int $accountId, array $allowed = TRANSITIONS, ?string $details = null): void
{
    db_transaction(function () use ($requestId, $new, $remarks, $accountId, $allowed, $details) {
        $row = db_one('SELECT status FROM document_request WHERE request_id = ? FOR UPDATE', [$requestId]);
        if ($row === null) {
            fail(404, 'request_not_found', 'Request not found.');
        }
        $current = $row['status'];
        if (in_array($current, FINAL_STATUSES, true)) {
            fail(409, 'already_final', "This request is already $current and can no longer change.");
        }
        if (!in_array($new, $allowed[$current] ?? [], true)) {
            $next = $allowed[$current] ?? [];
            fail(422, 'status_not_allowed', "A request that is $current cannot be moved to $new"
                . ($next ? ' here. Next step: ' . implode(' or ', $next) . '.' : '.'));
        }
        if (in_array($new, [STATUS_RETURNED, STATUS_REJECTED], true) && trim((string) $remarks) === '') {
            fail(422, 'remarks_required', 'Write the reason so the resident knows what to do.', ['remarks' => 'Required when returning or rejecting.']);
        }
        db_run('UPDATE document_request SET status = ?, remarks = ?, processed_by = ?, date_processed = NOW() WHERE request_id = ?',
            [$new, $remarks === null || trim($remarks) === '' ? null : trim($remarks), $accountId, $requestId]);
        audit($accountId, 'STATUS_' . strtoupper(str_replace(' ', '_', $new)), 'document_request', $requestId,
            $details ?? ($remarks ? "Remarks: $remarks" : "$current -> $new"));
    });
}

/**
 * PATCH /api/requests/{id}/status  { status, remarks?, requirements_checked? }
 * Approving requires requirements_checked: true (FR-18) and a verified resident record.
 */
function requests_change_status(array $args): array
{
    $accountId = require_role([ROLE_PERSONNEL]);
    $r = load_request_for($args['id'], $accountId);
    $data = request_body();
    $v = new Validator($data);
    $new = $v->enum('status', ALL_STATUSES);
    $remarks = $v->string('remarks', 255, required: false);
    if ($new === STATUS_APPROVED && !$v->bool('requirements_checked')) {
        $v->error('requirements_checked', 'Confirm that you checked the identity and the attached requirements.');
    }
    $v->check();

    if ($new === STATUS_APPROVED && $r['verification_status'] !== 'Verified') {
        fail(422, 'resident_not_verified', 'Verify the resident record before approving this request.');
    }
    if ($new === STATUS_FOR_PRINTING) {
        fail(422, 'status_not_allowed', 'Generate the document to move the request to For Printing.');
    }
    if ($new === STATUS_RELEASED) {
        fail(422, 'status_not_allowed', 'Record the release of the document to mark it Released.');
    }
    change_status((int) $r['request_id'], $new, $remarks, $accountId, MANUAL_TRANSITIONS,
        $new === STATUS_APPROVED ? 'Identity and requirements checked' . ($remarks ? "; $remarks" : '') : null);
    return request_out(load_request_for((int) $r['request_id'], $accountId), true);
}

/** PATCH /api/requests/{id}/urgent  { is_urgent: true, urgency_reason } (FR-16) */
function requests_mark_urgent(array $args): array
{
    $accountId = require_role([ROLE_PERSONNEL]);
    $r = load_request_for($args['id'], $accountId);
    $data = request_body();
    $v = new Validator($data);
    $urgent = $v->bool('is_urgent');
    $reason = $urgent ? $v->string('urgency_reason', 255) : null;
    $v->check();
    if (in_array($r['status'], FINAL_STATUSES, true)) {
        fail(409, 'already_final', "This request is already {$r['status']}.");
    }
    db_transaction(function () use ($r, $urgent, $reason, $accountId) {
        db_run('UPDATE document_request SET is_urgent = ?, urgency_reason = ? WHERE request_id = ?', [(int) $urgent, $reason, $r['request_id']]);
        audit($accountId, $urgent ? 'MARK_URGENT' : 'UNMARK_URGENT', 'document_request', (int) $r['request_id'], $reason);
    });
    return request_out(load_request_for((int) $r['request_id'], $accountId), true);
}
