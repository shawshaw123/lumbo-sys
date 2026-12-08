<?php
/**
 * Document types (FR-04, FR-43). New documents are added and retired here, without changing
 * the database structure (NFR-17). A type is never deleted; it is retired with is_offered = false.
 *
 *   GET   /api/document-types           public: offered types only.
 *                                        ?include_unoffered=1 (Administrator) also lists retired types.
 *   POST  /api/document-types           Administrator
 *   PATCH /api/document-types/{id}      Administrator
 */
declare(strict_types=1);

/** Shapes a document_type row for JSON. Template and prefix are shown to staff only. */
function document_type_out(array $t, bool $forStaff = false): array
{
    $out = [
        'document_type_id' => (int) $t['document_type_id'],
        'document_name'    => $t['document_name'],
        'description'      => $t['description'],
        'fee'              => (float) $t['fee'],
        'processing_days'  => (int) $t['processing_days'],
        'requirements'     => json_decode($t['requirements'], true),
        'requires_photo'   => (bool) $t['requires_photo'],
        'is_offered'       => (bool) $t['is_offered'],
    ];
    if ($forStaff) {
        $out['template_file'] = $t['template_file'];
        $out['control_prefix'] = $t['control_prefix'];
    }
    return $out;
}

function find_document_type(int $id): array
{
    $t = db_one('SELECT * FROM document_type WHERE document_type_id = ?', [$id]);
    if ($t === null) {
        fail(404, 'document_type_not_found', 'Document type not found.');
    }
    return $t;
}

/**
 * Validates a requirements list:
 *   [{ "key": "valid_id", "label": "Valid government ID", "mimes": ["image/jpeg","image/png","application/pdf"] }, ...]
 * Keys are lowercase words with underscores and must be unique; "photo" marks the ID photo (FR-07).
 * Returns the cleaned list, or null after recording an error.
 */
function validate_requirements(Validator $v, mixed $list): ?array
{
    if (is_string($list)) {
        $list = json_decode($list, true);   // multipart forms may send JSON text
    }
    if (!is_array($list) || $list === [] || !array_is_list($list)) {
        return $v->error('requirements', 'List at least one requirement.');
    }
    $clean = [];
    foreach ($list as $i => $req) {
        $key = is_array($req) ? ($req['key'] ?? null) : null;
        $label = is_array($req) ? trim((string) ($req['label'] ?? '')) : '';
        $mimes = is_array($req) ? ($req['mimes'] ?? MIME_DOCUMENT) : null;
        if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{1,39}$/', $key)) {
            return $v->error('requirements', "Requirement " . ($i + 1) . ": the key must be lowercase letters, digits, or underscores.");
        }
        if (isset($clean[$key])) {
            return $v->error('requirements', "Requirement key '$key' is listed twice.");
        }
        if ($label === '' || mb_strlen($label) > 120) {
            return $v->error('requirements', "Requirement '$key' needs a label of up to 120 characters.");
        }
        if (!is_array($mimes) || $mimes === [] || array_diff($mimes, MIME_DOCUMENT)) {
            return $v->error('requirements', "Requirement '$key' may only accept image/jpeg, image/png, or application/pdf.");
        }
        if ($key === 'photo' && array_diff($mimes, MIME_PHOTO)) {
            return $v->error('requirements', 'The photo requirement may only accept JPG or PNG.');
        }
        $clean[$key] = ['key' => $key, 'label' => $label, 'mimes' => array_values(array_unique($mimes))];
    }
    return array_values($clean);
}

/** GET /api/document-types */
function document_types_index(array $args): array
{
    $all = query('include_unoffered') === '1';
    if ($all) {
        require_role([ROLE_ADMIN]);
    }
    $forStaff = in_array(current_role(), STAFF_ROLES, true);
    $rows = db_all('SELECT * FROM document_type' . ($all ? '' : ' WHERE is_offered = 1') . ' ORDER BY document_name');
    return ['items' => array_map(fn($t) => document_type_out($t, $forStaff), $rows)];
}

/**
 * Reads and validates the editable fields. With $partial, only fields present are checked.
 * @return array<string,mixed> column => value
 */
