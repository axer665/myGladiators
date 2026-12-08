<?php

declare(strict_types=1);

namespace App\Core;

interface Middleware
{
    /**
     * Either returns a response directly or delegates to $next.
     *
     * @param callable(Request): Response $next
     */
    public function handle(Request $request, callable $next): Response;
}
