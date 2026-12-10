<?php

declare(strict_types=1);

namespace App\Domain\Combat;

use App\Domain\Forge\EquipmentAttribute;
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
        // The worn forge set, frozen when the fight is set up (D-69): {setId, quality, bonuses: attribute => percent}.
        public ?array $equipment = null,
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
        ] + ($this->equipment === null ? [] : ['equipment' => $this->equipment]);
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
            isset($data['equipment']) ? $data['equipment'] : null,
        );
    }

    /**
     * The worn set's bonus for an attribute in percent; 0 without a set or when the set has no such bonus.
     */
    public function bonus(EquipmentAttribute $attribute): int
    {
        return (int) ($this->equipment['bonuses'][$attribute->value] ?? 0);
    }
}
