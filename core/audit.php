<?php
/**
 * Audit trail writer (FR-49, Listing 2.7).
 * Call after every create / change / release of data, every failed log-in and every denied access.
 * The audit_log table has no update or delete path anywhere in the application.
 */
declare(strict_types=1);

/**
 * @param int|null    $accountId Who did it; null for anonymous actions (e.g. failed log-in with an unknown username)
 * @param string      $action    UPPER_SNAKE verb, e.g. LOGIN, FAILED_LOGIN, SUBMIT_REQUEST, STATUS_APPROVED
 * @param string      $table     Table affected, e.g. 'document_request'
 * @param int|null    $recordId  Primary key of the affected row
 * @param string|null $details   Short human-readable description (max 255 chars)
 */
function audit(?int $accountId, string $action, string $table, ?int $recordId, ?string $details = null): void
{
    db_run(
        'INSERT INTO audit_log (account_id, action, table_affected, record_id, details, ip_address)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$accountId, $action, $table, $recordId, $details === null ? null : mb_substr($details, 0, 255), client_ip()]
    );
}

/** Network address of the client. Uses REMOTE_ADDR only; proxy headers are not trusted. */
function client_ip(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
}
