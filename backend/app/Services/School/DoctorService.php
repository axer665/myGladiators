<?php

declare(strict_types=1);

namespace App\Services\School;

use App\Core\Clock;
use App\Core\Database;
use App\Core\Exceptions\BusinessRuleException;
use App\Core\Exceptions\NotFoundException;
use App\Domain\Gladiators\HealthRecovery;
use App\Domain\School\BuildingType;
use App\Domain\School\DoctorProcedures;
use App\Models\Gladiator;
use App\Repositories\BuildingRepository;
use App\Repositories\GladiatorRepository;
use App\Repositories\InjuryRepository;
use App\Repositories\SchoolRepository;
use DateTimeImmutable;

/**
 * The doctor (building type `healer`, D-64): treats one injury per procedure, instantly.
 */
final class DoctorService
{
    public function __construct(
        private readonly Database $db,
        private readonly SchoolRepository $schools,
        private readonly BuildingRepository $buildings,
        private readonly GladiatorRepository $gladiators,
        private readonly InjuryRepository $injuries,
        private readonly DoctorProcedures $procedures,
        private readonly HealthRecovery $recovery,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return array{now: DateTimeImmutable, level: int, procedures: array{capacity: int, available: int, regenerating: list<DateTimeImmutable>, nextAt: DateTimeImmutable|null}, gladiators: list<array{gladiator: Gladiator, injuries: list<array<string, mixed>>}>}
     */
    public function overview(int $userId): array
    {
        $school = $this->schools->findByUserId($userId) ?? throw new NotFoundException('School not found.');

        return $this->view($school->id, $this->clock->now());
    }

    /**
     * Treats one injury of one of the school's gladiators with one procedure. Removes the injury and raises maximum
     * health at once; current health stays where it is (natural recovery up to now is stored first, so the higher
     * maximum is not applied to the time before the treatment).
     *
     * Concurrency: the school row is locked first, so two treatments of one school run one after the other and see
     * each other's used procedures; the injury is then locked and marked treated only if it is still active.
     *
     * @return array<string, mixed> the refreshed overview
     */
    public function treat(int $userId, int $injuryId): array
    {
        $now = $this->clock->now();
        $schoolId = $this->db->transaction(function () use ($userId, $injuryId, $now): int {
            $school = $this->schools->findByUserIdForUpdate($userId) ?? throw new NotFoundException('School not found.');
            $status = $this->procedureStatus($school->id, $now);
            if ($status['available'] < 1) {
                throw new BusinessRuleException('no_procedures', 'The doctor has no procedure available. The next one is ready in a while.');
            }
            $injury = $this->injuries->findForUpdate($injuryId, $school->id) ?? throw new NotFoundException('Injury not found.');
            if ($injury['treated_at'] !== null) {
                throw new BusinessRuleException('injury_treated', 'This injury has already been treated.');
            }
            $gladiator = $this->gladiators->findActiveForUpdate($school->id, (int) $injury['gladiator_id'])
                ?? throw new NotFoundException('Gladiator not found.');
            $gladiator = $gladiator->recoveredAt($this->recovery, $now);

            if (!$this->injuries->markTreated($injuryId, $school->id, $now)) {
                throw new BusinessRuleException('injury_treated', 'This injury has already been treated.');
            }
            $penalty = $this->injuries->activePenalty($gladiator->id);
            $this->gladiators->updateHealthAndPenalty($gladiator->id, $gladiator->currentHealth, $penalty, $now);

            return $school->id;
        });

        return $this->view($schoolId, $now);
    }

    /**
     * @return array{capacity: int, available: int, regenerating: list<DateTimeImmutable>, nextAt: DateTimeImmutable|null}
     */
    private function procedureStatus(int $schoolId, DateTimeImmutable $now): array
    {
        $level = $this->buildings->level($schoolId, BuildingType::Healer);
        $used = $this->injuries->treatmentsSince($schoolId, $this->procedures->windowStart($now));

        return $this->procedures->status($level, $used, $now);
    }

    /**
     * @return array<string, mixed>
     */
    private function view(int $schoolId, DateTimeImmutable $now): array
    {
        $byGladiator = [];
        foreach ($this->injuries->activeForSchool($schoolId) as $injury) {
            $byGladiator[(int) $injury['gladiator_id']][] = $injury;
        }
        $injured = [];
        foreach ($this->gladiators->listActive($schoolId) as $gladiator) {
            if (isset($byGladiator[$gladiator->id])) {
                $injured[] = ['gladiator' => $gladiator->recoveredAt($this->recovery, $now), 'injuries' => $byGladiator[$gladiator->id]];
            }
        }

        return [
            'now' => $now,
            'level' => $this->buildings->level($schoolId, BuildingType::Healer),
            'procedures' => $this->procedureStatus($schoolId, $now),
            'gladiators' => $injured,
        ];
    }
}
