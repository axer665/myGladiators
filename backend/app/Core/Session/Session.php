<?php

declare(strict_types=1);

namespace App\Core\Session;

interface Session
{
    public function start(): void;

    public function get(string $key, mixed $default = null): mixed;

    public function set(string $key, mixed $value): void;

    public function remove(string $key): void;

    /**
     * Issues a new session id and keeps the data (prevents session fixation).
     */
    public function regenerate(): void;

    /**
     * Removes all data, invalidates the id, and clears the session cookie.
     */
    public function destroy(): void;

    public function id(): string;
}
