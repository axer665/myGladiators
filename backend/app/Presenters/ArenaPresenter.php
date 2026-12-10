<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Domain\Combat\Strategy;
use App\Domain\Gladiators\GladiatorClass;
use App\Models\ArenaRequest;
use App\Services\Arena\ArenaRequestView;

/**
 * JSON shape of the arena. The opponent's gladiator is shown by name, class and health only, and the
 * opponent's strategy stays hidden (D-43). Hidden traits and battle seeds never leave the server.
 */
final class ArenaPresenter
{
    public function __construct(private readonly GladiatorPresenter $gladiators)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(ArenaRequest $request): array
    {
        return [
            'id' => $request->id,
            'format' => $request->format,
            'allowedClasses' => array_map(GladiatorPresenter::gladiatorClass(...), $request->allowedClasses),
            'status' => $request->status,
            'createdAt' => $request->createdAt->format(DATE_ATOM),
            'creator' => $request->creatorName,
            'joiner' => $request->joinerName,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function request(ArenaRequestView $view): array
    {
        $request = $view->request;
        $sides = [];
        foreach ([0, 1] as $side) {
            $name = $side === 0 ? $request->creatorName : $request->joinerName;
            $lineup = $view->lineups[$side] ?? [];
            $mine = $side === $view->viewerSide;
            $sides[] = [
                'side' => $side,
                'school' => $name,
                'mine' => $mine,
                'ready' => $lineup !== [] && $lineup[0]['entry']->ready,
                // Lineup order (slot 0 first); null until the school has chosen.
                'lineup' => $lineup === [] ? null : array_map(fn (array $member): array => [
                    'gladiator' => $mine
                        ? $this->gladiators->gladiator($member['gladiator'])
                        : [
                            'id' => $member['gladiator']->id,
                            'name' => $member['gladiator']->name,
                            'class' => GladiatorPresenter::gladiatorClass($member['gladiator']->class),
                            'health' => [
                                'current' => $member['gladiator']->currentHealth,
                                'max' => $member['gladiator']->maxHealth(),
                            ],
                        ],
                    'strategy' => $mine ? self::strategy($member['entry']->strategy) : null,
                ], $lineup),
            ];
        }

        return $this->summary($request) + [
            'role' => match ($view->viewerSide) {
                0 => 'creator',
                1 => 'joiner',
                default => 'visitor',
            },
            'teamSize' => $view->teamSize,
            'sides' => $sides,
            'battleId' => $view->battleId,
        ];
    }

    /**
     * @param array<string, mixed> $row from BattleRepository::recentForSchool
     * @return array<string, mixed>
     */
    public function battleSummary(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'format' => (string) $row['format'],
            'foughtAt' => (new \DateTimeImmutable((string) $row['fought_at']))->format(DATE_ATOM),
            'result' => (string) $row['result'],
            'reward' => (int) $row['reward'],
            'gladiator' => (string) $row['gladiator_name'],
            'opponent' => (string) $row['opponent_name'],
            'opponentGladiator' => (string) $row['opponent_gladiator'],
        ];
    }

    /**
     * @param array{battle: array<string, mixed>, participants: list<array<string, mixed>>, viewerSide: int} $data
     * @return array<string, mixed>
     */
    public function battle(array $data): array
    {
        $battle = $data['battle'];
        $sides = [];
        foreach ($data['participants'] as $p) {
            $side = (int) $p['side'];
            $mine = $side === $data['viewerSide'];
            $sides[$side] ??= [
                'side' => $side,
                'school' => (string) $p['username'],
                'mine' => $mine,
                'result' => (string) $p['result'],
                'reward' => 0,
                'fighters' => [],
            ];
            $sides[$side]['reward'] += (int) $p['reward'];
            $sides[$side]['fighters'][] = [
                'gladiator' => [
                    'id' => (int) $p['gladiator_id'],
                    'name' => (string) $p['gladiator_name'],
                    'class' => GladiatorPresenter::gladiatorClass(GladiatorClass::from((string) $p['gladiator_class'])),
                ],
                'strategy' => $mine ? self::strategy(Strategy::from((string) $p['strategy'])) : null,
                'health' => ['before' => (int) $p['health_before'], 'after' => (int) $p['health_after']],
            ];
        }
        ksort($sides);
        $sides = array_values($sides);

        return [
            'id' => (int) $battle['id'],
            'requestId' => $battle['request_id'] === null ? null : (int) $battle['request_id'],
            'tournamentMatchId' => isset($battle['tournament_match_id']) ? (int) $battle['tournament_match_id'] : null,
            'format' => (string) $battle['format'],
            'outcome' => (string) $battle['outcome'],
            'winnerSide' => $battle['winner_side'] === null ? null : (int) $battle['winner_side'],
            'ticks' => (int) $battle['ticks'],
            'foughtAt' => (new \DateTimeImmutable((string) $battle['fought_at']))->format(DATE_ATOM),
            'viewerSide' => $data['viewerSide'],
            'sides' => $sides,
            'log' => $battle['log'],
        ];
    }

    /**
     * @return array{id: string, name: string}
     */
    public static function strategy(Strategy $strategy): array
    {
        return ['id' => $strategy->value, 'name' => $strategy->label()];
    }
}
