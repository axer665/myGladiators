<?php

declare(strict_types=1);

namespace App\Services\Tournaments;

use App\Core\Clock;
use App\Core\Database;
use App\Core\Exceptions\BusinessRuleException;
use App\Core\Exceptions\NotFoundException;
use App\Domain\Arena\ArenaResult;
use App\Domain\Combat\BattleSimulator;
use App\Domain\Combat\FighterSetup;
use App\Domain\Combat\Strategy;
use App\Domain\Gladiators\HealthRecovery;
use App\Domain\Tournaments\AutomaticSelection;
use App\Domain\Tournaments\Bracket;
use App\Domain\Tournaments\GroupFormation;
use App\Domain\Tournaments\MatchDecision;
use App\Domain\Tournaments\TournamentSchedule;
use App\Models\Gladiator;
use App\Models\School;
use App\Repositories\ArenaRequestRepository;
use App\Repositories\BattleRepository;
use App\Repositories\EquipmentRepository;
use App\Repositories\GladiatorRepository;
use App\Repositories\LedgerRepository;
use App\Repositories\SchoolRepository;
use App\Repositories\TournamentRepository;
use App\Repositories\InjuryRepository;
use App\Services\Gladiators\BattleAftermath;
use DateTimeImmutable;
use PDOException;
use Random\Randomizer;

/**
 * Tournaments (D-54 – D-60): registration with a roster of four, group formation at the end of registration,
 * per-round gladiator selection, and the scheduled rounds of a single-elimination 1x1 bracket.
 *
 * Every state change runs in a transaction under row locks, and every scheduled step checks the stored state first,
 * so `tick()` may run any number of times, concurrently, or late: each cycle is formed once, each round played once,
 * each reward paid once.
 *
 * Lock order (to avoid deadlocks): tournament → cycle → schools → gladiators.
 */
final class TournamentService
{
    /**
     * @param array{winner: int|null, runner_up: int|null} $rewards
     */
    public function __construct(
        private readonly Database $db,
        private readonly SchoolRepository $schools,
        private readonly GladiatorRepository $gladiators,
        private readonly ArenaRequestRepository $arenaRequests,
        private readonly TournamentRepository $tournaments,
        private readonly BattleRepository $battles,
        private readonly LedgerRepository $ledger,
        private readonly BattleSimulator $simulator,
        private readonly HealthRecovery $recovery,
        private readonly Randomizer $randomizer,
        private readonly Clock $clock,
        private readonly TournamentSchedule $schedule,
        private readonly GroupFormation $formation,
        private readonly int $rosterSize,
        private readonly array $rewards,
        private readonly Strategy $automaticStrategy,
        private readonly BattleAftermath $aftermath,
        private readonly InjuryRepository $injuries,
        private readonly EquipmentRepository $equipment,
    ) {
    }

    public function schedule(): TournamentSchedule
    {
        return $this->schedule;
    }

    // ---------------------------------------------------------------- player actions

    /**
     * Registers the school for the current cycle with exactly `rosterSize` of its gladiators, and locks them.
     *
     * @param list<int> $gladiatorIds distinct ids (the validator checks count and uniqueness)
     */
    public function register(int $userId, array $gladiatorIds): void
    {
        $this->db->transaction(function () use ($userId, $gladiatorIds): void {
            $now = $this->clock->now();
            // One registration at a time per school: duplicate submissions wait here and then find the first one.
            $school = $this->lockSchool($userId);
            $cycle = $this->schedule->cycleStart($now);
            if (!$this->schedule->isRegistrationOpen($cycle, $now)) {
                throw new BusinessRuleException('registration_closed', 'Tournament registration is closed. It opens again at '
                    . $this->schedule->nextCycleStart($now)->format('H:i') . ' UTC.');
            }
            $this->tournaments->ensureCycle($cycle);
            $cycleRow = $this->tournaments->cycleLocked($cycle, false);
            if ($cycleRow === null || $cycleRow['status'] !== 'registration') {
                throw new BusinessRuleException('registration_closed', 'Tournament registration is closed.');
            }
            if ($this->tournaments->activeRegistration($cycle, $school->id) !== null) {
                throw new BusinessRuleException('already_registered', 'Your school is already registered for this tournament cycle.');
            }
            if (count($gladiatorIds) !== $this->rosterSize) {
                throw new BusinessRuleException('roster_size', "Choose exactly {$this->rosterSize} gladiators.");
            }
            if ($this->gladiators->countActive($school->id) < $this->rosterSize) {
                throw new BusinessRuleException('not_enough_gladiators', "You need at least {$this->rosterSize} gladiators in your barracks.");
            }

            sort($gladiatorIds); // Lock rows in a fixed order.
            $chosen = [];
            foreach ($gladiatorIds as $id) {
                $chosen[$id] = $this->eligibleForRegistration($school->id, $id, $now);
            }

            try {
                $registrationId = $this->tournaments->createRegistration($cycle, $school->id, $now);
                foreach (array_values($chosen) as $position => $gladiator) {
                    $this->tournaments->addToRoster($registrationId, $position, $gladiator->id);
                }
            } catch (PDOException $e) {
                if ($e->getCode() === '23505') { // A unique index caught a race the checks above could not see.
                    throw new BusinessRuleException('already_registered', 'This registration conflicts with another one. Reload and try again.');
                }
                throw $e;
            }
        });
    }

