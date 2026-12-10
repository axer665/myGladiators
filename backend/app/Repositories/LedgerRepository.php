<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * Append-only record of balance changes ("record the operation", docs/01 §7).
 */
final class LedgerRepository
{
    public const string STARTING_GRANT = 'starting_grant';
    public const string GLADIATOR_PURCHASE = 'gladiator_purchase';
    public const string ARENA_REWARD = 'arena_reward';
    public const string TOURNAMENT_REWARD = 'tournament_reward';
    public const string EQUIPMENT_PURCHASE = 'equipment_purchase';

    public function __construct(private readonly Database $db)
    {
    }

    public function record(
        int $schoolId,
        string $kind,
        int $amount,
        int $balanceAfter,
        ?string $referenceType = null,
        ?int $referenceId = null,
    ): void {
        $this->db->execute(
            'INSERT INTO school_ledger (school_id, kind, amount, balance_after, reference_type, reference_id)
             VALUES (?, ?, ?, ?, ?, ?)',
            [$schoolId, $kind, $amount, $balanceAfter, $referenceType, $referenceId],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function entries(int $schoolId): array
    {
        return $this->db->fetchAll(
            'SELECT kind, amount, balance_after, reference_type, reference_id, created_at
             FROM school_ledger WHERE school_id = ? ORDER BY id',
            [$schoolId],
        );
    }
}
