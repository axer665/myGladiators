<?php

declare(strict_types=1);

namespace App\Domain\Tournaments;

/**
 * Single-elimination bracket of 8 (D-57): seeds are the registration order inside the group (1 = first).
 * Quarterfinals pair seeds 1–2, 3–4, 5–6, 7–8 (positions 0–3); the winners of positions 2p and 2p+1 meet in
 * position p of the next round. 4 + 2 + 1 = 7 matches; the winner of the final wins the tournament.
 */
final class Bracket
{
    public const int ROUNDS = 3;

    /** Matches in a round: 4, 2, 1. */
    public static function matchesIn(int $round): int
    {
        return 8 >> $round;
    }

    /**
     * Quarterfinal pairings.
     *
     * @template T
     * @param list<T> $seeded the 8 entrants in seed order
     * @return list<array{T, T}> indexed by position
     */
    public static function quarterfinals(array $seeded): array
    {
        if (count($seeded) !== 8) {
            throw new \InvalidArgumentException('A bracket needs exactly 8 entrants.');
        }

        return [[$seeded[0], $seeded[1]], [$seeded[2], $seeded[3]], [$seeded[4], $seeded[5]], [$seeded[6], $seeded[7]]];
    }

    /**
     * Next round pairings from the winners of a finished round.
     *
     * @template T
     * @param list<T> $winners winners indexed by position in the finished round
     * @return list<array{T, T}>
     */
    public static function nextRound(array $winners): array
    {
        $pairs = [];
        for ($p = 0; $p + 1 < count($winners); $p += 2) {
            $pairs[] = [$winners[$p], $winners[$p + 1]];
        }

        return $pairs;
    }
}
