<?php

declare(strict_types=1);

namespace App\Domain\Tournaments;

/**
 * The gladiator chosen for a player who did not confirm one before the deadline (D-58): among the registered
 * four that can fight (health ≥ 1), the one with the most current health; ties go to the earlier roster position.
 * Deterministic: depends only on the roster and current health.
 */
final class AutomaticSelection
{
    /**
     * @param list<array{gladiatorId: int, position: int, health: int}> $roster
     * @return int|null gladiator id, or null when nobody can fight (technical defeat)
     */
    public static function choose(array $roster): ?int
    {
        $best = null;
        foreach ($roster as $member) {
            if ($member['health'] < 1) {
                continue;
            }
            if ($best === null
                || $member['health'] > $best['health']
                || ($member['health'] === $best['health'] && $member['position'] < $best['position'])) {
                $best = $member;
            }
        }

        return $best['gladiatorId'] ?? null;
    }
}
