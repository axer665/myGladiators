<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Domain\School\BuildingType;

final class BuildingRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function createAll(int $schoolId, int $level): void
    {
        foreach (BuildingType::cases() as $type) {
            $this->db->execute(
                'INSERT INTO school_buildings (school_id, type, level) VALUES (?, ?, ?)',
                [$schoolId, $type->value, $level],
            );
        }
    }

    /**
     * @return array<string, int> building type => level, for every building of the school
     */
    public function levels(int $schoolId): array
    {
        $levels = [];
        foreach ($this->db->fetchAll('SELECT type, level FROM school_buildings WHERE school_id = ?', [$schoolId]) as $row) {
            $levels[(string) $row['type']] = (int) $row['level'];
        }

        return $levels;
    }

    public function level(int $schoolId, BuildingType $type): int
    {
        $level = $this->db->fetchValue(
            'SELECT level FROM school_buildings WHERE school_id = ? AND type = ?',
            [$schoolId, $type->value],
        );

        if ($level === null) {
            throw new \RuntimeException("School {$schoolId} has no {$type->value} building.");
        }

        return (int) $level;
    }
}
