<?php
/**
 * Administrative Reporting (FR-34 to FR-39). Personnel, Official, Administrator.
 * Every report takes ?date_from=YYYY-MM-DD&date_to=YYYY-MM-DD (default: this month so far)
 * and ?format=csv for a download (FR-39). A period with no activity returns zeros, not an error (TC-15).
 *
 *   GET /api/reports/summary              received and released per document type, average processing time,
 *                                         returned and rejected counts (FR-35, FR-37)
 *   GET /api/reports/transactions         transaction log for the period (FR-34)
 *   GET /api/reports/purok                residents and households per purok (FR-36; no period)
 *   GET /api/reports/awaiting-signature   documents generated but not yet ready, and the releases
 *                                         recorded in the period with who released them (FR-38)
 */
declare(strict_types=1);

const REPORT_ROLES = [ROLE_PERSONNEL, ROLE_OFFICIAL, ROLE_ADMIN];

/**
 * Reads the reporting period. 422 when the end is before the start.
 * @return array{from:string, to:string, start:string, end:string} dates and DATETIME bounds
 */
function report_period(): array
{
    $v = new Validator($_GET);
    $from = $v->date('date_from', required: false) ?? date('Y-m-01');
    $to = $v->date('date_to', required: false) ?? date('Y-m-d');
    if ($to < $from) {
        $v->error('date_to', 'The end date cannot be earlier than the start date.');
    }
    $v->check();
    return ['from' => $from, 'to' => $to, 'start' => "$from 00:00:00", 'end' => "$to 23:59:59"];
}

function wants_csv(): bool
{
    return query('format') === 'csv';
}

/** GET /api/reports/summary */
function reports_summary(array $args): Response|array
{
    require_role(REPORT_ROLES);
    $p = report_period();
    $range = [$p['start'], $p['end']];

    $rows = db_all(
        "SELECT dt.document_type_id, dt.document_name, dt.processing_days, dt.is_offered,
                (SELECT COUNT(*) FROM document_request dr
                  WHERE dr.document_type_id = dt.document_type_id AND dr.date_submitted BETWEEN ? AND ?) AS received,
                (SELECT COUNT(*) FROM document_issuance di JOIN document_request dr ON dr.request_id = di.request_id
                  WHERE dr.document_type_id = dt.document_type_id AND di.date_released BETWEEN ? AND ?) AS released,
                (SELECT AVG(TIMESTAMPDIFF(MINUTE, dr.date_submitted, di.date_released))
                   FROM document_issuance di JOIN document_request dr ON dr.request_id = di.request_id
                  WHERE dr.document_type_id = dt.document_type_id AND di.date_released BETWEEN ? AND ?) AS avg_minutes,
                (SELECT COUNT(*) FROM audit_log al JOIN document_request dr ON dr.request_id = al.record_id
                  WHERE al.table_affected = 'document_request' AND al.action = 'STATUS_RETURNED'
                    AND dr.document_type_id = dt.document_type_id AND al.date_time BETWEEN ? AND ?) AS returned,
                (SELECT COUNT(*) FROM audit_log al JOIN document_request dr ON dr.request_id = al.record_id
                  WHERE al.table_affected = 'document_request' AND al.action = 'STATUS_REJECTED'
                    AND dr.document_type_id = dt.document_type_id AND al.date_time BETWEEN ? AND ?) AS rejected
           FROM document_type dt
          ORDER BY dt.document_name",
        [...$range, ...$range, ...$range, ...$range, ...$range]
    );

    $items = [];
    $totals = ['received' => 0, 'released' => 0, 'returned' => 0, 'rejected' => 0];
    $minutesSum = 0.0;
    foreach ($rows as $r) {
        $avg = $r['avg_minutes'] === null ? null : (float) $r['avg_minutes'];
        $item = [
            'document_type_id'         => (int) $r['document_type_id'],
            'document_name'            => $r['document_name'],
            'received'                 => (int) $r['received'],
            'released'                 => (int) $r['released'],
            'returned'                 => (int) $r['returned'],
            'rejected'                 => (int) $r['rejected'],
            'avg_processing_days'      => $avg === null ? null : round($avg / 1440, 2),
            'allowed_processing_days'  => (int) $r['processing_days'],
        ];
        if ($item['received'] + $item['released'] + $item['returned'] + $item['rejected'] === 0 && !$r['is_offered']) {
            continue;   // a retired type with no activity is noise
        }
        $items[] = $item;
        foreach ($totals as $k => $_) {
            $totals[$k] += $item[$k];
        }
        $minutesSum += $avg === null ? 0 : $avg * $item['released'];
    }
    $totals['avg_processing_days'] = $totals['released'] ? round($minutesSum / $totals['released'] / 1440, 2) : null;

    if (wants_csv()) {
        $csv = array_map(fn($i) => [$i['document_name'], $i['received'], $i['released'], $i['returned'], $i['rejected'],
            $i['avg_processing_days'] ?? '', $i['allowed_processing_days']], $items);
        $csv[] = ['TOTAL', $totals['received'], $totals['released'], $totals['returned'], $totals['rejected'], $totals['avg_processing_days'] ?? '', ''];
        return csv_response("summary_{$p['from']}_to_{$p['to']}.csv",
            ['Document', 'Received', 'Released', 'Returned', 'Rejected', 'Average processing days', 'Allowed processing days'], $csv);
    }
    return ['date_from' => $p['from'], 'date_to' => $p['to'], 'items' => $items, 'totals' => $totals];
}

