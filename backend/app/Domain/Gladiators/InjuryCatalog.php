<?php

declare(strict_types=1);

namespace App\Domain\Gladiators;

/**
 * Injury types and the limit on lost maximum health (balance.php `combat.injuries`, D-62, D-63).
 */
final readonly class InjuryCatalog
{
    /**
     * @param array<string, mixed> $config balance.php `combat.injuries`
     */
    public function __construct(private array $config)
    {
    }

    /**
     * @return array{name: string, description: string}
     */
    public function describe(string $type): array
    {
        $t = $this->config['types'][$type] ?? null;

        return [
            'name' => (string) ($t['name'] ?? ucfirst(str_replace('_', ' ', $type))),
            'description' => (string) ($t['description'] ?? ''),
        ];
    }

    /**
     * Penalty actually applied for a new injury: the configured one, reduced so maximum health never falls below
     * `min_max_health_percent` of the base (rounded up).
     */
    public function applicablePenalty(int $penalty, int $baseMaxHealth, int $currentPenalty): int
    {
        $floor = intdiv($baseMaxHealth * (int) $this->config['min_max_health_percent'] + 99, 100);
        $room = max(0, $baseMaxHealth - $currentPenalty - max(1, $floor));

        return max(0, min($penalty, $room));
    }
}
