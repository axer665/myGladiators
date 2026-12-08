<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Database;
use PDOException;
use RuntimeException;
use Tests\Support\DatabaseTestCase;

final class DatabaseTest extends DatabaseTestCase
{
    private function insertUser(Database $db, string $name): void
    {
        $db->execute(
            'INSERT INTO users (username, username_normalized, email, password_hash) VALUES (?, ?, ?, ?)',
            [$name, strtolower($name), strtolower($name) . '@example.com', 'x'],
        );
    }

    private function userCount(): int
    {
        return (int) $this->db->fetchValue('SELECT count(*) FROM users');
    }

    public function testTransactionCommitsAndReturnsResult(): void
    {
        $result = $this->db->transaction(function (Database $db): string {
            $this->insertUser($db, 'Alpha');

            return 'done';
        });

        self::assertSame('done', $result);
        self::assertSame(1, $this->userCount());
    }

    public function testTransactionRollsBackOnException(): void
    {
        try {
            $this->db->transaction(function (Database $db): void {
                $this->insertUser($db, 'Alpha');
                throw new RuntimeException('fail after insert');
            });
            self::fail('Expected exception');
        } catch (RuntimeException $e) {
            self::assertSame('fail after insert', $e->getMessage());
        }

        self::assertSame(0, $this->userCount());
        self::assertFalse($this->db->pdo()->inTransaction());
    }

    public function testNestedTransactionJoinsOuterOne(): void
    {
        try {
            $this->db->transaction(function (Database $db): void {
                $db->transaction(fn (Database $inner) => $this->insertUser($inner, 'Inner'));
                throw new RuntimeException('outer fails');
            });
        } catch (RuntimeException) {
        }

        self::assertSame(0, $this->userCount());
    }

    public function testUniqueViolationIsDetected(): void
    {
        $this->insertUser($this->db, 'Alpha');

        try {
            $this->insertUser($this->db, 'Alpha');
            self::fail('Expected unique violation');
        } catch (PDOException $e) {
            self::assertTrue(Database::isUniqueViolation($e));
        }
    }
}
