<?php

declare(strict_types=1);

namespace App\Domain\Gladiators;

/**
 * A freshly generated gladiator, before it belongs to any school.
 */
final readonly class GeneratedGladiator
{
    public function __construct(
        public string $name,
        public GladiatorClass $class,
        public Traits $traits,
        public int $baseMaxHealth,
    ) {
    }
}
