<?php

declare(strict_types=1);

namespace App\Domain\Combat;

/**
 * The three approved strategy presets (D-34). They only shift probabilities; numbers live in balance.php.
 */
enum Strategy: string
{
    case Aggressive = 'aggressive';
    case Balanced = 'balanced';
    case Defensive = 'defensive';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
