<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\School;

use App\Domain\School\DoctorProcedures;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

final class DoctorProceduresTest extends TestCase
{
    private static function procedures(): DoctorProcedures
    {
        $doctor = (require dirname(__DIR__, 4) . '/config/balance.php')['doctor'];

        return new DoctorProcedures($doctor['procedures_by_level'], $doctor['regeneration_minutes']);
    }

    private static function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable("2026-12-08 {$time}", new DateTimeZone('UTC'));
    }

    public function testCapacityIsOneProcedurePerLevelUpToTen(): void
    {
        foreach (range(1, 10) as $level) {
            $status = self::procedures()->status($level, [], self::at('10:00'));
            self::assertSame([$level, $level, null], [$status['capacity'], $status['available'], $status['nextAt']], "level {$level}");
        }
        $this->expectException(\InvalidArgumentException::class);
        self::procedures()->capacity(11);
    }

    public function testAUsedProcedureComesBackExactlyOneHourLater(): void
    {
        $p = self::procedures();
        $used = [self::at('10:00')];
        self::assertSame(0, $p->status(1, $used, self::at('10:00'))['available'], 'consumed at once');
        self::assertEquals(self::at('11:00'), $p->status(1, $used, self::at('10:00'))['nextAt']);
        self::assertSame(0, $p->status(1, $used, self::at('10:59:59'))['available']);
        self::assertSame(1, $p->status(1, $used, self::at('11:00'))['available']);
        self::assertNull($p->status(1, $used, self::at('11:00'))['nextAt']);
    }

    public function testEveryProcedureHasItsOwnTimer(): void
    {
        $p = self::procedures();
        $used = [self::at('10:00'), self::at('10:20'), self::at('10:45')];
        $expected = ['10:30' => [0, '11:00'], '11:00' => [1, '11:20'], '11:19' => [1, '11:20'], '11:20' => [2, '11:45'], '11:45' => [3, null]];
        foreach ($expected as $time => [$available, $next]) {
            $status = $p->status(3, $used, self::at($time));
            self::assertSame($available, $status['available'], $time);
            self::assertEquals($next === null ? null : self::at($next), $status['nextAt'], $time);
        }
        self::assertEquals([self::at('11:20'), self::at('11:45')], $p->status(3, $used, self::at('11:00'))['regenerating']);
    }

    public function testRegenerationNeedsNobodyOnlineAndNothingAccumulatesAtFullCapacity(): void
    {
        $p = self::procedures();
        // Nothing is stored but when procedures were used: a week later everything is back, computed from the times.
        self::assertSame(2, $p->status(2, [self::at('10:00'), self::at('10:01')], self::at('10:00')->modify('+7 days'))['available']);

        // Idle at full capacity for a day: using one now still takes a full hour to come back.
        $later = self::at('10:00')->modify('+1 day');
        $status = $p->status(2, [self::at('10:00'), $later], $later->modify('+30 minutes'));
        self::assertSame(1, $status['available']);
        self::assertEquals($later->modify('+1 hour'), $status['nextAt']);
    }

    public function testAnUpgradeAddsProceduresWithoutResettingRunningTimers(): void
    {
        $p = self::procedures();
        $used = [self::at('10:00'), self::at('10:30')];
        $before = $p->status(2, $used, self::at('10:40'));
        $after = $p->status(3, $used, self::at('10:40'));
        self::assertSame([0, 1], [$before['available'], $after['available']]);
        self::assertEquals($before['regenerating'], $after['regenerating'], 'the same timers keep running');
        self::assertEquals(self::at('11:00'), $after['nextAt']);
        self::assertSame(3, $p->status(3, $used, self::at('11:30'))['available']);
    }
}
