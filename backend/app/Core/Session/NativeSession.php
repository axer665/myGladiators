<?php

declare(strict_types=1);

namespace App\Core\Session;

use RuntimeException;

/**
 * Server-side PHP session stored by the native handler (files on a Docker volume).
 * Cookie: HttpOnly, SameSite=Lax, Secure when configured (HTTPS).
 */
final class NativeSession implements Session
{
    /**
     * @param array{name: string, secure: bool, samesite: string} $config
     */
    public function __construct(private readonly array $config)
    {
    }

    public function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        session_name($this->config['name']);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $this->config['secure'],
            'httponly' => true,
            'samesite' => $this->config['samesite'],
        ]);

        if (!session_start()) {
            throw new RuntimeException('Could not start the session.');
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $this->start();

        return $_SESSION[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->start();
        $_SESSION[$key] = $value;
    }

    public function remove(string $key): void
    {
        $this->start();
        unset($_SESSION[$key]);
    }

    public function regenerate(): void
    {
        $this->start();
        session_regenerate_id(true);
    }

    public function destroy(): void
    {
        $this->start();
        $_SESSION = [];

        $params = session_get_cookie_params();
        setcookie(session_name() ?: $this->config['name'], '', [
            'expires' => time() - 42000,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'] ?: $this->config['samesite'],
        ]);

        session_destroy();
    }

    public function id(): string
    {
        $this->start();

        return (string) session_id();
    }
}
