<?php

declare(strict_types=1);

namespace App\Domain\Tournaments;

use InvalidArgumentException;

/**
 * Splits a cycle's registrations into tournaments (D-55): consecutive groups of exactly `size` in registration order.
 * A remainder smaller than a group is excluded; there are no byes or partial brackets.
 */
final readonly class GroupFormation
{
    public function __construct(private int $size = 8)
    {
        if ($size < 2 || ($size & ($size - 1)) !== 0) {
            throw new InvalidArgumentException('A group size must be a power of two.');
        }
    }

    /**
     * @template T
     * @param list<T> $ordered registrations, earliest first (registered_at, then id)
     * @return array{groups: list<list<T>>, excluded: list<T>}
     */
    public function form(array $ordered): array
    {
        $complete = intdiv(count($ordered), $this->size) * $this->size;

        return [
            'groups' => $complete === 0 ? [] : array_chunk(array_slice($ordered, 0, $complete), $this->size),
            'excluded' => array_slice($ordered, $complete),
        ];
    }

    /**
     * Numbers for the UI while registration is open.
     *
     * @return array{tournaments: int, remaining: int}
     */
    public function preview(int $registered): array
    {
        return ['tournaments' => intdiv($registered, $this->size), 'remaining' => $registered % $this->size];
    }
}
