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
            $lineup = $view->lineups[$side] ?? null;
            $mine = $side === $view->viewerSide;
            $sides[] = [
                'side' => $side,
                'school' => $name,
                'mine' => $mine,
                'ready' => $lineup !== null && $lineup['entry']->ready,
                'lineup' => $lineup === null ? null : [
                    'gladiator' => $mine
                        ? $this->gladiators->gladiator($lineup['gladiator'])
                        : [
                            'id' => $lineup['gladiator']->id,
                            'name' => $lineup['gladiator']->name,
                            'class' => GladiatorPresenter::gladiatorClass($lineup['gladiator']->class),
                            'health' => [
                                'current' => $lineup['gladiator']->currentHealth,
                                'max' => $lineup['gladiator']->maxHealth(),
                            ],
                        ],
                    'strategy' => $mine ? self::strategy($lineup['entry']->strategy) : null,
                ],
            ];
        }

        return $this->summary($request) + [
            'role' => match ($view->viewerSide) {
                0 => 'creator',
                1 => 'joiner',
                default => 'visitor',
            },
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
            $mine = (int) $p['side'] === $data['viewerSide'];
            $sides[] = [
                'side' => (int) $p['side'],
                'school' => (string) $p['username'],
                'mine' => $mine,
                'gladiator' => [
                    'id' => (int) $p['gladiator_id'],
                    'name' => (string) $p['gladiator_name'],
                    'class' => GladiatorPresenter::gladiatorClass(GladiatorClass::from((string) $p['gladiator_class'])),
                ],
                'strategy' => $mine ? self::strategy(Strategy::from((string) $p['strategy'])) : null,
                'result' => (string) $p['result'],
                'reward' => (int) $p['reward'],
                'health' => ['before' => (int) $p['health_before'], 'after' => (int) $p['health_after']],
            ];
        }

        return [
            'id' => (int) $battle['id'],
            'requestId' => (int) $battle['request_id'],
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
