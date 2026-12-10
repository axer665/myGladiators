<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Domain\School\BuildingType;
use App\Models\EquipmentSet;

/**
 * JSON of the forge screen (D-66): offers for sale, sets in storage, sets worn by gladiators.
 */
final readonly class ForgePresenter
{
    public function __construct(private EquipmentPresenter $sets)
    {
    }

    /**
     * @param array<string, mixed> $data ForgeService::overview()
     * @return array<string, mixed>
     */
    public function overview(array $data): array
    {
        $used = count($data['stored']);
        $free = max(0, $data['capacity'] - $used);

        return [
            'serverTime' => $data['now']->format(DATE_ATOM),
            'building' => ['type' => BuildingType::Forge->value, 'name' => BuildingType::Forge->label(), 'level' => $data['level']],
            'balance' => $data['balance'],
            'batchStartedAt' => $data['batchStartsAt']->format(DATE_ATOM),
            'nextBatchAt' => $data['nextBatchAt']->format(DATE_ATOM),
            // The server's view of whether each offer can be bought now; it checks again on purchase.
            'offers' => array_map(fn (EquipmentSet $set): array => $this->sets->set($set) + [
                'sold' => !$set->isOffer(),
                'unavailableReason' => match (true) {
                    !$set->isOffer() => 'Already bought.',
                    $free === 0 => 'The forge storage is full.',
                    $data['balance'] < $set->price => 'Not enough denarii.',
                    default => null,
                },
            ], $data['offers']),
            'storage' => [
                'capacity' => $data['capacity'],
                'used' => $used,
                'free' => $free,
                'sets' => array_map($this->sets->set(...), $data['stored']),
            ],
            'equipped' => array_map(fn (array $entry): array => $this->sets->set($entry['set']) + [
                'gladiator' => ['id' => $entry['gladiatorId'], 'name' => $entry['gladiatorName']],
            ], $data['equipped']),
        ];
    }

    /**
     * A gladiator's equipment (EquipmentService::view()).
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function gladiatorEquipment(array $data): array
    {
        return [
            'gladiator' => ['id' => $data['gladiator']->id, 'name' => $data['gladiator']->name, 'class' => GladiatorPresenter::gladiatorClass($data['gladiator']->class)],
            'equipped' => $data['equipped'] === null ? null : $this->sets->set($data['equipped']),
            'compatible' => array_map($this->sets->set(...), $data['compatible']),
            'storage' => ['capacity' => $data['capacity'], 'used' => $data['stored'], 'free' => max(0, $data['capacity'] - $data['stored'])],
        ];
    }
}
