<?php

declare(strict_types=1);

namespace App\Core;

use DateTimeImmutable;

/**
 * Source of the current time. Injected wherever game rules depend on time,
 * so tests can control it.
 */
interface Clock
{
    /** Current time in UTC. */
    public function now(): DateTimeImmutable;
}
