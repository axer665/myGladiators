<?php

declare(strict_types=1);

namespace App\Services\Trader;

use App\Core\Clock;
use App\Core\Database;
use App\Core\Exceptions\BusinessRuleException;
use App\Core\Exceptions\NotFoundException;
use App\Domain\Gladiators\GladiatorGenerator;
use App\Domain\School\Barracks;
use App\Domain\School\BuildingType;
use App\Domain\Trader\TraderRules;
use App\Domain\Trader\TraderSchedule;
use App\Models\Gladiator;
use App\Repositories\BuildingRepository;
use App\Repositories\GladiatorRepository;
use App\Repositories\LedgerRepository;
use App\Repositories\SchoolRepository;
use App\Repositories\TraderOfferRepository;

/**
 * Slave trader: per-school offer batches and gladiator purchases.
 *
 * Batches are generated lazily, the first time a school looks at the trader during
 * a slot; there is no background job (D-24).
 */
final class TraderService
{
    public function __construct(
        private readonly Database $db,
        private readonly SchoolRepository $schools,
        private readonly BuildingRepository $buildings,
        private readonly GladiatorRepository $gladiators,
        private readonly TraderOfferRepository $offers,
        private readonly LedgerRepository $ledger,
        private readonly GladiatorGenerator $generator,
        private readonly TraderRules $rules,
        private readonly TraderSchedule $schedule,
        private readonly Clock $clock,
    ) {
    }

    public function currentBatch(int $userId): TraderBatch
    {
        $now = $this->clock->now();
        $batchStart = $this->schedule->batchStart($now);
        $school = $this->schools->findByUserId($userId) ?? throw new NotFoundException('School not found.');

        $offerCount = $this->rules->offerCount($this->buildings->level($school->id, BuildingType::SlaveTrader));
        $offers = $this->offers->forBatch($school->id, $batchStart);

        if (count($offers) < $offerCount) {
            $this->db->transaction(function () use ($school, $batchStart, $offerCount, $offers): void {
                $this->offers->deleteExpiredUnsold($school->id, $batchStart);

                $taken = array_flip(array_map(static fn ($offer) => $offer->position, $offers));
                for ($position = 0; $position < $offerCount; $position++) {
                    if (isset($taken[$position])) {
                        continue;
                    }
                    $gladiator = $this->generator->generate();
                    $this->offers->insertIfAbsent(
                        $school->id,
                        $batchStart,
                        $position,
                        $gladiator,
                        $this->rules->price($gladiator->traits),
                    );
                }
            });
            $offers = $this->offers->forBatch($school->id, $batchStart);
        }

        return new TraderBatch($batchStart, $this->schedule->nextBatchStart($now), $offers);
    }

    /**
     * Buys an offer of the current batch. Runs in one transaction with the school row
     * locked, so concurrent purchases cannot overspend, overfill the barracks, or buy
     * the same offer twice.
     */
    public function purchase(int $userId, int $offerId): Gladiator
    {
        return $this->db->transaction(function () use ($userId, $offerId): Gladiator {
            $now = $this->clock->now();
            $school = $this->schools->findByUserIdForUpdate($userId) ?? throw new NotFoundException('School not found.');
            $offer = $this->offers->findForUpdate($school->id, $offerId) ?? throw new NotFoundException('Offer not found.');

            if ($offer->isSold()) {
                throw new BusinessRuleException('offer_sold', 'This gladiator has already been bought.');
            }
            if ($offer->batchStartsAt != $this->schedule->batchStart($now)) {
                throw new BusinessRuleException('offer_expired', 'This offer has expired. The trader has new gladiators.');
            }

            $capacity = Barracks::capacity($this->buildings->level($school->id, BuildingType::Barracks));
            if ($this->gladiators->countActive($school->id) >= $capacity) {
                throw new BusinessRuleException('barracks_full', 'Your barracks are full. Release a gladiator to make room.');
            }

            if ($school->balance < $offer->price) {
                throw new BusinessRuleException('insufficient_funds', 'You do not have enough denarii.');
            }

            $gladiator = $this->gladiators->create(
                $school->id,
                $offer->name,
                $offer->class,
                $offer->traits,
                $offer->baseMaxHealth,
            );
            $this->offers->markPurchased($offer->id, $gladiator->id, $now);

            $balance = $school->balance - $offer->price;
            $this->schools->updateBalance($school->id, $balance);
            $this->ledger->record($school->id, LedgerRepository::GLADIATOR_PURCHASE, -$offer->price, $balance, 'gladiator', $gladiator->id);

            return $gladiator;
        });
    }
}
