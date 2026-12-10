<?php

declare(strict_types=1);

namespace App\Domain\Forge;

/**
 * Equipment quality (owner's three levels).
 */
enum Quality: string
{
    case Common = 'common';
    case Good = 'good';
    case Excellent = 'excellent';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
