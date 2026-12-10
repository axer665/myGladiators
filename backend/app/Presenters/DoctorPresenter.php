<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Domain\School\BuildingType;
use DateTimeImmutable;

/**
 * JSON of the doctor screen (D-64): procedures and the school's injured gladiators.
 */
final readonly class DoctorPresenter
{
    public function __construct(private InjuryPresenter $injuries)
    {
    }

    /**
     * @param array<string, mixed> $data DoctorService::overview()
     * @return array<string, mixed>
     */
    public function overview(array $data): array
    {
        $procedures = $data['procedures'];

        return [
            'serverTime' => self::time($data['now']),
            'building' => ['type' => BuildingType::Healer->value, 'name' => BuildingType::Healer->label(), 'level' => $data['level']],
            'procedures' => [
                'available' => $procedures['available'],
                'capacity' => $procedures['capacity'],
                // When the next used procedure comes back (null at full capacity) and when each one does.
                'nextAt' => $procedures['nextAt'] === null ? null : self::time($procedures['nextAt']),
                'regenerating' => array_map(self::time(...), $procedures['regenerating']),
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


    private static function time(DateTimeImmutable $at): string
    {
        return $at->format(DATE_ATOM);
    }
}
