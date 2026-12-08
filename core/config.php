<?php
/**
 * config('db.host') reads a value from config/config.php using dot notation.
 * config_set('db.name', 'x') overrides a value at runtime (used by tests).
 * Requires: config/config.php (copy of config/config.sample.php).
 */
declare(strict_types=1);

/** @internal Holds the loaded configuration array. */
function &config_store(): array
{
    static $config = null;
    if ($config === null) {
        $file = APP_ROOT . '/config/config.php';
        if (!is_file($file)) {
            throw new RuntimeException('Missing config/config.php. Copy config/config.sample.php and fill it in.');
        }
        $config = require $file;
    }
    return $config;
}

function config(string $key, mixed $default = null): mixed
{
    $value = config_store();
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }
    return $value;
}

function config_set(string $key, mixed $value): void
{
    $ref = &config_store();
    foreach (explode('.', $key) as $part) {
        if (!isset($ref[$part]) || !is_array($ref[$part])) {
            $ref[$part] = [];
        }
        $ref = &$ref[$part];
    }
    $ref = $value;
}
