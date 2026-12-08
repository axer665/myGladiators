<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

use RuntimeException;

/**
 * A game rule forbids the requested action (not enough coins, barracks full, ...).
 * Thrown by services; the error handler turns it into HTTP 409 with the error code.
 * The message must be safe to show to the player.
 */
final class BusinessRuleException extends RuntimeException
{
    public function __construct(private readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
