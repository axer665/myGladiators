<?php

declare(strict_types=1);

namespace App\Domain\Combat;

final readonly class BattleResult
{
    public const string WIN = 'win';
    public const string DRAW = 'draw';

    /**
     * @param list<int> $finalHealth health per fighter index after the fight
     * @param array<string, mixed> $log the full event log (schema version 1)
     */
    public function __construct(
        public string $outcome,
        public ?int $winnerSide,
        public int $ticks,
        public array $finalHealth,
        public array $log,
    ) {
    }
}
