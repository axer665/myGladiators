<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Domain\School\BuildingType;
use App\Domain\School\MassageRoom;
use DateTimeImmutable;

/**
 * JSON of the massage room screen (D-65).
 */
final readonly class MassagePresenter
{
    public function __construct(private InjuryPresenter $injuries)
    {
    }

    /**
     * @param array<string, mixed> $data MassageService::overview()
     * @return array<string, mixed>
     */
    public function overview(array $data): array
    {
        /** @var DateTimeImmutable $now */
        $now = $data['now'];

        return [
            'serverTime' => $now->format(DATE_ATOM),
            'building' => ['type' => BuildingType::MassageRoom->value, 'name' => BuildingType::MassageRoom->label(), 'level' => $data['level']],
            'therapist' => [
                // Whole points can be spent; the fraction is progress toward the next point.
                'energy' => intdiv($data['energyMilli'], MassageRoom::MILLI),
                'energyExact' => $data['energyMilli'] / MassageRoom::MILLI,
                'maxEnergy' => $data['maxEnergy'],
                'energyPerHour' => $data['energyPerHour'],
                'healthPerEnergy' => $data['efficiency'],
                'nextPointAt' => $data['msToNextPoint'] === null
                    ? null
                    : $now->modify("+{$data['msToNextPoint']} milliseconds")->format('Y-m-d\TH:i:s.vP'),
            ],
            'gladiators' => array_map(fn (array $entry): array => [
                'id' => $entry['gladiator']->id,
                'name' => $entry['gladiator']->name,
                'class' => GladiatorPresenter::gladiatorClass($entry['gladiator']->class),
                'health' => [
                    'current' => $entry['gladiator']->currentHealth,
                    'max' => $entry['gladiator']->maxHealth(),
                    'base' => $entry['gladiator']->baseMaxHealth,
                ],
                'injuries' => $this->injuries->list($entry['injuries']),
            ], $data['gladiators']),
        ];
    }
}
