<?php

declare(strict_types=1);

namespace App\Services\Forge;

use App\Core\Database;
use App\Core\Exceptions\BusinessRuleException;
use App\Core\Exceptions\NotFoundException;
use App\Domain\Forge\ForgeRules;
use App\Domain\School\BuildingType;
use App\Models\EquipmentSet;
use App\Models\Gladiator;
use App\Models\School;
use App\Repositories\BuildingRepository;
use App\Repositories\EquipmentRepository;
use App\Repositories\GladiatorRepository;
use App\Repositories\SchoolRepository;

/**
 * Equipping, replacing and removing sets (D-66). Every change is one transaction that locks the school row first,
 * then the gladiator, then the set rows, so concurrent changes run one after the other and a set is never in two
 * places or lost. The database constraints back this up.
 */
final class EquipmentService
{
    public function __construct(
        private readonly Database $db,
        private readonly SchoolRepository $schools,
        private readonly BuildingRepository $buildings,
        private readonly GladiatorRepository $gladiators,
        private readonly EquipmentRepository $equipment,
    ) {
    }

    /**
     * A gladiator's equipment screen: the worn set, the stored sets of its class, storage use.
     *
     * @return array<string, mixed>
     */
    public function view(int $userId, int $gladiatorId): array
    {
        $school = $this->schools->findByUserId($userId) ?? throw new NotFoundException('School not found.');
        $gladiator = $this->gladiators->findActive($school->id, $gladiatorId) ?? throw new NotFoundException('Gladiator not found.');

        return $this->viewOf($school->id, $gladiator);
    }

    /**
     * Puts a stored set on the gladiator. If it already wears one, that set goes back to storage in the same
     * transaction: the number of stored sets stays the same, so no free slot is needed (owner's rule).
     *
     * @return array<string, mixed>
     */
    public function equip(int $userId, int $gladiatorId, int $setId): array
    {
        return $this->db->transaction(function () use ($userId, $gladiatorId, $setId): array {
            [$school, $gladiator] = $this->lock($userId, $gladiatorId);
            $set = $this->equipment->findForUpdate($school->id, $setId) ?? throw new NotFoundException('Equipment set not found.');
            if ($set->gladiatorId === $gladiator->id) {
                throw new BusinessRuleException('already_equipped', "{$gladiator->name} already wears this set.");
            }
            if ($set->location !== EquipmentSet::STORAGE) {
                throw new BusinessRuleException('set_not_in_storage', 'Only sets kept in the forge storage can be equipped.');
            }
            if ($set->class !== $gladiator->class) {
                throw new BusinessRuleException(
                    'wrong_class',
                    "This set is made for a {$set->class->label()}; {$gladiator->name} is a {$gladiator->class->label()}.",
                );
            }

            $current = $this->equipment->equippedBy($gladiator->id, true);
            if ($current !== null) {
                $this->equipment->moveToStorage($current->id);
            }
            $this->equipment->equip($set->id, $gladiator->id);

            return $this->viewOf($school->id, $gladiator);
        });
    }

    /**
     * Takes the gladiator's set off and returns it to storage; refused when the storage has no free slot.
     *
     * @return array<string, mixed>
     */
    public function unequip(int $userId, int $gladiatorId): array
    {
        return $this->db->transaction(function () use ($userId, $gladiatorId): array {
            [$school, $gladiator] = $this->lock($userId, $gladiatorId);
            $this->returnToStorage($school->id, $gladiator, 'not_equipped');

            return $this->viewOf($school->id, $gladiator);
        });
    }

    /**
     * Part of releasing a gladiator (the caller holds the school and gladiator locks): its set returns to storage,
     * which needs a free slot (owner's choice), so equipment never disappears.
     */
    public function returnOnRelease(int $schoolId, Gladiator $gladiator): void
    {
        $this->returnToStorage($schoolId, $gladiator, null);
    }

    private function returnToStorage(int $schoolId, Gladiator $gladiator, ?string $codeWhenBare): void
    {
        $current = $this->equipment->equippedBy($gladiator->id, true);
        if ($current === null) {
            if ($codeWhenBare !== null) {
                throw new BusinessRuleException($codeWhenBare, "{$gladiator->name} wears no forge set.");
            }
            return;
        }
        if ($this->equipment->countStored($schoolId) >= $this->capacity($schoolId)) {
            throw new BusinessRuleException(
                'storage_full',
                "The forge storage is full, so {$gladiator->name}'s set cannot be returned to it. Free a slot first.",
            );
        }
        $this->equipment->moveToStorage($current->id);
    }

    /** @return array{School, Gladiator} */
    private function lock(int $userId, int $gladiatorId): array
    {
        $school = $this->schools->findByUserIdForUpdate($userId) ?? throw new NotFoundException('School not found.');
        $gladiator = $this->gladiators->findActiveForUpdate($school->id, $gladiatorId) ?? throw new NotFoundException('Gladiator not found.');

        return [$school, $gladiator];
    }

    private function capacity(int $schoolId): int
    {
        return ForgeRules::storageCapacity($this->buildings->level($schoolId, BuildingType::Forge));
    }

    /**
     * @return array<string, mixed>
     */
    private function viewOf(int $schoolId, Gladiator $gladiator): array
    {
        return [
            'gladiator' => $gladiator,
            'equipped' => $this->equipment->equippedBy($gladiator->id),
            'compatible' => array_values(array_filter(
                $this->equipment->stored($schoolId),
                static fn (EquipmentSet $set): bool => $set->class === $gladiator->class,
            )),
            'stored' => $this->equipment->countStored($schoolId),
            'capacity' => $this->capacity($schoolId),
        ];
    }
}