function document_type_fields(Validator $v, array $data, bool $partial): array
{
    $out = [];
    $has = fn($f) => !$partial || array_key_exists($f, $data);
    if ($has('document_name')) {
        $out['document_name'] = $v->string('document_name', 80);
    }
    if ($has('description')) {
        $out['description'] = $v->string('description', 2000);
    }
    if ($has('fee')) {
        $out['fee'] = $v->money('fee');
    }
    if ($has('processing_days')) {
        $out['processing_days'] = $v->int('processing_days', min: 1, max: 60);
    }
    if ($has('template_file')) {
        $tpl = $v->string('template_file', 120);
        if ($tpl !== null && !preg_match('/^[a-z0-9_]+\.html$/', $tpl)) {
            $v->error('template_file', 'Use a file name like barangay_clearance.html.');
        }
        $out['template_file'] = $tpl;
    }
    if ($has('control_prefix')) {
        $prefix = $v->string('control_prefix', 10);
        if ($prefix !== null && !preg_match('/^[A-Z]{2,10}$/', $prefix)) {
            $v->error('control_prefix', 'Use 2 to 10 capital letters, e.g. BC.');
        }
        $out['control_prefix'] = $prefix;
    }
    if ($has('requirements')) {
        $req = validate_requirements($v, $data['requirements'] ?? null);
        if ($req !== null) {
            $out['requirements'] = json_encode($req, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $out['requires_photo'] = in_array('photo', array_column($req, 'key'), true) ? 1 : 0;
        }
    }
    if (array_key_exists('is_offered', $data) || !$partial) {
        $out['is_offered'] = $v->bool('is_offered', true) ? 1 : 0;
    }
    return $out;
}

/** Throws 409 if the name or control prefix is used by another type. */
function document_type_unique(array $fields, int $exceptId = 0): void
{
    foreach (['document_name' => 'That document name is already used.', 'control_prefix' => 'That control prefix is already used.'] as $col => $msg) {
        if (isset($fields[$col]) && db_one("SELECT 1 FROM document_type WHERE $col = ? AND document_type_id <> ?", [$fields[$col], $exceptId])) {
            fail(409, "duplicate_$col", $msg, [$col => $msg]);
        }
    }
}

/** POST /api/document-types */
function document_types_store(array $args): Response
{
    $adminId = require_role([ROLE_ADMIN]);
    $data = request_body();
    $v = new Validator($data);
    $fields = document_type_fields($v, $data, partial: false);
    $v->check();
    document_type_unique($fields);

    $cols = implode(', ', array_keys($fields));
    $marks = implode(', ', array_fill(0, count($fields), '?'));
    $id = db_transaction(function () use ($cols, $marks, $fields, $adminId) {
        db_run("INSERT INTO document_type ($cols) VALUES ($marks)", array_values($fields));
        $id = (int) db()->lastInsertId();
        audit($adminId, 'CREATE_DOCUMENT_TYPE', 'document_type', $id, $fields['document_name']);
        return $id;
    });
    return new Response(201, document_type_out(find_document_type($id), true));
}

/** PATCH /api/document-types/{id} — e.g. { fee: "75.00" } or { is_offered: false } to retire it. */
function document_types_update(array $args): array
{
    $adminId = require_role([ROLE_ADMIN]);
    $t = find_document_type($args['id']);
    $data = request_body();
    $v = new Validator($data);
    $fields = document_type_fields($v, $data, partial: true);
    $v->check();
    document_type_unique($fields, (int) $t['document_type_id']);

    $changed = array_filter($fields, fn($value, $col) => (string) $value !== (string) $t[$col], ARRAY_FILTER_USE_BOTH);
    if ($changed) {
        $set = implode(', ', array_map(fn($c) => "$c = ?", array_keys($changed)));
        db_transaction(function () use ($set, $changed, $t, $adminId) {
            db_run("UPDATE document_type SET $set WHERE document_type_id = ?", [...array_values($changed), $t['document_type_id']]);
            $parts = [];
            foreach ($changed as $col => $value) {
                $parts[] = in_array($col, ['description', 'requirements'], true) ? $col : "$col: {$t[$col]} -> $value";
            }
            audit($adminId, 'UPDATE_DOCUMENT_TYPE', 'document_type', (int) $t['document_type_id'],
                $t['document_name'] . ': ' . implode('; ', $parts));
        });
    }
    return document_type_out(find_document_type($args['id']), true);
}
