<?php
/**
 * Server-side input validation (NFR-07). Collects every field error, then fails once with 422.
 *
 *   $v = new Validator($body);
 *   $first = $v->string('first_name', max: 60);
 *   $sex   = $v->enum('sex', ['Male', 'Female']);
 *   $v->check();   // throws 422 { error: 'invalid_field', fields: { first_name: '...' } }
 */
declare(strict_types=1);

final class Validator
{
    /** @var array<string,string> */
    private array $errors = [];

    public function __construct(private readonly array $data)
    {
    }

    /** Trimmed string. Required unless $required is false (then returns null when empty). */
    public function string(string $field, int $max = 255, bool $required = true, int $min = 1): ?string
    {
        $raw = $this->data[$field] ?? null;
        if ($raw !== null && !is_scalar($raw)) {
            return $this->error($field, 'Invalid value.');
        }
        $value = trim((string) ($raw ?? ''));
        if ($value === '') {
            return $required ? $this->error($field, 'This field is required.') : null;
        }
        if (mb_strlen($value) < $min) {
            return $this->error($field, "Must be at least $min characters.");
        }
        if (mb_strlen($value) > $max) {
            return $this->error($field, "Must be at most $max characters.");
        }
        return $value;
    }

    /** One of the allowed values (exact match). */
    public function enum(string $field, array $allowed, bool $required = true): ?string
    {
        $value = $this->string($field, 100, $required);
        if ($value !== null && !in_array($value, $allowed, true)) {
            return $this->error($field, 'Must be one of: ' . implode(', ', $allowed) . '.');
        }
        return $value;
    }

    /** Date in YYYY-MM-DD. $notFuture rejects dates after today (e.g. birth date). */
    public function date(string $field, bool $required = true, bool $notFuture = false): ?string
    {
        $value = $this->string($field, 10, $required);
        if ($value === null) {
            return null;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($d === false || $d->format('Y-m-d') !== $value) {
            return $this->error($field, 'Enter a valid date (YYYY-MM-DD).');
        }
        if ($notFuture && $d > new DateTimeImmutable('today')) {
            return $this->error($field, 'Date cannot be later than today.');
        }
        return $value;
    }

    /** Philippine mobile number. Accepts 0917-555-0192, 0917 555 0192, +639175550192; returns 09175550192. */
    public function mobile(string $field, bool $required = true): ?string
    {
        $value = $this->string($field, 20, $required);
        if ($value === null) {
            return null;
        }
        $digits = preg_replace('/[\s\-()]/', '', $value);
        if (str_starts_with($digits, '+63')) {
            $digits = '0' . substr($digits, 3);
        }
        if (!preg_match('/^09\d{9}$/', $digits)) {
            return $this->error($field, 'Enter an 11-digit mobile number starting with 09.');
        }
        return $digits;
    }

    public function email(string $field, bool $required = false): ?string
    {
        $value = $this->string($field, 100, $required);
        if ($value !== null && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            return $this->error($field, 'Enter a valid email address.');
        }
        return $value === null ? null : strtolower($value);
    }

    public function int(string $field, bool $required = true, ?int $min = null, ?int $max = null): ?int
    {
        $raw = $this->data[$field] ?? null;
        if ($raw === null || $raw === '') {
            return $required ? $this->error($field, 'This field is required.') : null;
        }
        $value = filter_var($raw, FILTER_VALIDATE_INT);
        if ($value === false) {
            return $this->error($field, 'Must be a whole number.');
        }
        if ($min !== null && $value < $min) {
            return $this->error($field, "Must be $min or higher.");
        }
        if ($max !== null && $value > $max) {
            return $this->error($field, "Must be $max or lower.");
        }
        return $value;
    }

    /** Money amount, zero or higher, up to 2 decimals. Returned as a string for DECIMAL columns. */
    public function money(string $field, bool $required = true): ?string
    {
        $value = $this->string($field, 12, $required);
        if ($value !== null && !preg_match('/^\d{1,6}(\.\d{1,2})?$/', $value)) {
            return $this->error($field, 'Enter an amount of zero or higher, with up to 2 decimals.');
        }
        return $value;
    }

    /** true/false from JSON booleans, 1/0, "true"/"false" (multipart forms send strings). */
    public function bool(string $field, bool $default = false): bool
    {
        if (!array_key_exists($field, $this->data)) {
            return $default;
        }
        $value = filter_var($this->data[$field], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($value === null) {
            $this->error($field, 'Must be true or false.');
            return $default;
        }
        return $value;
    }

    /** Username: 4–50 letters, digits, dot, underscore or hyphen. */
    public function username(string $field): ?string
    {
        $value = $this->string($field, 50, true, 4);
        if ($value !== null && !preg_match('/^[A-Za-z0-9._-]+$/', $value)) {
            return $this->error($field, 'Use only letters, numbers, dot, underscore, or hyphen.');
        }
        return $value;
    }

    /** Password: at least 8 characters with a letter and a digit. Not trimmed. */
    public function password(string $field): ?string
    {
        $value = $this->data[$field] ?? '';
        if (!is_string($value) || $value === '') {
            return $this->error($field, 'This field is required.');
        }
        if (strlen($value) < 8 || strlen($value) > 72 || !preg_match('/[A-Za-z]/', $value) || !preg_match('/\d/', $value)) {
            return $this->error($field, 'Use 8 to 72 characters with at least one letter and one number.');
        }
        return $value;
    }

    /** Adds a custom error (for rules checked outside this class). */
    public function error(string $field, string $message): null
    {
        $this->errors[$field] ??= $message;
        return null;
    }

    public function errors(): array
    {
        return $this->errors;
    }

    /** Throws 422 if any field failed. */
    public function check(): void
    {
        if ($this->errors) {
            fail(422, 'invalid_field', 'Please correct the highlighted fields.', $this->errors);
        }
    }
}
