<?php

declare(strict_types=1);

namespace App\Domain\Arena;

/**
 * D-41: denarii paid to each school after a battle (provisional values in balance.php).
 */
final readonly class ArenaRewards
{
    public function __construct(private int $win, private int $draw, private int $loss)
    {
    }

    public function for(ArenaResult $result): int
    {
        return match ($result) {
            ArenaResult::Win => $this->win,
            ArenaResult::Draw => $this->draw,
            ArenaResult::Loss => $this->loss,
        };
    }
}
