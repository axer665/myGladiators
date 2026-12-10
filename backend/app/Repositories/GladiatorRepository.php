<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Domain\Gladiators\GladiatorClass;
use App\Domain\Gladiators\Traits;
use App\Models\Gladiator;
use DateTimeImmutable;

final class GladiatorRepository
{
    private const string COLUMNS = 'id, school_id, name, class, strength, agility, accuracy, endurance,
        base_max_health, current_health, status, acquired_at, health_updated_at, injury_penalty';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Adds a gladiator to a school at full health.
     */
    public function create(int $schoolId, string $name, GladiatorClass $class, Traits $traits, int $baseMaxHealth): Gladiator
    {
        $row = $this->db->fetchOne(
            'INSERT INTO gladiators (school_id, name, class, strength, agility, accuracy, endurance, base_max_health, current_health)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             RETURNING ' . self::COLUMNS,
            [
                $schoolId, $name, $class->value,
                $traits->strength, $traits->agility, $traits->accuracy, $traits->endurance,
                $baseMaxHealth, $baseMaxHealth,
            ],
        );

        return Gladiator::fromRow($row ?? []);
    }

    /**
     * @return list<Gladiator> active gladiators, oldest first
     */
    public function listActive(int $schoolId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT ' . self::COLUMNS . " FROM gladiators WHERE school_id = ? AND status = 'active' ORDER BY id",
            [$schoolId],
        );

        return array_map(Gladiator::fromRow(...), $rows);
    }

    public function findActive(int $schoolId, int $id): ?Gladiator
    {
        $row = $this->db->fetchOne(
            'SELECT ' . self::COLUMNS . " FROM gladiators WHERE id = ? AND school_id = ? AND status = 'active'",
            [$id, $schoolId],
        );

        return $row === null ? null : Gladiator::fromRow($row);
    }

    public function countActive(int $schoolId): int
    {
        return (int) $this->db->fetchValue(
            "SELECT count(*) FROM gladiators WHERE school_id = ? AND status = 'active'",
            [$schoolId],
        );
    }

    public function markReleased(int $id, DateTimeImmutable $at): void
    {
        $this->db->execute(
            "UPDATE gladiators SET status = 'released', released_at = ? WHERE id = ? AND status = 'active'",
            [$at->format(DATE_ATOM), $id],
        );
    }

    /**
     * Locks the gladiator row until the transaction ends.
     */
    public function findActiveForUpdate(int $schoolId, int $id): ?Gladiator
    {
        $row = $this->db->fetchOne(
            'SELECT ' . self::COLUMNS . " FROM gladiators WHERE id = ? AND school_id = ? AND status = 'active' FOR UPDATE",
            [$id, $schoolId],
        );

        return $row === null ? null : Gladiator::fromRow($row);
    }

    /**
     * Stores current health as of $at; natural recovery continues from that moment.
     */
    public function updateHealth(int $id, int $health, DateTimeImmutable $at): void
    {
        $this->db->execute(
            'UPDATE gladiators SET current_health = ?, health_updated_at = ? WHERE id = ?',
            [$health, $at->format(DATE_ATOM), $id],
        );
    }

    /**
     * Stores current health and the active injury penalty together (one statement, so the health check against
     * base - penalty always holds). Natural recovery continues from $at.
     */
    public function updateHealthAndPenalty(int $id, int $health, int $injuryPenalty, DateTimeImmutable $at): void
    {
        $this->db->execute(
            'UPDATE gladiators SET current_health = ?, injury_penalty = ?, health_updated_at = ? WHERE id = ?',
            [$health, $injuryPenalty, $at->format(DATE_ATOM), $id],
        );
    }
}
