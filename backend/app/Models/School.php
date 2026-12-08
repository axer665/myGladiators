<?php

declare(strict_types=1);

namespace App\Models;

use DateTimeImmutable;

final readonly class School
{
    public function __construct(
        public int $id,
        public int $userId,
        public int $balance,
        public DateTimeImmutable $createdAt,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (int) $row['user_id'],
            (int) $row['balance'],
            new DateTimeImmutable((string) $row['created_at']),
        );
    }
}
