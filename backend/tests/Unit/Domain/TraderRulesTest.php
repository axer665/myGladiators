<?php

declare(strict_types=1);

namespace Tests\Unit\Domain;

use App\Domain\Gladiators\Traits;
use App\Domain\Trader\TraderRules;
use App\Domain\Trader\TraderSchedule;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class TraderRulesTest extends TestCase
{
    public function testBatchSlotsAreFixedThreeHourWindowsInUtc(): void
    {
        $schedule = new TraderSchedule(3);

        $cases = [
            '2026-12-08T00:00:00+00:00' => ['2026-12-08T00:00:00+00:00', '2026-12-08T03:00:00+00:00'],
            '2026-12-08T02:59:59+00:00' => ['2026-12-08T00:00:00+00:00', '2026-12-08T03:00:00+00:00'],
            '2026-12-08T03:00:00+00:00' => ['2026-12-08T03:00:00+00:00', '2026-12-08T06:00:00+00:00'],
            '2026-12-08T23:30:00+00:00' => ['2026-12-08T21:00:00+00:00', '2026-12-09T00:00:00+00:00'],
            // Another timezone: the slot is still aligned to UTC.
            '2026-12-08T05:30:00+03:00' => ['2026-12-08T00:00:00+00:00', '2026-12-08T03:00:00+00:00'],
        ];

        foreach ($cases as $now => [$start, $next]) {
            $time = new DateTimeImmutable($now);
            self::assertSame($start, $schedule->batchStart($time)->format(DATE_ATOM), $now);
            self::assertSame($next, $schedule->nextBatchStart($time)->format(DATE_ATOM), $now);
        }
    }

    public function testBatchHoursMustDivideTheDay(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TraderSchedule(5);
    }

    public function testOfferCountUsesHighestConfiguredLevelNotAbove(): void
    {
        $rules = new TraderRules([1 => 2, 3 => 4], 100, 1);

        self::assertSame(2, $rules->offerCount(1));
        self::assertSame(2, $rules->offerCount(2));
        self::assertSame(4, $rules->offerCount(3));
        self::assertSame(4, $rules->offerCount(9));
    }

    public function testOfferCountRequiresLevelOne(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TraderRules([2 => 3], 100, 1);
    }

    public function testStrongerGladiatorsCostMore(): void
    {
        $rules = new TraderRules([1 => 2], 100, 2);

        self::assertSame(100 + 2 * 40, $rules->price(new Traits(10, 10, 10, 10)));
        self::assertGreaterThan(
            $rules->price(new Traits(50, 50, 50, 50)),
            $rules->price(new Traits(60, 50, 50, 50)),
        );
    }
}
