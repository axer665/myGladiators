<?php

declare(strict_types=1);

namespace Tests\Unit\Domain;

use App\Domain\Gladiators\Traits;
use App\Domain\Gladiators\TraitScale;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class TraitsTest extends TestCase
{
    public function testTotal(): void
    {
        self::assertSame(250, (new Traits(10, 40, 100, 100))->total());
    }

    public function testValuesOutsideOneToHundredAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Traits(0, 50, 50, 50);
    }

    public function testValueAboveHundredIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Traits(50, 50, 50, 101);
    }

    public function testScaleDescribesBandBoundaries(): void
    {
        $scale = new TraitScale([50 => 'average', 25 => 'weak', 100 => 'exceptional', 75 => 'strong']);

        self::assertSame('weak', $scale->describe(1));
        self::assertSame('weak', $scale->describe(25));
        self::assertSame('average', $scale->describe(26));
        self::assertSame('strong', $scale->describe(75));
        self::assertSame('exceptional', $scale->describe(100));
    }

    public function testScaleDescribesAllFourTraits(): void
    {
        $scale = new TraitScale([50 => 'low', 100 => 'high']);

        self::assertSame(
            ['strength' => 'low', 'agility' => 'high', 'accuracy' => 'low', 'endurance' => 'high'],
            $scale->describeAll(new Traits(1, 51, 50, 100)),
        );
    }

    public function testScaleMustCoverUpToHundred(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TraitScale([50 => 'low', 90 => 'high']);
    }
}
