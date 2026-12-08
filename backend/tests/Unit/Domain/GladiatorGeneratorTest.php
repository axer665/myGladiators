<?php

declare(strict_types=1);

namespace Tests\Unit\Domain;

use App\Domain\Gladiators\GladiatorClass;
use App\Domain\Gladiators\GladiatorGenerator;
use App\Domain\Gladiators\Names;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

final class GladiatorGeneratorTest extends TestCase
{
    private const array SIX_CLASSES = ['murmillo', 'secutor', 'dimachaerus', 'thraex', 'hoplomachus', 'retiarius'];

    private static function generator(int $seed, array $classes = self::SIX_CLASSES, int $rolls = 2): GladiatorGenerator
    {
        return new GladiatorGenerator(new Randomizer(new Xoshiro256StarStar($seed)), $classes, $rolls, 100);
    }

    public function testSameSeedGivesSameGladiators(): void
    {
        $a = self::generator(42);
        $b = self::generator(42);

        for ($i = 0; $i < 20; $i++) {
            self::assertEquals($a->generate(), $b->generate());
        }
    }

    public function testGeneratedValuesAreInRangeAndFromAllowedClasses(): void
    {
        $generator = self::generator(7);
        $seenClasses = [];

        for ($i = 0; $i < 1000; $i++) {
            $gladiator = $generator->generate();
            $seenClasses[$gladiator->class->value] = true;

            self::assertContains($gladiator->name, Names::ALL);
            self::assertSame(100, $gladiator->baseMaxHealth);
            foreach ($gladiator->traits->toArray() as $value) {
                self::assertGreaterThanOrEqual(1, $value);
                self::assertLessThanOrEqual(100, $value);
            }
        }

        ksort($seenClasses);
        $expected = self::SIX_CLASSES;
        sort($expected);
        self::assertSame($expected, array_keys($seenClasses), 'All six classes appear and nothing else');
    }

    public function testProvocatorIsNeverGeneratedWhenExcluded(): void
    {
        $generator = self::generator(3);

        for ($i = 0; $i < 500; $i++) {
            self::assertNotSame(GladiatorClass::Provocator, $generator->generate()->class);
        }
    }

    public function testMoreRollsClusterTraitsTowardsTheMiddle(): void
    {
        $spread = static function (int $rolls): float {
            $generator = self::generator(11, self::SIX_CLASSES, $rolls);
            $sumOfSquares = 0.0;
            $n = 2000;
            for ($i = 0; $i < $n; $i++) {
                $sumOfSquares += ($generator->generate()->traits->strength - 50.5) ** 2;
            }

            return sqrt($sumOfSquares / $n);
        };

        self::assertLessThan($spread(1), $spread(4));
    }

    public function testRejectsEmptyClassList(): void
    {
        $this->expectException(InvalidArgumentException::class);

        self::generator(1, []);
    }

    public function testRejectsUnknownClass(): void
    {
        $this->expectException(\ValueError::class);

        self::generator(1, ['ninja']);
    }
}
