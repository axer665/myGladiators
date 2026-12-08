<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Gladiators\GladiatorClass;
use App\Domain\Gladiators\Traits;
use DateTimeImmutable;

final readonly class Gladiator
{
    public function __construct(
        public int $id,
        public int $schoolId,
        public string $name,
        public GladiatorClass $class,
        public Traits $traits,
        public int $baseMaxHealth,
        public int $currentHealth,
        public string $status,
        public DateTimeImmutable $acquiredAt,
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
            (string) $row['name'],
            GladiatorClass::from((string) $row['class']),
            Traits::fromRow($row),
            (int) $row['base_max_health'],
            (int) $row['current_health'],
            (string) $row['status'],
            new DateTimeImmutable((string) $row['acquired_at']),
        );
    }

    /**
     * Maximum health after injuries. No injuries exist yet (healer phase), so it equals the base.
     */
    public function maxHealth(): int
    {
        return $this->baseMaxHealth;
    }
}
