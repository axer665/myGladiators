<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Csrf;
use App\Core\Request;
use App\Core\Response;
use App\Services\Auth\AuthService;

final class SessionController
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly Csrf $csrf,
    ) {
    }

    /**
     * Public: tells the client whether it is logged in, and hands out the CSRF token.
     */
    public function show(Request $request): Response
    {
        $user = $this->auth->user();

        return Response::json(['data' => [
            'user' => $user?->toPublicArray(),
            'csrfToken' => $this->csrf->token(),
        ]]);
    }
}
