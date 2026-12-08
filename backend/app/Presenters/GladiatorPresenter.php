<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Domain\Gladiators\GladiatorClass;
use App\Domain\Gladiators\Traits;
use App\Domain\Gladiators\TraitScale;
use App\Models\Gladiator;
use App\Models\TraderOffer;

/**
 * JSON shape of gladiators and trader offers. Trait values are hidden (D-22):
 * only their descriptors leave the server.
 */
final class GladiatorPresenter
{
    public function __construct(private readonly TraitScale $traitScale)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function gladiator(Gladiator $gladiator): array
    {
        return [
            'id' => $gladiator->id,
            'name' => $gladiator->name,
            'class' => self::gladiatorClass($gladiator->class),
            'traits' => $this->traits($gladiator->traits),
            'health' => ['current' => $gladiator->currentHealth, 'max' => $gladiator->maxHealth()],
            'acquiredAt' => $gladiator->acquiredAt->format(DATE_ATOM),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function offer(TraderOffer $offer): array
    {
        return [
            'id' => $offer->id,
            'name' => $offer->name,
            'class' => self::gladiatorClass($offer->class),
            'traits' => $this->traits($offer->traits),
            'health' => ['max' => $offer->baseMaxHealth],
            'price' => $offer->price,
            'sold' => $offer->isSold(),
        ];
    }

    /**
     * @return array{id: string, name: string, role: string}
     */
    public static function gladiatorClass(GladiatorClass $class): array
    {
        return ['id' => $class->value, 'name' => $class->label(), 'role' => $class->role()];
    }

    /**
     * @return array<string, string>
     */
    private function traits(Traits $traits): array
    {
        return $this->traitScale->describeAll($traits);
    }
}
