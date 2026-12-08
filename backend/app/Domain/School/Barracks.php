<?php

declare(strict_types=1);

namespace App\Domain\School;

use InvalidArgumentException;

/**
 * Confirmed rule (docs/02 §2.2): level 1 holds 4 gladiators, each further level adds 2,
 * level 10 holds 22.
 */
final class Barracks
{
    public const int MIN_LEVEL = 1;
    public const int MAX_LEVEL = 10;

    public static function capacity(int $level): int
    {
        if ($level < self::MIN_LEVEL || $level > self::MAX_LEVEL) {
            throw new InvalidArgumentException("Barracks level must be 1–10, got {$level}.");
        }

        return 4 + 2 * ($level - 1);
    }
}
