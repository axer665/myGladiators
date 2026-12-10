<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Forge\Quality;
use App\Domain\Gladiators\GladiatorClass;
use DateTimeImmutable;

/**
 * One equipment set (D-66): offered by the forge, then stored in it or worn by one gladiator.
 */
final readonly class EquipmentSet
{
    public const string OFFER = 'offer';
    public const string STORAGE = 'storage';
    public const string EQUIPPED = 'equipped';

    /**
     * @param array<string, int> $bonuses attribute => percent, fixed when the offer was generated
     */
    public function __construct(
        public int $id,
        public int $schoolId,
        public GladiatorClass $class,
        public Quality $quality,
        public array $bonuses,
        public int $price,
        public DateTimeImmutable $offerBatchStartsAt,
        public int $offerPosition,
        public string $location,
        public ?int $gladiatorId,
        public ?DateTimeImmutable $purchasedAt,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $bonuses = json_decode((string) $row['bonuses'], true, flags: JSON_THROW_ON_ERROR);

        return new self(
            (int) $row['id'],
            (int) $row['school_id'],
            GladiatorClass::from((string) $row['class']),
            Quality::from((string) $row['quality']),
            array_map(intval(...), $bonuses),
            (int) $row['price'],
            new DateTimeImmutable((string) $row['offer_batch_starts_at']),
            (int) $row['offer_position'],
            (string) $row['location'],
            $row['gladiator_id'] === null ? null : (int) $row['gladiator_id'],
            $row['purchased_at'] === null ? null : new DateTimeImmutable((string) $row['purchased_at']),
        );
    }

    public function isOffer(): bool
    {
        return $this->location === self::OFFER;
    }

    /**
     * What combat needs to know about the set, frozen into the fighter setup (D-69).
     *
     * @return array{setId: int, quality: string, bonuses: array<string, int>}
     */
    public function combatData(): array
    {
        return ['setId' => $this->id, 'quality' => $this->quality->value, 'bonuses' => $this->bonuses];
    }
}
