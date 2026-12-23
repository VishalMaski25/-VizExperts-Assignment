<?php

declare(strict_types=1);

namespace App\Support;

final class Router
{
    /** @var array<int, array{method: string, pattern: string, handler: callable}> */
    private array $routes = [];

    public function add(string $method, string $pathPattern, callable $handler): void
    {
        $regex = preg_replace('#\{([a-zA-Z_][a-zA-Z0-9_]*)\}#', '(?P<$1>[^/]+)', $pathPattern);
        $this->routes[] = [
            'method' => strtoupper($method),
            'pattern' => '#^' . $regex . '$#',
            'handler' => $handler,
        ];
    }

    public function get(string $pathPattern, callable $handler): void
    {
        $this->add('GET', $pathPattern, $handler);
    }

    public function post(string $pathPattern, callable $handler): void
    {
        $this->add('POST', $pathPattern, $handler);
    }

    public function delete(string $pathPattern, callable $handler): void
    {
        $this->add('DELETE', $pathPattern, $handler);
    }

    public function dispatch(string $method, string $path): mixed
    {
        $method = strtoupper($method);
        $path = '/' . trim($path, '/');
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }

        $matchedPath = false;

        foreach ($this->routes as $route) {
            if (!preg_match($route['pattern'], $path, $matches)) {
                continue;
            }
            $matchedPath = true;
            if ($route['method'] !== $method) {
                continue;
            }

            $params = [];
            foreach ($matches as $key => $value) {
                if (is_string($key)) {
                    $params[$key] = $value;
                }
            }

            return ($route['handler'])($params);
        }

        if ($matchedPath) {
            throw new HttpException(405, 'Method not allowed', 'METHOD_NOT_ALLOWED');
        }

        throw new HttpException(404, 'Endpoint not found', 'NOT_FOUND');
    }
}
