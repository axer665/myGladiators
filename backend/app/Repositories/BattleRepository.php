<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use DateTimeImmutable;

/**
 * Fought battles. Rows are returned as arrays; BattlePresenter decides what reaches the client.
 */
final class BattleRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<string, mixed> $inputs
     * @param array<string, mixed> $log
     */
    public function create(
        ?int $requestId,
        string $format,
        int $schemaVersion,
        int $seed,
        array $inputs,
        array $log,
        string $outcome,
        ?int $winnerSide,
        int $ticks,
        DateTimeImmutable $at,
        ?int $tournamentMatchId = null,
    ): int {
        // A battle belongs to an ordinary request or to a tournament match (constraint battles_origin).
        return (int) $this->db->fetchValue(
            'INSERT INTO battles (request_id, tournament_match_id, format, schema_version, seed, inputs, log, outcome, winner_side, ticks, fought_at)
             VALUES (?, ?, ?, ?, ?, ?::jsonb, ?::jsonb, ?, ?, ?, ?) RETURNING id',
            [
                $requestId, $tournamentMatchId, $format, $schemaVersion, $seed,
                json_encode($inputs, JSON_THROW_ON_ERROR), json_encode($log, JSON_THROW_ON_ERROR),
                $outcome, $winnerSide, $ticks, $at->format(DATE_ATOM),
            ],
        );
    }

    /**
     * @param array{side: int, slot: int, school_id: int, gladiator_id: int, gladiator_name: string, gladiator_class: string,
     *              strategy: string, result: string, reward: int, health_before: int, health_after: int} $p
     */
    public function addParticipant(int $battleId, array $p): void
    {
        $this->db->execute(
            'INSERT INTO battle_participants (battle_id, side, slot, school_id, gladiator_id, gladiator_name, gladiator_class,
                strategy, result, reward, health_before, health_after)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $battleId, $p['side'], $p['slot'], $p['school_id'], $p['gladiator_id'], $p['gladiator_name'], $p['gladiator_class'],
                $p['strategy'], $p['result'], $p['reward'], $p['health_before'], $p['health_after'],
            ],
        );
    }

    /**
     * @return array<string, mixed>|null battle row with decoded `log` (no inputs, no seed)
     */
    public function find(int $id): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT id, request_id, tournament_match_id, format, outcome, winner_side, ticks, fought_at, log FROM battles WHERE id = ?',
            [$id],
        );
        if ($row === null) {
            return null;
        }
        $row['log'] = json_decode((string) $row['log'], true, 512, JSON_THROW_ON_ERROR);

        return $row;
    }

    public function idForRequest(int $requestId): ?int
    {
        $id = $this->db->fetchValue('SELECT id FROM battles WHERE request_id = ?', [$requestId]);

        return $id === null || $id === false ? null : (int) $id;
    }

    /**
     * @return list<array<string, mixed>> participants by side and slot, with usernames
     */
    public function participants(int $battleId): array
    {
        return $this->db->fetchAll(
            'SELECT p.side, p.slot, p.school_id, p.gladiator_id, p.gladiator_name, p.gladiator_class, p.strategy, p.result,
                    p.reward, p.health_before, p.health_after, u.username
             FROM battle_participants p
             JOIN schools s ON s.id = p.school_id
             JOIN users u ON u.id = s.user_id
             WHERE p.battle_id = ? ORDER BY p.side, p.slot',
            [$battleId],
        );
    }

    /**
     * @return list<array<string, mixed>> the school's latest battles, newest first; gladiator names of a lineup are
     *                                     joined with " & " in slot order
     */
    public function recentForSchool(int $schoolId, int $limit): array
    {
        return $this->db->fetchAll(
            'SELECT b.id, b.format, b.outcome, b.fought_at, mine.result, mine.reward, mine.gladiator_name,
                    theirs.gladiator_name AS opponent_gladiator, u.username AS opponent_name
             FROM (
                 -- Ordinary arena battles only; tournament matches are shown on the tournament screen.
                 SELECT DISTINCT p.battle_id FROM battle_participants p
                 JOIN battles ob ON ob.id = p.battle_id AND ob.request_id IS NOT NULL
                 WHERE p.school_id = ? ORDER BY p.battle_id DESC LIMIT ?
             ) recent
             JOIN battles b ON b.id = recent.battle_id
             JOIN LATERAL (
                 SELECT MIN(p.side) AS side, MIN(p.result) AS result, SUM(p.reward) AS reward,
                        string_agg(p.gladiator_name, \' & \' ORDER BY p.slot) AS gladiator_name
                 FROM battle_participants p WHERE p.battle_id = b.id AND p.school_id = ?
             ) mine ON true
             JOIN LATERAL (
                 SELECT MIN(p.school_id) AS school_id, string_agg(p.gladiator_name, \' & \' ORDER BY p.slot) AS gladiator_name
                 FROM battle_participants p WHERE p.battle_id = b.id AND p.side <> mine.side
             ) theirs ON true
             JOIN schools s ON s.id = theirs.school_id
             JOIN users u ON u.id = s.user_id
             ORDER BY b.id DESC',
            [$schoolId, $limit, $schoolId],
        );
    }
}
