<?php

declare(strict_types=1);

namespace App\Domain\Forge;

use App\Domain\Gladiators\GladiatorClass;

final readonly class GeneratedSet
{
    /**
     * @param array<string, int> $bonuses attribute => percent
     */
    public function __construct(
        public GladiatorClass $class,
        public Quality $quality,
        public array $bonuses,
    ) {
    }
}
