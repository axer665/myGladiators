<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Session\Session;

/**
 * Synchronizer-token CSRF protection. One token per session; forms send it
 * as the _csrf field, JavaScript sends it in the X-CSRF-Token header.
 */
final class Csrf
{
    public const string SESSION_KEY = '_csrf_token';
    public const string FORM_FIELD = '_csrf';
    public const string HEADER = 'X-CSRF-Token';

    public function __construct(private readonly Session $session)
    {
    }

    public function token(): string
    {
        $token = $this->session->get(self::SESSION_KEY);

        if (!is_string($token) || $token === '') {
            $token = $this->regenerate();
        }

        return $token;
    }

    public function regenerate(): string
    {
        $token = bin2hex(random_bytes(32));
        $this->session->set(self::SESSION_KEY, $token);

        return $token;
    }

    public function isValid(?string $submitted): bool
    {
        $expected = $this->session->get(self::SESSION_KEY);

        return is_string($expected)
            && $expected !== ''
            && is_string($submitted)
            && hash_equals($expected, $submitted);
    }
}
