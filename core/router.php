<?php
/**
 * Minimal router. Routes are registered in api/routes.php:
 *
 *   $router->get('/requests/{reference}', 'requests_show');
 *   $router->patch('/requests/{id:int}/status', 'requests_change_status');
 *
 * {name} matches one path segment; {name:int} matches digits and is passed as int.
 * The handler receives the path parameters as an array and returns data (200) or a Response.
 */
declare(strict_types=1);

final class Router
{
    /** @var array<int, array{method:string, regex:string, params:array, ints:array, handler:callable}> */
    private array $routes = [];

    public function get(string $path, callable|string $handler): void    { $this->add('GET', $path, $handler); }
    public function post(string $path, callable|string $handler): void   { $this->add('POST', $path, $handler); }
    public function patch(string $path, callable|string $handler): void  { $this->add('PATCH', $path, $handler); }
    public function delete(string $path, callable|string $handler): void { $this->add('DELETE', $path, $handler); }

    public function add(string $method, string $path, callable|string $handler): void
    {
        $params = [];
        $ints = [];
        $regex = preg_replace_callback('/\{(\w+)(:int)?\}/', function ($m) use (&$params, &$ints) {
            $params[] = $m[1];
            if (!empty($m[2])) {
                $ints[] = $m[1];
                return '(\d+)';
            }
            return '([^/]+)';
        }, rtrim($path, '/') ?: '/');

        $this->routes[] = [
            'method'  => $method,
            'regex'   => '#^' . $regex . '$#',
            'params'  => $params,
            'ints'    => $ints,
            'handler' => $handler,
        ];
    }

    /**
     * Finds the handler for a method and path.
     * @return array{0: callable|string, 1: array} handler and path params
     * Throws 404 when no path matches, 405 when the path matches with another method.
     */
    public function match(string $method, string $path): array
    {
        $path = '/' . trim($path, '/');
        $allowed = [];
        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $path, $m)) {
                continue;
            }
            if ($route['method'] !== $method) {
                $allowed[] = $route['method'];
                continue;
            }
            $args = [];
            foreach ($route['params'] as $i => $name) {
                $value = rawurldecode($m[$i + 1]);
                $args[$name] = in_array($name, $route['ints'], true) ? (int) $value : $value;
            }
            return [$route['handler'], $args];
        }
        if ($allowed) {
            fail(405, 'method_not_allowed', 'This action is not supported here.');
        }
        fail(404, 'not_found', 'The requested resource was not found.');
    }

    /** Runs the matched handler and normalizes its result into a Response. */
    public function dispatch(string $method, string $path): Response
    {
        [$handler, $args] = $this->match($method, $path);
        $result = $handler($args);
        return $result instanceof Response ? $result : new Response(200, $result);
    }
}

/**
 * Extracts the API path from the request URI: everything after the first "/api" segment.
 *   /api/requests/5            -> /requests/5
 *   /lumbo-sys/public/api/me   -> /me
 */
function api_path(string $uri): string
{
    $path = (string) parse_url($uri, PHP_URL_PATH);
    $pos = strpos($path, '/api/');
    if ($pos === false) {
        return str_ends_with($path, '/api') ? '/' : $path;
    }
    return '/' . ltrim(substr($path, $pos + 4), '/');
}
