<?php

declare(strict_types=1);

namespace App\Core\Routing;

use App\Core\Exceptions\HttpException;

/**
 * Registers routes and matches a method + path to one of them.
 * Contains no business logic and no SQL.
 */
final class Router
{
    /** @var list<Route> */
    private array $routes = [];

    private string $prefix = '';

    /** @var list<string> */
    private array $groupMiddleware = [];

    /**
     * @param array{0: class-string, 1: string}|\Closure $handler
     */
    public function get(string $pattern, array|\Closure $handler): Route
    {
        return $this->add('GET', $pattern, $handler);
    }

    /**
     * @param array{0: class-string, 1: string}|\Closure $handler
     */
    public function post(string $pattern, array|\Closure $handler): Route
    {
        return $this->add('POST', $pattern, $handler);
    }

    /**
     * Routes registered inside $callback share the prefix and middleware.
     * Groups can be nested.
     *
     * @param list<string> $middleware
     * @param callable(Router): void $callback
     */
    public function group(string $prefix, array $middleware, callable $callback): void
    {
        $previousPrefix = $this->prefix;
        $previousMiddleware = $this->groupMiddleware;

        $this->prefix = $previousPrefix . $prefix;
        $this->groupMiddleware = [...$previousMiddleware, ...$middleware];

        try {
            $callback($this);
        } finally {
            $this->prefix = $previousPrefix;
            $this->groupMiddleware = $previousMiddleware;
        }
    }

    /**
     * @throws HttpException 404 when no route matches the path, 405 when only other methods match
     */
    public function match(string $method, string $path): RouteMatch
    {
        $method = strtoupper($method);
        $lookupMethod = $method === 'HEAD' ? 'GET' : $method;
        $allowed = [];

        foreach ($this->routes as $route) {
            $params = $route->matchPath($path);
            if ($params === null) {
                continue;
            }

            if ($route->method() === $lookupMethod) {
                return new RouteMatch($route, $params);
            }

            $allowed[$route->method()] = true;
        }

        if ($allowed !== []) {
            if (isset($allowed['GET'])) {
                $allowed['HEAD'] = true;
            }
            throw HttpException::methodNotAllowed(array_keys($allowed));
        }

        throw HttpException::notFound();
    }

    /**
     * @return list<Route>
     */
    public function routes(): array
    {
        return $this->routes;
    }

    /**
     * @param array{0: class-string, 1: string}|\Closure $handler
     */
    private function add(string $method, string $pattern, array|\Closure $handler): Route
    {
        $fullPattern = $this->prefix . $pattern;
        if ($fullPattern !== '/') {
            $fullPattern = rtrim($fullPattern, '/');
        }

        $route = new Route($method, $fullPattern, $handler, $this->groupMiddleware);
        $this->routes[] = $route;

        return $route;
    }
}
