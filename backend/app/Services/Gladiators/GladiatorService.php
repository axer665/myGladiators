<?php

declare(strict_types=1);

namespace App\Services\Gladiators;

use App\Core\Clock;
use App\Core\Database;
use App\Core\Exceptions\NotFoundException;
use App\Models\Gladiator;
use App\Models\School;
use App\Repositories\GladiatorRepository;
use App\Repositories\SchoolRepository;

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
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return list<Gladiator>
     */
    public function list(int $userId): array
    {
        return $this->gladiators->listActive($this->school($userId)->id);
    }

    public function get(int $userId, int $gladiatorId): Gladiator
    {
        return $this->gladiators->findActive($this->school($userId)->id, $gladiatorId)
            ?? throw new NotFoundException('Gladiator not found.');
    }

    /**
     * D-28: the gladiator leaves permanently and no coins are refunded.
     *
     * Rules still to add with later phases (nothing exists yet for them to check):
     *  - equipment returns to the school inventory (forge phase);
     *  - release is refused while the gladiator is committed to a match (arena phase).
     */
    public function release(int $userId, int $gladiatorId): void
    {
        $this->db->transaction(function () use ($userId, $gladiatorId): void {
            $school = $this->schools->findByUserIdForUpdate($userId) ?? throw new NotFoundException('School not found.');
            $gladiator = $this->gladiators->findActive($school->id, $gladiatorId)
                ?? throw new NotFoundException('Gladiator not found.');

            $this->gladiators->markReleased($gladiator->id, $this->clock->now());
        });
    }

    private function school(int $userId): School
    {
        return $this->schools->findByUserId($userId) ?? throw new NotFoundException('School not found.');
    }
}
