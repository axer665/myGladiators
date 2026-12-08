<?php

declare(strict_types=1);

namespace App\Domain\Gladiators;

use InvalidArgumentException;

/**
 * A gladiator's natural traits. Hidden integers 1–100, fixed at generation (D-22).
 * Players never assign them and never see the numbers.
 */
final readonly class Traits
{
    public const int MIN = 1;
    public const int MAX = 100;
    public const array NAMES = ['strength', 'agility', 'accuracy', 'endurance'];

    public function __construct(
        public int $strength,
        public int $agility,
        public int $accuracy,
        public int $endurance,
    ) {
        foreach ($this->toArray() as $name => $value) {
            if ($value < self::MIN || $value > self::MAX) {
                throw new InvalidArgumentException("Trait {$name} must be 1–100, got {$value}.");
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self((int) $row['strength'], (int) $row['agility'], (int) $row['accuracy'], (int) $row['endurance']);
    }

    public function total(): int
    {
        return $this->strength + $this->agility + $this->accuracy + $this->endurance;
    }

    /**
     * @return array{strength: int, agility: int, accuracy: int, endurance: int}
     */
    public function toArray(): array
    {
        return [
            'strength' => $this->strength,
            'agility' => $this->agility,
            'accuracy' => $this->accuracy,
            'endurance' => $this->endurance,
        ];
    }
}
