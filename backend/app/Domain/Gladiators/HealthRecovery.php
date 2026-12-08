<?php

declare(strict_types=1);

namespace App\Domain\Gladiators;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * D-39: natural recovery of current health over real time (provisional rate in balance.php).
 * Computed on read from the time the stored value was written, so no background job is needed.
 */
final readonly class HealthRecovery
{
    public function __construct(private int $perHour)
    {
        if ($perHour < 0) {
            throw new InvalidArgumentException('Recovery per hour cannot be negative.');
        }
    }

    public function current(int $stored, int $max, DateTimeImmutable $since, DateTimeImmutable $now): int
    {
        $seconds = max(0, $now->getTimestamp() - $since->getTimestamp());

        return min($max, $stored + intdiv($seconds * $this->perHour, 3600));
    }
}
