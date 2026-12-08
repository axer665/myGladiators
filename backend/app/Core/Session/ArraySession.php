<?php

declare(strict_types=1);

namespace App\Core\Session;

/**
 * In-memory session for tests. One instance plays the role of one browser.
 */
final class ArraySession implements Session
{
    /** @var array<string, mixed> */
    private array $data = [];

    private string $id;

    public function __construct()
    {
        $this->id = self::newId();
    }

    public function start(): void
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
    }

    public function remove(string $key): void
    {
        unset($this->data[$key]);
    }

    public function regenerate(): void
    {
        $this->id = self::newId();
    }

    public function destroy(): void
    {
        $this->data = [];
        $this->id = self::newId();
    }

    public function id(): string
    {
        return $this->id;
    }

    private static function newId(): string
    {
        return bin2hex(random_bytes(16));
    }
}
