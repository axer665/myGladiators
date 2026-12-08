<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Gladiators\GladiatorClass;
use App\Domain\Gladiators\Traits;
use DateTimeImmutable;

final readonly class TraderOffer
{
    public function __construct(
        public int $id,
        public int $schoolId,
        public DateTimeImmutable $batchStartsAt,
        public int $position,
        public string $name,
        public GladiatorClass $class,
        public Traits $traits,
        public int $baseMaxHealth,
        public int $price,
        public ?int $gladiatorId,
        public ?DateTimeImmutable $purchasedAt,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (int) $row['school_id'],
            new DateTimeImmutable((string) $row['batch_starts_at']),
            (int) $row['position'],
            (string) $row['name'],
            GladiatorClass::from((string) $row['class']),
            Traits::fromRow($row),
            (int) $row['base_max_health'],
            (int) $row['price'],
            $row['gladiator_id'] === null ? null : (int) $row['gladiator_id'],
            $row['purchased_at'] === null ? null : new DateTimeImmutable((string) $row['purchased_at']),
        );
    }

    public function isSold(): bool
    {
        return $this->purchasedAt !== null;
    }
}
