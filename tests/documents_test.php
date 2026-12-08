<?php
/**
 * Increment 3: document generation, preview, printing, and release.
 * Maps to planned test cases TC-11, TC-12, TC-13 and TC-16 (manuscript Table 2.12).
 */
declare(strict_types=1);

/** Maria submits a request for $docName (with every file it needs) and the secretary approves it. Returns the request id. */
function approved_request(string $docName = 'Barangay Clearance', string $purpose = 'Employment requirement'): int
{
    login_as('maria');
    $type = db_one('SELECT document_type_id, requirements FROM document_type WHERE document_name = ?', [$docName]);
    $files = [];
    foreach (json_decode($type['requirements'], true) as $req) {
        $files[$req['key']] = $req['key'] === 'photo' ? fake_upload(png_bytes(), 'me.png') : fake_upload(pdf_bytes(), 'doc.pdf');
    }
    $res = call('POST', '/api/requests', ['document_type_id' => $type['document_type_id'], 'purpose' => $purpose], attachment_files($files));
    assert_status(201, $res);
    $id = $res->body['request_id'];
    login_as('secretary');
    assert_status(200, call('PATCH', "/api/requests/$id/status", ['status' => 'Under Review']));
    assert_status(200, call('PATCH', "/api/requests/$id/status", ['status' => 'Approved', 'requirements_checked' => true]));
    return $id;
}

/** Runs a streamed response and returns what it printed. */
function stream_output(Response $res): string
{
    ob_start();
    @($res->body)();
    return (string) ob_get_clean();
}

