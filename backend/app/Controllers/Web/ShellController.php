<?php

declare(strict_types=1);

namespace App\Controllers\Web;

use App\Core\Csrf;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;

/**
 * Serves the game shell (the page that loads the JavaScript application).
 * Only reachable through the Authenticate middleware.
 */
final class ShellController
{
    public function __construct(
        private readonly View $view,
        private readonly Csrf $csrf,
    ) {
    }

    public function show(Request $request): Response
    {
        return Response::html($this->view->render('shell', [
            'csrfToken' => $this->csrf->token(),
        ], null));
    }
}
