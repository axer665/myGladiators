<?php

declare(strict_types=1);

namespace App\Domain\Tournaments;

/**
 * Who advances from a tournament match (D-58, owner's decisions of 2026-12-10). Side 0 / 1 are the two entrants;
 * `earlierSide` is the one that registered first in the cycle (lower seed).
 *
 *  - a fight won in combat: the winner;
 *  - a draw at the time limit: the higher remaining health in percent of maximum health; if equal, the earlier
 *    registrant;
 *  - one side without a gladiator able to fight: technical defeat, the other side advances;
 *  - neither side able to fight: the earlier registrant advances.
 */
final readonly class MatchDecision
{
    public const string FIGHT = 'fight';
    public const string HEALTH = 'health';
    public const string TIEBREAK = 'tiebreak';
    public const string TECHNICAL = 'technical';
    public const string DOUBLE_TECHNICAL = 'double_technical';

    private function __construct(public int $winnerSide, public string $decidedBy)
    {
    }

    public static function forfeit(bool $side0CanFight, bool $side1CanFight, int $earlierSide): self
    {
        if ($side0CanFight && $side1CanFight) {
            throw new \LogicException('Both sides can fight: this is not a forfeit.');
        }
        if ($side0CanFight || $side1CanFight) {
            return new self($side0CanFight ? 0 : 1, self::TECHNICAL);
        }

        return new self($earlierSide, self::DOUBLE_TECHNICAL);
    }

    /**
     * @param array{int, int} $healthAfter health left per side
     * @param array{int, int} $maxHealth maximum health per side
     */
    public static function fromBattle(?int $winnerSide, array $healthAfter, array $maxHealth, int $earlierSide): self
    {
        if ($winnerSide !== null) {
            return new self($winnerSide, self::FIGHT);
        }
        // Compare health0/max0 with health1/max1 without rounding.
        $left = $healthAfter[0] * $maxHealth[1];
        $right = $healthAfter[1] * $maxHealth[0];
        if ($left !== $right) {
            return new self($left > $right ? 0 : 1, self::HEALTH);
        }

        return new self($earlierSide, self::TIEBREAK);
    }
}