    /**
     * Withdraws the school's registration before registration closes and unlocks its gladiators.
     */
    public function cancel(int $userId): void
    {
        $this->db->transaction(function () use ($userId): void {
            $now = $this->clock->now();
            $school = $this->lockSchool($userId);
            $cycle = $this->schedule->cycleStart($now);
            $cycleRow = $this->tournaments->cycleLocked($cycle, false);
            $registration = $cycleRow === null ? null : $this->tournaments->activeRegistration($cycle, $school->id, true);
            if ($registration === null) {
                throw new NotFoundException('Your school is not registered for this tournament cycle.');
            }
            if ($registration['status'] !== 'registered' || $cycleRow['status'] !== 'registration'
                || !$this->schedule->isRegistrationOpen($cycle, $now)) {
                throw new BusinessRuleException('registration_closed', 'Registration has closed; it can no longer be cancelled.');
            }
            $this->tournaments->setRegistrationStatus((int) $registration['id'], 'cancelled', $now);
            $this->tournaments->unlockRoster((int) $registration['id']);
        });
    }

    /**
     * Confirms the gladiator and strategy for the school's next match. Final once confirmed.
     */
    public function select(int $userId, int $gladiatorId, Strategy $strategy): void
    {
        $this->db->transaction(function () use ($userId, $gladiatorId, $strategy): void {
            $now = $this->clock->now();
            $school = $this->schools->findByUserId($userId) ?? throw new NotFoundException('School not found.');
            $registration = $this->tournaments->relevantRegistration($this->schedule->cycleStart($now), $school->id);
            if ($registration === null || $registration['tournament_id'] === null) {
                throw new BusinessRuleException('not_in_tournament', 'Your school is not playing in a tournament.');
            }
            // The tournament lock keeps a selection and the round it is for from crossing each other.
            $tournament = $this->tournaments->tournament((int) $registration['tournament_id'], true);
            if ($tournament['status'] !== 'running') {
                throw new BusinessRuleException('tournament_over', 'This tournament is over.');
            }
            $round = (int) $tournament['rounds_played'] + 1;
            $cycle = new DateTimeImmutable($tournament['cycle_starts_at']);
            if (!$this->schedule->isPreparing($cycle, $round, $now)) {
                throw new BusinessRuleException('selection_closed', 'Gladiators can only be chosen during the preparation period.');
            }
            $registrationId = (int) $registration['id'];
            if ($this->tournaments->matchOf($registrationId, $round) === null) {
                throw new BusinessRuleException('eliminated', 'Your school is out of this tournament.');
            }
            if (!in_array($gladiatorId, array_column($this->tournaments->roster($registrationId), 'gladiator_id'), true)) {
                throw new BusinessRuleException('not_in_roster', 'Only one of your four registered gladiators can fight.');
            }
            $gladiator = $this->gladiators->findActive($school->id, $gladiatorId)
                ?? throw new NotFoundException('Gladiator not found.');
            if ($gladiator->recoveredAt($this->recovery, $now)->currentHealth < 1) {
                throw new BusinessRuleException('gladiator_exhausted', "{$gladiator->name} has no health left to fight.");
            }
            if (!$this->tournaments->saveSelection($registrationId, $round, $gladiatorId, $strategy->value, false, $now)) {
                throw new BusinessRuleException('selection_confirmed', 'Your choice for this round is already confirmed and cannot be changed.');
            }
        });
    }

