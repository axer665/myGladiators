<?php

declare(strict_types=1);

namespace Tests\Unit\Domain;

use App\Domain\School\Barracks;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BarracksTest extends TestCase
{
    /**
     * Confirmed rule, docs/02 §2.2.
     *
     * @return array<string, array{int, int}>
     */
    public static function capacities(): array
    {
        return [
            'level 1' => [1, 4],
            'level 2' => [2, 6],
            'level 5' => [5, 12],
            'level 10' => [10, 22],
        ];
    }

    #[DataProvider('capacities')]
    public function testCapacity(int $level, int $capacity): void
    {
        self::assertSame($capacity, Barracks::capacity($level));
    }

    public function testLevelsOutsideOneToTenAreRejected(): void
    {
        foreach ([0, 11] as $level) {
            try {
                Barracks::capacity($level);
                self::fail("Level {$level} should be rejected.");
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }
}
