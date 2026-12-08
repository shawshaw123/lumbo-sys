<?php
/**
 * Sessions and role checks (NFR-06, NFR-08, Listing 2.3).
 *
 * The log-in endpoint itself is built in Increment 1; this file holds what every endpoint needs:
 *   session_boot()        start the PHP session with safe cookie settings
 *   current_account()     the logged-in account row, or null
 *   require_login()       401 if there is no live session
 *   require_role([...])   401 if no session, 403 (+ audit + session ended) if the role is not allowed
 */
declare(strict_types=1);

const ROLE_RESIDENT  = 'Resident';
const ROLE_PERSONNEL = 'Personnel';
const ROLE_OFFICIAL  = 'Official';
const ROLE_ADMIN     = 'Administrator';
const ALL_ROLES      = [ROLE_RESIDENT, ROLE_PERSONNEL, ROLE_OFFICIAL, ROLE_ADMIN];
const STAFF_ROLES    = [ROLE_PERSONNEL, ROLE_OFFICIAL, ROLE_ADMIN];

const MAX_FAILED_LOGINS = 5;

/**
 * Resumes the session if the browser sent a session cookie. Anonymous requests get no session;
 * session_login() starts one at log-in.
 */
function session_boot(): void
{
    $name = (string) config('session.name', 'LUMBOSESS');
    if (isset($_COOKIE[$name])) {
        session_open();
    }
}

/** Starts (or resumes) the PHP session with safe cookie settings. No-op under CLI (tests). */
function session_open(): void
{
    if (session_status() === PHP_SESSION_ACTIVE || PHP_SAPI === 'cli') {
        return;
    }
    session_name((string) config('session.name', 'LUMBOSESS'));
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => (bool) config('session.secure', false),
        'httponly' => true,      // JavaScript cannot read the session cookie
        'samesite' => 'Lax',     // blocks the cookie on cross-site POST/PATCH (CSRF protection)
    ]);
    ini_set('session.use_strict_mode', '1');
    session_start();
}

/** Ends the session and clears the cookie. */
function session_end(): void
{
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 3600, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        session_destroy();
    }
}

/** Stores the account in the session after a successful log-in. */
function session_login(array $account): void
{
    session_open();
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    $_SESSION = [
        'account_id' => (int) $account['account_id'],
        'role'       => $account['role'],
        'last_seen'  => time(),
    ];
}

/** True if the session exists and has not been idle longer than the limit. */
function session_is_live(): bool
{
    if (empty($_SESSION['account_id'])) {
        return false;
    }
    $idle = time() - (int) ($_SESSION['last_seen'] ?? 0);
    return $idle <= (int) config('session.idle_limit', 20 * 60);
}

/** Account id of the logged-in user, or null. Does not touch the database. */
function current_account_id(): ?int
{
    return session_is_live() ? (int) $_SESSION['account_id'] : null;
}

/**
 * The logged-in account joined with its resident record (if any), or null.
 * Columns: account_id, resident_id, username, role, account_status, display_name, last_login,
 *          verification_status (null for staff without a resident record).
 */
function current_account(): ?array
{
    $id = current_account_id();
    if ($id === null) {
        return null;
    }
    return db_one(
        'SELECT a.account_id, a.resident_id, a.username, a.role, a.account_status, a.display_name, a.last_login,
                r.verification_status
           FROM user_account a
           LEFT JOIN resident r ON r.resident_id = a.resident_id
          WHERE a.account_id = ?',
        [$id]
    );
}

/** 401 unless a live session exists. Returns the account id and refreshes the idle timer. */
function require_login(): int
{
    if (!session_is_live()) {
        $expired = !empty($_SESSION['account_id']);
        session_end();
        fail(401, 'no_session', $expired
            ? 'Your session ended after 20 minutes of inactivity. Please log in again.'
            : 'Please log in to continue.');
    }

    // An account deactivated by the administrator loses access on its next request.
    $status = db_one('SELECT account_status, role FROM user_account WHERE account_id = ?', [$_SESSION['account_id']]);
    if ($status === null || $status['account_status'] !== 'Active') {
        session_end();
        fail(401, 'no_session', 'This account is not active. Contact the System Administrator.');
    }
    $_SESSION['role'] = $status['role'];
    $_SESSION['last_seen'] = time();
    return (int) $_SESSION['account_id'];
}

/**
 * Allows the request only for the listed roles (NFR-06).
 * A user outside those roles is denied, the attempt is audited, and the session is ended (FR-51, Table 2.8).
 *
 * @param string[] $allowed e.g. [ROLE_PERSONNEL, ROLE_ADMIN]
 * @return int account id
 */
function require_role(array $allowed): int
{
    $accountId = require_login();
    $role = $_SESSION['role'];
    if (!in_array($role, $allowed, true)) {
        audit($accountId, 'ACCESS_DENIED', 'user_account', $accountId,
            sprintf('%s tried %s %s', $role, $_SERVER['REQUEST_METHOD'] ?? '', $_SERVER['REQUEST_URI'] ?? ''));
        session_end();
        fail(403, 'role_not_allowed', 'You do not have access to this function. You have been logged out.');
    }
    return $accountId;
}

/** Role of the logged-in user (call after require_login/require_role). */
function current_role(): ?string
{
    return session_is_live() ? $_SESSION['role'] : null;
}
