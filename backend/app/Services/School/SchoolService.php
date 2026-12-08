<?php

declare(strict_types=1);

namespace App\Services\School;

use App\Core\Database;
use App\Core\Exceptions\NotFoundException;
use App\Domain\School\Barracks;
use App\Domain\School\BuildingType;
use App\Models\School;
use App\Repositories\BuildingRepository;
use App\Repositories\GladiatorRepository;
use App\Repositories\LedgerRepository;
use App\Repositories\SchoolRepository;

final class SchoolService
{
    public function __construct(
        private readonly Database $db,
        private readonly SchoolRepository $schools,
        private readonly BuildingRepository $buildings,
        private readonly LedgerRepository $ledger,
        private readonly GladiatorRepository $gladiators,
        private readonly int $startingBalance,
    ) {
    }

    /**
     * Creates a new player's school (D-21): every building at level 1, the starting
     * balance, and no gladiators. Joins the caller's transaction if one is open.
     */
    public function found(int $userId): School
    {
        return $this->db->transaction(function () use ($userId): School {
            $school = $this->schools->createForUser($userId, $this->startingBalance);
            $this->buildings->createAll($school->id, 1);

            if ($this->startingBalance > 0) {
                $this->ledger->record($school->id, LedgerRepository::STARTING_GRANT, $this->startingBalance, $this->startingBalance);
            }

            return $school;
        });
    }

    public function overview(int $userId): SchoolOverview
    {
        $school = $this->schools->findByUserId($userId) ?? throw new NotFoundException('School not found.');
        $levels = $this->buildings->levels($school->id);

        return new SchoolOverview(
            $school,
            $levels,
            $this->gladiators->countActive($school->id),
            Barracks::capacity($levels[BuildingType::Barracks->value]),
        );
    }
}
