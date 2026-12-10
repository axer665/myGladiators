<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Domain\Forge\EquipmentAttribute;
use App\Domain\Forge\ForgeRules;
use App\Models\EquipmentSet;

/**
 * JSON of one equipment set: what it is, what it is for and what it gives. Nothing here is computed in the browser.
 */
final readonly class EquipmentPresenter
{
    public function __construct(private ForgeRules $rules)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function set(EquipmentSet $set): array
    {
        // Always in the attribute catalogue's order (the database does not keep the order of the stored keys).
        $bonuses = [];
        foreach (EquipmentAttribute::cases() as $attribute) {
            if (isset($set->bonuses[$attribute->value])) {
                $bonuses[] = ['attribute' => $attribute->value, 'name' => $attribute->label(), 'percent' => $set->bonuses[$attribute->value]];
            }
        }

        return [
            'id' => $set->id,
            'class' => GladiatorPresenter::gladiatorClass($set->class),
            'quality' => ['id' => $set->quality->value, 'name' => $set->quality->label()],
            'components' => $this->rules->components($set->class),
            'bonuses' => $bonuses,
            'price' => $set->price,
            'location' => $set->location,
        ];
    }
}
