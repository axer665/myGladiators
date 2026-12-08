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
     * @param array<int, array{entry: ArenaEntry, gladiator: Gladiator}> $lineups keyed by side
     */
    public function __construct(
        public ArenaRequest $request,
        public ?int $viewerSide,
        public array $lineups,
        public ?int $battleId,
    ) {
    }
}
