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

    /**
     * The massage room level and stored therapist energy (D-65), optionally locked. Energy null = never used.
     *
     * @return array{level: int, energyMilli: int|null, energyAt: \DateTimeImmutable|null}
     */
    public function massageRoom(int $schoolId, bool $forUpdate = false): array
    {
        $row = $this->db->fetchOne(
            "SELECT level, masseur_energy_milli, masseur_energy_updated_at FROM school_buildings WHERE school_id = ? AND type = 'massage_room'"
                . ($forUpdate ? ' FOR UPDATE' : ''),
            [$schoolId],
        ) ?? throw new \RuntimeException("School {$schoolId} has no massage room.");

        return [
            'level' => (int) $row['level'],
            'energyMilli' => $row['masseur_energy_milli'] === null ? null : (int) $row['masseur_energy_milli'],
            'energyAt' => $row['masseur_energy_updated_at'] === null ? null : new \DateTimeImmutable((string) $row['masseur_energy_updated_at']),
        ];
    }

    public function saveMasseurEnergy(int $schoolId, int $energyMilli, \DateTimeImmutable $at): void
    {
        $this->db->execute(
            "UPDATE school_buildings SET masseur_energy_milli = ?, masseur_energy_updated_at = ? WHERE school_id = ? AND type = 'massage_room'",
            [$energyMilli, $at->format('Y-m-d\TH:i:s.uP'), $schoolId],
        );
    }
}
