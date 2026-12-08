<?php

declare(strict_types=1);

namespace App\Core\Routing;

use InvalidArgumentException;

/**
 * A single route: HTTP method + URI pattern + handler + middleware.
 *
 * Pattern syntax: literal segments and {name} placeholders, optionally with
 * a regex constraint: {id:\d+}. Constraints must not contain braces.
 */
final class Route
{
    private readonly string $regex;

    /** @var list<string> */
    private array $middleware;

    /**
     * @param array{0: class-string, 1: string}|\Closure $handler
     * @param list<string> $middleware middleware class names
     */
    public function __construct(
        private readonly string $method,
        private readonly string $pattern,
        private readonly array|\Closure $handler,
        array $middleware = [],
    ) {
        $this->middleware = $middleware;
        $this->regex = self::compile($pattern);
    }

    public function method(): string
    {
        return $this->method;
    }

    public function pattern(): string
    {
        return $this->pattern;
    }

    /**
     * @return array{0: class-string, 1: string}|\Closure
     */
    public function handler(): array|\Closure
    {
        return $this->handler;
    }

    /**
     * @return list<string>
     */
    public function middleware(): array
    {
        return $this->middleware;
    }

    /**
     * Adds middleware that runs only for this route (after group middleware).
     */
    public function with(string ...$middleware): self
    {
        array_push($this->middleware, ...$middleware);

        return $this;
    }

    /**
     * @return array<string, string>|null path parameters, or null if the path does not match
     */
    public function matchPath(string $path): ?array
    {
        if (preg_match($this->regex, $path, $matches) !== 1) {
            return null;
        }

        $params = [];
        foreach ($matches as $key => $value) {
            if (is_string($key)) {
                $params[$key] = rawurldecode($value);
            }
        }

        return $params;
    }

    private static function compile(string $pattern): string
    {
        $result = preg_match_all(
            '/\{([A-Za-z_][A-Za-z0-9_]*)(?::([^{}]+))?\}/',
            $pattern,
            $matches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE,
        );
        if ($result === false) {
            throw new InvalidArgumentException("Invalid route pattern: {$pattern}");
        }

        $regex = '';
        $offset = 0;
        $seen = [];
        foreach ($matches as $match) {
            [$placeholder, $position] = $match[0];
            $name = $match[1][0];

            if (isset($seen[$name])) {
                throw new InvalidArgumentException("Duplicate route parameter {$name} in {$pattern}");
            }
            $seen[$name] = true;

            $hasConstraint = isset($match[2]) && $match[2][1] !== -1 && $match[2][0] !== '';
            $constraint = $hasConstraint ? $match[2][0] : '[^/]+';

            $regex .= preg_quote(substr($pattern, $offset, $position - $offset), '#');
            $regex .= '(?P<' . $name . '>' . $constraint . ')';
            $offset = $position + strlen($placeholder);
        }
        $regex .= preg_quote(substr($pattern, $offset), '#');

        return '#^' . $regex . '$#';
    }
}
