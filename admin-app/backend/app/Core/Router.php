<?php
/**
 * Router: maps URLs to controller methods.
 *
 *   $router->get('/products/{handle}', [ProductController::class, 'show']);
 *   $router->post('/cart/add.js', [CartController::class, 'add']);
 *
 * {name} matches one URL segment. Values arrive as an array: ['handle' => 'abc'].
 * URLs match Shopify's, so old links and search rankings keep working.
 */

declare(strict_types=1);

namespace App\Core;

final class Router
{
    /** @var array<string, array<int, array{regex:string, handler:mixed}>> */
    private array $routes = ['GET' => [], 'POST' => []];

    public function get(string $pattern, callable|array $handler): void
    {
        $this->add('GET', $pattern, $handler);
    }

    public function post(string $pattern, callable|array $handler): void
    {
        $this->add('POST', $pattern, $handler);
    }

    private function add(string $method, string $pattern, callable|array $handler): void
    {
        $regex = preg_replace('#\{([a-zA-Z_][a-zA-Z0-9_]*)\}#', '(?P<$1>[^/]+)', $pattern);
        $this->routes[$method][] = [
            'regex'   => '#^' . $regex . '$#',
            'handler' => $handler,
        ];
    }

    /**
     * Find and run the handler. Returns false when no route matches (caller shows 404).
     */
    public function dispatch(string $method, string $path): bool
    {
        $method = strtoupper($method);
        if ($method === 'HEAD') {
            $method = 'GET';
        }

        // /products/abc/  ->  /products/abc  (but keep "/" as is)
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }
        $path = rawurldecode($path);

        foreach ($this->routes[$method] ?? [] as $route) {
            if (preg_match($route['regex'], $path, $m)) {
                $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
                $this->call($route['handler'], $params);
                return true;
            }
        }
        return false;
    }

    private function call(callable|array $handler, array $params): void
    {
        if (is_array($handler)) {
            [$class, $action] = $handler;
            $handler = [new $class(), $action];
        }
        $handler($params);
    }
}
