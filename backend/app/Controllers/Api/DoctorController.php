<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Request;
use App\Core\Response;
use App\Models\User;
use App\Presenters\DoctorPresenter;
use App\Services\School\DoctorService;
use App\Validators\DoctorValidator;

/**
 * Doctor screen and treatments. A treatment answers with the refreshed screen.
 */
final class DoctorController
{
    public function __construct(
        private readonly DoctorService $doctor,
        private readonly DoctorValidator $validator,
        private readonly DoctorPresenter $presenter,
    ) {
    }

    public function show(Request $request): Response
    {
        return Response::json(['data' => $this->presenter->overview($this->doctor->overview(self::userId($request)))]);
    }

    public function treat(Request $request): Response
    {
        $data = $this->doctor->treat(self::userId($request), $this->validator->treatment($request->body()));

        return Response::json(['data' => $this->presenter->overview($data)]);
    }

    private static function userId(Request $request): int
    {
        /** @var User $user */
        $user = $request->attribute('user');

        return $user->id;
    }
}
