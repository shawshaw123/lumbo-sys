<?php
/**
 * Front controller for every /api/* request.
 * public/api/index.php forwards here; Apache rewrites /api/anything to that file.
 *
 * Flow for each request: start session -> match route -> handler (checks role, validates,
 * queries, audits) -> JSON. Any ApiException becomes its JSON error; anything else is logged
 * and returned as a generic 500.
 */
declare(strict_types=1);

require_once __DIR__ . '/../core/bootstrap.php';

/** Builds the router with all routes. Kept as a function so tests can reuse it. */
function api_router(): Router
{
    $router = new Router();
    require __DIR__ . '/routes.php';
    return $router;
}

/** Handles one HTTP request and returns the response to send. */
function api_handle(string $method, string $uri): Response
{
    try {
        return api_router()->dispatch($method, api_path($uri));
    } catch (ApiException $e) {
        if ($e->status >= 500) {
            log_error("API error {$e->error}: {$e->getMessage()}", $e);
        }
        return new Response($e->status, $e->toArray());
    } catch (Throwable $e) {
        log_error('Unhandled exception', $e);
        $body = ['error' => 'server_error', 'message' => 'Something went wrong. Please try again later.'];
        if (config('app.env') === 'development') {
            $body['debug'] = $e::class . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
        }
        return new Response(500, $body);
    }
}

if (PHP_SAPI !== 'cli') {
    session_boot();
    $response = api_handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/');
    if ($response->body instanceof Closure) {
        // Streaming responses (file downloads) send their own headers and body.
        ($response->body)();
    } else {
        send_json($response->status, $response->body, $response->headers);
    }
}
