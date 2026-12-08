<?php
/**
 * Assertions and helpers for tests/run.php.
 */
declare(strict_types=1);

final class AssertionFailed extends RuntimeException
{
}

function assert_true(bool $cond, string $message = 'Expected true'): void
{
    if (!$cond) {
        throw new AssertionFailed($message);
    }
}

function assert_same(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        throw new AssertionFailed(($message ? "$message: " : '') .
            'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

/** Runs $fn and asserts it throws ApiException with the given status (and error code if given). */
function assert_api_error(int $status, ?string $error, callable $fn): ApiException
{
    try {
        $fn();
    } catch (ApiException $e) {
        assert_same($status, $e->status, 'HTTP status');
        if ($error !== null) {
            assert_same($error, $e->error, 'error code');
        }
        return $e;
    }
    throw new AssertionFailed("Expected ApiException $status" . ($error ? " ($error)" : '') . ', nothing thrown');
}

/** Asserts that $fn throws a PDOException (constraint violation). */
function assert_db_rejects(callable $fn, string $message = 'Expected the database to reject this'): void
{
    try {
        $fn();
    } catch (PDOException) {
        return;
    }
    throw new AssertionFailed($message);
}

/** Clears session and request globals between tests. */
function reset_request_state(): void
{
    $_SESSION = [];
    $_POST = [];
    $_FILES = [];
    $_GET = [];
    request_body_override(false);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/api/';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
}

/** Puts a demo account in the session as if it had logged in. */
function login_as(string $username): int
{
    $acc = db_one('SELECT account_id, role FROM user_account WHERE username = ?', [$username]);
    assert_true($acc !== null, "No demo account $username");
    session_login($acc);
    return (int) $acc['account_id'];
}

/** Writes bytes to a temp file and returns a fake $_FILES entry for it. */
function fake_upload(string $bytes, string $name): array
{
    $tmp = tempnam(sys_get_temp_dir(), 'upl');
    file_put_contents($tmp, $bytes);
    return ['name' => $name, 'type' => '', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)];
}

/** Smallest valid PNG (1x1 pixel). */
function png_bytes(): string
{
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
}

/**
 * Sends a request through the real router and returns the Response, the same path a browser takes.
 *   call('POST', '/api/login', ['username' => 'admin', 'password' => '...'])
 *   call('GET', '/api/residents?q=maria')
 *   call('POST', '/api/register', $fields, ['id_file' => fake_upload(png_bytes(), 'id.png')])
 */
function call(string $method, string $uri, ?array $body = null, array $files = []): Response
{
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['REQUEST_URI'] = $uri;
    $_GET = [];
    parse_str((string) parse_url($uri, PHP_URL_QUERY), $_GET);
    $_FILES = $files;
    request_body_override($body ?? []);
    return api_handle($method, $uri);
}

/** Asserts a Response status, showing the body on mismatch. */
function assert_status(int $expected, Response $res, string $message = ''): void
{
    if ($res->status !== $expected) {
        $body = $res->body instanceof Closure ? '(file stream)' : json_encode($res->body);
        throw new AssertionFailed(($message ? "$message: " : '') . "expected HTTP $expected, got {$res->status}: $body");
    }
}

/** Latest audit row for an action. */
function last_audit(string $action): ?array
{
    return db_one('SELECT * FROM audit_log WHERE action = ? ORDER BY log_id DESC LIMIT 1', [$action]);
}

/** A complete, valid registration form. */
function registration_form(array $overrides = []): array
{
    return array_merge([
        'first_name' => 'Pedro', 'middle_name' => 'Lopez', 'last_name' => 'Garcia', 'suffix' => '',
        'sex' => 'Male', 'birth_date' => '1990-07-15', 'civil_status' => 'Married',
        'contact_number' => '0918-222-3344', 'email' => 'Pedro@Example.com',
        'purok' => 'Purok 2 - Pag-asa', 'street_address' => '19 Molave St.',
        'id_type' => "Driver's License", 'id_number' => 'N01-23-456789',
        'username' => 'pedro', 'password' => 'Secret123', 'privacy_consent' => 'true',
    ], $overrides);
}

// --- Request helpers (shared by requests_test and documents_test) ---------------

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
