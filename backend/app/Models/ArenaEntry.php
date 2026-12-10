<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Combat\Strategy;

/**
 * One gladiator of a school's lineup in an open arena request (slot = position in the lineup).
 */
final readonly class ArenaEntry
{
    public function __construct(
        public int $requestId,
        public int $schoolId,
        public int $gladiatorId,
        public Strategy $strategy,
        public bool $ready,
        public int $slot = 0,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['request_id'],
            (int) $row['school_id'],
            (int) $row['gladiator_id'],
            Strategy::from((string) $row['strategy']),
            (bool) $row['ready'],
            (int) ($row['slot'] ?? 0),
        );
    }
}
