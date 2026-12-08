<?php

declare(strict_types=1);

/*
 * Game balance values.
 *
 * Every number here is PROVISIONAL: the specification leaves it undecided, and the
 * value only exists so the game can run. Change numbers here, never in code.
 * Confirmed rules (e.g. barracks capacity 4 + 2 per level) live in the domain code instead.
 * See docs/decisions.md for the decision behind each group.
 */

return [
    // D-20: one currency. New schools receive the starting balance; arena rewards come later.
    'economy' => [
        'currency' => 'denarii',
        'starting_balance' => 1000,
    ],

    'gladiators' => [
        // The spec's only example uses 100 maximum health. Same for every gladiator for now.
        'base_max_health' => 100,

        // D-22: traits are hidden integers 1–100. Each trait is the rounded average of
        // this many uniform rolls (more rolls = values cluster closer to the middle).
        'trait_rolls' => 2,

        // D-22: how hidden values are shown to players: upper bound => descriptor.
        'trait_descriptors' => [
            25 => 'weak',
            50 => 'average',
            75 => 'strong',
            100 => 'exceptional',
        ],
    ],

    'slave_trader' => [
        // D-24: per-school batches at fixed UTC slots (00:00, 03:00, ...). 3 hours is confirmed.
        'batch_hours' => 3,

        // Offers per batch by building level. 2 at level 1 is confirmed; growth per level is not.
        'offers_by_level' => [
            1 => 2,
        ],

        // D-25: price = base + per_trait_point × (sum of the four traits).
        'price_base' => 100,
        'price_per_trait_point' => 1,

        // D-26: Provocator is excluded until its unique mechanic is approved.
        'classes' => ['murmillo', 'secutor', 'dimachaerus', 'thraex', 'hoplomachus', 'retiarius'],
    ],
];
