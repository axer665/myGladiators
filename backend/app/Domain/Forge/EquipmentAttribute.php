<?php

declare(strict_types=1);

namespace App\Domain\Forge;

/**
 * Bonuses an equipment set can carry (D-67). Every bonus is a percentage that raises the standard kit's value of the
 * same thing (D-68), so a bonus can only exist where the class's kit has that piece: no block bonus without a shield,
 * no head protection without a helmet.
 *
 * Critical hit chance is deliberately missing: a critical hit is a landed heavy attack (D-61), there is no chance to
 * raise. It needs an approved critical mechanic first.
 */
enum EquipmentAttribute: string
{
    /** Weapon damage of melee strikes (main and close weapon, both Dimachaerus swords). */
    case StrikeDamage = 'strike_damage';
    /** The shield's block bonus. */
    case BlockChance = 'block_chance';
    /** Armour: the share of damage absorbed. */
    case BodyProtection = 'body_protection';
    /** The helmet's protection against head injuries. */
    case HeadProtection = 'head_protection';
    /** The greaves' protection against leg injuries. */
    case LegProtection = 'leg_protection';
    /** Lowers the chance that a critical hit injures, anywhere. */
    case InjuryResistance = 'injury_resistance';

    public function label(): string
    {
        return match ($this) {
            self::StrikeDamage => 'Strike damage',
            self::BlockChance => 'Block chance',
            self::BodyProtection => 'Body protection',
            self::HeadProtection => 'Head protection',
            self::LegProtection => 'Leg protection',
            self::InjuryResistance => 'Injury resistance',
        };
    }

    /**
     * Whether a class's standard kit has the piece this bonus improves.
     *
     * @param array<string, mixed> $kit balance.php combat.classes.<class>
     * @param array<string, int> $protection balance.php combat.injuries.protection.<class>
     */
    public function appliesTo(array $kit, array $protection): bool
    {
        return match ($this) {
            self::StrikeDamage => (int) ($kit['weapon'][2] ?? 0) > 0,
            self::BlockChance => ($kit['shield'] ?? null) !== null && (int) $kit['shield'] > 0,
            self::BodyProtection => (int) ($kit['armour'] ?? 0) > 0,
            self::HeadProtection => (int) ($protection['head'] ?? 0) > 0,
            self::LegProtection => (int) ($protection['leg'] ?? 0) > 0,
            self::InjuryResistance => true,
        };
    }
}
