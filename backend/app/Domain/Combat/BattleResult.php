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
     * @param list<list<array{int, int}>>|null $trace server positions [x, y] per fighter after every tick (tests only)
     */
    public function __construct(
        public string $outcome,
        public ?int $winnerSide,
        public int $ticks,
        public array $finalHealth,
        public array $log,
        public ?array $trace = null,
    ) {
    }

    /**
     * @return array<int, int> health after the battle, by gladiator id
     */
    public function healthByGladiator(): array
    {
        $health = [];
        foreach ($this->log['fighters'] as $fighter) {
            $health[(int) $fighter['gladiatorId']] = $this->finalHealth[$fighter['index']];
        }

        return $health;
    }
}
