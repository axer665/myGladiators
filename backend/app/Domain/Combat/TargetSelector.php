<?php

declare(strict_types=1);

namespace App\Domain\Combat;

/**
 * Chooses which living enemy a fighter goes after (D-49). Pure and deterministic: no randomness.
 *
 * Default rule: the nearest living enemy, measured on both axes. A depth unit counts as `depthWeight` X units,
 * because changing lane is slower than walking. The current target is kept unless another enemy is closer by
 * more than `switchMargin`, so near-equal distances never make a fighter flip between targets.
 *
 * Future rules (vulnerable enemy, enemy attacking an ally, class preferences) belong in score(): they adjust an
 * enemy's score, and the lowest score wins.
 */
final readonly class TargetSelector
{
    public function __construct(
        private int $depthWeight,
        private int $switchMargin,
    ) {
    }

    /**
     * @param array{int, int} $from
     * @param array{int, int} $to
     */
    public function distance(array $from, array $to): int
    {
        return abs($from[0] - $to[0]) + $this->depthWeight * abs($from[1] - $to[1]);
    }

    /**
     * @param array{int, int} $self position of the deciding fighter
     * @param array<int, array{int, int}> $enemies positions of the living enemies, by fighter index
     * @param int|null $current index of the current target (ignored if it is no longer among $enemies)
     * @return int|null index of the chosen enemy, null when no enemy is left
     */
    public function choose(array $self, array $enemies, ?int $current): ?int
    {
        $best = null;
        $bestScore = PHP_INT_MAX;
        foreach ($enemies as $index => $position) {
            $score = $this->score($self, $position);
            if ($score < $bestScore || ($score === $bestScore && $index < $best)) {
                $best = $index;
                $bestScore = $score;
            }
        }
        if ($current !== null && isset($enemies[$current])
            && $this->score($self, $enemies[$current]) <= $bestScore + $this->switchMargin) {
            return $current;
        }

        return $best;
    }

    /**
     * @param array{int, int} $self
     * @param array{int, int} $enemy
     */
    private function score(array $self, array $enemy): int
    {
        return $this->distance($self, $enemy);
    }
}
