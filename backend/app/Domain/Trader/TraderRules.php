<?php

declare(strict_types=1);

namespace App\Domain\Trader;

use App\Domain\Gladiators\Traits;
use InvalidArgumentException;

/**
 * Offer count by building level and offer pricing. Values come from config/balance.php.
 */
final readonly class TraderRules
{
    /** @var array<int, int> level => offers */
    private array $offersByLevel;

    /**
     * @param array<int, int> $offersByLevel must define level 1
     */
    public function __construct(
        array $offersByLevel,
        private int $priceBase,
        private int $pricePerTraitPoint,
    ) {
        if (!isset($offersByLevel[1])) {
            throw new InvalidArgumentException('offersByLevel must define level 1.');
        }
        ksort($offersByLevel);
        $this->offersByLevel = $offersByLevel;
    }

    /**
     * Offers for the highest configured level not above $level.
     */
    public function offerCount(int $level): int
    {
        $count = $this->offersByLevel[1];
        foreach ($this->offersByLevel as $configuredLevel => $offers) {
            if ($configuredLevel <= $level) {
                $count = $offers;
            }
        }

        return $count;
    }

    /**
     * D-25: stronger fighters cost more.
     */
    public function price(Traits $traits): int
    {
        return $this->priceBase + $this->pricePerTraitPoint * $traits->total();
    }
}
