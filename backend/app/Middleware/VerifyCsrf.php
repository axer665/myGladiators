<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Csrf;
use App\Core\Exceptions\HttpException;
use App\Core\Middleware;
use App\Core\Request;
use App\Core\Response;

/**
 * Rejects every state-changing request without a valid CSRF token.
 */
final class VerifyCsrf implements Middleware
{
    private const array SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function __construct(private readonly Csrf $csrf)
    {
    }

    public function handle(Request $request, callable $next): Response
    {
        if (!in_array($request->method(), self::SAFE_METHODS, true)) {
            $token = $request->header(Csrf::HEADER);
            if ($token === null) {
                $field = $request->input(Csrf::FORM_FIELD);
                $token = is_string($field) ? $field : null;
            }

            if (!$this->csrf->isValid($token)) {
                throw HttpException::csrfMismatch();
            }
        }

        return $next($request);
    }
}