/** GET /api/reports/transactions — requests submitted or released in the period. */
function reports_transactions(array $args): Response|array
{
    require_role(REPORT_ROLES);
    $p = report_period();
    $rows = db_all(
        "SELECT dr.reference_number, dt.document_name, dr.purpose, dr.status, dr.date_submitted, dr.date_processed,
                r.first_name, r.middle_name, r.last_name, r.suffix, r.purok,
                pa.display_name AS processed_by_name,
                di.control_number, di.date_generated, g.display_name AS generated_by_name,
                di.date_released, rl.display_name AS released_by_name, di.received_by
           FROM document_request dr
           JOIN document_type dt ON dt.document_type_id = dr.document_type_id
           JOIN resident r       ON r.resident_id = dr.resident_id
           LEFT JOIN user_account pa      ON pa.account_id = dr.processed_by
           LEFT JOIN document_issuance di ON di.request_id = dr.request_id
           LEFT JOIN user_account g       ON g.account_id = di.generated_by
           LEFT JOIN user_account rl      ON rl.account_id = di.released_by
          WHERE dr.date_submitted BETWEEN ? AND ? OR di.date_released BETWEEN ? AND ?
          ORDER BY dr.date_submitted, dr.request_id
          LIMIT 10000",
        [$p['start'], $p['end'], $p['start'], $p['end']]
    );
    $items = array_map(fn($r) => [
        'reference_number'  => $r['reference_number'],
        'document_name'     => $r['document_name'],
        'resident_name'     => resident_short_name($r),
        'purok'             => $r['purok'],
        'purpose'           => $r['purpose'],
        'status'            => $r['status'],
        'date_submitted'    => iso_dt($r['date_submitted']),
        'processed_by_name' => $r['processed_by_name'],
        'date_processed'    => iso_dt($r['date_processed']),
        'control_number'    => $r['control_number'],
        'generated_by_name' => $r['generated_by_name'],
        'date_released'     => iso_dt($r['date_released']),
        'released_by_name'  => $r['released_by_name'],
        'received_by'       => $r['received_by'],
    ], $rows);

    if (wants_csv()) {
        return csv_response("transactions_{$p['from']}_to_{$p['to']}.csv",
            ['Reference No.', 'Document', 'Resident', 'Purok', 'Purpose', 'Status', 'Submitted', 'Last processed by',
             'Last processed', 'Control No.', 'Generated by', 'Released', 'Released by', 'Received by'],
            array_map(fn($i) => [$i['reference_number'], $i['document_name'], $i['resident_name'], $i['purok'], $i['purpose'],
                $i['status'], $i['date_submitted'], $i['processed_by_name'], $i['date_processed'], $i['control_number'],
                $i['generated_by_name'], $i['date_released'], $i['released_by_name'], $i['received_by']], $items));
    }
    return ['date_from' => $p['from'], 'date_to' => $p['to'], 'total' => count($items), 'items' => $items];
}

