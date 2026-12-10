<?php

declare(strict_types=1);

namespace App\Services\Gladiators;

use App\Core\Clock;
use App\Core\Database;
use App\Core\Exceptions\BusinessRuleException;
use App\Core\Exceptions\NotFoundException;
use App\Domain\Gladiators\HealthRecovery;
use App\Models\Gladiator;
use App\Models\School;
use App\Repositories\ArenaRequestRepository;
use App\Repositories\GladiatorRepository;
use App\Repositories\SchoolRepository;
use App\Repositories\TournamentRepository;
use App\Services\Forge\EquipmentService;

/**
 * The player's roster. Every lookup is scoped to the current user's school:
 * another player's gladiator is reported as not found.
 */
final class GladiatorService
{
    public function __construct(
        private readonly Database $db,
        private readonly SchoolRepository $schools,
        private readonly GladiatorRepository $gladiators,
        private readonly ArenaRequestRepository $arenaRequests,
        private readonly HealthRecovery $recovery,
        private readonly Clock $clock,
        private readonly TournamentRepository $tournaments,
        private readonly EquipmentService $equipment,
    ) {
    }

    /**
     * @return list<Gladiator> with natural recovery applied (D-39)
     */
    public function list(int $userId): array
    {
        $now = $this->clock->now();

        return array_map(
            fn (Gladiator $g): Gladiator => $g->recoveredAt($this->recovery, $now),
            $this->gladiators->listActive($this->school($userId)->id),
        );
    }

    public function get(int $userId, int $gladiatorId): Gladiator
    {
        $gladiator = $this->gladiators->findActive($this->school($userId)->id, $gladiatorId)
            ?? throw new NotFoundException('Gladiator not found.');

        return $gladiator->recoveredAt($this->recovery, $this->clock->now());
    }

    /**
     * D-28: the gladiator leaves permanently and no coins are refunded.
     * Refused while the gladiator stands in an open arena request.
     *
     * Its forge set returns to the forge storage first, which needs a free slot (D-66); otherwise refused.
     */
    public function release(int $userId, int $gladiatorId): void
    {
        $this->db->transaction(function () use ($userId, $gladiatorId): void {
            $school = $this->schools->findByUserIdForUpdate($userId) ?? throw new NotFoundException('School not found.');
            $gladiator = $this->gladiators->findActiveForUpdate($school->id, $gladiatorId)
                ?? throw new NotFoundException('Gladiator not found.');
            if ($this->tournaments->lockingRegistration($gladiator->id) !== null) {
                throw new BusinessRuleException(
                    'gladiator_in_tournament',
                    "{$gladiator->name} is registered for a tournament and cannot leave until it is over.",
                );
            }
            if ($this->arenaRequests->requestOfGladiator($gladiator->id) !== null) {
                throw new BusinessRuleException(
                    'gladiator_in_arena',
                    "{$gladiator->name} is entered in an arena request. Leave or cancel that request first.",
                );
            }

            $this->equipment->returnOnRelease($school->id, $gladiator);
            $this->gladiators->markReleased($gladiator->id, $this->clock->now());
        });
    }

    private function school(int $userId): School
    {
        return $this->schools->findByUserId($userId) ?? throw new NotFoundException('School not found.');
    }
}
