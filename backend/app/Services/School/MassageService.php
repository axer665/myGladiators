<?php

declare(strict_types=1);

namespace App\Services\School;

use App\Core\Clock;
use App\Core\Database;
use App\Core\Exceptions\BusinessRuleException;
use App\Core\Exceptions\NotFoundException;
use App\Domain\Gladiators\HealthRecovery;
use App\Domain\School\MassageRoom;
use App\Repositories\BuildingRepository;
use App\Repositories\GladiatorRepository;
use App\Repositories\InjuryRepository;
use App\Repositories\SchoolRepository;
use DateTimeImmutable;

/**
 * The massage room (D-65): the therapist spends energy to restore a gladiator's current health, instantly, up to the
 * gladiator's current maximum. It never removes injuries or raises maximum health (that is the doctor, D-64).
 */
final class MassageService
{
    public function __construct(
        private readonly Database $db,
        private readonly SchoolRepository $schools,
        private readonly BuildingRepository $buildings,
        private readonly GladiatorRepository $gladiators,
        private readonly InjuryRepository $injuries,
        private readonly MassageRoom $rules,
        private readonly HealthRecovery $recovery,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function overview(int $userId): array
    {
        $school = $this->schools->findByUserId($userId) ?? throw new NotFoundException('School not found.');

        return $this->view($school->id, $this->clock->now());
    }

    /**
     * Restores $health current health to one of the school's gladiators. Everything is recomputed on the server at
     * this moment: therapist energy (with regeneration), the gladiator's health (with natural recovery) and maximum
     * (with injuries), the cost from the current level. Energy and health are written in one transaction.
     *
     * Concurrency: the school row, then the massage room row, then the gladiator row are locked, so parallel
     * treatments run one after the other and each sees the energy and health the previous one left.
     *
     * @return array<string, mixed> the refreshed overview
     */
    public function heal(int $userId, int $gladiatorId, int $health): array
    {
        $now = $this->clock->now();
        $schoolId = $this->db->transaction(function () use ($userId, $gladiatorId, $health, $now): int {
            $school = $this->schools->findByUserIdForUpdate($userId) ?? throw new NotFoundException('School not found.');
            $room = $this->buildings->massageRoom($school->id, true);
            $gladiator = $this->gladiators->findActiveForUpdate($school->id, $gladiatorId)
                ?? throw new NotFoundException('Gladiator not found.');
            $gladiator = $gladiator->recoveredAt($this->recovery, $now);

            $missing = $gladiator->maxHealth() - $gladiator->currentHealth;
            if ($missing < 1) {
                throw new BusinessRuleException('full_health', "{$gladiator->name} is already at full health.");
            }
            if ($health > $missing) {
                throw new BusinessRuleException('too_much_healing', "{$gladiator->name} can recover at most {$missing} health.");
            }
            $energy = $this->rules->energyAt($room['level'], $room['energyMilli'], $room['energyAt'], $now);
            $cost = $this->rules->cost($room['level'], $health) * MassageRoom::MILLI;
            if ($energy < $cost) {
                throw new BusinessRuleException('not_enough_energy', 'The massage therapist does not have enough energy for that.');
            }

            $this->buildings->saveMasseurEnergy($school->id, $energy - $cost, $now);
            $this->gladiators->updateHealth($gladiator->id, $gladiator->currentHealth + $health, $now);

            return $school->id;
        });

        return $this->view($schoolId, $now);
    }

    /**
     * @return array<string, mixed>
     */
    private function view(int $schoolId, DateTimeImmutable $now): array
    {
        $room = $this->buildings->massageRoom($schoolId);
        $level = $room['level'];
        $energy = $this->rules->energyAt($level, $room['energyMilli'], $room['energyAt'], $now);

        $injuries = [];
        foreach ($this->injuries->activeForSchool($schoolId) as $injury) {
            $injuries[(int) $injury['gladiator_id']][] = $injury;
        }
        $needing = [];
        foreach ($this->gladiators->listActive($schoolId) as $gladiator) {
            $gladiator = $gladiator->recoveredAt($this->recovery, $now);
            if ($gladiator->currentHealth < $gladiator->maxHealth()) {
                $needing[] = ['gladiator' => $gladiator, 'injuries' => $injuries[$gladiator->id] ?? []];
            }
        }

        return [
            'now' => $now,
            'level' => $level,
            'energyMilli' => $energy,
            'maxEnergy' => $this->rules->maxEnergy($level),
            'energyPerHour' => $this->rules->energyPerHour($level),
            'efficiency' => $this->rules->efficiency($level),
            'msToNextPoint' => $this->rules->msToNextPoint($level, $energy),
            'gladiators' => $needing,
        ];
    }
}
