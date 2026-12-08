<?php

declare(strict_types=1);

namespace App\Services\School;

use App\Models\School;

final readonly class SchoolOverview
{
    /**
     * @param array<string, int> $buildingLevels building type => level
     */
    public function __construct(
        public School $school,
        public array $buildingLevels,
        public int $gladiatorCount,
        public int $barracksCapacity,
    ) {
    }
}
