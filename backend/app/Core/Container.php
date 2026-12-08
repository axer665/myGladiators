<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Explicit service registry. Every service is wired by hand in
 * bootstrap/services.php; there is no reflection or autowiring.
 * Each service is created once per container (one container per request).
 */
final class Container
{
    /** @var array<string, callable(Container): object> */
    private array $factories = [];

    /** @var array<string, object> */
    private array $instances = [];

    /**
     * @param callable(Container): object $factory
     */
    public function set(string $id, callable $factory): void
    {
        $this->factories[$id] = $factory;
        unset($this->instances[$id]);
    }

    /**
     * Registers (or replaces) a ready-made instance.
     */
    public function instance(string $id, object $service): void
    {
        $this->instances[$id] = $service;
    }

    public function has(string $id): bool
    {
        return isset($this->instances[$id]) || isset($this->factories[$id]);
    }

    /**
     * @template T of object
     * @param class-string<T>|string $id
     * @return ($id is class-string<T> ? T : object)
     */
    public function get(string $id): object
    {
        if (isset($this->instances[$id])) {
            return $this->instances[$id];
        }

        if (!isset($this->factories[$id])) {
            throw new RuntimeException("Service not registered: {$id}");
        }

        return $this->instances[$id] = ($this->factories[$id])($this);
    }
}
