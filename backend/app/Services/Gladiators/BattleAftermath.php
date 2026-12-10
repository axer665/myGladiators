<?php

declare(strict_types=1);

namespace App\Services\Gladiators;

use App\Domain\Combat\BattleResult;
use App\Domain\Gladiators\InjuryCatalog;
use App\Models\Gladiator;
use App\Repositories\GladiatorRepository;
use App\Repositories\InjuryRepository;
use DateTimeImmutable;

/**
 * Writes a fought battle back to its gladiators (D-63): injuries from the log are stored, maximum health drops by
 * their penalties, and current health is the health left after the fight, capped at the new maximum.
 * Runs inside the caller's battle transaction, with the gladiator rows already locked.
 */
final readonly class BattleAftermath
{
    public function __construct(
        private GladiatorRepository $gladiators,
        private InjuryRepository $injuries,
        private InjuryCatalog $catalog,
    ) {
    }

    /**
     * @param list<Gladiator> $fighters the gladiators as they entered the battle
     * @return array<int, int> stored current health by gladiator id
     */
    public function apply(BattleResult $result, int $battleId, array $fighters, DateTimeImmutable $now): array
    {
        $healthAfter = $result->healthByGladiator();
        $injuries = $result->injuriesByGladiator();
        $stored = [];
        foreach ($fighters as $gladiator) {
            $penalty = $gladiator->injuryPenalty;
            foreach ($injuries[$gladiator->id] ?? [] as $injury) {
                $applied = $this->catalog->applicablePenalty($injury['penalty'], $gladiator->baseMaxHealth, $penalty);
                $this->injuries->add($gladiator->id, $battleId, $injury['injury'], $injury['part'], $applied, $now);
                $penalty += $applied;
            }
            $health = min($healthAfter[$gladiator->id], $gladiator->baseMaxHealth - $penalty);
            $this->gladiators->updateHealthAndPenalty($gladiator->id, $health, $penalty, $now);
            $stored[$gladiator->id] = $health;
        }

        return $stored;
    }
}
