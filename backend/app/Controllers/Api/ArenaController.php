<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Request;
use App\Core\Response;
use App\Domain\Combat\Strategy;
use App\Models\User;
use App\Presenters\ArenaPresenter;
use App\Presenters\GladiatorPresenter;
use App\Services\Arena\ArenaRequestView;
use App\Services\Arena\ArenaService;
use App\Validators\ArenaValidator;

final class ArenaController
{
    /**
     * @param list<string> $formats playable formats (D-37)
     * @param array{win: int, draw: int, loss: int} $rewards
     */
    public function __construct(
        private readonly ArenaService $arena,
        private readonly ArenaValidator $validator,
        private readonly ArenaPresenter $presenter,
        private readonly array $formats,
        private readonly array $playableClasses,
        private readonly array $rewards,
    ) {
    }

    public function index(Request $request): Response
    {
        $overview = $this->arena->overview(self::userId($request));

        return Response::json(['data' => [
            'formats' => $this->formats,
            'upcomingFormats' => ['2x2'],
            'classes' => array_map(
                static fn (string $c): array => GladiatorPresenter::gladiatorClass(\App\Domain\Gladiators\GladiatorClass::from($c)),
                $this->playableClasses,
            ),
            'strategies' => array_map(ArenaPresenter::strategy(...), Strategy::cases()),
            'rewards' => $this->rewards,
            'joinable' => array_map($this->presenter->summary(...), $overview['joinable']),
            'mine' => array_map($this->presenter->request(...), $overview['mine']),
            'battles' => array_map($this->presenter->battleSummary(...), $overview['battles']),
        ]]);
    }

    public function create(Request $request): Response
    {
        $input = $this->validator->request($request->body());
        $view = $this->arena->create(self::userId($request), $input['format'], $input['allowedClasses']);

        return $this->view($view, 201);
    }

    public function show(Request $request): Response
    {
        return $this->view($this->arena->get(self::userId($request), self::id($request)));
    }

    public function join(Request $request): Response
    {
        return $this->view($this->arena->join(self::userId($request), self::id($request)));
    }

    public function leave(Request $request): Response
    {
        $this->arena->leave(self::userId($request), self::id($request));

        return Response::json(['data' => ['left' => true]]);
    }

    public function cancel(Request $request): Response
    {
        $this->arena->cancel(self::userId($request), self::id($request));

        return Response::json(['data' => ['cancelled' => true]]);
    }

    public function lineup(Request $request): Response
    {
        $input = $this->validator->lineup($request->body());

        return $this->view($this->arena->setLineup(self::userId($request), self::id($request), $input['gladiatorId'], $input['strategy']));
    }

    public function ready(Request $request): Response
    {
        $userId = self::userId($request);
        $battleId = $this->arena->ready($userId, self::id($request));

        return Response::json(['data' => [
            'battleId' => $battleId,
            'request' => $this->presenter->request($this->arena->get($userId, self::id($request))),
        ]]);
    }

    public function battle(Request $request): Response
    {
        return Response::json(['data' => $this->presenter->battle($this->arena->battle(self::userId($request), self::id($request)))]);
    }

    private function view(ArenaRequestView $view, int $status = 200): Response
    {
        return Response::json(['data' => $this->presenter->request($view)], $status);
    }

    private static function id(Request $request): int
    {
        return (int) $request->param('id');
    }

    private static function userId(Request $request): int
    {
        /** @var User $user */
        $user = $request->attribute('user');

        return $user->id;
    }
}
