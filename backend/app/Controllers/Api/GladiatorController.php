<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Request;
use App\Core\Response;
use App\Models\User;
use App\Presenters\GladiatorPresenter;
use App\Services\Gladiators\GladiatorService;

final class GladiatorController
{
    public function __construct(
        private readonly GladiatorService $gladiators,
        private readonly GladiatorPresenter $presenter,
    ) {
    }

    public function index(Request $request): Response
    {
        $list = $this->gladiators->list(self::userId($request));

        return Response::json(['data' => array_map($this->presenter->gladiator(...), $list)]);
    }

    public function show(Request $request): Response
    {
        $gladiator = $this->gladiators->get(self::userId($request), (int) $request->param('id'));

        return Response::json(['data' => $this->presenter->gladiator($gladiator)]);
    }

    public function release(Request $request): Response
    {
        $this->gladiators->release(self::userId($request), (int) $request->param('id'));

        return Response::json(['data' => ['released' => true]]);
    }

    private static function userId(Request $request): int
    {
        /** @var User $user */
        $user = $request->attribute('user');

        return $user->id;
    }
}
