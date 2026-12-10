<?php

declare(strict_types=1);

namespace App\Domain\School;

/**
 * The five MVP buildings (confirmed, docs/02 §2).
 */
enum BuildingType: string
{
    case Barracks = 'barracks';
    case MassageRoom = 'massage_room';
    case Healer = 'healer';
    case Forge = 'forge';
    case SlaveTrader = 'slave_trader';

    public function label(): string
    {
        return match ($this) {
            self::Barracks => 'Barracks',
            self::MassageRoom => 'Massage room',
            self::Healer => 'Doctor',
            self::Forge => 'Forge',
            self::SlaveTrader => 'Slave trader',
        };
    }
}
