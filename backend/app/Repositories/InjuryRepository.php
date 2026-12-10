<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use DateTimeImmutable;

/**
 * Gladiator injuries (D-63) and the doctor's used procedures (D-64), which are the treatments themselves.
 */
final class InjuryRepository
{
    private const string COLUMNS = 'i.id, i.gladiator_id, i.battle_id, i.type, i.body_part, i.penalty, i.received_at, i.treated_at';

    public function __construct(private readonly Database $db)
    {
    }

    public function add(int $gladiatorId, ?int $battleId, string $type, string $bodyPart, int $penalty, DateTimeImmutable $at): int
    {
        return (int) $this->db->fetchValue(
            'INSERT INTO gladiator_injuries (gladiator_id, battle_id, type, body_part, penalty, received_at)
             VALUES (?, ?, ?, ?, ?, ?) RETURNING id',
            [$gladiatorId, $battleId, $type, $bodyPart, $penalty, $at->format(DATE_ATOM)],
        );
    }

    /**
     * Active injuries of a school's active gladiators, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function activeForSchool(int $schoolId): array
    {
        return $this->db->fetchAll(
            'SELECT ' . self::COLUMNS . " FROM gladiator_injuries i JOIN gladiators g ON g.id = i.gladiator_id
             WHERE g.school_id = ? AND g.status = 'active' AND i.treated_at IS NULL ORDER BY i.received_at, i.id",
            [$schoolId],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function activeFor(int $gladiatorId): array
    {
        return $this->db->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM gladiator_injuries i WHERE i.gladiator_id = ? AND i.treated_at IS NULL ORDER BY i.received_at, i.id',
            [$gladiatorId],
        );
    }

    /**
     * An injury of the school's active gladiator, locked (null when it is not the school's).
     *
     * @return array<string, mixed>|null
     */
    public function findForUpdate(int $injuryId, int $schoolId): ?array
    {
        return $this->db->fetchOne(
            'SELECT ' . self::COLUMNS . " FROM gladiator_injuries i JOIN gladiators g ON g.id = i.gladiator_id
             WHERE i.id = ? AND g.school_id = ? AND g.status = 'active' FOR UPDATE OF i",
            [$injuryId, $schoolId],
        );
    }

    /** Marks an active injury treated; false when it already was (a repeated request). */
    public function markTreated(int $injuryId, int $schoolId, DateTimeImmutable $at): bool
    {
        return $this->db->fetchValue(
            'UPDATE gladiator_injuries SET treated_at = ?, treated_by_school_id = ? WHERE id = ? AND treated_at IS NULL RETURNING 1',
            [$at->format(DATE_ATOM), $schoolId, $injuryId],
        ) !== null;
    }

    /** Sum of a gladiator's active injury penalties. */
    public function activePenalty(int $gladiatorId): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COALESCE(SUM(penalty), 0) FROM gladiator_injuries WHERE gladiator_id = ? AND treated_at IS NULL',
            [$gladiatorId],
        );
    }

    /**
     * When the school used doctor procedures after $since (those still regenerating).
     *
     * @return list<DateTimeImmutable>
     */
    public function treatmentsSince(int $schoolId, DateTimeImmutable $since): array
    {
        return array_map(
            static fn (array $r): DateTimeImmutable => new DateTimeImmutable((string) $r['treated_at']),
            $this->db->fetchAll(
                'SELECT treated_at FROM gladiator_injuries WHERE treated_by_school_id = ? AND treated_at > ? ORDER BY treated_at',
                [$schoolId, $since->format(DATE_ATOM)],
            ),
        );
    }
}
