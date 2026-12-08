<?php

declare(strict_types=1);

namespace App\Domain\Arena;

use App\Domain\Combat\BattleResult;

enum ArenaResult: string
{
    case Win = 'win';
    case Loss = 'loss';
    case Draw = 'draw';

    public static function forSide(BattleResult $battle, int $side): self
    {
        if ($battle->outcome === BattleResult::DRAW) {
            return self::Draw;
        }

        return $battle->winnerSide === $side ? self::Win : self::Loss;
    }
}
