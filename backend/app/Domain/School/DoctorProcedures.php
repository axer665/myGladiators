<?php

declare(strict_types=1);

namespace App\Domain\School;

use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Doctor treatment procedures (D-64). The level sets how many procedures exist; each used procedure comes back
 * exactly `regeneration_minutes` after it was used, on its own timer. Nothing is stored but the moments procedures
 * were used, so procedures regenerate while the player is offline, no time accumulates at full capacity, and an
 * upgrade adds procedures without touching running timers.
 */
final readonly class DoctorProcedures
{
    /**
     * @param array<int, int> $byLevel maximum procedures per building level
     */
    public function __construct(private array $byLevel, private int $regenerationMinutes)
    {
        if ($regenerationMinutes < 1 || $byLevel === []) {
            throw new InvalidArgumentException('Doctor procedures need levels and a regeneration time.');
        }
    }

    public function capacity(int $level): int
    {
        if (!isset($this->byLevel[$level])) {
            throw new InvalidArgumentException("Unknown doctor level {$level}.");
        }

        return $this->byLevel[$level];
    }

    /** Procedures used after this moment are still regenerating at $now. */
    public function windowStart(DateTimeImmutable $now): DateTimeImmutable
    {
        return $now->sub(new DateInterval("PT{$this->regenerationMinutes}M"));
    }

    /**
     * @param list<DateTimeImmutable> $usedAt when procedures were used (any order; older ones are ignored)
     * @return array{capacity: int, available: int, regenerating: list<DateTimeImmutable>, nextAt: DateTimeImmutable|null}
     *         regenerating = when each used procedure comes back, earliest first; nextAt = when one more is available
     */
    public function status(int $level, array $usedAt, DateTimeImmutable $now): array
    {
        $capacity = $this->capacity($level);
        $back = [];
        foreach ($usedAt as $used) {
            $returns = $used->add(new DateInterval("PT{$this->regenerationMinutes}M"));
            if ($returns > $now) {
                $back[] = $returns;
            }
        }
        sort($back);
        $available = max(0, $capacity - count($back));
        // With more procedures regenerating than the capacity (only after a level decrease), the next one becomes
        // available when the count drops below the capacity.
        $nextAt = $available < $capacity && $back !== [] ? $back[max(0, count($back) - $capacity)] : null;

        return ['capacity' => $capacity, 'available' => $available, 'regenerating' => $back, 'nextAt' => $nextAt];
    }
}
