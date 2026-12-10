<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Gladiators\GladiatorClass;
use App\Domain\Gladiators\HealthRecovery;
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
        public DateTimeImmutable $healthUpdatedAt,
        /** Sum of active injury penalties (D-63). */
        public int $injuryPenalty = 0,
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
            new DateTimeImmutable((string) $row['health_updated_at']),
            (int) ($row['injury_penalty'] ?? 0),
        );
    }

    /**
     * Maximum health after injuries: base minus every active injury's penalty (D-63).
     */
    public function maxHealth(): int
    {
        return $this->baseMaxHealth - $this->injuryPenalty;
    }

    /**
     * The same gladiator with natural recovery up to $now applied to current health (D-39).
     */
    public function recoveredAt(HealthRecovery $recovery, DateTimeImmutable $now): self
    {
        $health = $recovery->current($this->currentHealth, $this->maxHealth(), $this->healthUpdatedAt, $now);
        if ($health === $this->currentHealth) {
            return $this;
        }

        return new self(
            $this->id, $this->schoolId, $this->name, $this->class, $this->traits, $this->baseMaxHealth,
            $health, $this->status, $this->acquiredAt, $this->healthUpdatedAt, $this->injuryPenalty,
        );
    }
}
