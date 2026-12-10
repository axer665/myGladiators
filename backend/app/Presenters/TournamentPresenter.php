<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Domain\Gladiators\GladiatorClass;
use App\Domain\Tournaments\Bracket;
use App\Domain\Tournaments\TournamentSchedule;
use DateTimeImmutable;

/**
 * JSON shape of the tournament screen. Opponents are shown by school; their gladiators only once a match is fought,
 * and their strategies never (as in D-43).
 */
final readonly class TournamentPresenter
{
    public function __construct(private GladiatorPresenter $gladiators, private int $rosterSize)
    {
    }

    /**
     * @param array<string, mixed> $data from TournamentService::overview()
     * @return array<string, mixed>
     */
    public function overview(array $data, TournamentSchedule $schedule): array
    {
        $now = $data['now'];
        $cycle = $data['cycle'];
        $stage = $schedule->stageAt($cycle, $now);
        $registration = $data['registration'];

        return [
            'serverTime' => self::time($now),
            'rosterSize' => $this->rosterSize,
            'schedule' => [
                'timezone' => 'UTC',
                'dailyStarts' => $schedule->dailyStarts(),
                'rounds' => $this->rounds($schedule, $cycle),
            ],
            'cycle' => [
                'startsAt' => self::time($cycle),
                'registrationClosesAt' => self::time($schedule->registrationCloses($cycle)),
                'registrationOpen' => $schedule->isRegistrationOpen($cycle, $now) && !$data['formed'],
                'nextCycleAt' => self::time($data['nextCycle']),
                'stage' => $stage['stage'],
                'stageRound' => $stage['round'],
                'stageLabel' => $this->stageLabel($stage, $schedule),
                'nextChangeAt' => $stage['until'] === null ? self::time($data['nextCycle']) : self::time($stage['until']),
                'formed' => $data['formed'],
                'registered' => $data['registered'],
                'tournaments' => $data['preview']['tournaments'],
                'remaining' => $data['preview']['remaining'],
            ],
            'registration' => $registration === null ? null : [
                'id' => (int) $registration['id'],
                'status' => $registration['status'],
                'cycleStartsAt' => self::time(new DateTimeImmutable($registration['cycle_starts_at'])),
                'registeredAt' => self::time(new DateTimeImmutable($registration['registered_at'])),
                'tournamentId' => $registration['tournament_id'] === null ? null : (int) $registration['tournament_id'],
                'seed' => $registration['seed'] === null ? null : (int) $registration['seed'],
            ],
            'roster' => array_map(fn (array $m): array => [
                ...$this->gladiators->gladiator($m['gladiator']),
                'locked' => $m['locked'],
                'available' => $m['gladiator']->currentHealth >= 1,
                // Injuries do not exist yet (C-9); the field is here so the screen does not change when they do.
                'injuries' => [],
            ], $data['roster']),
            'candidates' => array_map(fn (array $c): array => [
                ...$this->gladiators->gladiator($c['gladiator']),
                'eligible' => $c['reason'] === null,
                'reason' => $c['reason'],
            ], $data['candidates']),
            'tournament' => $data['tournament'] === null ? null : $this->tournament($data['tournament'], $registration, $schedule),
        ];
    }

    /**
     * @param array<string, mixed> $view
     * @param array<string, mixed> $registration
     * @return array<string, mixed>
     */
    private function tournament(array $view, array $registration, TournamentSchedule $schedule): array
    {
        $mine = (int) $registration['id'];
        $row = $view['row'];
        $school = static fn (?int $id): ?string => $id === null ? null : ($view['entrants'][$id]['school'] ?? null);

        $rounds = [];
        foreach ($this->rounds($schedule, $view['cycle']) as $round) {
            $rounds[$round['round']] = [...$round, 'matches' => []];
        }
        foreach ($view['matches'] as $m) {
            $a = (int) $m['registration_a'];
            $b = (int) $m['registration_b'];
            $winner = $m['winner_registration_id'] === null ? null : (int) $m['winner_registration_id'];
            $rounds[(int) $m['round']]['matches'][] = [
                'position' => (int) $m['position'],
                'decided' => $m['status'] === 'decided',
                'decidedBy' => $m['decided_by'],
                'battleId' => $m['battle_id'] === null ? null : (int) $m['battle_id'],
                'sides' => array_map(static fn (int $id): array => [
                    'registrationId' => $id,
                    'school' => $school($id),
                    'mine' => $id === $mine,
                    'won' => $winner === null ? null : $winner === $id,
                    'gladiator' => isset($m['fighters'][$id]) ? [
                        'name' => $m['fighters'][$id]['name'],
                        'class' => GladiatorPresenter::gladiatorClass(GladiatorClass::from($m['fighters'][$id]['class'])),
                        'health' => ['before' => $m['fighters'][$id]['healthBefore'], 'after' => $m['fighters'][$id]['healthAfter']],
                    ] : null,
                ], [$a, $b]),
            ];
        }
        // Rounds not reached yet still show their empty slots.
        foreach ($rounds as $r => &$round) {
            $round['slots'] = Bracket::matchesIn($r);
        }
        unset($round);

        $next = null;
        if ($view['nextRound'] !== null) {
            $match = $view['myMatch'];
            $selection = $view['mySelection'];
            $opponent = $match === null ? null
                : ((int) $match['registration_a'] === $mine ? (int) $match['registration_b'] : (int) $match['registration_a']);
            $next = [
                'round' => $view['nextRound'],
                'name' => $schedule->roundName($view['nextRound']),
                'prepareAt' => self::time($schedule->prepareAt($view['cycle'], $view['nextRound'])),
                'fightAt' => self::time($schedule->fightAt($view['cycle'], $view['nextRound'])),
                'preparing' => $view['preparing'],
                'eliminated' => $match === null,
                'opponent' => $school($opponent),
                'selection' => $selection === null ? null : [
                    'gladiatorId' => (int) $selection['gladiator_id'],
                    'strategy' => $selection['strategy'],
                    'automatic' => (bool) $selection['automatic'],
                    'confirmedAt' => self::time(new DateTimeImmutable($selection['confirmed_at'])),
                ],
            ];
        }

        $winner = $row['winner_registration_id'] === null ? null : (int) $row['winner_registration_id'];

        return [
            'id' => (int) $row['id'],
            'groupNumber' => (int) $row['group_number'],
            'status' => $row['status'],
            'roundsPlayed' => (int) $row['rounds_played'],
            'winner' => $winner === null ? null : ['school' => $school($winner), 'mine' => $winner === $mine],
            'entrants' => array_values(array_map(static fn (array $e): array => [
                'seed' => (int) $e['seed'],
                'school' => $e['school'],
                'mine' => (int) $e['id'] === $mine,
            ], $view['entrants'])),
            'rounds' => array_values($rounds),
            'next' => $next,
            'rewards' => array_map(static fn (array $r): array => [
                'place' => $r['place'],
                'school' => $school((int) $r['registration_id']),
                'amount' => (int) $r['amount'],
            ], $view['rewards']),
        ];
    }

    /**
     * @return list<array{round: int, name: string, prepareAt: string, fightAt: string}>
     */
    private function rounds(TournamentSchedule $schedule, DateTimeImmutable $cycle): array
    {
        $list = [];
        for ($r = 1; $r <= Bracket::ROUNDS; $r++) {
            $list[] = [
                'round' => $r,
                'name' => $schedule->roundName($r),
                'prepareAt' => self::time($schedule->prepareAt($cycle, $r)),
                'fightAt' => self::time($schedule->fightAt($cycle, $r)),
            ];
        }

        return $list;
    }

    /**
     * @param array{stage: string, round: int|null} $stage
     */
    private function stageLabel(array $stage, TournamentSchedule $schedule): string
    {
        return match ($stage['stage']) {
            TournamentSchedule::REGISTRATION => 'Registration open',
            TournamentSchedule::PREPARATION => $schedule->roundName((int) $stage['round']) . ' preparation',
            TournamentSchedule::FIGHTING => $schedule->roundName((int) $stage['round']) . ' fought',
            default => 'Final fought; registration opens again at the next cycle',
        };
    }

    private static function time(DateTimeImmutable $at): string
    {
        return $at->format(DATE_ATOM);
    }
}
