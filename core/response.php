<?php
/**
 * JSON response helpers.
 *
 * Handlers return data (sent as 200) or a Response (custom status / headers).
 * Errors are thrown as ApiException and turned into JSON by the front controller, so every
 * error the frontend sees has the same shape:
 *   { "error": "pending_duplicate", "message": "Human readable text", "fields": { "purpose": "..." } }
 */
declare(strict_types=1);

final class ApiException extends RuntimeException
{
    /**
     * @param int    $status  HTTP status code (401, 403, 404, 409, 410, 413, 415, 422, 423, 500 ...)
     * @param string $error   Stable machine code the frontend can switch on, e.g. 'pending_duplicate'
     * @param string $message Plain-language message that can be shown to the user as-is
     * @param array<string,string> $fields Per-field messages for form validation (422)
     * @param array  $extra   Additional top-level keys, e.g. ['duplicates' => [...]]
     */
    public function __construct(
        public readonly int $status,
        public readonly string $error,
        string $message = '',
        public readonly array $fields = [],
        public readonly array $extra = [],
    ) {
        parent::__construct($message !== '' ? $message : $error);
    }

    public function toArray(): array
    {
        $body = ['error' => $this->error, 'message' => $this->getMessage()];
        if ($this->fields) {
            $body['fields'] = $this->fields;
        }
        return $body + $this->extra;
    }
}

/** A success response with a non-200 status (e.g. 201 Created) or extra headers. */
final class Response
{
    /** @param array<string,string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly mixed $body,
        public readonly array $headers = [],
    ) {
    }
}

/** Shorthand for throwing an ApiException. */
function fail(int $status, string $error, string $message = '', array $fields = [], array $extra = []): never
{
    throw new ApiException($status, $error, $message, $fields, $extra);
}

/** Writes a JSON response to the client. */
function send_json(int $status, mixed $body, array $headers = []): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    foreach ($headers as $name => $value) {
        header("$name: $value");
    }
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/**
 * Reads the request body as JSON. Returns [] for an empty body.
 * For multipart/form-data requests (file uploads) it returns $_POST instead.
 */
function request_body(): array
{
    $override = request_body_override();
    if ($override !== null) {
        return $override;
    }
    $type = $_SERVER['CONTENT_TYPE'] ?? '';
    if (str_starts_with($type, 'multipart/form-data') || str_starts_with($type, 'application/x-www-form-urlencoded')) {
        return $_POST;
    }
    $raw = file_get_contents('php://input');
    if ($raw === '' || $raw === false) {
        return [];
    }
    try {
        $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        fail(400, 'invalid_json', 'The request body is not valid JSON.');
    }
    if (!is_array($data)) {
        fail(400, 'invalid_json', 'The request body must be a JSON object.');
    }
    return $data;
}

/**
 * Lets tests supply the request body (php://input cannot be written under CLI).
 * Pass an array to set it, false to clear it; call with no argument to read it.
 */
function request_body_override(array|false|null $set = null): ?array
{
    static $body = null;
    if ($set === false) {
        $body = null;
    } elseif ($set !== null) {
        $body = $set;
    }
    return $body;
}

/** Query-string parameter as a trimmed string, or null when absent/empty. */
function query(string $name): ?string
{
    $v = $_GET[$name] ?? null;
    if (!is_string($v)) {
        return null;
    }
    $v = trim($v);
    return $v === '' ? null : $v;
}

/**
 * Page and page size from ?page=&per_page= (default 1 and 25, max 100).
 * @return array{0:int,1:int,2:int} page, per_page, offset
 */
function pagination(): array
{
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $per = min(100, max(1, (int) ($_GET['per_page'] ?? 25)));
    return [$page, $per, ($page - 1) * $per];
}

/** Standard list envelope: { items, page, per_page, total }. */
function paged(array $items, int $page, int $per, int $total): array
{
    return ['items' => $items, 'page' => $page, 'per_page' => $per, 'total' => $total];
}

/** MySQL DATETIME ('2026-12-08 15:00:00') to ISO 8601 with the Philippine offset, or null. */
function iso_dt(?string $dt): ?string
{
    if ($dt === null || $dt === '') {
        return null;
    }
    return (new DateTimeImmutable($dt))->format(DATE_ATOM);
}

/**
 * A response that streams a stored file inline (for viewing an uploaded ID or attachment).
 * The file name is sent only as a download hint; the bytes come from storage/uploads.
 */
function file_response(string $path, string $mime, string $downloadName): Response
{
    if (!is_file($path)) {
        fail(404, 'file_missing', 'The file can no longer be opened. Ask the resident to upload it again.');
    }
    $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $downloadName);
    return new Response(200, function () use ($path, $mime, $safeName) {
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: inline; filename="' . $safeName . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        readfile($path);
    });
}

/**
 * A CSV download (FR-39: reports exported for printing and for higher local government units).
 * Starts with a UTF-8 byte-order mark so Excel shows ñ and other characters correctly.
 *
 * @param string[]          $headers column titles
 * @param array<int, array> $rows    each row in the same order as $headers
 */
function csv_response(string $filename, array $headers, array $rows): Response
{
    $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename);
    return new Response(200, function () use ($safe, $headers, $rows) {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $safe . '"');
        header('Cache-Control: private, no-store');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $headers);
        foreach ($rows as $row) {
            // Neutralize spreadsheet formulas in text cells (CSV injection): =, +, -, @ at the start.
            fputcsv($out, array_map(fn($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v, $row));
        }
        fclose($out);
    });
}
