<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Clock;
use DateTimeImmutable;
use DateTimeZone;

final class FixedClock implements Clock
{
    private DateTimeImmutable $now;

    public function __construct(string $time = '2026-12-08 10:00:00')
    {
        $this->set($time);
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function set(string $time): void
    {
        $this->now = new DateTimeImmutable($time, new DateTimeZone('UTC'));
    }

    public function advance(string $modifier): void
    {
        $this->now = $this->now->modify($modifier);
    }
}
