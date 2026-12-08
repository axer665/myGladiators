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

    // D-40: arena flow. 1x1 only for now (2x2 is shown as coming next).
    'arena' => [
        'formats' => ['1x1'],
        // D-41: rewards in denarii, recorded in the ledger.
        'rewards' => ['win' => 150, 'draw' => 50, 'loss' => 0],
        // D-39: natural recovery of current health over real time (the massage room will be faster).
        'recovery_per_hour' => 10,
    ],

    // D-32 … D-38: combat. See docs/06-combat-design.md. Energy values are in tenths (80 = 8.0 energy),
    // chances in percent, times in ticks of 100 ms, distances in arena units.
    'combat' => [
        'time_limit_ticks' => 1800,
        'arena' => [
            'width' => 1000,
            'start_x' => [300, 700],
            'start_y_min' => 20,
            'start_y_max' => 80,
            'wall_margin' => 20,
            'min_separation' => 30,
            'lane_tolerance' => 12,
        ],
        'movement' => ['step_ticks' => 3, 'speed_base' => 6, 'speed_agility_divisor' => 12, 'lane_speed' => 4],
        'energy' => [
            'max_base' => 600,
            'max_per_endurance' => 4,
            'regen_base' => 4,
            'regen_endurance_divisor' => 25,
            'rest_multiplier' => 3,
            'min_to_defend' => 80,
            'snapshot_every_ticks' => 5,
        ],
        'attacks' => [
            'normal' => ['windup' => 4, 'recovery' => 3, 'energy' => 80, 'multiplier' => 10],
            'heavy' => ['windup' => 7, 'recovery' => 5, 'energy' => 160, 'multiplier' => 18],
            'counter' => ['windup' => 2, 'recovery' => 3, 'energy' => 80, 'multiplier' => 10],
            'kick' => ['windup' => 4, 'recovery' => 3, 'energy' => 60, 'damage' => 3, 'knockback' => 70, 'off_balance_ticks' => 4],
        ],
        // Share of attacks that are kicks when the opponent is not in a stance, and against a stance.
        'kick_percent' => 10,
        'kick_vs_stance_percent' => 80,
        'defence' => [
            'block_base' => 55, 'block_min' => 15, 'block_max' => 90,
            'parry_base' => 30, 'parry_min' => 10, 'parry_max' => 60,
            'strength_divisor' => 4,
            'dodge_base' => 30, 'dodge_min' => 5, 'dodge_max' => 70, 'dodge_divisor' => 2, 'dodge_heavy_bonus' => 10,
            'resting_percent' => 60,
            'block_energy' => 30, 'parry_energy' => 50, 'dodge_energy' => 50,
            'heavy_block_knockback' => 40, 'heavy_block_energy' => 80, 'heavy_dodge_attacker_energy' => 150,
        ],
        'hit' => ['base' => 75, 'divisor' => 3, 'min' => 50, 'max' => 95],
        // Damage = weapon × (strength_base + strength_per_point × strength) / 1000 × multiplier / 10 × (100 − armour) / 100.
        'damage' => ['strength_base' => 700, 'strength_per_point' => 6],
        // A Murmillo considers its stance once the opponent is within its longest reach plus this margin.
        'threat_margin' => 20,
        'stance' => [
            'enter_ticks' => 2,
            'drain_per_tick' => 6,
            'exit_below' => 250,
            'push' => 30,
            'push_energy' => 100,
            'review_ticks' => 10,
            'cooldown_ticks' => 20,
        ],
        'net' => ['windup' => 4, 'recovery' => 3, 'energy' => 100, 'speed' => 60, 'min' => 60, 'max' => 160, 'immobilize_ticks' => 50],
        'spear' => ['windup' => 5, 'recovery' => 3, 'energy' => 100, 'speed' => 60, 'min' => 200, 'max' => 450, 'damage' => 16],
        'second_strike' => ['delay' => 2, 'energy' => 60, 'multiplier' => 10],
        'shield_bash' => ['delay' => 3, 'energy' => 120, 'damage' => 6, 'knockback' => 60, 'off_balance_ticks' => 6, 'chance' => 50],
        // Standard class kits (D-34). weapon = [name, reach, damage]; shield = block bonus in percent
        // (null = no shield, weapon parry instead).
        'classes' => [
            'murmillo' => ['weapon' => ['gladius', 60, 10], 'shield' => 20, 'armour' => 15, 'stance' => true],
            'secutor' => ['weapon' => ['sword', 60, 10], 'shield' => 12, 'armour' => 20, 'net_ticks' => 5],
            'dimachaerus' => ['weapon' => ['twin_swords', 55, 8], 'shield' => null, 'armour' => 10, 'second_strike' => true],
            'thraex' => ['weapon' => ['sica', 50, 9], 'shield' => 6, 'armour' => 15, 'shield_bash' => true],
            'hoplomachus' => ['weapon' => ['dagger', 45, 7], 'shield' => null, 'armour' => 10, 'spears' => 2],
            'retiarius' => ['weapon' => ['trident', 90, 11], 'close_weapon' => ['dagger', 45, 7], 'close_below' => 50, 'shield' => null, 'armour' => 5, 'net' => true],
            'provocator' => ['weapon' => ['sword', 60, 10], 'shield' => 12, 'armour' => 20],
        ],
        // D-34: the three strategy presets. Percentages; rest thresholds are percent of maximum energy.
        'strategies' => [
            'aggressive' => ['defend' => 60, 'heavy' => 40, 'rest_below' => 15, 'rest_until' => 40, 'counter' => 40, 'stance' => 20, 'wait' => 0],
            'balanced' => ['defend' => 80, 'heavy' => 25, 'rest_below' => 25, 'rest_until' => 55, 'counter' => 25, 'stance' => 40, 'wait' => 10],
            'defensive' => ['defend' => 95, 'heavy' => 15, 'rest_below' => 35, 'rest_until' => 70, 'counter' => 35, 'stance' => 70, 'wait' => 30],
        ],
    ],
];
