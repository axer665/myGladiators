<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Domain\Combat\Strategy;
use App\Domain\Gladiators\GladiatorClass;
use App\Models\ArenaEntry;
use App\Models\ArenaRequest;
use DateTimeImmutable;

final class ArenaRequestRepository
{
    private const string SELECT = 'SELECT r.id, r.format, r.allowed_classes, r.creator_school_id, r.joiner_school_id,
            r.status, r.created_at, cu.username AS creator_name, ju.username AS joiner_name
        FROM arena_requests r
        JOIN schools cs ON cs.id = r.creator_school_id
        JOIN users cu ON cu.id = cs.user_id
        LEFT JOIN schools js ON js.id = r.joiner_school_id
        LEFT JOIN users ju ON ju.id = js.user_id';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param list<GladiatorClass> $allowedClasses
     */
    public function create(string $format, array $allowedClasses, int $creatorSchoolId): int
    {
        $classes = array_map(static fn (GladiatorClass $c): string => $c->value, $allowedClasses);

        return (int) $this->db->fetchValue(
            'INSERT INTO arena_requests (format, allowed_classes, creator_school_id) VALUES (?, ?::jsonb, ?) RETURNING id',
            [$format, json_encode($classes, JSON_THROW_ON_ERROR), $creatorSchoolId],
        );
    }

    public function find(int $id): ?ArenaRequest
    {
        $row = $this->db->fetchOne(self::SELECT . ' WHERE r.id = ?', [$id]);

        return $row === null ? null : ArenaRequest::fromRow($row);
    }

    /**
     * Locks the request row. Every change to a request or its lineups takes this lock first.
     */
    public function findForUpdate(int $id): ?ArenaRequest
    {
        $row = $this->db->fetchOne(self::SELECT . ' WHERE r.id = ? FOR UPDATE OF r', [$id]);

        return $row === null ? null : ArenaRequest::fromRow($row);
    }

    /**
     * @return list<ArenaRequest> open requests of other schools still waiting for an opponent, oldest first
     */
    public function listJoinable(int $exceptSchoolId): array
    {
        $rows = $this->db->fetchAll(
            self::SELECT . " WHERE r.status = 'open' AND r.joiner_school_id IS NULL AND r.creator_school_id <> ? ORDER BY r.id",
            [$exceptSchoolId],
        );

        return array_map(ArenaRequest::fromRow(...), $rows);
    }

    /**
     * @return list<ArenaRequest> open requests the school created or joined, newest first
     */
    public function listOpenFor(int $schoolId): array
    {
        $rows = $this->db->fetchAll(
            self::SELECT . " WHERE r.status = 'open' AND (r.creator_school_id = ? OR r.joiner_school_id = ?) ORDER BY r.id DESC",
            [$schoolId, $schoolId],
        );

        return array_map(ArenaRequest::fromRow(...), $rows);
    }

    public function setJoiner(int $id, ?int $schoolId): void
    {
        $this->db->execute('UPDATE arena_requests SET joiner_school_id = ? WHERE id = ?', [$schoolId, $id]);
    }

    public function close(int $id, string $status, DateTimeImmutable $at): void
    {
        $this->db->execute(
            "UPDATE arena_requests SET status = ?, closed_at = ? WHERE id = ? AND status = 'open'",
            [$status, $at->format(DATE_ATOM), $id],
        );
        $this->db->execute('DELETE FROM arena_entries WHERE request_id = ?', [$id]);
    }

    /**
     * @return array<int, list<ArenaEntry>> lineups keyed by school id, in slot order
     */
    public function entries(int $requestId): array
    {
        $entries = [];
        foreach ($this->db->fetchAll(
            'SELECT request_id, school_id, slot, gladiator_id, strategy, ready FROM arena_entries
             WHERE request_id = ? ORDER BY school_id, slot',
            [$requestId],
        ) as $row) {
            $entry = ArenaEntry::fromRow($row);
            $entries[$entry->schoolId][] = $entry;
        }

        return $entries;
    }

    /**
     * Replaces a school's whole lineup. Clears every ready flag of the request (D-40).
     *
     * @param list<array{gladiatorId: int, strategy: Strategy}> $lineup in slot order
     */
    public function saveLineup(int $requestId, int $schoolId, array $lineup): void
    {
        $this->db->execute('DELETE FROM arena_entries WHERE request_id = ? AND school_id = ?', [$requestId, $schoolId]);
        foreach ($lineup as $slot => $member) {
            $this->db->execute(
                'INSERT INTO arena_entries (request_id, school_id, slot, gladiator_id, strategy) VALUES (?, ?, ?, ?, ?)',
                [$requestId, $schoolId, $slot, $member['gladiatorId'], $member['strategy']->value],
            );
        }
        $this->clearReady($requestId);
    }

    /**
     * Removes a side's lineup. Clears every ready flag of the request (D-40).
     */
    public function deleteEntry(int $requestId, int $schoolId): void
    {
        $this->db->execute('DELETE FROM arena_entries WHERE request_id = ? AND school_id = ?', [$requestId, $schoolId]);
        $this->clearReady($requestId);
    }

    public function markReady(int $requestId, int $schoolId): void
    {
        $this->db->execute('UPDATE arena_entries SET ready = true WHERE request_id = ? AND school_id = ?', [$requestId, $schoolId]);
    }

    /**
     * Id of the open request the gladiator stands in, if any.
     */
    public function requestOfGladiator(int $gladiatorId): ?int
    {
        $id = $this->db->fetchValue('SELECT request_id FROM arena_entries WHERE gladiator_id = ?', [$gladiatorId]);

        return $id === null || $id === false ? null : (int) $id;
    }

    private function clearReady(int $requestId): void
    {
        $this->db->execute('UPDATE arena_entries SET ready = false WHERE request_id = ?', [$requestId]);
    }
}
