<?php

declare(strict_types=1);

namespace App\Domain\Gladiators;

/**
 * Gladiator classes (confirmed, docs/03 §7). Roles are quoted from the spec.
 */
enum GladiatorClass: string
{
    case Murmillo = 'murmillo';
    case Secutor = 'secutor';
    case Dimachaerus = 'dimachaerus';
    case Thraex = 'thraex';
    case Hoplomachus = 'hoplomachus';
    case Retiarius = 'retiarius';
    case Provocator = 'provocator';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    public function role(): string
    {
        return match ($this) {
            self::Murmillo => 'Defensive specialist with a tower shield.',
            self::Secutor => 'Offensive fighter with sword and shield, resistant to nets.',
            self::Dimachaerus => 'Aggressive fighter with two short swords.',
            self::Thraex => 'Fast attacker with a curved dagger and a small shield.',
            self::Hoplomachus => 'Throws two spears from range, then fights with a dagger.',
            self::Retiarius => 'Controls opponents with a net and attacks with a trident.',
            self::Provocator => 'Duelist with sword and medium shield.',
        };
    }
}
