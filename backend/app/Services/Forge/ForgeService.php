<?php

declare(strict_types=1);

namespace App\Services\Forge;

use App\Core\Clock;
use App\Core\Database;
use App\Core\Exceptions\BusinessRuleException;
use App\Core\Exceptions\NotFoundException;
use App\Domain\Forge\EquipmentGenerator;
use App\Domain\Forge\ForgeRules;
use App\Domain\School\BuildingType;
use App\Domain\Trader\TraderSchedule;
use App\Models\EquipmentSet;
use App\Repositories\BuildingRepository;
use App\Repositories\EquipmentRepository;
use App\Repositories\GladiatorRepository;
use App\Repositories\LedgerRepository;
use App\Repositories\SchoolRepository;
use DateTimeImmutable;

/**
 * The forge (D-66): per-school batches of equipment offers every 3 hours, purchases into the forge's storage.
 *
 * Like the slave trader (D-24), a batch is generated the first time the school looks at the forge during its slot and
 * stored; reloading, logging out or being offline never generates new offers, only a new slot does.
 */
final class ForgeService
{
    public function __construct(
        private readonly Database $db,
        private readonly SchoolRepository $schools,
        private readonly BuildingRepository $buildings,
        private readonly GladiatorRepository $gladiators,
        private readonly EquipmentRepository $equipment,
        private readonly LedgerRepository $ledger,
        private readonly EquipmentGenerator $generator,
        private readonly ForgeRules $rules,
        private readonly TraderSchedule $schedule,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function overview(int $userId): array
    {
        $school = $this->schools->findByUserId($userId) ?? throw new NotFoundException('School not found.');
        $now = $this->clock->now();
        $this->ensureBatch($school->id, $now);

        return $this->view($school->id, $now);
    }

    /**
     * Buys a whole set from the current batch into storage. One transaction with the school row locked first, so
     * concurrent or repeated purchases cannot overspend, overfill the storage or buy one set twice.
     *
     * @return array<string, mixed> the refreshed overview
     */
    public function purchase(int $userId, int $setId): array
    {
        $now = $this->clock->now();
        $schoolId = $this->db->transaction(function () use ($userId, $setId, $now): int {
            $school = $this->schools->findByUserIdForUpdate($userId) ?? throw new NotFoundException('School not found.');
            $set = $this->equipment->findForUpdate($school->id, $setId) ?? throw new NotFoundException('Offer not found.');

            if (!$set->isOffer()) {
                throw new BusinessRuleException('offer_sold', 'This set has already been bought.');
            }
            if ($set->offerBatchStartsAt != $this->schedule->batchStart($now)) {
                throw new BusinessRuleException('offer_expired', 'This offer has expired. The forge has new sets.');
            }
            $capacity = ForgeRules::storageCapacity($this->buildings->level($school->id, BuildingType::Forge));
            if ($this->equipment->countStored($school->id) >= $capacity) {
                throw new BusinessRuleException('storage_full', 'The forge storage is full. Equip or make room for a set first.');
            }
            if ($school->balance < $set->price) {
                throw new BusinessRuleException('insufficient_funds', 'You do not have enough denarii.');
            }

            $this->equipment->markPurchased($set->id, $now);
            $balance = $school->balance - $set->price;
            $this->schools->updateBalance($school->id, $balance);
            $this->ledger->record($school->id, LedgerRepository::EQUIPMENT_PURCHASE, -$set->price, $balance, 'equipment_set', $set->id);

            return $school->id;
        });

        return $this->view($schoolId, $now);
    }

    private function ensureBatch(int $schoolId, DateTimeImmutable $now): void
    {
        $batchStart = $this->schedule->batchStart($now);
        $level = $this->buildings->level($schoolId, BuildingType::Forge);
        $count = $this->rules->offerCount($level);
        $offers = $this->equipment->offers($schoolId, $batchStart);
        if (count($offers) >= $count) {
            return;
        }
        $this->db->transaction(function () use ($schoolId, $batchStart, $level, $count, $offers): void {
            $this->equipment->deleteExpiredOffers($schoolId, $batchStart);
            $taken = array_flip(array_map(static fn (EquipmentSet $s): int => $s->offerPosition, $offers));
            for ($position = 0; $position < $count; $position++) {
                if (!isset($taken[$position])) {
                    $set = $this->generator->generate($level);
                    $this->equipment->insertOfferIfAbsent($schoolId, $batchStart, $position, $set, $this->rules->price($set->quality));
                }
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function view(int $schoolId, DateTimeImmutable $now): array
    {
        $level = $this->buildings->level($schoolId, BuildingType::Forge);
        $names = [];
        foreach ($this->gladiators->listActive($schoolId) as $gladiator) {
            $names[$gladiator->id] = $gladiator->name;
        }
        $equipped = [];
        foreach ($this->equipment->equippedBySchool($schoolId) as $gladiatorId => $set) {
            $equipped[] = ['set' => $set, 'gladiatorId' => $gladiatorId, 'gladiatorName' => $names[$gladiatorId] ?? null];
        }

        return [
            'now' => $now,
            'level' => $level,
            'balance' => $this->schools->balance($schoolId),
            'batchStartsAt' => $this->schedule->batchStart($now),
            'nextBatchAt' => $this->schedule->nextBatchStart($now),
            'offers' => $this->equipment->offers($schoolId, $this->schedule->batchStart($now)),
            'stored' => $this->equipment->stored($schoolId),
            'capacity' => ForgeRules::storageCapacity($level),
            'equipped' => $equipped,
        ];
    }
}
