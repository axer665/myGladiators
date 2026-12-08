<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Exceptions\HttpException;
use JsonException;

/**
 * Immutable view of an HTTP request, plus mutable attributes
 * (route parameters, authenticated user) set during dispatch.
 */
final class Request
{
    /** @var array<string, mixed> */
    private array $attributes = [];

    /** @var array<string, mixed>|null */
    private ?array $parsedBody = null;

    /** @var array<string, string> lower-cased header name => value */
    private readonly array $headers;

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $formBody already-decoded form fields ($_POST)
     * @param array<string, string> $headers
     */
    public function __construct(
        private readonly string $method,
        private readonly string $path,
        private readonly array $query = [],
        private readonly array $formBody = [],
        array $headers = [],
        private readonly string $rawBody = '',
    ) {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalized[strtolower($name)] = $value;
        }
        $this->headers = $normalized;
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $headers[str_replace('_', '-', substr($key, 5))] = (string) $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['Content-Type'] = (string) $_SERVER['CONTENT_TYPE'];
        }

        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH);

        $rawBody = file_get_contents('php://input');

        return new self(
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            self::normalizePath(is_string($path) ? $path : '/'),
            $_GET,
            $_POST,
            $headers,
            $rawBody === false ? '' : $rawBody,
        );
    }

    /**
     * Builds a request without PHP globals (used by tests and internal calls).
     *
     * @param array<string, mixed> $body sent as JSON if the Content-Type header is JSON, else as form fields
     * @param array<string, string> $headers
     */
    public static function create(string $method, string $uri, array $body = [], array $headers = []): self
    {
        $path = parse_url($uri, PHP_URL_PATH);
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);

        $isJson = false;
        foreach ($headers as $name => $value) {
            if (strtolower($name) === 'content-type' && str_contains(strtolower($value), 'application/json')) {
                $isJson = true;
            }
        }

        return new self(
            strtoupper($method),
            self::normalizePath(is_string($path) ? $path : '/'),
            $query,
            $isJson ? [] : $body,
            $headers,
            $isJson ? json_encode($body, JSON_THROW_ON_ERROR) : '',
        );
    }

    /**
     * Collapses duplicate slashes and removes the trailing slash (except for "/").
     */
    public static function normalizePath(string $path): string
    {
        $path = '/' . trim((string) preg_replace('#/+#', '/', $path), '/');

        return $path;
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function allQuery(): array
    {
        return $this->query;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function isJson(): bool
    {
        return str_contains(strtolower($this->header('Content-Type', '')), 'application/json');
    }

    /**
     * True for API requests, which receive JSON errors instead of HTML pages.
     */
    public function wantsJson(): bool
    {
        return $this->path === '/api'
            || str_starts_with($this->path, '/api/')
            || str_contains(strtolower($this->header('Accept', '')), 'application/json');
    }

    /**
     * Request body: decoded JSON for JSON requests, form fields otherwise.
     *
     * @return array<string, mixed>
     * @throws HttpException 400 when the JSON body is invalid or not an object
     */
    public function body(): array
    {
        if ($this->parsedBody !== null) {
            return $this->parsedBody;
        }

        if (!$this->isJson()) {
            return $this->parsedBody = $this->formBody;
        }

        if (trim($this->rawBody) === '') {
            return $this->parsedBody = [];
        }

        try {
            $decoded = json_decode($this->rawBody, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw HttpException::badRequest('The request body is not valid JSON.');
        }

        if (!is_array($decoded) || (array_is_list($decoded) && $decoded !== [])) {
            throw HttpException::badRequest('The request body must be a JSON object.');
        }

        return $this->parsedBody = $decoded;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body()[$key] ?? $default;
    }

    /**
     * Returns a body field as a string, or '' when it is missing or not a scalar.
     */
    public function string(string $key): string
    {
        $value = $this->input($key);

        return is_scalar($value) ? (string) $value : '';
    }

    public function setAttribute(string $name, mixed $value): void
    {
        $this->attributes[$name] = $value;
    }

    public function attribute(string $name, mixed $default = null): mixed
    {
        return $this->attributes[$name] ?? $default;
    }

    /**
     * A path parameter extracted by the router, e.g. {id}.
     */
    public function param(string $name): ?string
    {
        $params = $this->attributes['route_params'] ?? [];

        return isset($params[$name]) ? (string) $params[$name] : null;
    }
}
