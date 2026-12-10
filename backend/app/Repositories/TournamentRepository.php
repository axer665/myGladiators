<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use DateTimeImmutable;

/**
 * Tournament cycles, registrations, rosters, brackets, selections and reward records (0008_tournaments.sql).
 * Rows are returned as arrays; TournamentService and TournamentPresenter give them meaning.
 */
final class TournamentRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    // ------------------------------------------------------------ cycles

    public function ensureCycle(DateTimeImmutable $cycle): void
    {
        $this->db->execute('INSERT INTO tournament_cycles (starts_at) VALUES (?) ON CONFLICT DO NOTHING', [self::ts($cycle)]);
    }

    /**
     * Locks the cycle row: FOR SHARE lets registrations run side by side while keeping group formation (FOR UPDATE)
     * out until they commit.
     *
     * @return array<string, mixed>|null
     */
    public function cycleLocked(DateTimeImmutable $cycle, bool $exclusive): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM tournament_cycles WHERE starts_at = ? ' . ($exclusive ? 'FOR UPDATE' : 'FOR SHARE'),
            [self::ts($cycle)],
        );
    }

    /** @return array<string, mixed>|null */
    public function cycle(DateTimeImmutable $cycle): ?array
    {
        return $this->db->fetchOne('SELECT * FROM tournament_cycles WHERE starts_at = ?', [self::ts($cycle)]);
    }

    /**
     * Cycles whose registration is over but whose groups have not been formed.
     *
     * @return list<DateTimeImmutable>
     */
    public function cyclesToForm(DateTimeImmutable $registrationStartedBefore): array
    {
        $rows = $this->db->fetchAll(
            "SELECT starts_at FROM tournament_cycles WHERE status = 'registration' AND starts_at <= ? ORDER BY starts_at",
            [self::ts($registrationStartedBefore)],
        );

        return array_map(static fn (array $r): DateTimeImmutable => new DateTimeImmutable($r['starts_at']), $rows);
    }

    public function markFormed(DateTimeImmutable $cycle, int $tournaments, int $excluded, DateTimeImmutable $at): void
    {
        $this->db->execute(
            "UPDATE tournament_cycles SET status = 'formed', formed_at = ?, tournament_count = ?, excluded_count = ? WHERE starts_at = ?",
            [self::ts($at), $tournaments, $excluded, self::ts($cycle)],
        );
    }

    /** Registrations still standing in a cycle (not cancelled). */
    public function countRegistered(DateTimeImmutable $cycle): int
    {
        return (int) $this->db->fetchValue(
            "SELECT count(*) FROM tournament_registrations WHERE cycle_starts_at = ? AND status <> 'cancelled'",
            [self::ts($cycle)],
        );
    }

    // ------------------------------------------------------------ registrations and rosters

    public function createRegistration(DateTimeImmutable $cycle, int $schoolId, DateTimeImmutable $at): int
    {
        return (int) $this->db->fetchValue(
            'INSERT INTO tournament_registrations (cycle_starts_at, school_id, registered_at) VALUES (?, ?, ?) RETURNING id',
            [self::ts($cycle), $schoolId, self::ts($at)],
        );
    }

    public function addToRoster(int $registrationId, int $position, int $gladiatorId): void
    {
        $this->db->execute(
            'INSERT INTO tournament_roster (registration_id, position, gladiator_id) VALUES (?, ?, ?)',
            [$registrationId, $position, $gladiatorId],
        );
    }

    /**
     * The school's registration in a cycle that is not cancelled, if any.
     *
     * @return array<string, mixed>|null
     */
    public function activeRegistration(DateTimeImmutable $cycle, int $schoolId, bool $forUpdate = false): ?array
    {
        return $this->db->fetchOne(
            "SELECT * FROM tournament_registrations WHERE cycle_starts_at = ? AND school_id = ? AND status <> 'cancelled'"
            . ($forUpdate ? ' FOR UPDATE' : ''),
            [self::ts($cycle), $schoolId],
        );
    }

    /**
     * The school's registration a tournament screen should show: the current cycle's, else the one whose
     * tournament is still running (from an earlier cycle).
     *
     * @return array<string, mixed>|null
     */
    public function relevantRegistration(DateTimeImmutable $cycle, int $schoolId): ?array
    {
        return $this->activeRegistration($cycle, $schoolId)
            ?? $this->db->fetchOne(
                "SELECT r.* FROM tournament_registrations r JOIN tournaments t ON t.id = r.tournament_id
                 WHERE r.school_id = ? AND t.status = 'running' ORDER BY r.id DESC LIMIT 1",
                [$schoolId],
            );
    }

    /** @return array<string, mixed>|null */
    public function registration(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM tournament_registrations WHERE id = ?', [$id]);
    }

    public function setRegistrationStatus(int $id, string $status, ?DateTimeImmutable $closedAt = null): void
    {
        $this->db->execute(
            'UPDATE tournament_registrations SET status = ?, closed_at = ? WHERE id = ?',
            [$status, $closedAt === null ? null : self::ts($closedAt), $id],
        );
    }

    /**
     * @return list<array{position: int, gladiator_id: int, locked: bool}>
     */
    public function roster(int $registrationId): array
    {
        return array_map(
            static fn (array $r): array => ['position' => (int) $r['position'], 'gladiator_id' => (int) $r['gladiator_id'], 'locked' => (bool) $r['locked']],
            $this->db->fetchAll(
                'SELECT position, gladiator_id, locked FROM tournament_roster WHERE registration_id = ? ORDER BY position',
                [$registrationId],
            ),
        );
    }

    public function unlockRoster(int $registrationId): void
    {
        $this->db->execute('UPDATE tournament_roster SET locked = false WHERE registration_id = ? AND locked', [$registrationId]);
    }

    public function unlockTournament(int $tournamentId): void
    {
        $this->db->execute(
            'UPDATE tournament_roster SET locked = false
             WHERE locked AND registration_id IN (SELECT id FROM tournament_registrations WHERE tournament_id = ?)',
            [$tournamentId],
        );
    }

    /** The registration a gladiator is locked in, if any (D-56). */
    public function lockingRegistration(int $gladiatorId): ?int
    {
        $id = $this->db->fetchValue('SELECT registration_id FROM tournament_roster WHERE gladiator_id = ? AND locked', [$gladiatorId]);

        return $id === null || $id === false ? null : (int) $id;
    }

    /**
     * Registrations of a cycle awaiting group formation, in registration order, locked.
     *
     * @return list<array<string, mixed>>
     */
    public function registrationsToForm(DateTimeImmutable $cycle): array
    {
        return $this->db->fetchAll(
            "SELECT * FROM tournament_registrations WHERE cycle_starts_at = ? AND status = 'registered'
             ORDER BY registered_at, id FOR UPDATE",
            [self::ts($cycle)],
        );
    }

    public function place(int $registrationId, int $tournamentId, int $seed): void
    {
        $this->db->execute(
            "UPDATE tournament_registrations SET status = 'placed', tournament_id = ?, seed = ? WHERE id = ?",
            [$tournamentId, $seed, $registrationId],
        );
    }

    // ------------------------------------------------------------ tournaments and matches

    public function createTournament(DateTimeImmutable $cycle, int $groupNumber, DateTimeImmutable $at): int
    {
        return (int) $this->db->fetchValue(
            'INSERT INTO tournaments (cycle_starts_at, group_number, created_at) VALUES (?, ?, ?) RETURNING id',
            [self::ts($cycle), $groupNumber, self::ts($at)],
        );
    }

    /** @return list<array<string, mixed>> */
    public function runningTournaments(): array
    {
        return $this->db->fetchAll("SELECT * FROM tournaments WHERE status = 'running' ORDER BY id");
    }

    /** @return array<string, mixed>|null */
    public function tournament(int $id, bool $forUpdate = false): ?array
    {
        return $this->db->fetchOne('SELECT * FROM tournaments WHERE id = ?' . ($forUpdate ? ' FOR UPDATE' : ''), [$id]);
    }

    public function setRoundsPlayed(int $tournamentId, int $rounds): void
    {
        $this->db->execute('UPDATE tournaments SET rounds_played = ? WHERE id = ?', [$rounds, $tournamentId]);
    }

    public function complete(int $tournamentId, int $winnerRegistrationId, DateTimeImmutable $at): void
    {
        $this->db->execute(
            "UPDATE tournaments SET status = 'completed', rounds_played = 3, winner_registration_id = ?, completed_at = ? WHERE id = ?",
            [$winnerRegistrationId, self::ts($at), $tournamentId],
        );
    }

    /**
     * The eight entrants with their school names, by seed.
     *
     * @return list<array<string, mixed>>
     */
    public function entrants(int $tournamentId): array
    {
        return $this->db->fetchAll(
            'SELECT r.*, u.username AS school FROM tournament_registrations r
             JOIN schools s ON s.id = r.school_id JOIN users u ON u.id = s.user_id
             WHERE r.tournament_id = ? ORDER BY r.seed',
            [$tournamentId],
        );
    }

    public function createMatch(int $tournamentId, int $round, int $position, int $registrationA, int $registrationB): void
    {
        $this->db->execute(
            'INSERT INTO tournament_matches (tournament_id, round, position, registration_a, registration_b) VALUES (?, ?, ?, ?, ?)',
            [$tournamentId, $round, $position, $registrationA, $registrationB],
        );
    }

    /**
     * @return list<array<string, mixed>> ordered by round, then position
     */
    public function matches(int $tournamentId, ?int $round = null): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM tournament_matches WHERE tournament_id = ?' . ($round === null ? '' : ' AND round = ' . (int) $round)
            . ' ORDER BY round, position',
            [$tournamentId],
        );
    }

    /**
     * A registration's match in a round, if it has one.
     *
     * @return array<string, mixed>|null
     */
    public function matchOf(int $registrationId, int $round): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM tournament_matches WHERE round = ? AND (registration_a = ? OR registration_b = ?)',
            [$round, $registrationId, $registrationId],
        );
    }

    public function decideMatch(int $matchId, int $winnerRegistrationId, string $decidedBy, ?int $battleId, DateTimeImmutable $at): void
    {
        $this->db->execute(
            "UPDATE tournament_matches SET status = 'decided', winner_registration_id = ?, decided_by = ?, battle_id = ?, fought_at = ?
             WHERE id = ? AND status = 'pending'",
            [$winnerRegistrationId, $decidedBy, $battleId, self::ts($at), $matchId],
        );
    }

    // ------------------------------------------------------------ selections

    /** @return array<string, mixed>|null */
    public function selection(int $registrationId, int $round): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM tournament_selections WHERE registration_id = ? AND round = ?',
            [$registrationId, $round],
        );
    }

    /**
     * Writes a selection. Returns false if one already exists (selections are final).
     */
    public function saveSelection(int $registrationId, int $round, int $gladiatorId, string $strategy, bool $automatic, DateTimeImmutable $at): bool
    {
        return $this->db->fetchValue(
            'INSERT INTO tournament_selections (registration_id, round, gladiator_id, strategy, automatic, confirmed_at)
             VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT DO NOTHING RETURNING 1',
            [$registrationId, $round, $gladiatorId, $strategy, $automatic ? 'true' : 'false', self::ts($at)],
        ) !== null;
    }

    // ------------------------------------------------------------ rewards

    /**
     * Records a reward for a place. Returns false if that place was already rewarded (no second payment).
     */
    public function recordReward(int $tournamentId, string $place, int $registrationId, int $amount, DateTimeImmutable $at): bool
    {
        $inserted = $this->db->fetchValue(
            'INSERT INTO tournament_rewards (tournament_id, place, registration_id, amount, paid_at) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT DO NOTHING RETURNING 1',
            [$tournamentId, $place, $registrationId, $amount, self::ts($at)],
        );

        return $inserted !== null && $inserted !== false;
    }

    /** @return list<array<string, mixed>> */
    public function rewards(int $tournamentId): array
    {
        return $this->db->fetchAll('SELECT * FROM tournament_rewards WHERE tournament_id = ? ORDER BY place', [$tournamentId]);
    }

    private static function ts(DateTimeImmutable $at): string
    {
        return $at->format(DATE_ATOM);
    }
}
