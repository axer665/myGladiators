<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Domain\Gladiators\InjuryCatalog;
use DateTimeImmutable;

/**
 * Active injuries as shown to the player (doctor and tournament screens).
 */
final readonly class InjuryPresenter
{
    public function __construct(private InjuryCatalog $catalog)
    {
    }

    /**
     * @param list<array<string, mixed>> $rows gladiator_injuries rows
     * @return list<array<string, mixed>>
     */
    public function list(array $rows): array
    {
        return array_map(fn (array $row): array => [
            'id' => (int) $row['id'],
            'type' => $row['type'],
            ...$this->catalog->describe((string) $row['type']),
            'bodyPart' => $row['body_part'],
            'penalty' => (int) $row['penalty'],
            'receivedAt' => (new DateTimeImmutable((string) $row['received_at']))->format(DATE_ATOM),
            'battleId' => $row['battle_id'] === null ? null : (int) $row['battle_id'],
        ], $rows);
    }
}
