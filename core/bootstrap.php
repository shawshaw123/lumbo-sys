<?php
/**
 * Loads configuration and the core helpers. Every entry point (API, CLI tools, tests) requires this first.
 */
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/response.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/log.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/validate.php';
require_once __DIR__ . '/upload.php';
require_once __DIR__ . '/router.php';
require_once __DIR__ . '/backup.php';

date_default_timezone_set(config('app.timezone', 'Asia/Manila'));
