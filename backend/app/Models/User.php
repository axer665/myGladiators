<?php

declare(strict_types=1);

namespace App\Models;

use DateTimeImmutable;

final readonly class User
{
    public function __construct(
        public int $id,
        public string $username,
        public string $email,
        public string $passwordHash,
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
            (string) $row['username'],
            (string) $row['email'],
            (string) $row['password_hash'],
            new DateTimeImmutable((string) $row['created_at']),
        );
    }

    /**
     * Data that may be shown to the user themself. Never includes the password hash.
     *
     * @return array{id: int, username: string}
     */
    public function toPublicArray(): array
    {
        return ['id' => $this->id, 'username' => $this->username];
    }
}
