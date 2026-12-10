<?php

declare(strict_types=1);

namespace App\Services\Arena;

use App\Models\ArenaEntry;
use App\Models\ArenaRequest;
use App\Models\Gladiator;

/**
 * A request with both sides' lineups, as seen by one school.
 */
final readonly class ArenaRequestView
{
    /**
     * @param int $teamSize gladiators each school enters (format)
     * @param array<int, list<array{entry: ArenaEntry, gladiator: Gladiator}>> $lineups keyed by side, in slot order
     */
    public function __construct(
        public ArenaRequest $request,
        public ?int $viewerSide,
        public int $teamSize,
        public array $lineups,
        public ?int $battleId,
    ) {
    }
}
