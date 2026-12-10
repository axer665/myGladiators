<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Combat;

use App\Domain\Combat\BattleSimulator;
use App\Domain\Combat\CombatRules;
use App\Domain\Combat\FighterSetup;
use App\Domain\Combat\Strategy;
use App\Domain\Gladiators\GladiatorClass;
use App\Domain\Gladiators\Traits;
use PHPUnit\Framework\TestCase;

/**
 * Forge set bonuses in combat (D-68, D-69): relative to the standard kit, only for the wearer, applied once, and
 * no change at all without equipment.
 */
final class EquipmentCombatTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $combat;

    protected function setUp(): void
    {
        $this->combat = (require dirname(__DIR__, 4) . '/config/balance.php')['combat'];
    }

    private function rules(): CombatRules
    {
        return new CombatRules($this->combat);
    }

    /** @param array<string, int>|null $bonuses */
    private function fighter(int $side, ?array $bonuses, GladiatorClass $class = GladiatorClass::Secutor): FighterSetup
    {
        return new FighterSetup(
            $side, $side + 1, $side === 0 ? 'Aulus' : 'Brutus', $class, new Traits(60, 50, 55, 50), 100, 100,
            Strategy::Aggressive, $bonuses === null ? null : ['setId' => 10 + $side, 'quality' => 'good', 'bonuses' => $bonuses],
        );
    }

    public function testFormulasWithoutBonusesAreUnchanged(): void
    {
        $rules = $this->rules();
        for ($strength = 1; $strength <= 100; $strength += 9) {
            foreach ([[10, 10, 15], [11, 18, 5], [7, 10, 20], [8, 18, 10]] as [$weapon, $multiplier, $armour]) {
                $legacy = max(1, intdiv($weapon * (700 + 6 * $strength) * $multiplier * (100 - $armour), 1000 * 10 * 100));
                self::assertSame($legacy, $rules->damage($weapon, $strength, $multiplier, $armour));
                self::assertSame($legacy, $rules->damage($weapon, $strength, $multiplier, $armour, 0, 0));
            }
        }
        self::assertSame($rules->blockChance(20, 60, 40), $rules->blockChance(20, 60, 40, 0));
        self::assertSame(
            intdiv(min(300, 40 + 5 * 20) * (100 - 70), 100),
            $rules->injuryChance(20, GladiatorClass::Secutor, 'head', 0, 0),
        );
    }

    public function testBonusesRaiseTheKitValuesByTheirPercentage(): void
    {
        $rules = $this->rules();
        // Strike damage +20%: weapon 10 → 12.
        self::assertSame($rules->damage(12, 50, 10, 0), $rules->damage(10, 50, 10, 0, 20));
        // Body protection +20%: armour 20 → 24.
        self::assertSame($rules->damage(10, 50, 18, 24), $rules->damage(10, 50, 18, 20, 0, 20));
        // Block chance +20%: the Murmillo shield's 20 → 24.
        self::assertSame($rules->blockChance(24, 50, 50), $rules->blockChance(20, 50, 50, 20));
        // Head protection +20%: the Secutor helmet 70 → 84; injury resistance 10% lowers the chance by a tenth.
        $chance = min(300, 40 + 5 * 20);
        self::assertSame(intdiv($chance * (100 - 84), 100), $rules->injuryChance(20, GladiatorClass::Secutor, 'head', 20));
        self::assertSame(intdiv($chance * 30 * 90, 100 * 100), $rules->injuryChance(20, GladiatorClass::Secutor, 'head', 0, 10));
        self::assertSame(0, $rules->injuryChance(20, GladiatorClass::Secutor, 'head', 100), 'protection never above 100%');
    }

    public function testEveryHitUsesTheWearersBonusExactlyOnce(): void
    {
        // Aulus wears +20% strike damage, Brutus wears +15% body protection; both Secutors (sword 10, armour 20).
        $setups = [$this->fighter(0, ['strike_damage' => 20]), $this->fighter(1, ['body_protection' => 15])];
        $rules = $this->rules();
        $multipliers = ['normal' => 10, 'heavy' => 18, 'counter' => 10];
        $checked = 0;
        foreach (range(1, 20) as $seed) {
            $log = (new BattleSimulator($rules))->run($setups, $seed)->log;
            foreach ($log['events'] as $e) {
                if ($e['type'] !== 'hit' || !isset($multipliers[$e['attack']])) {
                    continue;
                }
                $expected = $e['f'] === 0
                    ? $rules->damage(10, 60, $multipliers[$e['attack']], 20, 20, 15)   // Aulus's bonus, Brutus's armour
                    : $rules->damage(10, 60, $multipliers[$e['attack']], 20, 0, 0);    // Brutus has no damage bonus, Aulus no armour bonus
                self::assertSame($expected, $e['damage'], "seed {$seed}, tick {$e['t']}");
                $checked++;
            }
        }
        self::assertGreaterThan(100, $checked);
    }

    public function testNoEquipmentAndEmptyBonusesFightExactlyAsBefore(): void
    {
        $simulator = new BattleSimulator($this->rules());
        foreach ([1, 2, 3] as $seed) {
            $plain = $simulator->run([$this->fighter(0, null), $this->fighter(1, null, GladiatorClass::Thraex)], $seed)->log;
            $zero = $simulator->run([$this->fighter(0, []), $this->fighter(1, [], GladiatorClass::Thraex)], $seed)->log;
            self::assertSame($plain['events'], $zero['events']);
            self::assertArrayNotHasKey('equipment', $plain['fighters'][0]);
            self::assertSame(['quality' => 'good', 'bonuses' => []], $zero['fighters'][0]['equipment']);
        }
    }

    public function testEquipmentChangesTheFightAndIsReproducibleFromTheStoredInputs(): void
    {
        $simulator = new BattleSimulator($this->rules());
        $setups = [
            $this->fighter(0, ['strike_damage' => 20, 'block_chance' => 20, 'body_protection' => 20, 'head_protection' => 20, 'leg_protection' => 20, 'injury_resistance' => 20]),
            $this->fighter(1, null, GladiatorClass::Murmillo),
        ];
        $log = $simulator->run($setups, 42)->log;
        $plain = $simulator->run([$this->fighter(0, null), $setups[1]], 42)->log;
        self::assertNotSame($plain['events'], $log['events'], 'the set matters');

        // Battles store FighterSetup::toArray(); replaying from it gives the identical log (deterministic playback).
        $stored = json_decode(json_encode(array_map(static fn (FighterSetup $s): array => $s->toArray(), $setups)), true);
        self::assertSame(20, $stored[0]['equipment']['bonuses']['strike_damage']);
        self::assertArrayNotHasKey('equipment', $stored[1]);
        self::assertSame($log, $simulator->run(array_map(FighterSetup::fromArray(...), $stored), 42)->log);
    }
}
