<?php
/**
 * Automated Document Generation and release (FR-28 to FR-33, FR-21, Listing 2.6).
 *
 *   POST /api/documents/{request_id}/generate     Personnel: Approved -> For Printing, assigns the control number
 *   GET  /api/documents/{issuance_id}             Personnel, Official: issuance details + the document HTML
 *   GET  /api/documents/{issuance_id}/print       Personnel, Official: the document as a printable page
 *   POST /api/documents/{issuance_id}/release     Personnel: Ready for Pickup -> Released, records who received it
 *
 * Templates live in templates/ (outside the web root). A template is HTML with {{PLACEHOLDERS}}. A template
 * that starts with <!DOCTYPE is a complete page (the Barangay ID card); any other template is a body that is
 * placed inside templates/_certificate_layout.html. Every value is HTML-escaped before it is inserted.
 *
 * The document is rendered from the current verified record each time it is viewed, with the control number
 * and issue date fixed at generation. A reprint (Table 2.8, printer unavailable) keeps the same control number.
 */
declare(strict_types=1);

const DOCUMENT_VIEWERS = [ROLE_PERSONNEL, ROLE_OFFICIAL];

const ISSUANCE_SELECT = "
    SELECT di.*, dr.reference_number, dr.purpose, dr.status, dr.resident_id, dr.document_type_id,
           dt.document_name, dt.template_file, dt.fee, dt.requires_photo,
           g.display_name AS generated_by_name, rl.display_name AS released_by_name
      FROM document_issuance di
      JOIN document_request dr ON dr.request_id = di.request_id
      JOIN document_type dt    ON dt.document_type_id = dr.document_type_id
      JOIN user_account g      ON g.account_id = di.generated_by
      LEFT JOIN user_account rl ON rl.account_id = di.released_by";

function find_issuance(int $id): array
{
    $i = db_one(ISSUANCE_SELECT . ' WHERE di.issuance_id = ?', [$id]);
    if ($i === null) {
        fail(404, 'issuance_not_found', 'Document not found.');
    }
    return $i;
}

function issuance_out(array $i): array
{
    return [
        'issuance_id'       => (int) $i['issuance_id'],
        'request_id'        => (int) $i['request_id'],
        'reference_number'  => $i['reference_number'],
        'control_number'    => $i['control_number'],
        'document_name'     => $i['document_name'],
        'status'            => $i['status'],
        'generated_by_name' => $i['generated_by_name'],
        'date_generated'    => iso_dt($i['date_generated']),
        'released_by_name'  => $i['released_by_name'],
        'date_released'     => iso_dt($i['date_released']),
        'received_by'       => $i['received_by'],
        'print_url'         => '/api/documents/' . $i['issuance_id'] . '/print',
    ];
}

/** "8th day of December, 2026" */
function long_date(DateTimeImmutable $d): string
{
    $day = (int) $d->format('j');
    $suffix = ($day % 100 >= 11 && $day % 100 <= 13) ? 'th' : (['th', 'st', 'nd', 'rd'][$day % 10] ?? 'th');
    return "{$day}{$suffix} day of " . $d->format('F, Y');
}

/** Full years between two dates. */
function age_on(string $birthDate, DateTimeImmutable $on): int
{
    return (new DateTimeImmutable($birthDate))->diff($on)->y;
}

