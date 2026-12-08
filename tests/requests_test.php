<?php
/**
 * Increment 2: document types and the request workflow.
 * Maps to planned test cases TC-05 to TC-10 (manuscript Table 2.12).
 */
declare(strict_types=1);

function type_id(string $name): int
{
    return (int) db_one('SELECT document_type_id FROM document_type WHERE document_name = ?', [$name])['document_type_id'];
}

/** Builds $_FILES['attachments'] the way PHP does for inputs named attachments[key]. */
function attachment_files(array $byKey): array
{
    $out = ['name' => [], 'type' => [], 'tmp_name' => [], 'error' => [], 'size' => []];
    foreach ($byKey as $key => $f) {
        foreach ($out as $field => $_) {
            $out[$field][$key] = $f[$field];
        }
    }
    return ['attachments' => $out];
}

function pdf_bytes(): string
{
    return "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
}

/** Maria (verified) submits a Barangay Clearance with a valid ID. Returns the response. */
function submit_clearance(string $purpose = 'Employment requirement'): Response
{
    login_as('maria');
    return call('POST', '/api/requests', ['document_type_id' => type_id('Barangay Clearance'), 'purpose' => $purpose],
        attachment_files(['valid_id' => fake_upload(pdf_bytes(), 'philid.pdf')]));
}

/** Submits as Maria, then walks the request to $status as the secretary. Returns the request id. */
function request_at(string $status): int
{
    $id = submit_clearance()->body['request_id'];
    login_as('secretary');
    $path = [
        'Under Review' => [['status' => 'Under Review']],
        'Approved'     => [['status' => 'Under Review'], ['status' => 'Approved', 'requirements_checked' => true]],
        'Returned'     => [['status' => 'Under Review'], ['status' => 'Returned', 'remarks' => 'ID photo is blurry.']],
        'Rejected'     => [['status' => 'Under Review'], ['status' => 'Rejected', 'remarks' => 'Not a resident.']],
    ][$status] ?? [];
    foreach ($path as $step) {
        assert_status(200, call('PATCH', "/api/requests/$id/status", $step));
    }
    return $id;
}

