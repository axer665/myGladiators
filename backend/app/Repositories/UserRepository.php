<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Models\User;

final class UserRepository
{
    private const string COLUMNS = 'id, username, email, password_hash, created_at';

    public function __construct(private readonly Database $db)
    {
    }

    public function findById(int $id): ?User
    {
        $row = $this->db->fetchOne('SELECT ' . self::COLUMNS . ' FROM users WHERE id = ?', [$id]);

        return $row === null ? null : User::fromRow($row);
    }

    public function findByUsername(string $username): ?User
    {
        $row = $this->db->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM users WHERE username_normalized = ?',
            [strtolower($username)],
        );

        return $row === null ? null : User::fromRow($row);
    }

    public function findByEmail(string $email): ?User
    {
        $row = $this->db->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM users WHERE email = ?',
            [strtolower($email)],
        );

        return $row === null ? null : User::fromRow($row);
    }

    public function usernameExists(string $username): bool
    {
        return (bool) $this->db->fetchValue(
            'SELECT EXISTS (SELECT 1 FROM users WHERE username_normalized = ?)',
            [strtolower($username)],
        );
    }

    public function emailExists(string $email): bool
    {
        return (bool) $this->db->fetchValue(
            'SELECT EXISTS (SELECT 1 FROM users WHERE email = ?)',
            [strtolower($email)],
        );
    }

    /**
     * @throws \PDOException on a unique-constraint race; see Database::isUniqueViolation()
     */
    public function create(string $username, string $email, string $passwordHash): User
    {
        $row = $this->db->fetchOne(
            'INSERT INTO users (username, username_normalized, email, password_hash)
             VALUES (?, ?, ?, ?)
             RETURNING ' . self::COLUMNS,
            [$username, strtolower($username), strtolower($email), $passwordHash],
        );

        return User::fromRow($row ?? []);
    }

    public function updatePasswordHash(int $userId, string $passwordHash): void
    {
        $this->db->execute('UPDATE users SET password_hash = ? WHERE id = ?', [$passwordHash, $userId]);
    }
}
