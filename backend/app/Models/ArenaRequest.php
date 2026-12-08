<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Gladiators\GladiatorClass;
use DateTimeImmutable;

final readonly class ArenaRequest
{
    public const string OPEN = 'open';
    public const string CANCELLED = 'cancelled';
    public const string FOUGHT = 'fought';

    /**
     * @param list<GladiatorClass> $allowedClasses
     */
    public function __construct(
        public int $id,
        public string $format,
        public array $allowedClasses,
        public int $creatorSchoolId,
        public string $creatorName,
        public ?int $joinerSchoolId,
        public ?string $joinerName,
        public string $status,
        public DateTimeImmutable $createdAt,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $classes = json_decode((string) $row['allowed_classes'], true, 4, JSON_THROW_ON_ERROR);

        return new self(
            (int) $row['id'],
            (string) $row['format'],
            array_map(GladiatorClass::from(...), $classes),
            (int) $row['creator_school_id'],
            (string) $row['creator_name'],
            $row['joiner_school_id'] === null ? null : (int) $row['joiner_school_id'],
            $row['joiner_name'] === null ? null : (string) $row['joiner_name'],
            (string) $row['status'],
            new DateTimeImmutable((string) $row['created_at']),
        );
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    public function allows(GladiatorClass $class): bool
    {
        return in_array($class, $this->allowedClasses, true);
    }

    /** 0 = creator, 1 = joiner, null = not a participant. */
    public function sideOf(int $schoolId): ?int
    {
        return match ($schoolId) {
            $this->creatorSchoolId => 0,
            $this->joinerSchoolId => 1,
            default => null,
        };
    }

    public function schoolOnSide(int $side): ?int
    {
        return $side === 0 ? $this->creatorSchoolId : $this->joinerSchoolId;
    }
}