/** GET /api/reports/purok — current totals; officials see counts only, never names (Table 2.7). */
function reports_purok(array $args): Response|array
{
    require_role(REPORT_ROLES);
    $rows = db_all(
        "SELECT p.purok,
                (SELECT COUNT(*) FROM resident r WHERE r.purok = p.purok) AS residents,
                (SELECT COUNT(*) FROM resident r WHERE r.purok = p.purok AND r.verification_status = 'Verified') AS verified_residents,
                (SELECT COUNT(*) FROM household h WHERE h.purok = p.purok) AS households
           FROM (SELECT purok FROM resident UNION SELECT purok FROM household) p
          ORDER BY p.purok"
    );
    $items = array_map(fn($r) => [
        'purok'              => $r['purok'],
        'residents'          => (int) $r['residents'],
        'verified_residents' => (int) $r['verified_residents'],
        'households'         => (int) $r['households'],
    ], $rows);
    $totals = [
        'residents'          => array_sum(array_column($items, 'residents')),
        'verified_residents' => array_sum(array_column($items, 'verified_residents')),
        'households'         => array_sum(array_column($items, 'households')),
    ];

    if (wants_csv()) {
        $csv = array_map(fn($i) => array_values($i), $items);
        $csv[] = ['TOTAL', $totals['residents'], $totals['verified_residents'], $totals['households']];
        return csv_response('residents_per_purok_' . date('Y-m-d') . '.csv', ['Purok', 'Residents', 'Verified residents', 'Households'], $csv);
    }
    return ['as_of' => date('c'), 'items' => $items, 'totals' => $totals];
}

/** GET /api/reports/awaiting-signature */
function reports_awaiting_signature(array $args): Response|array
{
    require_role(REPORT_ROLES);
    $p = report_period();
    $select = "SELECT di.issuance_id, di.control_number, di.date_generated, di.date_released, di.received_by,
                      dr.reference_number, dr.status, dt.document_name,
                      r.first_name, r.middle_name, r.last_name, r.suffix,
                      g.display_name AS generated_by_name, rl.display_name AS released_by_name
                 FROM document_issuance di
                 JOIN document_request dr ON dr.request_id = di.request_id
                 JOIN document_type dt    ON dt.document_type_id = dr.document_type_id
                 JOIN resident r          ON r.resident_id = dr.resident_id
                 JOIN user_account g      ON g.account_id = di.generated_by
                 LEFT JOIN user_account rl ON rl.account_id = di.released_by";
    $shape = fn($r) => [
        'issuance_id'       => (int) $r['issuance_id'],
        'control_number'    => $r['control_number'],
        'reference_number'  => $r['reference_number'],
        'document_name'     => $r['document_name'],
        'resident_name'     => resident_short_name($r),
        'status'            => $r['status'],
        'date_generated'    => iso_dt($r['date_generated']),
        'generated_by_name' => $r['generated_by_name'],
        'date_released'     => iso_dt($r['date_released']),
        'released_by_name'  => $r['released_by_name'],
        'received_by'       => $r['received_by'],
    ];
    $awaiting = array_map($shape, db_all("$select WHERE dr.status = 'For Printing' ORDER BY di.date_generated"));
    $released = array_map($shape, db_all("$select WHERE di.date_released BETWEEN ? AND ? ORDER BY di.date_released", [$p['start'], $p['end']]));

    if (wants_csv()) {
        $csv = [];
        foreach ($awaiting as $a) {
            $csv[] = ['Awaiting signature', $a['control_number'], $a['reference_number'], $a['document_name'], $a['resident_name'],
                $a['date_generated'], $a['generated_by_name'], '', '', ''];
        }
        foreach ($released as $a) {
            $csv[] = ['Released', $a['control_number'], $a['reference_number'], $a['document_name'], $a['resident_name'],
                $a['date_generated'], $a['generated_by_name'], $a['date_released'], $a['released_by_name'], $a['received_by']];
        }
        return csv_response("signature_and_releases_{$p['from']}_to_{$p['to']}.csv",
            ['List', 'Control No.', 'Reference No.', 'Document', 'Resident', 'Generated', 'Generated by', 'Released', 'Released by', 'Received by'], $csv);
    }
    return ['date_from' => $p['from'], 'date_to' => $p['to'], 'awaiting_signature' => $awaiting, 'released' => $released];
}