    // ---------------------------------------------------------------- scheduled work

    /**
     * Runs every transition that is due: forms the groups of cycles whose registration has closed, then plays every
     * round whose time has come, in order. Safe to run repeatedly and concurrently.
     *
     * @return array{formed: int, rounds: int}
     */
    public function tick(): array
    {
        $now = $this->clock->now();
        $formed = 0;
        foreach ($this->tournaments->cyclesToForm($now) as $cycle) {
            if ($this->schedule->registrationCloses($cycle) <= $now && $this->formCycle($cycle)) {
                $formed++;
            }
        }

        $rounds = 0;
        foreach ($this->tournaments->runningTournaments() as $tournament) {
            $cycle = new DateTimeImmutable($tournament['cycle_starts_at']);
            for ($round = (int) $tournament['rounds_played'] + 1; $round <= Bracket::ROUNDS; $round++) {
                if ($this->schedule->fightAt($cycle, $round) > $now || !$this->playRound((int) $tournament['id'], $round)) {
                    break;
                }
                $rounds++;
            }
        }

        return ['formed' => $formed, 'rounds' => $rounds];
    }

    /**
     * Splits the cycle's registrations into groups of 8 in registration order; excluded players are released.
     * Returns false if the cycle was already formed.
     */
    public function formCycle(DateTimeImmutable $cycle): bool
    {
        return $this->db->transaction(function () use ($cycle): bool {
            $now = $this->clock->now();
            $cycleRow = $this->tournaments->cycleLocked($cycle, true);
            if ($cycleRow === null || $cycleRow['status'] !== 'registration') {
                return false;
            }
            $split = $this->formation->form($this->tournaments->registrationsToForm($cycle));
            foreach ($split['groups'] as $n => $group) {
                $tournamentId = $this->tournaments->createTournament($cycle, $n + 1, $now);
                $ids = [];
                foreach ($group as $i => $registration) {
                    $this->tournaments->place((int) $registration['id'], $tournamentId, $i + 1);
                    $ids[] = (int) $registration['id'];
                }
                foreach (Bracket::quarterfinals($ids) as $position => [$a, $b]) {
                    $this->tournaments->createMatch($tournamentId, 1, $position, $a, $b);
                }
            }
            // Not enough players for a full group: no tournament, gladiators free again, no carry-over (D-55).
            foreach ($split['excluded'] as $registration) {
                $this->tournaments->setRegistrationStatus((int) $registration['id'], 'excluded', $now);
                $this->tournaments->unlockRoster((int) $registration['id']);
            }
            $this->tournaments->markFormed($cycle, count($split['groups']), count($split['excluded']), $now);

            return true;
        });
    }

    /**
     * Plays one round of one tournament. Returns false if that round is not the next one (already played).
     */
    public function playRound(int $tournamentId, int $round): bool
    {
        return $this->db->transaction(function () use ($tournamentId, $round): bool {
            $now = $this->clock->now();
            $tournament = $this->tournaments->tournament($tournamentId, true);
            if ($tournament === null || $tournament['status'] !== 'running' || (int) $tournament['rounds_played'] !== $round - 1) {
                return false;
            }

            $winners = [];
            $losers = [];
            foreach ($this->tournaments->matches($tournamentId, $round) as $match) {
                [$winner, $loser] = $this->playMatch($match, $round, $now);
                $winners[(int) $match['position']] = $winner;
                $losers[(int) $match['position']] = $loser;
            }
            ksort($winners);

            if ($round < Bracket::ROUNDS) {
                foreach (Bracket::nextRound(array_values($winners)) as $position => [$a, $b]) {
                    $this->tournaments->createMatch($tournamentId, $round + 1, $position, $a, $b);
                }
                $this->tournaments->setRoundsPlayed($tournamentId, $round);

                return true;
            }

            // The final: the tournament is decided. Everyone's gladiators are free again (D-56).
            $champion = $winners[0];
            $this->tournaments->complete($tournamentId, $champion, $now);
            $this->tournaments->unlockTournament($tournamentId);
            foreach ($this->tournaments->entrants($tournamentId) as $entrant) {
                $this->tournaments->setRegistrationStatus((int) $entrant['id'], 'placed', $now);
            }
            $this->payRewards($tournamentId, ['winner' => $champion, 'runner_up' => $losers[0]], $now);

            return true;
        });
    }

