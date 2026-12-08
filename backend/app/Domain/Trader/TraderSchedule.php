<?php

declare(strict_types=1);

namespace App\Domain\Trader;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Fixed batch slots aligned to midnight UTC (D-24). With 3-hour batches the
 * slots start at 00:00, 03:00, 06:00, ... UTC. Unsold offers expire with their slot.
 */
final readonly class TraderSchedule
{
    private int $batchSeconds;

    public function __construct(int $batchHours)
    {
        if ($batchHours < 1 || 24 % $batchHours !== 0) {
            throw new InvalidArgumentException('batchHours must divide 24.');
        }
        $this->batchSeconds = $batchHours * 3600;
    }

    public function batchStart(DateTimeImmutable $now): DateTimeImmutable
    {
        $timestamp = $now->getTimestamp();
        $start = intdiv($timestamp, $this->batchSeconds) * $this->batchSeconds;

        return (new DateTimeImmutable('@' . $start))->setTimezone(new DateTimeZone('UTC'));
    }

    public function nextBatchStart(DateTimeImmutable $now): DateTimeImmutable
    {
        return $this->batchStart($now)->modify('+' . $this->batchSeconds . ' seconds');
    }
}
