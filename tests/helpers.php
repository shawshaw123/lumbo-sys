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
