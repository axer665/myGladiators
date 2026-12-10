<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Request;
use App\Core\Response;
use App\Models\User;
use App\Presenters\MassagePresenter;
use App\Services\School\MassageService;
use App\Validators\MassageValidator;

/**
 * Massage room screen and treatments. A treatment answers with the refreshed screen.
 */
final class MassageController
{
    public function __construct(
        private readonly MassageService $massage,
        private readonly MassageValidator $validator,
        private readonly MassagePresenter $presenter,
    ) {
    }

    public function show(Request $request): Response
    {
        return Response::json(['data' => $this->presenter->overview($this->massage->overview(self::userId($request)))]);
    }

    public function treat(Request $request): Response
    {
        $input = $this->validator->treatment($request->body());
        $data = $this->massage->heal(self::userId($request), $input['gladiatorId'], $input['health']);

        return Response::json(['data' => $this->presenter->overview($data)]);
    }

    private static function userId(Request $request): int
    {
        /** @var User $user */
        $user = $request->attribute('user');

        return $user->id;
    }
}
