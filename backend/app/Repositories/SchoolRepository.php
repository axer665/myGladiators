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

    public function updateBalance(int $schoolId, int $balance): void
    {
        $this->db->execute('UPDATE schools SET balance = ? WHERE id = ?', [$balance, $schoolId]);
    }
}
