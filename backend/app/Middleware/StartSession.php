<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Middleware;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session\Session;

final class StartSession implements Middleware
{
    public function __construct(private readonly Session $session)
    {
    }

    public function handle(Request $request, callable $next): Response
    {
        $this->session->start();

        $response = $next($request);

        // Pages that show session-specific content must never be cached.
        return $response->header('Cache-Control') === null
            ? $response->withHeader('Cache-Control', 'no-store')
            : $response;
    }
}
