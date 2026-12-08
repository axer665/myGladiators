<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

use RuntimeException;

/**
 * The resource does not exist, or it belongs to someone else (its existence is
 * not disclosed). Thrown by services; the error handler turns it into HTTP 404.
 */
final class NotFoundException extends RuntimeException
{
}
