<?php
/**
 * Increment 4: reports (FR-34 to FR-39, TC-14), announcements (FR-46 to FR-48), audit viewer (FR-44, FR-50).
 */
declare(strict_types=1);

/** Takes a request all the way to Released. Returns the request id. */
function released_request(string $docName = 'Barangay Clearance'): int
{
    $id = approved_request($docName);
    $iss = call('POST', "/api/documents/$id/generate")->body['issuance_id'];
    call('PATCH', "/api/requests/$id/status", ['status' => 'Ready for Pickup']);
    assert_status(200, call('POST', "/api/documents/$iss/release", ['received_by' => 'Maria Dela Cruz']));
    return $id;
}

/** Reads a CSV response into rows (without the byte-order mark). */
function csv_rows(Response $res): array
{
    ob_start();
    @($res->body)();
    $text = ob_get_clean();
    assert_true(str_starts_with($text, "\xEF\xBB\xBF"), 'CSV starts with a UTF-8 BOM for Excel');
    $lines = preg_split('/\R/', trim(substr($text, 3)));
    return array_map('str_getcsv', $lines);
}

return [

    // --- Reports ---------------------------------------------------------------------

    'FR-35/37 the summary counts received and released per document and the average processing time' => function () {
        $id = released_request();
        db_run("UPDATE document_request SET date_submitted = DATE_SUB(NOW(), INTERVAL 2 DAY) WHERE request_id = ?", [$id]);
        $returned = request_at('Returned');
        db_run("UPDATE document_type SET document_name = 'Certificate of Residency X' WHERE document_name = 'Certificate of Residency'");

        login_as('captain');
        $today = date('Y-m-d');
        $from = date('Y-m-d', strtotime('-7 days'));
        $res = call('GET', "/api/reports/summary?date_from=$from&date_to=$today");
        assert_status(200, $res);
        $bc = array_values(array_filter($res->body['items'], fn($i) => $i['document_name'] === 'Barangay Clearance'))[0];
        assert_same(1, $bc['released']);
        assert_same(1, $bc['returned']);
        assert_same(2, $bc['received']);
        assert_true($bc['avg_processing_days'] >= 1.9 && $bc['avg_processing_days'] <= 2.1, 'about 2 days: ' . $bc['avg_processing_days']);
        assert_same(2, $res->body['totals']['received']);
    },

    'TC-14 a period without transactions shows zeros, not an error' => function () {
        login_as('secretary');
        $res = call('GET', '/api/reports/summary?date_from=2020-01-01&date_to=2020-01-31');
        assert_status(200, $res);
        assert_same(5, count($res->body['items']));
        assert_same(['received' => 0, 'released' => 0, 'returned' => 0, 'rejected' => 0, 'avg_processing_days' => null], $res->body['totals']);
        assert_same(0, call('GET', '/api/reports/transactions?date_from=2020-01-01&date_to=2020-01-31')->body['total']);
    },

    'reports reject an end date before the start date, and residents cannot open them' => function () {
        login_as('secretary');
        assert_status(422, call('GET', '/api/reports/summary?date_from=2026-12-31&date_to=2026-12-01'));
        login_as('maria');
        assert_status(403, call('GET', '/api/reports/summary'));
    },

    'FR-34 the transaction log lists each request with who processed, generated, and released it' => function () {
        released_request();
        login_as('admin');
        $res = call('GET', '/api/reports/transactions');
        assert_same(1, $res->body['total']);
        $t = $res->body['items'][0];
        assert_same('Released', $t['status']);
        assert_same('Elena R. Bautista', $t['released_by_name']);
        assert_same('Maria Dela Cruz', $t['received_by']);
        assert_true(str_starts_with($t['control_number'], 'BC-'));
    },

    'FR-36 residents and households per purok' => function () {
        login_as('captain');
        $res = call('GET', '/api/reports/purok');
        assert_status(200, $res);
        $byPurok = array_column($res->body['items'], null, 'purok');
        assert_same(1, $byPurok['Purok 3 - Mabuhay']['residents']);
        assert_same(1, $byPurok['Purok 3 - Mabuhay']['households']);
        assert_same(0, $byPurok['Purok 1 - Maligaya']['verified_residents']);
        assert_same(2, $res->body['totals']['residents']);
        assert_true(!str_contains(json_encode($res->body), 'Maria'), 'officials see totals only, no names');
    },

    'FR-38 documents awaiting signature and the releases with who released them' => function () {
        $waiting = approved_request('Certificate of Indigency');
        call('POST', "/api/documents/$waiting/generate");
        released_request();
        login_as('captain');
        $res = call('GET', '/api/reports/awaiting-signature');
        assert_same(['Certificate of Indigency'], array_column($res->body['awaiting_signature'], 'document_name'));
        assert_same(['Elena R. Bautista'], array_column($res->body['released'], 'released_by_name'));
    },

    'FR-39 reports export to CSV for higher LGUs, with formula injection neutralized' => function () {
        approved_request('Barangay Clearance', '=HYPERLINK("http://evil")');
        login_as('secretary');
        $rows = csv_rows(call('GET', '/api/reports/transactions?format=csv'));
        assert_same('Reference No.', $rows[0][0]);
        assert_same("'=HYPERLINK(\"http://evil\")", $rows[1][4], 'a leading = is escaped');

        $summary = csv_rows(call('GET', '/api/reports/summary?format=csv'));
        assert_same('TOTAL', end($summary)[0]);
        $purok = csv_rows(call('GET', '/api/reports/purok?format=csv'));
        assert_same(['Purok', 'Residents', 'Verified residents', 'Households'], $purok[0]);
    },

    // --- Announcements ----------------------------------------------------------------

    'FR-48 residents and visitors see only published announcements, pinned first' => function () {
        $res = call('GET', '/api/announcements');
        assert_status(200, $res);
        assert_same(2, $res->body['total']);
        assert_same(true, $res->body['items'][0]['is_pinned']);
        assert_same('Elena R. Bautista', $res->body['items'][0]['posted_by_name']);
        assert_status(401, call('GET', '/api/announcements?include_unpublished=1'), 'unpublished list needs a staff log-in');
    },

    'FR-46/47 personnel post and withdraw announcements; the record is kept' => function () {
        login_as('secretary');
        $new = call('POST', '/api/announcements', ['title' => 'Water interruption', 'content' => 'No water on Purok 2 from 1 PM to 5 PM.', 'category' => 'Advisory']);
        assert_status(201, $new);
        $id = $new->body['announcement_id'];
        assert_same(true, $new->body['is_published']);
        assert_same(3, call('GET', '/api/announcements')->body['total']);

        $w = call('PATCH', "/api/announcements/$id", ['is_published' => false]);
        assert_same(false, $w->body['is_published']);
        assert_true(last_audit('WITHDRAW_ANNOUNCEMENT') !== null);
        assert_same(2, call('GET', '/api/announcements')->body['total'], 'hidden from residents');
        assert_same(3, call('GET', '/api/announcements?include_unpublished=1')->body['total'], 'still on record');

        assert_status(422, call('POST', '/api/announcements', ['title' => '', 'content' => '']));
        login_as('maria');
        assert_status(403, call('POST', '/api/announcements', ['title' => 'x', 'content' => 'y']));
    },

    // --- Audit trail ------------------------------------------------------------------

    'FR-50 only the administrator can view the audit trail' => function () {
        login_as('secretary');
        assert_status(403, call('GET', '/api/audit'));
        login_as('captain');
        assert_status(403, call('GET', '/api/audit'));
    },

    'TC-16 filter the audit trail by reference number shows every action on that request' => function () {
        $id = released_request();
        $ref = db_one('SELECT reference_number FROM document_request WHERE request_id = ?', [$id])['reference_number'];
        login_as('admin');
        $res = call('GET', "/api/audit?reference=$ref&per_page=100");
        $actions = array_reverse(array_column($res->body['items'], 'action'));
        assert_same(['SUBMIT_REQUEST', 'STATUS_UNDER_REVIEW', 'STATUS_APPROVED', 'STATUS_FOR_PRINTING', 'STATUS_READY_FOR_PICKUP', 'STATUS_RELEASED'], $actions);
        foreach ($res->body['items'] as $e) {
            assert_same($ref, $e['reference_number']);
            assert_true($e['actor'] !== null && $e['date_time'] !== null && $e['ip_address'] !== null);
        }
    },

    'FR-44 filter the audit trail by user, action, and date' => function () {
        call('POST', '/api/login', ['username' => 'nobody', 'password' => 'x']);
        $secretary = login_as('secretary');
        call('PATCH', '/api/me/password', []);
        call('GET', '/api/users');    // denied: writes ACCESS_DENIED for the secretary
        login_as('admin');
        assert_same(1, call('GET', '/api/audit?action=failed_login')->body['total']);
        assert_same('Anonymous', call('GET', '/api/audit?action=FAILED_LOGIN')->body['items'][0]['actor']);
        assert_same(['ACCESS_DENIED'], array_column(call('GET', "/api/audit?account_id=$secretary")->body['items'], 'action'));
        assert_same(0, call('GET', '/api/audit?date_from=2020-01-01&date_to=2020-01-02')->body['total']);
        assert_true(in_array('ACCESS_DENIED', call('GET', '/api/audit/actions')->body['items'], true));
        $csv = csv_rows(call('GET', '/api/audit?format=csv'));
        assert_same('Log ID', $csv[0][0]);
    },
];
