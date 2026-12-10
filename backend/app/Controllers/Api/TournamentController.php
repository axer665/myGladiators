<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Request;
use App\Core\Response;
use App\Models\User;
use App\Presenters\TournamentPresenter;
use App\Services\Tournaments\TournamentService;
use App\Validators\TournamentValidator;

/**
 * Tournament screen and the player's actions. Every action answers with the refreshed screen.
 */
final class TournamentController
{
    public function __construct(
        private readonly TournamentService $tournaments,
        private readonly TournamentValidator $validator,
        private readonly TournamentPresenter $presenter,
    ) {
    }

    public function show(Request $request): Response
    {
        return $this->screen($request);
    }

    public function register(Request $request): Response
    {
        $this->tournaments->register(self::userId($request), $this->validator->registration($request->body()));

        return $this->screen($request);
    }

    public function cancel(Request $request): Response
    {
        $this->tournaments->cancel(self::userId($request));

        return $this->screen($request);
    }

    public function select(Request $request): Response
    {
        $input = $this->validator->selection($request->body());
        $this->tournaments->select(self::userId($request), $input['gladiatorId'], $input['strategy']);

        return $this->screen($request);
    }

    private function screen(Request $request): Response
    {
        $data = $this->tournaments->overview(self::userId($request));

        return Response::json(['data' => $this->presenter->overview($data, $this->tournaments->schedule())]);
    }

    private static function userId(Request $request): int
    {
        /** @var User $user */
        $user = $request->attribute('user');

        return $user->id;
    }
}
