<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

use RuntimeException;

/**
 * An error whose message is safe to show to the client.
 */
class HttpException extends RuntimeException
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        private readonly int $status,
        string $message,
        private readonly string $errorCode,
        private readonly array $headers = [],
    ) {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    public static function badRequest(string $message = 'The request is malformed.'): self
    {
        return new self(400, $message, 'bad_request');
    }

    public static function unauthorized(): self
    {
        return new self(401, 'You must be logged in.', 'unauthenticated');
    }

    public static function forbidden(string $message = 'You do not have access to this resource.'): self
    {
        return new self(403, $message, 'forbidden');
    }

    public static function csrfMismatch(): self
    {
        return new self(
            403,
            'Your session has expired or the form is out of date. Reload the page and try again.',
            'csrf_token_mismatch',
        );
    }

    public static function notFound(string $message = 'Not found.'): self
    {
        return new self(404, $message, 'not_found');
    }

    /**
     * @param list<string> $allowed
     */
    public static function methodNotAllowed(array $allowed): self
    {
        return new self(405, 'Method not allowed.', 'method_not_allowed', ['Allow' => implode(', ', $allowed)]);
    }
}
