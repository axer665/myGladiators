<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Middleware;
use App\Core\Request;
use App\Core\Response;
use App\Services\Auth\AuthService;

/**
 * Sends logged-in users from the login/registration pages to their school.
 */
final class RedirectIfAuthenticated implements Middleware
{
    public function __construct(private readonly AuthService $auth)
    {
    }

    public function handle(Request $request, callable $next): Response
    {
        if ($this->auth->user() !== null) {
            return Response::redirect('/school');
        }

        return $next($request);
    }
}