return [

    // --- Document types ------------------------------------------------------------

    'FR-04 anyone can list the offered document types with fee and processing days' => function () {
        $res = call('GET', '/api/document-types');
        assert_status(200, $res);
        assert_same(5, count($res->body['items']));
        $id = array_values(array_filter($res->body['items'], fn($t) => $t['document_name'] === 'Barangay ID'))[0];
        assert_same(100.0, $id['fee']);
        assert_same(3, $id['processing_days']);
        assert_same(['valid_id', 'photo'], array_column($id['requirements'], 'key'));
        assert_true(!array_key_exists('template_file', $id), 'template hidden from the public');
    },

    'FR-43 the administrator adds a document type and retires another' => function () {
        login_as('admin');
        $new = call('POST', '/api/document-types', [
            'document_name' => 'Certificate of Good Moral', 'description' => 'For school and work.', 'fee' => '30',
            'processing_days' => 2, 'template_file' => 'good_moral.html', 'control_prefix' => 'GM',
            'requirements' => [['key' => 'valid_id', 'label' => 'Valid ID']],
        ]);
        assert_status(201, $new);
        assert_same(['image/jpeg', 'image/png', 'application/pdf'], $new->body['requirements'][0]['mimes'], 'default file types');

        $retire = call('PATCH', '/api/document-types/' . type_id('Business Certification'), ['is_offered' => false]);
        assert_same(false, $retire->body['is_offered']);
        assert_true(last_audit('UPDATE_DOCUMENT_TYPE') !== null);

        $_SESSION = [];
        $names = array_column(call('GET', '/api/document-types')->body['items'], 'document_name');
        assert_true(in_array('Certificate of Good Moral', $names, true));
        assert_true(!in_array('Business Certification', $names, true), 'retired type hidden');
    },

    'document type rules: unique name and prefix, valid requirements, admin only' => function () {
        login_as('admin');
        $dupe = call('POST', '/api/document-types', [
            'document_name' => 'Barangay ID', 'description' => 'x', 'fee' => '1', 'processing_days' => 1,
            'template_file' => 'x.html', 'control_prefix' => 'ZZ', 'requirements' => [['key' => 'valid_id', 'label' => 'ID']],
        ]);
        assert_status(409, $dupe);
        $bad = call('PATCH', '/api/document-types/1', ['fee' => '-5', 'requirements' => [['key' => 'photo', 'label' => 'Photo', 'mimes' => ['application/pdf']]]]);
        assert_status(422, $bad);
        assert_same(['fee', 'requirements'], array_keys($bad->body['fields']));
        login_as('secretary');
        assert_status(403, call('PATCH', '/api/document-types/1', ['fee' => '10']));
    },

    // --- Submission ---------------------------------------------------------------

    'TC-05 submitting with complete requirements issues a BL reference number' => function () {
        $res = submit_clearance();
        assert_status(201, $res);
        assert_true((bool) preg_match('/^BL-\d{4}-\d{6}$/', $res->body['reference_number']), $res->body['reference_number']);
        assert_same(sprintf('BL-%s-%06d', date('Y'), $res->body['request_id']), $res->body['reference_number']);
        assert_same('Submitted', $res->body['status']);
        assert_true(str_contains($res->body['status_description'], 'received'), 'status explained in words');
        assert_same(1, (int) db_one('SELECT COUNT(*) AS n FROM request_attachment WHERE request_id = ?', [$res->body['request_id']])['n']);
        assert_true(last_audit('SUBMIT_REQUEST') !== null);
    },

    'TC-06 a missing requirement is named and no request is created' => function () {
        login_as('maria');
        $res = call('POST', '/api/requests', ['document_type_id' => type_id('Barangay ID'), 'purpose' => 'First ID'],
            attachment_files(['valid_id' => fake_upload(pdf_bytes(), 'id.pdf')]));
        assert_status(422, $res);
        assert_same('missing_requirement', $res->body['error']);
        assert_same(['attachments[photo]'], array_keys($res->body['fields']));
        assert_same(0, (int) db_one('SELECT COUNT(*) AS n FROM document_request')['n']);
    },

    'FR-07 the Barangay ID photo must be JPG or PNG' => function () {
        login_as('maria');
        $res = call('POST', '/api/requests', ['document_type_id' => type_id('Barangay ID'), 'purpose' => 'First ID'],
            attachment_files(['valid_id' => fake_upload(pdf_bytes(), 'id.pdf'), 'photo' => fake_upload(pdf_bytes(), 'photo.pdf')]));
        assert_status(415, $res);
        $ok = call('POST', '/api/requests', ['document_type_id' => type_id('Barangay ID'), 'purpose' => 'First ID'],
            attachment_files(['valid_id' => fake_upload(pdf_bytes(), 'id.pdf'), 'photo' => fake_upload(png_bytes(), 'me.png')]));
        assert_status(201, $ok);
    },

    'TC-07 a document type no longer offered cannot be requested (410)' => function () {
        db_run('UPDATE document_type SET is_offered = 0 WHERE document_name = ?', ['Barangay Clearance']);
        $res = submit_clearance();
        assert_status(410, $res);
        assert_same('document_type_not_offered', $res->body['error']);
    },

    'FR-08 a second pending request for the same document is refused with the existing reference' => function () {
        $first = submit_clearance()->body['reference_number'];
        $second = submit_clearance('Another purpose');
        assert_status(409, $second);
        assert_same('pending_duplicate', $second->body['error']);
        assert_same($first, $second->body['existing_reference_number']);
    },

    'a rejected request does not block a new one' => function () {
        request_at('Rejected');
        assert_status(201, submit_clearance('Second try'));
    },

    'unverified residents and staff cannot submit' => function () {
        login_as('juan');
        $res = call('POST', '/api/requests', ['document_type_id' => 1, 'purpose' => 'x'], attachment_files(['valid_id' => fake_upload(pdf_bytes(), 'a.pdf')]));
        assert_status(403, $res);
        assert_same('account_not_eligible', $res->body['error']);
        login_as('secretary');
        assert_status(403, call('POST', '/api/requests', ['document_type_id' => 1, 'purpose' => 'x']));
    },

    'a purpose is required' => function () {
        login_as('maria');
        $res = call('POST', '/api/requests', ['document_type_id' => type_id('Barangay Clearance'), 'purpose' => '  '],
            attachment_files(['valid_id' => fake_upload(pdf_bytes(), 'a.pdf')]));
        assert_status(422, $res);
        assert_true(isset($res->body['fields']['purpose']));
    },

    // --- Viewing ------------------------------------------------------------------

    'FR-11/12 residents see only their own requests, with status in words' => function () {
        $ref = submit_clearance()->body['reference_number'];
        login_as('maria');
        $list = call('GET', '/api/requests');
        assert_same(1, $list->body['total']);
        assert_true(!array_key_exists('resident_name', $list->body['items'][0]), 'no staff fields for residents');

        // Another resident cannot open it: 404, so it does not even reveal that it exists.
        db_run("UPDATE resident SET verification_status = 'Verified' WHERE first_name = 'Juan'");
        login_as('juan');
        assert_same(0, call('GET', '/api/requests')->body['total']);
        assert_status(404, call('GET', "/api/requests/$ref"));
    },

    'request details include requirements, attachments for the owner, and status history' => function () {
        $id = request_at('Returned');
        $ref = db_one('SELECT reference_number FROM document_request WHERE request_id = ?', [$id])['reference_number'];
        login_as('maria');
        $d = call('GET', '/api/requests/' . strtolower($ref))->body;
        assert_same('ID photo is blurry.', $d['remarks']);
        assert_same(['Submitted', 'Under Review', 'Returned'], array_column($d['history'], 'status'));
        assert_true(!array_key_exists('by', $d['history'][1]), 'residents do not see staff names');
        assert_same('valid_id', $d['attachments'][0]['requirement']);
    },

    'officials can view requests but not attachments or changes' => function () {
        $id = request_at('Under Review');
        login_as('captain');
        $list = call('GET', '/api/requests');
        assert_same(1, $list->body['total']);
        $ref = $list->body['items'][0]['reference_number'];
        assert_true(!array_key_exists('attachments', call('GET', "/api/requests/$ref")->body));
        assert_status(403, call('PATCH', "/api/requests/$id/status", ['status' => 'Approved']));
    },

    'attachments open for the owner and personnel only' => function () {
        submit_clearance();
        $att = (int) db_one('SELECT attachment_id FROM request_attachment ORDER BY attachment_id DESC LIMIT 1')['attachment_id'];
        login_as('maria');
        $res = call('GET', "/api/attachments/$att");
        assert_status(200, $res);
        ob_start();
        @($res->body)();
        assert_same(pdf_bytes(), ob_get_clean());
        login_as('secretary');
        assert_status(200, call('GET', "/api/attachments/$att"));
        assert_true(last_audit('VIEW_ATTACHMENT') !== null);
        login_as('admin');
        assert_status(403, call('GET', "/api/attachments/$att"));
    },

    // --- Queue ----------------------------------------------------------------------

    'FR-14/15 the queue puts urgent first, then oldest first, and filters' => function () {
        $a = submit_clearance()->body['request_id'];
        login_as('maria');
        $b = call('POST', '/api/requests', ['document_type_id' => type_id('Certificate of Residency'), 'purpose' => 'Bank'],
            attachment_files(['valid_id' => fake_upload(pdf_bytes(), 'a.pdf')]))->body['request_id'];
        db_run("UPDATE document_request SET date_submitted = '2026-01-05 09:00:00' WHERE request_id = ?", [$a]);
        db_run("UPDATE document_request SET date_submitted = '2026-01-06 09:00:00' WHERE request_id = ?", [$b]);

        login_as('secretary');
        assert_same([$a, $b], array_column(call('GET', '/api/requests')->body['items'], 'request_id'), 'oldest first');
        assert_status(200, call('PATCH', "/api/requests/$b/urgent", ['is_urgent' => true, 'urgency_reason' => 'Hospital bill due today']));
        $queue = call('GET', '/api/requests')->body['items'];
        assert_same([$b, $a], array_column($queue, 'request_id'), 'urgent first');
        assert_same('Maria S. Dela Cruz', $queue[0]['resident_name']);
        assert_same(true, $queue[1]['is_overdue'], 'January request is overdue');

        assert_same(1, call('GET', '/api/requests?document_type_id=' . type_id('Certificate of Residency'))->body['total']);
        assert_same(1, call('GET', '/api/requests?date_from=2026-01-06&date_to=2026-01-06')->body['total']);
        assert_same(2, call('GET', '/api/requests?q=dela%20cruz')->body['total']);
        assert_same(0, call('GET', '/api/requests?status=Released')->body['total']);
        assert_status(422, call('GET', '/api/requests?date_from=2026-02-01&date_to=2026-01-01'));
    },

    'released and rejected requests leave the default queue' => function () {
        request_at('Rejected');
        login_as('secretary');
        assert_same(0, call('GET', '/api/requests')->body['total']);
        assert_same(1, call('GET', '/api/requests?status=all')->body['total']);
    },

    'due dates count working days only' => function () {
        // Submitted Friday 2026-12-04 with 1 processing day: due Monday 2026-12-07.
        $r = ['date_submitted' => '2026-12-04 16:00:00', 'processing_days' => 1, 'status' => 'Submitted'];
        assert_same('2026-12-07', request_due($r, new DateTimeImmutable('2026-12-04'))['due_date']);
        assert_same(true, request_due($r, new DateTimeImmutable('2026-12-04'))['is_near_due'], 'due next working day');
        assert_same(false, request_due($r, new DateTimeImmutable('2026-12-07'))['is_overdue']);
        assert_same(true, request_due($r, new DateTimeImmutable('2026-12-08'))['is_overdue']);
        $r['status'] = 'Released';
        assert_same(false, request_due($r, new DateTimeImmutable('2026-12-30'))['is_overdue'], 'finished requests are never overdue');
    },

    'FR-16 marking urgent needs a reason and is audited' => function () {
        $id = submit_clearance()->body['request_id'];
        login_as('secretary');
        assert_status(422, call('PATCH', "/api/requests/$id/urgent", ['is_urgent' => true]));
        assert_status(200, call('PATCH', "/api/requests/$id/urgent", ['is_urgent' => true, 'urgency_reason' => 'Burial assistance']));
        assert_same('Burial assistance', last_audit('MARK_URGENT')['details']);
        $off = call('PATCH', "/api/requests/$id/urgent", ['is_urgent' => false]);
        assert_same(false, $off->body['is_urgent']);
    },

    // --- Workflow ---------------------------------------------------------------------

    'TC-08 approving records the processing user and date' => function () {
        $id = request_at('Approved');
        $r = db_one('SELECT status, processed_by, date_processed FROM document_request WHERE request_id = ?', [$id]);
        assert_same('Approved', $r['status']);
        assert_same((int) db_one("SELECT account_id FROM user_account WHERE username = 'secretary'")['account_id'], (int) $r['processed_by']);
        assert_true($r['date_processed'] !== null);
        assert_true(str_contains(last_audit('STATUS_APPROVED')['details'], 'requirements checked'));
    },

    'approval needs the requirements check and a verified resident' => function () {
        $id = request_at('Under Review');
        $res = call('PATCH', "/api/requests/$id/status", ['status' => 'Approved']);
        assert_status(422, $res);
        assert_true(isset($res->body['fields']['requirements_checked']));
        db_run("UPDATE resident SET verification_status = 'Unverified' WHERE first_name = 'Maria'");
        $res = call('PATCH', "/api/requests/$id/status", ['status' => 'Approved', 'requirements_checked' => true]);
        assert_same('resident_not_verified', $res->body['error']);
    },

    'status changes follow the workflow (Listing 2.5)' => function () {
        $id = submit_clearance()->body['request_id'];
        login_as('secretary');
        $skip = call('PATCH', "/api/requests/$id/status", ['status' => 'Approved', 'requirements_checked' => true]);
        assert_status(422, $skip);
        assert_same('status_not_allowed', $skip->body['error']);
        assert_true(str_contains($skip->body['message'], 'Under Review'), 'message names the next step');
        call('PATCH', "/api/requests/$id/status", ['status' => 'Under Review']);
        call('PATCH', "/api/requests/$id/status", ['status' => 'Approved', 'requirements_checked' => true]);
        $print = call('PATCH', "/api/requests/$id/status", ['status' => 'For Printing']);
        assert_status(422, $print);
        assert_true(str_contains($print->body['message'], 'Generate'), 'For Printing only through document generation');
    },

    'TC-09 returning needs a remark, which the resident sees' => function () {
        $id = request_at('Under Review');
        $res = call('PATCH', "/api/requests/$id/status", ['status' => 'Returned']);
        assert_same('remarks_required', $res->body['error']);
        call('PATCH', "/api/requests/$id/status", ['status' => 'Returned', 'remarks' => 'Upload a clearer ID.']);
        login_as('maria');
        $mine = call('GET', '/api/requests')->body['items'][0];
        assert_same('Returned', $mine['status']);
        assert_same('Upload a clearer ID.', $mine['remarks']);
    },

    'FR-10 a returned request is fixed and resubmitted with a new file' => function () {
        $id = request_at('Returned');
        $oldPath = db_one('SELECT stored_path FROM request_attachment WHERE request_id = ?', [$id])['stored_path'];
        login_as('maria');
        $res = call('POST', "/api/requests/$id/resubmit", ['purpose' => 'Employment, with clearer ID'],
            attachment_files(['valid_id' => fake_upload(png_bytes(), 'clear-id.png')]));
        assert_status(200, $res);
        assert_same('Submitted', $res->body['status']);
        assert_same(null, $res->body['remarks']);
        assert_same(1, count($res->body['attachments']), 'old file replaced, not added');
        assert_same('clear-id.png', $res->body['attachments'][0]['original_filename']);
        assert_true(!is_file(upload_path($oldPath)), 'replaced file deleted from storage');
        assert_status(409, call('POST', "/api/requests/$id/resubmit", []), 'cannot resubmit twice');
    },

    'rejected requests are final' => function () {
        $id = request_at('Rejected');
        assert_same('already_final', call('PATCH', "/api/requests/$id/status", ['status' => 'Under Review'])->body['error']);
        login_as('maria');
        $res = call('POST', "/api/requests/$id/resubmit", []);
        assert_status(409, $res);
        assert_true(str_contains($res->body['message'], 'new request'));
    },

    'files can be replaced only while Returned' => function () {
        $id = submit_clearance()->body['request_id'];
        $res = call('POST', "/api/requests/$id/attachments", [], attachment_files(['valid_id' => fake_upload(png_bytes(), 'x.png')]));
        assert_status(409, $res);
    },
];
