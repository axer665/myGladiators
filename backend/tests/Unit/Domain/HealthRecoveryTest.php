<?php

declare(strict_types=1);

namespace Tests\Unit\Domain;

use App\Domain\Gladiators\HealthRecovery;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class HealthRecoveryTest extends TestCase
{
    public function testRecoversTenPerHourUpToTheMaximum(): void
    {
        $recovery = new HealthRecovery(10);
        $since = new DateTimeImmutable('2026-12-08 10:00:00Z');

        self::assertSame(20, $recovery->current(20, 100, $since, $since));
        self::assertSame(20, $recovery->current(20, 100, $since, $since->modify('+5 minutes')));
        self::assertSame(21, $recovery->current(20, 100, $since, $since->modify('+6 minutes')));
        self::assertSame(45, $recovery->current(20, 100, $since, $since->modify('+2 hours +30 minutes')));
        self::assertSame(100, $recovery->current(20, 100, $since, $since->modify('+3 days')));
        self::assertSame(20, $recovery->current(20, 100, $since, $since->modify('-1 hour')), 'clock skew never lowers health');
    }
}
