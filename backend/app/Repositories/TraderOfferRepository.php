<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Domain\Gladiators\GeneratedGladiator;
use App\Models\TraderOffer;
use DateTimeImmutable;

final class TraderOfferRepository
{
    private const string COLUMNS = 'id, school_id, batch_starts_at, position, name, class,
        strength, agility, accuracy, endurance, base_max_health, price, gladiator_id, purchased_at';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return list<TraderOffer> ordered by position
     */
    public function forBatch(int $schoolId, DateTimeImmutable $batchStartsAt): array
    {
        $rows = $this->db->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM trader_offers
             WHERE school_id = ? AND batch_starts_at = ? ORDER BY position',
            [$schoolId, $batchStartsAt->format(DATE_ATOM)],
        );

        return array_map(TraderOffer::fromRow(...), $rows);
    }

    /**
     * Inserts an offer unless another request already filled this slot position.
     */
    public function insertIfAbsent(
        int $schoolId,
        DateTimeImmutable $batchStartsAt,
        int $position,
        GeneratedGladiator $gladiator,
        int $price,
    ): void {
        $traits = $gladiator->traits;
        $this->db->execute(
            'INSERT INTO trader_offers
                (school_id, batch_starts_at, position, name, class, strength, agility, accuracy, endurance, base_max_health, price)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (school_id, batch_starts_at, position) DO NOTHING',
            [
                $schoolId, $batchStartsAt->format(DATE_ATOM), $position,
                $gladiator->name, $gladiator->class->value,
                $traits->strength, $traits->agility, $traits->accuracy, $traits->endurance,
                $gladiator->baseMaxHealth, $price,
            ],
        );
    }

    /**
     * Unsold offers from earlier batches have expired; sold ones are kept as purchase history.
     */
    public function deleteExpiredUnsold(int $schoolId, DateTimeImmutable $currentBatchStartsAt): void
    {
        $this->db->execute(
            'DELETE FROM trader_offers WHERE school_id = ? AND batch_starts_at < ? AND purchased_at IS NULL',
            [$schoolId, $currentBatchStartsAt->format(DATE_ATOM)],
        );
    }

    public function findForUpdate(int $schoolId, int $offerId): ?TraderOffer
    {
        $row = $this->db->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM trader_offers WHERE id = ? AND school_id = ? FOR UPDATE',
            [$offerId, $schoolId],
        );

        return $row === null ? null : TraderOffer::fromRow($row);
    }

    public function markPurchased(int $offerId, int $gladiatorId, DateTimeImmutable $at): void
    {
        $this->db->execute(
            'UPDATE trader_offers SET gladiator_id = ?, purchased_at = ? WHERE id = ?',
            [$gladiatorId, $at->format(DATE_ATOM), $offerId],
        );
    }
}
