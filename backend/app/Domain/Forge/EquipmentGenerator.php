<?php

declare(strict_types=1);

namespace App\Domain\Forge;

use Random\Randomizer;

/**
 * Generates forge offers (D-66, D-67): a random class, a quality from the level's odds, and an independent random
 * bonus within the quality's range for every attribute that applies to the class. Called once per offer; the result
 * is stored and never rolled again.
 */
final readonly class EquipmentGenerator
{
    public function __construct(private Randomizer $random, private ForgeRules $rules)
    {
    }

    public function generate(int $forgeLevel): GeneratedSet
    {
        $classes = $this->rules->classes();
        $class = $classes[$this->random->getInt(0, count($classes) - 1)];
        $quality = $this->quality($this->rules->qualityWeights($forgeLevel));
        [$min, $max] = $this->rules->bonusRange($quality);

        $bonuses = [];
        foreach ($this->rules->attributesFor($class) as $attribute) {
            $bonuses[$attribute->value] = $this->random->getInt($min, $max);
        }

        return new GeneratedSet($class, $quality, $bonuses);
    }

    /**
     * @param array<string, int> $weights
     */
    private function quality(array $weights): Quality
    {
        $roll = $this->random->getInt(1, array_sum($weights));
        foreach ($weights as $quality => $weight) {
            $roll -= $weight;
            if ($roll <= 0) {
                return Quality::from($quality);
            }
        }
        throw new \LogicException('Quality weights must be positive.');
    }
}
