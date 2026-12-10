<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Models\School;

final class SchoolRepository
{
    private const string COLUMNS = 'id, user_id, balance, created_at';

    public function __construct(private readonly Database $db)
    {
    }

    public function createForUser(int $userId, int $balance): School
    {
        $row = $this->db->fetchOne(
            'INSERT INTO schools (user_id, balance) VALUES (?, ?) RETURNING ' . self::COLUMNS,
            [$userId, $balance],
        );

        return School::fromRow($row ?? []);
    }

    public function findByUserId(int $userId): ?School
    {
        $row = $this->db->fetchOne('SELECT ' . self::COLUMNS . ' FROM schools WHERE user_id = ?', [$userId]);

        return $row === null ? null : School::fromRow($row);
    }

    /**
     * Locks the school row until the transaction ends. Every operation that changes the
     * balance or the roster takes this lock first, so they run one at a time per school.
     */
    public function findByUserIdForUpdate(int $userId): ?School
    {
        $row = $this->db->fetchOne('SELECT ' . self::COLUMNS . ' FROM schools WHERE user_id = ? FOR UPDATE', [$userId]);

        return $row === null ? null : School::fromRow($row);
    }

    public function balance(int $schoolId): int
    {
        return (int) $this->db->fetchValue('SELECT balance FROM schools WHERE id = ?', [$schoolId]);
    }

    public function updateBalance(int $schoolId, int $balance): void
    {
        $this->db->execute('UPDATE schools SET balance = ? WHERE id = ?', [$balance, $schoolId]);
    }

    /**
     * Locks several school rows in id order (a fixed order, so two transactions cannot deadlock).
     *
     * @param list<int> $ids
     * @return array<int, School> keyed by school id
     */
    public function findByIdsForUpdate(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids);
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $schools = [];
        foreach ($this->db->fetchAll(
            'SELECT ' . self::COLUMNS . " FROM schools WHERE id IN ({$placeholders}) ORDER BY id FOR UPDATE",
            $ids,
        ) as $row) {
            $school = School::fromRow($row);
            $schools[$school->id] = $school;
        }

        return $schools;
    }
}