    /**
     * Decides one match: a fight if both sides field a gladiator, otherwise a technical result.
     *
     * @param array<string, mixed> $match
     * @return array{int, int} [winner registration id, loser registration id]
     */
    private function playMatch(array $match, int $round, DateTimeImmutable $now): array
    {
        $registrations = [
            $this->tournaments->registration((int) $match['registration_a']),
            $this->tournaments->registration((int) $match['registration_b']),
        ];
        $earlierSide = (int) $registrations[0]['seed'] < (int) $registrations[1]['seed'] ? 0 : 1;
        $fighters = [];
        foreach ($registrations as $side => $registration) {
            $fighters[$side] = $this->fighterFor($registration, $round, $now);
        }

        if ($fighters[0] === null || $fighters[1] === null) {
            $decision = MatchDecision::forfeit($fighters[0] !== null, $fighters[1] !== null, $earlierSide);
            $battleId = null;
        } else {
            [$decision, $battleId] = $this->fight((int) $match['id'], $fighters, $now, $earlierSide);
        }

        $winner = (int) $registrations[$decision->winnerSide]['id'];
        $loser = (int) $registrations[1 - $decision->winnerSide]['id'];
        $this->tournaments->decideMatch((int) $match['id'], $winner, $decision->decidedBy, $battleId, $now);

        return [$winner, $loser];
    }

    /**
     * The gladiator a registration fields this round: its confirmed choice, else the automatic choice (recorded as
     * such). Null when none of its four can fight: a technical defeat.
     *
     * @param array<string, mixed> $registration
     * @return array{gladiator: Gladiator, strategy: Strategy, schoolId: int}|null
     */
    private function fighterFor(array $registration, int $round, DateTimeImmutable $now): ?array
    {
        $registrationId = (int) $registration['id'];
        $schoolId = (int) $registration['school_id'];
        $health = [];
        $roster = [];
        foreach ($this->tournaments->roster($registrationId) as $member) {
            $gladiator = $this->gladiators->findActiveForUpdate($schoolId, $member['gladiator_id']);
            if ($gladiator === null) {
                continue;
            }
            $gladiator = $gladiator->recoveredAt($this->recovery, $now);
            $health[$gladiator->id] = $gladiator;
            $roster[] = ['gladiatorId' => $gladiator->id, 'position' => $member['position'], 'health' => $gladiator->currentHealth];
        }

        $selection = $this->tournaments->selection($registrationId, $round);
        if ($selection !== null && ($health[(int) $selection['gladiator_id']]->currentHealth ?? 0) >= 1) {
            return [
                'gladiator' => $health[(int) $selection['gladiator_id']],
                'strategy' => Strategy::from($selection['strategy']),
                'schoolId' => $schoolId,
            ];
        }

        $chosen = AutomaticSelection::choose($roster);
        if ($chosen === null) {
            return null;
        }
        $this->tournaments->saveSelection($registrationId, $round, $chosen, $this->automaticStrategy->value, true, $now);

        return ['gladiator' => $health[$chosen], 'strategy' => $this->automaticStrategy, 'schoolId' => $schoolId];
    }

