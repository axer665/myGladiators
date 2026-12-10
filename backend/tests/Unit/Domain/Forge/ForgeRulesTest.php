<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Forge;

use App\Domain\Forge\EquipmentAttribute;
use App\Domain\Forge\EquipmentGenerator;
use App\Domain\Forge\ForgeRules;
use App\Domain\Forge\Quality;
use App\Domain\Gladiators\GladiatorClass;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * Forge rules (D-66, D-67): storage capacity, offers and quality per level, which bonuses each class gets, generation.
 */
final class ForgeRulesTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $balance;

    protected function setUp(): void
    {
        $this->balance = require dirname(__DIR__, 4) . '/config/balance.php';
    }

    private function rules(?array $forge = null): ForgeRules
    {
        return new ForgeRules($forge ?? $this->balance['forge'], $this->balance['combat']);
    }

    private function generator(?array $forge = null, int $seed = 1): EquipmentGenerator
    {
        return new EquipmentGenerator(new Randomizer(new Xoshiro256StarStar($seed)), $this->rules($forge));
    }

    public function testStorageCapacityIsFourPlusTwoPerLevel(): void
    {
        $capacities = array_map(ForgeRules::storageCapacity(...), range(1, 10));
        self::assertSame([4, 6, 8, 10, 12, 14, 16, 18, 20, 22], $capacities);
    }

    public function testUnknownLevelsAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ForgeRules::storageCapacity(11);
    }

    public function testLevelOneOffersTwoSetsAndHigherLevelsFollowTheConfiguration(): void
    {
        $rules = $this->rules();
        self::assertSame(2, $rules->offerCount(1));
        for ($level = 2; $level <= 10; $level++) {
            self::assertSame($this->balance['forge']['offers_by_level'][$level], $rules->offerCount($level));
            self::assertGreaterThan($rules->offerCount($level - 1), $rules->offerCount($level), 'upgrades add offers');
            self::assertGreaterThan(
                $rules->qualityWeights($level - 1)['excellent'] / array_sum($rules->qualityWeights($level - 1)),
                $rules->qualityWeights($level)['excellent'] / array_sum($rules->qualityWeights($level)),
                'upgrades make excellent sets more likely',
            );
        }
    }

    public function testLevelOneMustOfferTwoSets(): void
    {
        $forge = $this->balance['forge'];
        $forge['offers_by_level'][1] = 3;
        $this->expectException(InvalidArgumentException::class);
        $this->rules($forge);
    }

    public function testBonusesOnlyForPiecesTheClassHas(): void
    {
        $names = fn (GladiatorClass $class): array => array_map(
            static fn (EquipmentAttribute $a): string => $a->value,
            $this->rules()->attributesFor($class),
        );
        self::assertSame(['strike_damage', 'block_chance', 'body_protection', 'head_protection', 'leg_protection', 'injury_resistance'], $names(GladiatorClass::Murmillo));
        self::assertNotContains('block_chance', $names(GladiatorClass::Dimachaerus), 'no shield');
        self::assertNotContains('block_chance', $names(GladiatorClass::Hoplomachus), 'no shield in the kit');
        self::assertSame(['strike_damage', 'body_protection', 'injury_resistance'], $names(GladiatorClass::Retiarius), 'no shield, helmet or greaves');
        self::assertNotContains('critical_hit_chance', $names(GladiatorClass::Secutor), 'no critical chance mechanic');
    }

    public function testTheConfiguredAttributeListCanBeNarrowed(): void
    {
        $forge = $this->balance['forge'];
        $forge['attributes'] = ['strike_damage'];
        $set = $this->generator($forge)->generate(1);
        self::assertSame(['strike_damage'], array_keys($set->bonuses));
    }

    public function testEverySetRollsItsOwnBonusesWithinItsQualityRange(): void
    {
        $generator = $this->generator(seed: 7);
        $seen = [];
        for ($i = 0; $i < 300; $i++) {
            $set = $generator->generate(10);
            [$min, $max] = $this->rules()->bonusRange($set->quality);
            self::assertSame(
                array_map(static fn (EquipmentAttribute $a): string => $a->value, $this->rules()->attributesFor($set->class)),
                array_keys($set->bonuses),
            );
            foreach ($set->bonuses as $percent) {
                self::assertGreaterThanOrEqual($min, $percent);
                self::assertLessThanOrEqual($max, $percent);
            }
            $seen[$set->quality->value][] = json_encode($set->bonuses);
        }
        self::assertSame([2, 10], $this->rules()->bonusRange(Quality::Common));
        self::assertSame([5, 15], $this->rules()->bonusRange(Quality::Good));
        self::assertSame([9, 20], $this->rules()->bonusRange(Quality::Excellent));
        self::assertGreaterThan(20, count(array_unique($seen['common'])), 'common sets are not identical');
    }

    public function testQualityFollowsTheLevelsOdds(): void
    {
        $forge = $this->balance['forge'];
        $forge['quality_weights_by_level'] = [
            1 => ['common' => 1, 'good' => 0, 'excellent' => 0],
            5 => ['common' => 0, 'good' => 0, 'excellent' => 1],
        ];
        $generator = $this->generator($forge);
        self::assertSame(Quality::Common, $generator->generate(1)->quality);
        self::assertSame(Quality::Common, $generator->generate(4)->quality, 'level 4 uses level 1 odds');
        self::assertSame(Quality::Excellent, $generator->generate(5)->quality);

        // With the configured odds, the share of each quality matches the weights.
        $counts = ['common' => 0, 'good' => 0, 'excellent' => 0];
        $generator = $this->generator(seed: 3);
        for ($i = 0; $i < 5000; $i++) {
            $counts[$generator->generate(1)->quality->value]++;
        }
        $weights = $this->rules()->qualityWeights(1);
        foreach ($counts as $quality => $count) {
            self::assertEqualsWithDelta($weights[$quality] / array_sum($weights), $count / 5000, 0.02, $quality);
        }
    }

    public function testPricesAndContentsComeFromTheConfiguration(): void
    {
        self::assertSame(150, $this->rules()->price(Quality::Common));
        self::assertSame(['Trident', 'Net', 'Dagger', 'Shoulder guard'], $this->rules()->components(GladiatorClass::Retiarius));
        self::assertSame(['Two short swords', 'Helmet', 'Light armour', 'Greaves'], $this->rules()->components(GladiatorClass::Dimachaerus));
    }
}
