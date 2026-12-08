<?php
/**
 * Audit trail viewer (FR-44, FR-50). Administrator only. Read-only: there is no edit or delete anywhere.
 *
 *   GET /api/audit           filters: ?account_id= ?action= ?table= ?record_id= ?reference=BL-2026-000014
 *                                     ?date_from= ?date_to= ?page= ?per_page=   ?format=csv
 *   GET /api/audit/actions   the distinct action names, for the filter dropdown
 */
declare(strict_types=1);

/** GET /api/audit */
function audit_index(array $args): Response|array
{
    require_role([ROLE_ADMIN]);
    $v = new Validator($_GET);
    $from = $v->date('date_from', required: false);
    $to = $v->date('date_to', required: false);
    if ($from !== null && $to !== null && $to < $from) {
        $v->error('date_to', 'The end date cannot be earlier than the start date.');
    }
    $v->check();

    $where = ['1 = 1'];
    $params = [];
    if (($acc = query('account_id')) !== null) {
        $where[] = 'al.account_id = ?';
        $params[] = (int) $acc;
    }
    if (($action = query('action')) !== null) {
        $where[] = 'al.action = ?';
        $params[] = strtoupper($action);
    }
    if (($table = query('table')) !== null) {
        $where[] = 'al.table_affected = ?';
        $params[] = $table;
    }
    if (($rec = query('record_id')) !== null) {
        $where[] = 'al.record_id = ?';
        $params[] = (int) $rec;
    }
    if (($ref = query('reference')) !== null) {
        // Every entry about one request (TC-16): its id, found from the reference number.
        $req = db_one('SELECT request_id FROM document_request WHERE reference_number = ?', [strtoupper($ref)]);
        $where[] = "al.table_affected = 'document_request' AND al.record_id = ?";
        $params[] = $req === null ? 0 : (int) $req['request_id'];
    }
    if ($from !== null) {
        $where[] = 'al.date_time >= ?';
        $params[] = "$from 00:00:00";
    }
    if ($to !== null) {
        $where[] = 'al.date_time <= ?';
        $params[] = "$to 23:59:59";
    }
    $sqlWhere = implode(' AND ', $where);
    $select = "SELECT al.*, ua.display_name, ua.username, ua.role, dr.reference_number
                 FROM audit_log al
                 LEFT JOIN user_account ua     ON ua.account_id = al.account_id
                 LEFT JOIN document_request dr ON al.table_affected = 'document_request' AND dr.request_id = al.record_id
                WHERE $sqlWhere
                ORDER BY al.log_id DESC";

    $shape = fn($r) => [
        'log_id'           => (int) $r['log_id'],
        'date_time'        => iso_dt($r['date_time']),
        'account_id'       => $r['account_id'] === null ? null : (int) $r['account_id'],
        'actor'            => $r['display_name'] ?? 'Anonymous',
        'username'         => $r['username'],
        'role'             => $r['role'],
        'action'           => $r['action'],
        'table_affected'   => $r['table_affected'],
        'record_id'        => $r['record_id'] === null ? null : (int) $r['record_id'],
        'reference_number' => $r['reference_number'],
        'details'          => $r['details'],
        'ip_address'       => $r['ip_address'],
    ];

    if (query('format') === 'csv') {
        $rows = array_map($shape, db_all("$select LIMIT 50000", $params));
        return csv_response('audit_trail_' . date('Y-m-d') . '.csv',
            ['Log ID', 'Date and time', 'User', 'Username', 'Role', 'Action', 'Table', 'Record ID', 'Reference No.', 'Details', 'IP address'],
            array_map(fn($r) => [$r['log_id'], $r['date_time'], $r['actor'], $r['username'], $r['role'], $r['action'],
                $r['table_affected'], $r['record_id'], $r['reference_number'], $r['details'], $r['ip_address']], $rows));
    }

    [$page, $per, $offset] = pagination();
    $total = (int) db_one("SELECT COUNT(*) AS n FROM audit_log al WHERE $sqlWhere", $params)['n'];
    return paged(array_map($shape, db_all("$select LIMIT $per OFFSET $offset", $params)), $page, $per, $total);
}

/** GET /api/audit/actions */
function audit_actions(array $args): array
{
    require_role([ROLE_ADMIN]);
    return ['items' => array_column(db_all('SELECT DISTINCT action FROM audit_log ORDER BY action'), 'action')];
}