    /**
     * Runs the battle with the ordinary simulator, records it like an arena battle (no arena reward) and writes the
     * gladiators' health back. Every fight starts with full energy (D-32), so energy is restored between rounds.
     *
     * @param array{0: array{gladiator: Gladiator, strategy: Strategy, schoolId: int}, 1: array{gladiator: Gladiator, strategy: Strategy, schoolId: int}} $fighters
     * @return array{MatchDecision, int}
     */
    private function fight(int $matchId, array $fighters, DateTimeImmutable $now, int $earlierSide): array
    {
        $setups = [];
        foreach ($fighters as $side => ['gladiator' => $g, 'strategy' => $strategy]) {
            // The set worn at fight time is frozen into the battle inputs (D-69).
            $setups[] = new FighterSetup(
                $side, $g->id, $g->name, $g->class, $g->traits, $g->currentHealth, $g->maxHealth(), $strategy,
                $this->equipment->equippedBy($g->id)?->combatData(),
            );
        }
        $seed = $this->randomizer->getInt(0, PHP_INT_MAX);
        $result = $this->simulator->run($setups, $seed);

        $battleId = $this->battles->create(
            null,
            '1x1',
            BattleSimulator::SCHEMA_VERSION,
            $seed,
            ['format' => '1x1', 'tournamentMatchId' => $matchId, 'fighters' => array_map(static fn (FighterSetup $s): array => $s->toArray(), $setups)],
            $result->log,
            $result->outcome,
            $result->winnerSide,
            $result->ticks,
            $now,
            $matchId,
        );

        $healthAfter = $result->healthByGladiator();
        foreach ($fighters as $side => ['gladiator' => $g, 'strategy' => $strategy, 'schoolId' => $schoolId]) {
            $this->battles->addParticipant($battleId, [
                'side' => $side,
                'slot' => 0,
                'school_id' => $schoolId,
                'gladiator_id' => $g->id,
                'gladiator_name' => $g->name,
                'gladiator_class' => $g->class->value,
                'strategy' => $strategy->value,
                'result' => ArenaResult::forSide($result, $side)->value,
                'reward' => 0,
                'health_before' => $g->currentHealth,
                'health_after' => $healthAfter[$g->id],
            ]);
        }
        // Injuries, lower maximum health and capped current health (D-63).
        $this->aftermath->apply($result, $battleId, [$fighters[0]['gladiator'], $fighters[1]['gladiator']], $now);

        $decision = MatchDecision::fromBattle(
            $result->winnerSide,
            [$healthAfter[$fighters[0]['gladiator']->id], $healthAfter[$fighters[1]['gladiator']->id]],
            [$fighters[0]['gladiator']->maxHealth(), $fighters[1]['gladiator']->maxHealth()],
            $earlierSide,
        );

        return [$decision, $battleId];
    }

    /**
     * Pays the configured reward for each place once (D-60). No amounts are approved yet: with null amounts nothing
     * is paid.
     *
     * @param array<string, int> $places place => registration id
     */
    private function payRewards(int $tournamentId, array $places, DateTimeImmutable $now): void
    {
        foreach ($places as $place => $registrationId) {
            $amount = (int) ($this->rewards[$place] ?? 0);
            if ($amount <= 0 || !$this->tournaments->recordReward($tournamentId, $place, $registrationId, $amount, $now)) {
                continue;
            }
            $schoolId = (int) $this->tournaments->registration($registrationId)['school_id'];
            $school = $this->schools->findByIdsForUpdate([$schoolId])[$schoolId];
            $balance = $school->balance + $amount;
            $this->schools->updateBalance($schoolId, $balance);
            $this->ledger->record($schoolId, LedgerRepository::TOURNAMENT_REWARD, $amount, $balance, 'tournament', $tournamentId);
        }
    }

    // ---------------------------------------------------------------- reading

