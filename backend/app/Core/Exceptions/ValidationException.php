<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

use RuntimeException;

/**
 * Input failed validation. Field messages are safe to show to the user.
 */
final class ValidationException extends RuntimeException
{
    /**
     * @param array<string, string> $errors field name => message
     */
    public function __construct(private readonly array $errors, string $message = 'The submitted data is invalid.')
    {
        parent::__construct($message);
    }

    /**
     * @return array<string, string>
     */
    public function errors(): array
    {
        return $this->errors;
    }
}
