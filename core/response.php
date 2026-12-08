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
     */
    public function __construct(
        public readonly int $status,
        public readonly string $error,
        string $message = '',
        public readonly array $fields = [],
    ) {
        parent::__construct($message !== '' ? $message : $error);
    }

    public function toArray(): array
    {
        $body = ['error' => $this->error, 'message' => $this->getMessage()];
        if ($this->fields) {
            $body['fields'] = $this->fields;
        }
        return $body;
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
function fail(int $status, string $error, string $message = '', array $fields = []): never
{
    throw new ApiException($status, $error, $message, $fields);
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
