<?php
/**
 * File uploads (FR-06, FR-07, NFR-09).
 * Files are checked by their actual content type (not the extension or the browser's claim),
 * limited to 5 MB, renamed to a random name, and stored in storage/uploads (outside public/).
 */
declare(strict_types=1);

const MIME_DOCUMENT = ['image/jpeg', 'image/png', 'application/pdf'];
const MIME_PHOTO    = ['image/jpeg', 'image/png'];

const MIME_EXTENSION = [
    'image/jpeg'      => 'jpg',
    'image/png'       => 'png',
    'application/pdf' => 'pdf',
];

/**
 * Validates one entry of $_FILES and returns its details without moving it.
 * Errors: 422 missing file, 413 too large, 415 unsupported type.
 *
 * @param array|null $file  one $_FILES entry: name, tmp_name, size, error
 * @param string     $field form field name, used in the error message
 * @return array{name:string, tmp_name:string, size:int, mime:string}
 */
function check_upload(?array $file, string $field, array $allowedMimes = MIME_DOCUMENT): array
{
    if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        fail(422, 'missing_requirement', 'A required file is missing.', [$field => 'Please attach this file.']);
    }
    $err = $file['error'] ?? UPLOAD_ERR_OK;
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        fail(413, 'file_too_large', 'The file is larger than 5 MB.', [$field => 'The file is larger than 5 MB.']);
    }
    if ($err !== UPLOAD_ERR_OK) {
        fail(422, 'upload_failed', 'The file could not be uploaded. Please try again.', [$field => 'Upload failed.']);
    }

    $max = (int) config('uploads.max_bytes', 5 * 1024 * 1024);
    $size = (int) filesize($file['tmp_name']);
    if ($size > $max) {
        fail(413, 'file_too_large', 'The file is larger than 5 MB.', [$field => 'The file is larger than 5 MB.']);
    }
    if ($size === 0) {
        fail(422, 'upload_failed', 'The file is empty.', [$field => 'The file is empty.']);
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: '';
    if (!in_array($mime, $allowedMimes, true)) {
        $allowed = implode(', ', array_map(fn($m) => strtoupper(MIME_EXTENSION[$m]), $allowedMimes));
        fail(415, 'unsupported_file_type', "Only $allowed files are accepted.", [$field => "Only $allowed files are accepted."]);
    }

    return [
        'name'     => mb_substr(basename((string) $file['name']), 0, 150),
        'tmp_name' => $file['tmp_name'],
        'size'     => $size,
        'mime'     => $mime,
    ];
}

/**
 * Moves a checked upload into storage/uploads under a random name.
 * Returns the stored file name (relative to the uploads folder) for the stored_path column.
 *
 * @param callable|null $mover for tests; defaults to move_uploaded_file
 */
function store_upload(array $checked, ?callable $mover = null): string
{
    $dir = upload_dir();
    $stored = bin2hex(random_bytes(16)) . '.' . MIME_EXTENSION[$checked['mime']];
    $mover ??= config('uploads.mover', 'move_uploaded_file');   // tests set 'rename'
    if (!$mover($checked['tmp_name'], $dir . '/' . $stored)) {
        fail(500, 'storage_failed', 'The file could not be saved. Please contact the barangay office.');
    }
    return $stored;
}

/** Absolute path of a stored upload. Rejects anything that is not a plain stored file name. */
function upload_path(string $stored): string
{
    if (!preg_match('/^[a-f0-9]{32}\.(jpg|png|pdf)$/', $stored)) {
        throw new RuntimeException('Invalid stored file name.');
    }
    return upload_dir() . '/' . $stored;
}

function upload_dir(): string
{
    $dir = (string) config('paths.uploads', APP_ROOT . '/storage/uploads');
    if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
        throw new RuntimeException("Cannot create upload folder $dir");
    }
    return rtrim($dir, '/\\');
}

/**
 * Turns a multi-file $_FILES entry (name="attachments[valid_id]") into a list keyed by the inner name.
 * @return array<string, array>
 */
function normalize_files(?array $entry): array
{
    if ($entry === null || !is_array($entry['name'] ?? null)) {
        return [];
    }
    $out = [];
    foreach ($entry['name'] as $key => $_) {
        $out[$key] = [
            'name'     => $entry['name'][$key],
            'type'     => $entry['type'][$key] ?? '',
            'tmp_name' => $entry['tmp_name'][$key],
            'error'    => $entry['error'][$key],
            'size'     => $entry['size'][$key],
        ];
    }
    return $out;
}
