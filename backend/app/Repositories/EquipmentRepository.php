<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Domain\Forge\GeneratedSet;
use App\Models\EquipmentSet;
use DateTimeImmutable;

/**
 * Equipment sets (D-66): forge offers, forge storage and sets worn by gladiators. The location columns are guarded by
 * database constraints (one state per set, one set per gladiator, wearer of the set's class and school).
 */
final class EquipmentRepository
{
    private const string COLUMNS = 'id, school_id, class, quality, bonuses, price, offer_batch_starts_at, offer_position, location, gladiator_id, purchased_at';

    public function __construct(private readonly Database $db)
    {
    }

    /** @return list<EquipmentSet> */
    public function offers(int $schoolId, DateTimeImmutable $batchStartsAt): array
    {
        return $this->list(
            'WHERE school_id = ? AND offer_batch_starts_at = ? ORDER BY offer_position',
            [$schoolId, $batchStartsAt->format(DATE_ATOM)],
        );
    }

    /**
     * Inserts an offer unless another request already filled this batch position.
     */
    public function insertOfferIfAbsent(int $schoolId, DateTimeImmutable $batchStartsAt, int $position, GeneratedSet $set, int $price): void
    {
        $this->db->execute(
            'INSERT INTO equipment_sets (school_id, class, quality, bonuses, price, offer_batch_starts_at, offer_position)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (school_id, offer_batch_starts_at, offer_position) DO NOTHING',
            [
                $schoolId, $set->class->value, $set->quality->value, json_encode($set->bonuses, JSON_THROW_ON_ERROR),
                $price, $batchStartsAt->format(DATE_ATOM), $position,
            ],
        );
    }

    /** Unsold offers of earlier batches expire; bought sets are never deleted. */
    public function deleteExpiredOffers(int $schoolId, DateTimeImmutable $currentBatchStartsAt): void
    {
        $this->db->execute(
            "DELETE FROM equipment_sets WHERE school_id = ? AND location = 'offer' AND offer_batch_starts_at < ?",
            [$schoolId, $currentBatchStartsAt->format(DATE_ATOM)],
        );
    }

    /** @return list<EquipmentSet> */
    public function stored(int $schoolId): array
    {
        return $this->list("WHERE school_id = ? AND location = 'storage' ORDER BY purchased_at, id", [$schoolId]);
    }

    public function countStored(int $schoolId): int
    {
        return (int) $this->db->fetchValue("SELECT count(*) FROM equipment_sets WHERE school_id = ? AND location = 'storage'", [$schoolId]);
    }

    /**
     * Sets worn by the school's gladiators, keyed by gladiator id.
     *
     * @return array<int, EquipmentSet>
     */
    public function equippedBySchool(int $schoolId): array
    {
        $sets = [];
        foreach ($this->list("WHERE school_id = ? AND location = 'equipped' ORDER BY id", [$schoolId]) as $set) {
            $sets[(int) $set->gladiatorId] = $set;
        }

        return $sets;
    }

    public function equippedBy(int $gladiatorId, bool $forUpdate = false): ?EquipmentSet
    {
        return $this->one("WHERE gladiator_id = ?" . ($forUpdate ? ' FOR UPDATE' : ''), [$gladiatorId]);
    }

    public function findForUpdate(int $schoolId, int $setId): ?EquipmentSet
    {
        return $this->one('WHERE id = ? AND school_id = ? FOR UPDATE', [$setId, $schoolId]);
    }

    public function markPurchased(int $setId, DateTimeImmutable $at): void
    {
        $this->db->execute(
            "UPDATE equipment_sets SET location = 'storage', purchased_at = ? WHERE id = ? AND location = 'offer'",
            [$at->format(DATE_ATOM), $setId],
        );
    }

    public function moveToStorage(int $setId): void
    {
        $this->db->execute("UPDATE equipment_sets SET location = 'storage', gladiator_id = NULL WHERE id = ?", [$setId]);
    }

    public function equip(int $setId, int $gladiatorId): void
    {
        $this->db->execute(
            "UPDATE equipment_sets SET location = 'equipped', gladiator_id = ? WHERE id = ? AND location = 'storage'",
            [$gladiatorId, $setId],
        );
    }

    /**
     * @param list<mixed> $params
     * @return list<EquipmentSet>
     */
    private function list(string $where, array $params): array
    {
        return array_map(EquipmentSet::fromRow(...), $this->db->fetchAll('SELECT ' . self::COLUMNS . ' FROM equipment_sets ' . $where, $params));
    }

    /**
     * @param list<mixed> $params
     */
    private function one(string $where, array $params): ?EquipmentSet
    {
        $row = $this->db->fetchOne('SELECT ' . self::COLUMNS . ' FROM equipment_sets ' . $where, $params);

        return $row === null ? null : EquipmentSet::fromRow($row);
    }
}