return [

    'TC-11 generating from a verified record fills the template and assigns a control number' => function () {
        $id = approved_request();
        $res = call('POST', "/api/documents/$id/generate");
        assert_status(201, $res);
        assert_same(sprintf('BC-%s-%06d', date('Y'), $id), $res->body['control_number']);
        assert_same('For Printing', $res->body['status']);
        $html = $res->body['html'];
        foreach (['BARANGAY CLEARANCE', 'Maria Santos Dela Cruz', '142 Acacia St., Purok 3 - Mabuhay, Barangay Lumbo, Valencia City',
                  'single', 'Employment requirement', $res->body['reference_number'], $res->body['control_number'],
                  'May 14, 1996', 'Elena R. Bautista', 'PHP 50.00'] as $expected) {
            assert_true(str_contains($html, $expected), "document contains '$expected'");
        }
        assert_true(!str_contains($html, '{{'), 'no unfilled placeholders');
        assert_same(1, substr_count($html, 'This clearance is issued'), 'body appears exactly once');
        assert_same(1, substr_count($html, '<!DOCTYPE html>'), 'one complete page');
        $issuance = db_one('SELECT * FROM document_issuance WHERE request_id = ?', [$id]);
        assert_same($res->body['control_number'], $issuance['control_number']);
        assert_true($issuance['date_generated'] !== null);
    },

    'TC-12 a document cannot be generated from an unverified record, and nothing is saved' => function () {
        $id = approved_request();
        db_run("UPDATE resident SET verification_status = 'Unverified' WHERE first_name = 'Maria'");
        $res = call('POST', "/api/documents/$id/generate");
        assert_status(422, $res);
        assert_same('resident_not_verified', $res->body['error']);
        assert_same(null, db_one('SELECT 1 FROM document_issuance WHERE request_id = ?', [$id]));
        assert_same('Approved', db_one('SELECT status FROM document_request WHERE request_id = ?', [$id])['status']);
    },

    'only Approved requests generate, and only once' => function () {
        login_as('maria');
        $sub = submit_clearance()->body['request_id'];
        login_as('secretary');
        assert_same('not_approved', call('POST', "/api/documents/$sub/generate")->body['error']);
        db_run("DELETE FROM document_request WHERE request_id = ?", [$sub]);

        $id = approved_request();
        assert_status(201, call('POST', "/api/documents/$id/generate"));
        $again = call('POST', "/api/documents/$id/generate");
        assert_status(409, $again);
        assert_same('already_generated', $again->body['error']);
        assert_status(404, call('POST', '/api/documents/999999/generate'));
    },

    'FR-30 every document type renders, and the Barangay ID carries the photo' => function () {
        $expect = [
            'Barangay Clearance'       => 'BARANGAY CLEARANCE',
            'Certificate of Residency' => 'CERTIFICATE OF RESIDENCY',
            'Certificate of Indigency' => 'CERTIFICATE OF INDIGENCY',
            'Barangay ID'              => 'RESIDENT ID',
            'Business Certification'   => 'BUSINESS CERTIFICATION',
        ];
        foreach ($expect as $doc => $heading) {
            $id = approved_request($doc, "Purpose for $doc");
            $res = call('POST', "/api/documents/$id/generate");
            assert_status(201, $res, $doc);
            assert_true(str_contains($res->body['html'], $heading), "$doc heading");
            assert_true(!str_contains($res->body['html'], '{{'), "$doc fully filled");
        }
        $idHtml = call('GET', '/api/documents/' . db_one(
            "SELECT di.issuance_id FROM document_issuance di JOIN document_request dr ON dr.request_id = di.request_id
              JOIN document_type dt ON dt.document_type_id = dr.document_type_id WHERE dt.document_name = 'Barangay ID'")['issuance_id'])->body['html'];
        assert_true(str_contains($idHtml, 'src="data:image/png;base64,' . base64_encode(png_bytes()) . '"'), 'photo embedded');
        assert_true(str_contains(db_one("SELECT control_number FROM document_issuance ORDER BY issuance_id DESC LIMIT 1")['control_number'], 'BUS-'));
    },

    'values typed by residents are escaped and cannot inject markup or placeholders' => function () {
        $id = approved_request('Barangay Clearance', '<script>alert(1)</script> {{CONTROL_NO}}');
        $html = call('POST', "/api/documents/$id/generate")->body['html'];
        assert_true(!str_contains($html, '<script>'));
        assert_true(str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt; {{CONTROL_NO}}'), 'shown as text, not filled');
    },

    'FR-31 preview and print show the same control number every time (reprint)' => function () {
        $id = approved_request();
        $gen = call('POST', "/api/documents/$id/generate")->body;
        $show = call('GET', "/api/documents/{$gen['issuance_id']}");
        assert_status(200, $show);
        assert_same($gen['control_number'], $show->body['control_number']);

        $print = call('GET', $gen['print_url']);
        assert_status(200, $print);
        $page = stream_output($print);
        assert_true(str_starts_with(ltrim($page), '<!DOCTYPE html>'), 'a complete printable page');
        assert_true(str_contains($page, $gen['control_number']));
        stream_output(call('GET', $gen['print_url']));
        assert_same(2, (int) db_one("SELECT COUNT(*) AS n FROM audit_log WHERE action = 'PRINT_DOCUMENT' AND record_id = ?", [$id])['n'], 'each print audited');
    },

    'officials can view documents; residents and admins cannot; only personnel generate' => function () {
        $id = approved_request();
        $iss = call('POST', "/api/documents/$id/generate")->body['issuance_id'];
        login_as('captain');
        assert_status(200, call('GET', "/api/documents/$iss"));
        assert_status(403, call('POST', "/api/documents/$iss/release", ['received_by' => 'X']));
        login_as('admin');
        assert_status(403, call('GET', "/api/documents/$iss"));
        login_as('maria');
        assert_status(403, call('GET', "/api/documents/$iss"));
    },

    'TC-13 recording the release marks it Released with the receiver and the releasing personnel' => function () {
        $id = approved_request();
        $iss = call('POST', "/api/documents/$id/generate")->body['issuance_id'];
        $early = call('POST', "/api/documents/$iss/release", ['received_by' => 'Maria Dela Cruz']);
        assert_status(409, $early);
        assert_same('not_ready', $early->body['error']);

        assert_status(200, call('PATCH', "/api/requests/$id/status", ['status' => 'Ready for Pickup']));
        assert_status(422, call('POST', "/api/documents/$iss/release", ['received_by' => ' ']), 'receiver name required');
        $res = call('POST', "/api/documents/$iss/release", ['received_by' => 'Jose Dela Cruz (brother, with authorization letter)']);
        assert_status(200, $res);
        assert_same('Released', $res->body['status']);
        assert_same('Elena R. Bautista', $res->body['released_by_name']);
        assert_same('Jose Dela Cruz (brother, with authorization letter)', $res->body['received_by']);
        assert_true($res->body['date_released'] !== null);
        assert_same('already_released', call('POST', "/api/documents/$iss/release", ['received_by' => 'Again'])->body['error']);

        login_as('maria');
        $mine = call('GET', '/api/requests?status=Released')->body['items'][0];
        assert_same('Released', $mine['status']);
        assert_true($mine['date_released'] !== null);
    },

    'TC-16 the audit trail of a released document shows every step with user and time' => function () {
        $id = approved_request();
        $iss = call('POST', "/api/documents/$id/generate")->body['issuance_id'];
        call('PATCH', "/api/requests/$id/status", ['status' => 'Ready for Pickup']);
        call('POST', "/api/documents/$iss/release", ['received_by' => 'Maria Dela Cruz']);

        $ref = db_one('SELECT reference_number FROM document_request WHERE request_id = ?', [$id])['reference_number'];
        $history = call('GET', "/api/requests/$ref")->body['history'];
        assert_same(['Submitted', 'Under Review', 'Approved', 'For Printing', 'Ready for Pickup', 'Released'], array_column($history, 'status'));
        foreach ($history as $h) {
            assert_true($h['by'] !== null && $h['date_time'] !== null, "{$h['status']} has user and time");
        }
        assert_true(str_contains($history[3]['details'], 'control no.'), 'generation step names the control number');
    },

    'a missing template is reported clearly and nothing is saved' => function () {
        $id = approved_request();
        db_run("UPDATE document_type SET template_file = 'missing.html' WHERE document_name = 'Barangay Clearance'");
        $res = call('POST', "/api/documents/$id/generate");
        assert_status(422, $res);
        assert_same('template_missing', $res->body['error']);
        assert_same(null, db_one('SELECT 1 FROM document_issuance WHERE request_id = ?', [$id]));
    },

    'long dates use ordinals' => function () {
        assert_same('1st day of December, 2026', long_date(new DateTimeImmutable('2026-12-01')));
        assert_same('12th day of December, 2026', long_date(new DateTimeImmutable('2026-12-12')));
        assert_same('22nd day of December, 2026', long_date(new DateTimeImmutable('2026-12-22')));
        assert_same('23rd day of December, 2026', long_date(new DateTimeImmutable('2026-12-23')));
    },
];
