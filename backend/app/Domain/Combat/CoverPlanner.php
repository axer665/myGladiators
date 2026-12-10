<?php

declare(strict_types=1);

namespace App\Domain\Combat;

/**
 * Geometry of shield cover (D-51): where a shield bearer must stand to take an attack meant for an ally, whether
 * he can walk there in time, and whether he is actually in the way when the attack lands. Pure and deterministic.
 *
 * Bodies are boxes `separation` wide on X and `bodyDepth` deep. A cover spot lies on the line of the attack:
 * strictly between the attacker and the ally on X, with room for the bearer's body on both sides, and within the
 * lane tolerance of the attack's depth (a thrown weapon's release depth, or the attacker's depth for a strike).
 */
final readonly class CoverPlanner
{
    public function __construct(
        private int $separation,
        private int $bodyDepth,
        private int $laneTolerance,
        private int $stepTicks,
        private int $laneSpeed,
    ) {
    }

    /**
     * A spot the bearer can reach before the attack gets there, or null when he is out of position.
     *
     * @param array{int, int} $bearer bearer position
     * @param int $speed bearer walking speed (units per tick)
     * @param array{int, int} $ally ally position (the attack's target)
     * @param int $sourceX attacker's X (where the weapon comes from)
     * @param int $laneY depth of the attack
     * @param int $releaseIn ticks until the strike lands or the weapon is thrown (negative: already thrown)
     * @param int $projectileSpeed units per tick for thrown weapons, 0 for strikes
     * @return array{int, int}|null
     */
    public function plan(array $bearer, int $speed, array $ally, int $sourceX, int $laneY, int $releaseIn, int $projectileSpeed): ?array
    {
        [$bx, $by] = $bearer;
        [$allyX, $allyY] = $ally;
        $dir = $sourceX > $allyX ? 1 : -1; // from the ally toward the attacker
        $near = $allyX + $dir * $this->separation;
        $far = $sourceX - $dir * $this->separation;
        if (($far - $near) * $dir < 0) {
            return null; // No room for a body between them (e.g. an adjacent sword strike).
        }
        // The closest spot on that stretch.
        $cx = $dir > 0 ? CombatRules::clamp($bx, $near, $far) : CombatRules::clamp($bx, $far, $near);
        $reachableLane = $this->laneTolerance - 2;
        $cy = CombatRules::clamp($by, $laneY - $reachableLane, $laneY + $reachableLane);

        // He may not walk through the ally's or the attacker's body to get there.
        foreach ([[$allyX, $allyY], [$sourceX, $laneY]] as [$px, $py]) {
            if (($bx - $px) * ($cx - $px) < 0 && abs($by - $py) < $this->bodyDepth) {
                return null;
            }
        }

        $steps = max(
            intdiv(abs($cx - $bx) + $speed * $this->stepTicks - 1, max(1, $speed * $this->stepTicks)),
            intdiv(abs($cy - $by) + $this->laneSpeed * $this->stepTicks - 1, $this->laneSpeed * $this->stepTicks),
        );
        $needed = $steps * $this->stepTicks;
        $available = $releaseIn
            + ($projectileSpeed > 0 ? intdiv(abs($cx - $sourceX) + $projectileSpeed - 1, $projectileSpeed) : 0);

        return $needed <= $available ? [$cx, $cy] : null;
    }

    /**
     * Whether a body at $guard stands in the attack's way when it lands: strictly between source and target on X
     * and in the attack's lane.
     *
     * @param array{int, int} $guard
     */
    public function blocks(array $guard, int $sourceX, int $targetX, int $laneY): bool
    {
        return $guard[0] > min($sourceX, $targetX) && $guard[0] < max($sourceX, $targetX)
            && abs($guard[1] - $laneY) <= $this->laneTolerance;
    }
}