    /**
     * Everything the tournament screen needs for this school (raw; TournamentPresenter shapes it).
     *
     * @return array<string, mixed>
     */
    public function overview(int $userId): array
    {
        $now = $this->clock->now();
        $school = $this->schools->findByUserId($userId) ?? throw new NotFoundException('School not found.');
        $cycle = $this->schedule->cycleStart($now);
        $cycleRow = $this->tournaments->cycle($cycle);
        $registered = $cycleRow === null ? 0 : $this->tournaments->countRegistered($cycle);
        $formed = $cycleRow !== null && $cycleRow['status'] === 'formed';
        $preview = $formed
            ? ['tournaments' => (int) $cycleRow['tournament_count'], 'remaining' => (int) $cycleRow['excluded_count']]
            : $this->formation->preview($registered);

        $registration = $this->tournaments->relevantRegistration($cycle, $school->id);
        $data = [
            'now' => $now,
            'cycle' => $cycle,
            'nextCycle' => $this->schedule->nextCycleStart($now),
            'formed' => $formed,
            'registered' => $registered,
            'preview' => $preview,
            'registration' => $registration,
            'roster' => [],
            'candidates' => [],
            'tournament' => null,
        ];

        if ($registration === null) {
            $data['candidates'] = $this->candidates($school->id, $now);

            return $data;
        }

        $registrationId = (int) $registration['id'];
        foreach ($this->tournaments->roster($registrationId) as $member) {
            $gladiator = $this->gladiators->findActive($school->id, $member['gladiator_id']);
            if ($gladiator !== null) {
                $data['roster'][] = [
                    'gladiator' => $gladiator->recoveredAt($this->recovery, $now),
                    'locked' => $member['locked'],
                    'injuries' => $this->injuries->activeFor($gladiator->id),
                ];
            }
        }
        if ($registration['tournament_id'] !== null) {
            $data['tournament'] = $this->tournamentView((int) $registration['tournament_id'], $registrationId, $now);
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function tournamentView(int $tournamentId, int $myRegistrationId, DateTimeImmutable $now): array
    {
        $tournament = $this->tournaments->tournament($tournamentId);
        $cycle = new DateTimeImmutable($tournament['cycle_starts_at']);
        $entrants = [];
        foreach ($this->tournaments->entrants($tournamentId) as $entrant) {
            $entrants[(int) $entrant['id']] = $entrant;
        }
        $matches = [];
        foreach ($this->tournaments->matches($tournamentId) as $match) {
            // Revealed once the match is fought: which gladiator each side sent (no strategies, as in D-43).
            $fighters = [];
            if ($match['battle_id'] !== null) {
                foreach ($this->battles->participants((int) $match['battle_id']) as $p) {
                    $registrationId = (int) ($p['side'] === 0 || $p['side'] === '0' ? $match['registration_a'] : $match['registration_b']);
                    $fighters[$registrationId] = [
                        'name' => $p['gladiator_name'],
                        'class' => $p['gladiator_class'],
                        'healthBefore' => (int) $p['health_before'],
                        'healthAfter' => (int) $p['health_after'],
                    ];
                }
            }
            $match['fighters'] = $fighters;
            $matches[] = $match;
        }
        $nextRound = $tournament['status'] === 'running' ? (int) $tournament['rounds_played'] + 1 : null;

        return [
            'row' => $tournament,
            'cycle' => $cycle,
            'entrants' => $entrants,
            'matches' => $matches,
            'nextRound' => $nextRound,
            'myMatch' => $nextRound === null ? null : $this->tournaments->matchOf($myRegistrationId, $nextRound),
            'mySelection' => $nextRound === null ? null : $this->tournaments->selection($myRegistrationId, $nextRound),
            'preparing' => $nextRound !== null && $this->schedule->isPreparing($cycle, $nextRound, $now),
            'rewards' => $this->tournaments->rewards($tournamentId),
        ];
    }

    /**
     * The school's gladiators with whether each may be registered, and why not.
     *
     * @return list<array{gladiator: Gladiator, reason: string|null}>
     */
    private function candidates(int $schoolId, DateTimeImmutable $now): array
    {
        $list = [];
        foreach ($this->gladiators->listActive($schoolId) as $gladiator) {
            $gladiator = $gladiator->recoveredAt($this->recovery, $now);
            $reason = match (true) {
                $this->arenaRequests->requestOfGladiator($gladiator->id) !== null => 'In an arena request',
                $this->tournaments->lockingRegistration($gladiator->id) !== null => 'In another tournament',
                $gladiator->currentHealth < 1 => 'No health left',
                default => null,
            };
            $list[] = ['gladiator' => $gladiator, 'reason' => $reason];
        }

        return $list;
    }

    // ---------------------------------------------------------------- helpers

    private function lockSchool(int $userId): School
    {
        return $this->schools->findByUserIdForUpdate($userId) ?? throw new NotFoundException('School not found.');
    }

    /**
     * Locks the gladiator row and checks it may be registered (D-56, owner's decision): active, at least 1 health,
     * not in an open arena request, not locked in a tournament.
     */
    private function eligibleForRegistration(int $schoolId, int $gladiatorId, DateTimeImmutable $now): Gladiator
    {
        $gladiator = $this->gladiators->findActiveForUpdate($schoolId, $gladiatorId)
            ?? throw new NotFoundException('Gladiator not found.');
        if ($this->arenaRequests->requestOfGladiator($gladiator->id) !== null) {
            throw new BusinessRuleException('gladiator_busy', "{$gladiator->name} is entered in an arena request.");
        }
        if ($this->tournaments->lockingRegistration($gladiator->id) !== null) {
            throw new BusinessRuleException('gladiator_in_tournament', "{$gladiator->name} is already registered for a tournament.");
        }
        if ($gladiator->recoveredAt($this->recovery, $now)->currentHealth < 1) {
            throw new BusinessRuleException('gladiator_exhausted', "{$gladiator->name} has no health left to fight.");
        }

        return $gladiator;
    }
}
