<?php

declare(strict_types=1);

namespace App\Domain\Gladiators;

use InvalidArgumentException;

/**
 * Turns a hidden trait value into the word players see (D-22).
 */
final readonly class TraitScale
{
    /** @var array<int, string> upper bound => descriptor, ascending */
    private array $bands;

    /**
     * @param array<int, string> $bands upper bound (inclusive) => descriptor; the last bound must be 100
     */
    public function __construct(array $bands)
    {
        ksort($bands);
        if ($bands === [] || array_key_last($bands) !== Traits::MAX) {
            throw new InvalidArgumentException('The last trait band must end at 100.');
        }
        $this->bands = $bands;
    }

    public function describe(int $value): string
    {
        foreach ($this->bands as $upper => $descriptor) {
            if ($value <= $upper) {
                return $descriptor;
            }
        }

        throw new InvalidArgumentException("Trait value out of range: {$value}");
    }

    /**
     * @return array{strength: string, agility: string, accuracy: string, endurance: string}
     */
    public function describeAll(Traits $traits): array
    {
        return array_map($this->describe(...), $traits->toArray());
    }
}
