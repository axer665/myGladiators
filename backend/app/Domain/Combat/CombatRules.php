<?php

declare(strict_types=1);

namespace App\Domain\Combat;

use App\Domain\Gladiators\GladiatorClass;

/**
 * Pure combat formulas over the provisional numbers in balance.php `combat` (docs/06 §3–§4).
 * Integer math only, so results never depend on floating point.
 */
final readonly class CombatRules
{
    /**
     * @param array<string, mixed> $config balance.php `combat`
     */
    public function __construct(public array $config)
    {
    }

    /** @return array<string, mixed> */
    public function kit(GladiatorClass $class): array
    {
        return $this->config['classes'][$class->value];
    }

    /** @return array<string, int> */
    public function strategy(Strategy $strategy): array
    {
        return $this->config['strategies'][$strategy->value];
    }

    public function maxEnergy(int $endurance): int
    {
        $e = $this->config['energy'];
        return $e['max_base'] + $e['max_per_endurance'] * $endurance;
    }

    public function regen(int $endurance, bool $resting): int
    {
        $e = $this->config['energy'];
        $regen = $e['regen_base'] + intdiv($endurance, $e['regen_endurance_divisor']);
        return $resting ? $regen * $e['rest_multiplier'] : $regen;
    }

    /** Units per tick along the arena. */
    public function speed(int $agility): int
    {
        $m = $this->config['movement'];
        return $m['speed_base'] + intdiv($agility, $m['speed_agility_divisor']);
    }

    public function blockChance(int $shieldBonus, int $defenderStrength, int $attackerStrength): int
    {
        $d = $this->config['defence'];
        return self::clamp(
            $d['block_base'] + $shieldBonus + intdiv($defenderStrength - $attackerStrength, $d['strength_divisor']),
            $d['block_min'],
            $d['block_max'],
        );
    }

    public function parryChance(int $defenderStrength, int $attackerStrength): int
    {
        $d = $this->config['defence'];
        return self::clamp(
            $d['parry_base'] + intdiv($defenderStrength - $attackerStrength, $d['strength_divisor']),
            $d['parry_min'],
            $d['parry_max'],
        );
    }

    public function dodgeChance(int $defenderAgility, int $attackerAccuracy, bool $heavy): int
    {
        $d = $this->config['defence'];
        $chance = $d['dodge_base'] + intdiv($defenderAgility - $attackerAccuracy, $d['dodge_divisor']);
        return self::clamp($chance, $d['dodge_min'], $d['dodge_max']) + ($heavy ? $d['dodge_heavy_bonus'] : 0);
    }

    /** Chance that an attack the defender does not try to defend lands. */
    public function hitChance(int $attackerAccuracy, int $defenderAgility): int
    {
        $h = $this->config['hit'];
        return self::clamp($h['base'] + intdiv($attackerAccuracy - $defenderAgility, $h['divisor']), $h['min'], $h['max']);
    }

    /**
     * @param int $multiplier in tenths (10 = ×1.0)
     */
    public function damage(int $weaponDamage, int $strength, int $multiplier, int $armour): int
    {
        $d = $this->config['damage'];
        $raw = $weaponDamage * ($d['strength_base'] + $d['strength_per_point'] * $strength) * $multiplier * (100 - $armour);
        return max(1, intdiv($raw, 1000 * 10 * 100));
    }

    public static function clamp(int $value, int $min, int $max): int
    {
        return max($min, min($max, $value));
    }
}
