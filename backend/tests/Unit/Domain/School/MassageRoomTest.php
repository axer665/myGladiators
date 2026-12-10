<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\School;

use App\Domain\School\MassageRoom;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Massage room rules (D-65): healing efficiency per level, energy cost, regeneration over time.
 */
final class MassageRoomTest extends TestCase
{
    private function room(): MassageRoom
    {
        $balance = require dirname(__DIR__, 4) . '/config/balance.php';
        $config = $balance['massage_room'];

        return new MassageRoom($config['max_energy_by_level'], $config['health_per_energy_by_level'], $config['energy_per_hour_by_level']);
    }

    /** A room with a known regeneration rate, independent of the provisional balance values. */
    private function roomRegenerating(int $perHour): MassageRoom
    {
        return new MassageRoom([1 => 100], [1 => 1], [1 => $perHour]);
    }

    /** @return iterable<string, array{int, int}> */
    public static function efficiencyTable(): iterable
    {
        // The owner's table.
        foreach ([1 => 1, 2 => 1, 3 => 2, 4 => 2, 5 => 3, 6 => 3, 7 => 4, 8 => 4, 9 => 4, 10 => 5] as $level => $efficiency) {
            yield "level {$level}" => [$level, $efficiency];
        }
    }

    #[DataProvider('efficiencyTable')]
    public function testHealingEfficiencyAtEveryLevel(int $level, int $efficiency): void
    {
        self::assertSame($efficiency, $this->room()->efficiency($level));
        self::assertSame(100, $this->room()->maxEnergy($level), 'initial maximum energy');
    }

    public function testEnergyCostIsCeilOfHealthOverEfficiency(): void
    {
        $room = $this->room();
        // The owner's examples: 10 HP.
        self::assertSame([10, 5, 4, 3, 2], array_map(fn (int $level): int => $room->cost($level, 10), [1, 3, 5, 7, 10]));
        self::assertSame(1, $room->cost(10, 1), 'any healing costs at least 1');
        self::assertSame(1, $room->cost(10, 5));
        self::assertSame(2, $room->cost(10, 6));
        self::assertSame(34, $room->cost(5, 100));
        self::assertSame(15, $room->affordableHealth(5, 5_999), 'only whole energy points pay');
    }

    public function testHealingNothingIsNotAllowed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->room()->cost(1, 0);
    }

    public function testUnknownLevelsAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->room()->efficiency(11);
    }

    public function testEnergyRegeneratesFromElapsedTimeUpToTheMaximum(): void
    {
        $room = $this->roomRegenerating(20);
        $t = new DateTimeImmutable('2026-12-08 10:00:00');

        self::assertSame(100_000, $room->energyAt(1, null, null, $t), 'never used: full');
        self::assertSame(10_000, $room->energyAt(1, 10_000, $t, $t));
        self::assertSame(20_000, $room->energyAt(1, 10_000, $t, $t->modify('+30 minutes')), '20 per hour');
        self::assertSame(10_333, $room->energyAt(1, 10_000, $t, $t->modify('+1 minute')), 'progress toward the next point is kept');
        self::assertSame(100_000, $room->energyAt(1, 10_000, $t, $t->modify('+2 days')), 'nothing above the maximum');
        self::assertSame(10_000, $room->energyAt(1, 10_000, $t, $t->modify('-1 minute')), 'no negative time');
    }

    public function testTimeToTheNextPoint(): void
    {
        $room = $this->roomRegenerating(20);
        self::assertSame(180_000, $room->msToNextPoint(1, 10_000), '3 minutes per point at 20 per hour');
        self::assertSame(90_000, $room->msToNextPoint(1, 10_500));
        self::assertNull($room->msToNextPoint(1, 100_000));
    }

    public function testEveryLevelRegeneratesFasterThanTheOneBelow(): void
    {
        $room = $this->room();
        for ($level = 2; $level <= 10; $level++) {
            self::assertGreaterThan($room->energyPerHour($level - 1), $room->energyPerHour($level));
        }
    }
}