/** The ID photo attached to the request, as a data: URI (so the print page needs no second request). */
function photo_data_uri(int $requestId): string
{
    $p = db_one("SELECT stored_path, file_type FROM request_attachment WHERE request_id = ? AND requirement = 'photo'
                  ORDER BY attachment_id DESC LIMIT 1", [$requestId]);
    if ($p === null || !is_file(upload_path($p['stored_path']))) {
        fail(422, 'photo_missing', 'The ID photo of this request is missing. Return the request so the resident can upload it again.');
    }
    return 'data:' . $p['file_type'] . ';base64,' . base64_encode((string) file_get_contents(upload_path($p['stored_path'])));
}

/**
 * Fills the template of a request's document type (FR-28 to FR-30).
 * @param array $d request + resident + type columns
 */
function render_document(array $d, string $controlNumber, DateTimeImmutable $issued, string $preparedBy): string
{
    $dir = rtrim((string) config('paths.templates', APP_ROOT . '/templates'), '/\\');
    $file = basename((string) $d['template_file']);
    if (!preg_match('/^[a-z0-9_]+\.html$/', $file) || !is_file("$dir/$file")) {
        fail(422, 'template_missing', "The template file '{$d['template_file']}' for {$d['document_name']} was not found. Ask the System Administrator to fix the document type.");
    }
    $template = (string) file_get_contents("$dir/$file");
    if (!str_starts_with(ltrim(preg_replace('/^\s*<!--.*?-->/s', '', $template)), '<!DOCTYPE')) {
        $layout = (string) file_get_contents("$dir/_certificate_layout.html");
        if (substr_count($layout, '{{BODY}}') !== 1) {
            fail(422, 'template_invalid', 'The certificate layout must contain the BODY placeholder exactly once.');
        }
        $template = str_replace('{{BODY}}', $template, $layout);
    }

    $barangay = (string) config('barangay.name', 'Lumbo');
    $city = (string) config('barangay.city', 'Valencia City');
    $purok = (string) $d['purok'];
    $values = [
        'FULL_NAME'          => resident_full_name($d),
        'AGE'                => (string) age_on($d['birth_date'], $issued),
        'SEX'                => $d['sex'],
        'SEX_LOWER'          => strtolower($d['sex']),
        'CIVIL_STATUS'       => $d['civil_status'],
        'CIVIL_STATUS_LOWER' => strtolower($d['civil_status']),
        'BIRTH_DATE'         => (new DateTimeImmutable($d['birth_date']))->format('F j, Y'),
        'CONTACT_NUMBER'     => $d['contact_number'],
        'PUROK'              => $purok,
        'ADDRESS'            => "{$d['street_address']}, $purok, Barangay $barangay, $city",
        'ADDRESS_SHORT'      => "{$d['street_address']}, $purok",
        'PURPOSE'            => $d['purpose'],
        'REFERENCE_NO'       => $d['reference_number'],
        'CONTROL_NO'         => $controlNumber,
        'DOCUMENT_NAME'      => $d['document_name'],
        'FEE'                => (float) $d['fee'] == 0.0 ? 'Free' : 'PHP ' . number_format((float) $d['fee'], 2),
        'DATE_ISSUED'        => $issued->format('F j, Y'),
        'DATE_ISSUED_LONG'   => long_date($issued),
        'BARANGAY'           => $barangay,
        'BARANGAY_UPPER'     => strtoupper($barangay),
        'CITY'               => $city,
        'PROVINCE'           => (string) config('barangay.province', 'Bukidnon'),
        'PUNONG_BARANGAY'    => (string) config('barangay.punong_barangay', ''),
        'PREPARED_BY'        => $preparedBy,
    ];
    if (str_contains($template, '{{PHOTO_SRC}}')) {
        $values['PHOTO_SRC'] = photo_data_uri((int) $d['request_id']);   // FR-30: photograph on the Barangay ID
    }

    // Check the template's own placeholders before filling, so text typed by a resident can never trip this.
    preg_match_all('/\{\{([A-Z_]+)\}\}/', $template, $m);
    $unknown = array_diff(array_unique($m[1]), array_keys($values));
    if ($unknown) {
        fail(422, 'template_invalid', "The template for {$d['document_name']} uses an unknown placeholder: " . implode(', ', $unknown) . '.');
    }

    $pairs = [];
    foreach ($values as $key => $value) {
        $pairs['{{' . $key . '}}'] = htmlspecialchars((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    return strtr($template, $pairs);   // one pass: inserted values are never scanned again
}

/** Request, resident and document type columns needed to render a document. */
function document_data(int $requestId): ?array
{
    return db_one(
        'SELECT r.*, dr.request_id, dr.reference_number, dr.purpose, dr.status,
                dt.document_name, dt.template_file, dt.control_prefix, dt.fee
           FROM document_request dr
           JOIN resident r       ON r.resident_id = dr.resident_id
           JOIN document_type dt ON dt.document_type_id = dr.document_type_id
          WHERE dr.request_id = ?',
        [$requestId]
    );
}

/** Renders an existing issuance with its fixed control number and date. */
function render_issuance(array $i): string
{
    $d = document_data((int) $i['request_id']);
    return render_document($d, $i['control_number'], new DateTimeImmutable($i['date_generated']), $i['generated_by_name']);
}

// --- Handlers ---------------------------------------------------------------------------

/**
 * POST /api/documents/{request_id}/generate
 * 409 not_approved / already_generated · 422 resident_not_verified / template_missing / photo_missing
 * 201 → issuance + html + print_url, request status For Printing.
 */
function documents_generate(array $args): Response
{
    $accountId = require_role([ROLE_PERSONNEL]);
    $requestId = $args['request_id'];

    $issuanceId = db_transaction(function () use ($requestId, $accountId) {
        // Lock the request so two clerks cannot generate it at the same time.
        if (!db_one('SELECT request_id FROM document_request WHERE request_id = ? FOR UPDATE', [$requestId])) {
            fail(404, 'request_not_found', 'Request not found.');
        }
        $d = document_data($requestId);
        if (db_one('SELECT 1 FROM document_issuance WHERE request_id = ?', [$requestId])) {
            fail(409, 'already_generated', 'The document for this request was already generated. Open it to reprint with the same control number.');
        }
        if ($d['status'] !== STATUS_APPROVED) {
            fail(409, 'not_approved', "Only an Approved request can be generated. This request is {$d['status']}.");
        }
        if ($d['verification_status'] !== 'Verified') {
            fail(422, 'resident_not_verified', 'The resident record is not verified. A document cannot be generated from an unverified record.');
        }

        // Control number: <PREFIX>-<YEAR>-<request id>, unique because the request id is (Listing 2.6).
        $control = sprintf('%s-%s-%06d', $d['control_prefix'], date('Y'), $requestId);
        $preparedBy = db_one('SELECT display_name FROM user_account WHERE account_id = ?', [$accountId])['display_name'];
        render_document($d, $control, new DateTimeImmutable(), $preparedBy);   // fail before saving if the template is broken

        db_run('INSERT INTO document_issuance (request_id, control_number, generated_by) VALUES (?, ?, ?)', [$requestId, $control, $accountId]);
        $issuanceId = (int) db()->lastInsertId();
        change_status($requestId, STATUS_FOR_PRINTING, null, $accountId, TRANSITIONS, "Generated {$d['document_name']}, control no. $control");
        return $issuanceId;
    });

    $i = find_issuance($issuanceId);
    return new Response(201, issuance_out($i) + ['html' => render_issuance($i)]);
}

/** GET /api/documents/{issuance_id} — details and the document HTML for the preview screen (FR-31). */
function documents_show(array $args): array
{
    require_role(DOCUMENT_VIEWERS);
    $i = find_issuance($args['issuance_id']);
    return issuance_out($i) + ['html' => render_issuance($i)];
}

/**
 * GET /api/documents/{issuance_id}/print — the document as its own page; open it in a new tab and print.
 * Each opening is audited as PRINT_DOCUMENT, so reprints are accountable.
 */
function documents_print(array $args): Response
{
    $accountId = require_role(DOCUMENT_VIEWERS);
    $i = find_issuance($args['issuance_id']);
    $html = render_issuance($i);
    audit($accountId, 'PRINT_DOCUMENT', 'document_request', (int) $i['request_id'], "Opened {$i['control_number']} for printing");

    return new Response(200, function () use ($html) {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        // The page may only show its own inline styles and the embedded photo; no scripts, no outside requests.
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:");
        echo $html;
    });
}

/**
 * POST /api/documents/{issuance_id}/release  { received_by }  (FR-21)
 * Records the name of the person who claimed the document and the personnel who released it.
 * 409 not_ready when the document has not been marked Ready for Pickup.
 */
function documents_release(array $args): array
{
    $accountId = require_role([ROLE_PERSONNEL]);
    $v = new Validator(request_body());
    $receivedBy = $v->string('received_by', 120);
    $v->check();

    db_transaction(function () use ($args, $receivedBy, $accountId) {
        $i = db_one('SELECT di.issuance_id, di.request_id, di.control_number, dr.status
                       FROM document_issuance di JOIN document_request dr ON dr.request_id = di.request_id
                      WHERE di.issuance_id = ? FOR UPDATE', [$args['issuance_id']]);
        if ($i === null) {
            fail(404, 'issuance_not_found', 'Document not found.');
        }
        if ($i['status'] === STATUS_RELEASED) {
            fail(409, 'already_released', 'This document was already released.');
        }
        if ($i['status'] !== STATUS_READY) {
            fail(409, 'not_ready', 'Mark the document Ready for Pickup after printing, then record the release.');
        }
        db_run('UPDATE document_issuance SET date_released = NOW(), released_by = ?, received_by = ? WHERE issuance_id = ?',
            [$accountId, $receivedBy, $i['issuance_id']]);
        change_status((int) $i['request_id'], STATUS_RELEASED, null, $accountId, TRANSITIONS,
            "Released {$i['control_number']} to $receivedBy");
    });

    return issuance_out(find_issuance($args['issuance_id']));
}
