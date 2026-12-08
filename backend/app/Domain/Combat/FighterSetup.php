<?php

declare(strict_types=1);

namespace App\Domain\Combat;

use App\Domain\Gladiators\GladiatorClass;
use App\Domain\Gladiators\Traits;
use InvalidArgumentException;

/**
 * Frozen input for one fighter. Everything the simulator needs, nothing from the database.
 */
final readonly class FighterSetup
{
    public function __construct(
        public int $side,
        public int $gladiatorId,
        public string $name,
        public GladiatorClass $class,
        public Traits $traits,
        public int $health,
        public int $maxHealth,
        public Strategy $strategy,
    ) {
        if ($health < 1 || $health > $maxHealth) {
            throw new InvalidArgumentException('A fighter needs health between 1 and its maximum.');
        }
        if ($side !== 0 && $side !== 1) {
            throw new InvalidArgumentException('Side must be 0 or 1.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'side' => $this->side,
            'gladiatorId' => $this->gladiatorId,
            'name' => $this->name,
            'class' => $this->class->value,
            'traits' => $this->traits->toArray(),
            'health' => $this->health,
            'maxHealth' => $this->maxHealth,
            'strategy' => $this->strategy->value,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (int) $data['side'],
            (int) $data['gladiatorId'],
            (string) $data['name'],
            GladiatorClass::from((string) $data['class']),
            Traits::fromRow($data['traits']),
            (int) $data['health'],
            (int) $data['maxHealth'],
            Strategy::from((string) $data['strategy']),
        );
    }
}
