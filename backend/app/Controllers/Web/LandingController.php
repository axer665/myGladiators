<?php

declare(strict_types=1);

namespace App\Controllers\Web;

use App\Core\Csrf;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\Auth\AuthService;

final class LandingController
{
    public function __construct(
        private readonly View $view,
        private readonly AuthService $auth,
        private readonly Csrf $csrf,
    ) {
    }

    public function show(Request $request): Response
    {
        return Response::html($this->view->render('landing', [
            'title' => 'Gladiator School',
            'user' => $this->auth->user(),
            'csrfToken' => $this->csrf->token(),
        ]));
    }
}
