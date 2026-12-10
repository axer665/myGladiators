<?php

declare(strict_types=1);

namespace App\Domain\School;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Massage room rules (D-65): therapist energy, its regeneration over real time, and the energy cost of healing.
 *
 * Energy is handled in thousandths ("milli") so partial progress toward the next whole point is never lost. Only the
 * stored value and its timestamp are persisted; regeneration since then is computed on read, so it continues while
 * the player is offline and nothing accumulates above the maximum.
 */
final readonly class MassageRoom
{
    public const int MILLI = 1000;

    /**
     * @param array<int, int> $maxEnergyByLevel
     * @param array<int, int> $healthPerEnergyByLevel
     * @param array<int, int> $energyPerHourByLevel
     */
    public function __construct(
        private array $maxEnergyByLevel,
        private array $healthPerEnergyByLevel,
        private array $energyPerHourByLevel,
    ) {
    }

    public function maxEnergy(int $level): int
    {
        return $this->byLevel($this->maxEnergyByLevel, $level);
    }

    /** Health restored per 1 energy. */
    public function efficiency(int $level): int
    {
        return $this->byLevel($this->healthPerEnergyByLevel, $level);
    }

    public function energyPerHour(int $level): int
    {
        return $this->byLevel($this->energyPerHourByLevel, $level);
    }

    /** energy_cost = ceil(health / efficiency). */
    public function cost(int $level, int $health): int
    {
        if ($health < 1) {
            throw new InvalidArgumentException('Healing must restore at least 1 health.');
        }

        return intdiv($health + $this->efficiency($level) - 1, $this->efficiency($level));
    }

    /** The most health the given energy pays for (whole energy points only). */
    public function affordableHealth(int $level, int $energyMilli): int
    {
        return intdiv($energyMilli, self::MILLI) * $this->efficiency($level);
    }

    /**
     * Current energy in thousandths. $storedMilli null = never used = full.
     */
    public function energyAt(int $level, ?int $storedMilli, ?DateTimeImmutable $storedAt, DateTimeImmutable $now): int
    {
        $max = $this->maxEnergy($level) * self::MILLI;
        if ($storedMilli === null || $storedAt === null) {
            return $max;
        }
        $elapsedMs = max(0, (int) (($now->format('U.u') - $storedAt->format('U.u')) * 1000));
        $gained = intdiv($this->energyPerHour($level) * self::MILLI * $elapsedMs, 3_600_000);

        return min($max, $storedMilli + $gained);
    }

    /**
     * Milliseconds until the next whole energy point (null when full).
     */
    public function msToNextPoint(int $level, int $energyMilli): ?int
    {
        if ($energyMilli >= $this->maxEnergy($level) * self::MILLI) {
            return null;
        }
        $missing = self::MILLI - $energyMilli % self::MILLI;

        return intdiv($missing * 3_600_000 + $this->energyPerHour($level) * self::MILLI - 1, $this->energyPerHour($level) * self::MILLI);
    }

    /**
     * @param array<int, int> $table
     */
    private function byLevel(array $table, int $level): int
    {
        if (!isset($table[$level])) {
            throw new InvalidArgumentException("Unknown massage room level {$level}.");
        }

        return $table[$level];
    }
}
