<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Combat;

use App\Domain\Combat\CombatRules;
use PHPUnit\Framework\TestCase;

final class CombatRulesTest extends TestCase
{
    private CombatRules $rules;

    protected function setUp(): void
    {
        $this->rules = new CombatRules((require __DIR__ . '/../../../../config/balance.php')['combat']);
    }

    public function testEnergyScalesWithEndurance(): void
    {
        self::assertSame(604, $this->rules->maxEnergy(1));
        self::assertSame(1000, $this->rules->maxEnergy(100));
        self::assertSame(6, $this->rules->regen(50, false));
        self::assertSame(18, $this->rules->regen(50, true));
    }

    public function testShieldBlockIsCappedSoStrengthNeverGuaranteesIt(): void
    {
        self::assertSame(75, $this->rules->blockChance(20, 50, 50));
        self::assertSame(90, $this->rules->blockChance(20, 100, 1));
        self::assertSame(31, $this->rules->blockChance(0, 1, 100));
    }

    public function testWeaponParryIsWeakerThanAShieldBlock(): void
    {
        self::assertSame(30, $this->rules->parryChance(50, 50));
        self::assertSame(54, $this->rules->parryChance(100, 1));
        self::assertSame(10, $this->rules->parryChance(1, 100));
        self::assertLessThan($this->rules->blockChance(6, 50, 50), $this->rules->parryChance(50, 50));
    }

    public function testDodgeIsCappedAndEasierAgainstHeavyAttacks(): void
    {
        self::assertSame(30, $this->rules->dodgeChance(50, 50, false));
        self::assertSame(40, $this->rules->dodgeChance(50, 50, true));
        self::assertSame(70, $this->rules->dodgeChance(100, 1, false));
        self::assertSame(5, $this->rules->dodgeChance(1, 100, false));
    }

    public function testHitChanceStaysWithinBounds(): void
    {
        self::assertSame(75, $this->rules->hitChance(50, 50));
        self::assertSame(95, $this->rules->hitChance(100, 1));
        self::assertSame(50, $this->rules->hitChance(1, 100));
    }

    public function testDamageUsesStrengthMultiplierAndArmourWithAMinimumOfOne(): void
    {
        self::assertSame(8, $this->rules->damage(10, 50, 10, 15));
        self::assertSame(15, $this->rules->damage(10, 50, 18, 15));
        self::assertGreaterThan($this->rules->damage(10, 10, 10, 0), $this->rules->damage(10, 90, 10, 0));
        self::assertSame(1, $this->rules->damage(1, 1, 10, 90));
    }
}
