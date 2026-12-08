<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Exceptions\HttpException;
use App\Core\Middleware;
use App\Core\Request;
use App\Core\Response;
use App\Services\Auth\AuthService;

/**
 * Protects game pages and APIs. Guests get 401 (API) or a redirect to /login (pages).
 * On success the current user is available as the "user" request attribute.
 */
final class Authenticate implements Middleware
{
    public function __construct(private readonly AuthService $auth)
    {
    }

    public function handle(Request $request, callable $next): Response
    {
        $user = $this->auth->user();

        if ($user === null) {
            if ($request->wantsJson()) {
                throw HttpException::unauthorized();
            }

            return Response::redirect('/login');
        }

        $request->setAttribute('user', $user);

        return $next($request);
    }
}
