<?php
/**
 * Router for PHP's built-in web server, so the app runs without an Apache virtual host:
 *
 *   php -S localhost:8000 -t public tools/devserver.php
 *
 * /api/* goes to the front controller; everything else is served from public/ as-is.
 */
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/api' || str_starts_with($path, '/api/')) {
    require __DIR__ . '/../api/index.php';
    return true;
}
return false; // let the built-in server serve the static file
