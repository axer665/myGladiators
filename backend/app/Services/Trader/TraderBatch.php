<?php

declare(strict_types=1);

namespace App\Services\Trader;

use App\Models\TraderOffer;
use DateTimeImmutable;

final readonly class TraderBatch
{
    /**
     * @param list<TraderOffer> $offers
     */
    public function __construct(
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $nextBatchAt,
        public array $offers,
    ) {
    }
}
