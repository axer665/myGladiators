<?php

declare(strict_types=1);

namespace App\Domain\Gladiators;

use InvalidArgumentException;
use Random\Randomizer;

/**
 * Generates random gladiators for the slave trader.
 *
 * Confirmed: class and natural traits are random (docs/02 §2.5), and the trader's
 * building level must not make fighters stronger — so nothing here depends on it.
 * The trait distribution is provisional (config/balance.php).
 */
final class GladiatorGenerator
{
    /** @var list<GladiatorClass> */
    private readonly array $classes;

    /**
     * @param list<string> $classes class ids that may be generated
     * @param int $traitRolls each trait is the rounded average of this many uniform 1–100 rolls
     */
    public function __construct(
        private readonly Randomizer $random,
        array $classes,
        private readonly int $traitRolls,
        private readonly int $baseMaxHealth,
    ) {
        if ($classes === []) {
            throw new InvalidArgumentException('At least one class must be available.');
        }
        if ($traitRolls < 1) {
            throw new InvalidArgumentException('traitRolls must be at least 1.');
        }
        $this->classes = array_map(GladiatorClass::from(...), array_values($classes));
    }

    public function generate(): GeneratedGladiator
    {
        return new GeneratedGladiator(
            Names::ALL[$this->random->getInt(0, count(Names::ALL) - 1)],
            $this->classes[$this->random->getInt(0, count($this->classes) - 1)],
            new Traits($this->rollTrait(), $this->rollTrait(), $this->rollTrait(), $this->rollTrait()),
            $this->baseMaxHealth,
        );
    }

    private function rollTrait(): int
    {
        $sum = 0;
        for ($i = 0; $i < $this->traitRolls; $i++) {
            $sum += $this->random->getInt(Traits::MIN, Traits::MAX);
        }

        return (int) round($sum / $this->traitRolls);
    }
}
