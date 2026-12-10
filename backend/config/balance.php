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
        'formats' => ['1x1', '2x2'],
        // D-53: gladiators each school enters, per format.
        'team_sizes' => ['1x1' => 1, '2x2' => 2],
        // D-41: rewards in denarii, recorded in the ledger.
        'rewards' => ['win' => 150, 'draw' => 50, 'loss' => 0],
        // D-39: natural recovery of current health over real time (the massage room heals on demand, D-65).
        'recovery_per_hour' => 10,
    ],

    // D-54 … D-60: tournaments (owner's requirements). Times are minutes from the cycle start (UTC).
    'tournaments' => [
        'cycle_hours' => 4,                 // registration opens at 00:00, 04:00, … 20:00 UTC
        'registration_minutes' => 30,
        'group_size' => 8,
        'roster_size' => 4,
        // Per round: when gladiator selection opens, and when the matches are fought.
        'rounds' => [
            1 => ['name' => 'Quarterfinals', 'prepare_at' => 30, 'fight_at' => 45],
            2 => ['name' => 'Semifinals', 'prepare_at' => 55, 'fight_at' => 70],
            3 => ['name' => 'Final', 'prepare_at' => 80, 'fight_at' => 90],
        ],
        // NOT APPROVED: no tournament reward amounts have been decided. null = nothing is paid. The payment
        // mechanism (once per place, ledger kind `tournament_reward`) is in place for when amounts are set.
        'rewards' => ['winner' => null, 'runner_up' => null],
        // D-58: strategy used when a player misses the selection deadline.
        'automatic_strategy' => 'balanced',
    ],

    // D-32 … D-38: combat. See docs/06-combat-design.md. Energy values are in tenths (80 = 8.0 energy),
    // chances in percent, times in ticks of 100 ms, distances in arena units.
    // D-64: the doctor (building type `healer`). One procedure treats one injury; each used procedure comes back
    // exactly `regeneration_minutes` after it was used (owner's requirements).
    'doctor' => [
        'procedures_by_level' => [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6, 7 => 7, 8 => 8, 9 => 9, 10 => 10],
        'regeneration_minutes' => 60,
    ],

    // D-65: the massage room. The therapist spends energy to restore current health instantly; energy regenerates
    // over real time, computed on the server from elapsed time.
    'massage_room' => [
        // Maximum therapist energy per level (owner: 100 to start; no growth specified).
        'max_energy_by_level' => [1 => 100, 2 => 100, 3 => 100, 4 => 100, 5 => 100, 6 => 100, 7 => 100, 8 => 100, 9 => 100, 10 => 100],
        // Owner's table: health restored per 1 energy. Cost = ceil(health / efficiency).
        'health_per_energy_by_level' => [1 => 1, 2 => 1, 3 => 2, 4 => 2, 5 => 3, 6 => 3, 7 => 4, 8 => 4, 9 => 4, 10 => 5],
        // BALANCE PARAMETER — NOT APPROVED: energy regenerated per hour, per level. Placeholder values only; the
        // owner has not defined these rates yet. Each level must regenerate faster than the one below.
        'energy_per_hour_by_level' => [1 => 20, 2 => 24, 3 => 28, 4 => 32, 5 => 36, 6 => 40, 7 => 45, 8 => 50, 9 => 55, 10 => 60],
    ],

    // D-66 … D-69: the forge. Batches every 3 hours like the slave trader (owner); storage capacity is the owner's
    // formula 4 + 2 per level (domain code, ForgeStorage).
    'forge' => [
        'batch_hours' => 3,
        // Offers per batch by level. 2 at level 1 is the owner's; 2–10 are PLACEHOLDERS — NOT APPROVED (each level
        // must offer more than the one below).
        'offers_by_level' => [1 => 2, 2 => 3, 3 => 4, 4 => 5, 5 => 6, 6 => 7, 7 => 8, 8 => 9, 9 => 10, 10 => 11],
        // Quality odds (weights) by level: PLACEHOLDERS — NOT APPROVED. Higher levels make better quality more
        // likely without removing common sets (docs/02 §2.4).
        'quality_weights_by_level' => [
            1 => ['common' => 80, 'good' => 18, 'excellent' => 2],
            2 => ['common' => 76, 'good' => 20, 'excellent' => 4],
            3 => ['common' => 72, 'good' => 22, 'excellent' => 6],
            4 => ['common' => 68, 'good' => 24, 'excellent' => 8],
            5 => ['common' => 64, 'good' => 26, 'excellent' => 10],
            6 => ['common' => 60, 'good' => 28, 'excellent' => 12],
            7 => ['common' => 56, 'good' => 30, 'excellent' => 14],
            8 => ['common' => 52, 'good' => 32, 'excellent' => 16],
            9 => ['common' => 48, 'good' => 34, 'excellent' => 18],
            10 => ['common' => 44, 'good' => 36, 'excellent' => 20],
        ],
        // Random bonus range in percent per quality (owner's proposal, inclusive).
        'bonus_ranges' => ['common' => [2, 10], 'good' => [5, 15], 'excellent' => [9, 20]],
        // Price per quality in denarii: PLACEHOLDERS — NOT APPROVED.
        'prices' => ['common' => 150, 'good' => 300, 'excellent' => 500],
        // Attributes a set may roll (D-67). Each applies only where the class kit has that piece (EquipmentAttributes).
        // Critical hit chance is not listed: the combat system has no critical roll to modify (D-61).
        'attributes' => ['strike_damage', 'block_chance', 'body_protection', 'head_protection', 'leg_protection', 'injury_resistance'],
        // Classes the forge makes sets for: the classes the slave trader sells (D-26).
        'classes' => ['murmillo', 'secutor', 'dimachaerus', 'thraex', 'hoplomachus', 'retiarius'],
        // Set contents (content, not balance), following the class definitions in docs/03 §7 and the standard kits.
        'components' => [
            'murmillo' => ['Gladius', 'Tower shield', 'Helmet', 'Greave'],
            'secutor' => ['Sword', 'Rounded shield', 'Smooth helmet', 'Arm guard', 'Greave'],
            'dimachaerus' => ['Two short swords', 'Helmet', 'Light armour', 'Greaves'],
            'thraex' => ['Sica', 'Small square shield', 'Helmet', 'Arm guard', 'High greaves'],
            'hoplomachus' => ['Two throwing spears', 'Dagger', 'Helmet', 'Arm guard', 'Greaves'],
            'retiarius' => ['Trident', 'Net', 'Dagger', 'Shoulder guard'],
            'provocator' => ['Sword', 'Medium rectangular shield', 'Helmet', 'Chest plate', 'Arm guard', 'Greave'],
        ],
    ],

    'combat' => [
        'time_limit_ticks' => 1800,
        'arena' => [
            'width' => 1000,
            'start_x' => [300, 700],
            'start_y_min' => 20,
            'start_y_max' => 80,
            'wall_margin' => 20,
            // D-50: a fighter's body is min_separation wide on X and body_depth deep; bodies never overlap.
            'min_separation' => 30,
            'body_depth' => 10,
            'lane_tolerance' => 12,
            // D-52: team battles. Later lineup slots start this much further back, each in its own depth band.
            'max_team_size' => 5,
            'team_start_stagger' => 25,
        ],
        'movement' => [
            'step_ticks' => 3,
            'speed_base' => 6,
            'speed_agility_divisor' => 12,
            // Depth units per tick when changing lane.
            'lane_speed' => 6,
            // D-46: preferred depth = opponent's depth ± a small personal offset (rolled per approach),
            // so fighters stand almost level without being rigidly identical.
            'depth_jitter' => 3,
            // Differences from the preferred depth up to this size are not corrected.
            'depth_deadband' => 2,
            // Within this X distance, a depth gap larger than the lane tolerance is closed before advancing.
            'depth_priority_distance' => 160,
            'depth_min' => 5,
            'depth_max' => 95,
            // Backing away is slower than walking forward.
            'retreat_speed_percent' => 70,
        ],
        // D-47: movement intents (approach, observe, retreat). Ranges are [min, max] ticks, rolled with the battle seed.
        'behaviour' => [
            'approach_ticks' => [6, 18],
            'observe_ticks' => [5, 20],
            'retreat_ticks' => [3, 9],
            // Observe only when the opponent is at most this far away.
            'observe_max_distance' => 300,
            // Retreat only when the opponent is within the fighter's reach plus this margin.
            'retreat_margin' => 60,
            'retreat_cooldown_ticks' => 50,
            // Never retreat with less free space than this behind the fighter.
            'retreat_wall_space' => 60,
            // If nobody has started an attack for this long, fighters only approach.
            'engage_deadline_ticks' => 40,
            // Retreat chance is doubled when the fighter is losing (health % this far below the opponent's) or tired.
            'pressure_health_gap' => 15,
            'pressure_energy_percent' => 40,
        ],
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
        // D-49: target choice. A depth unit counts as depth_weight X units; another enemy must be closer by more than
        // switch_margin before a fighter changes target.
        'targeting' => ['depth_weight' => 2, 'switch_margin' => 40],
        // D-50: allies going after the same enemy from the same side spread over lanes this far apart.
        'teams' => ['shared_lane_offset' => 6],
        // D-51: shield cover. Shields of at least min_shield (Murmillo 20, Secutor 12) may cover an ally; after a cover
        // ends the bearer waits cooldown_ticks before covering again. Chance per strategy: strategies.*.protect.
        'protect' => ['min_shield' => 12, 'cooldown_ticks' => 20],
        // D-48: light knockback from ordinary hits (normal, counter, second strike) and from successful blocks/parries
        // of non-heavy melee attacks. A knocked-back fighter does not act for settle_ticks.
        'light_knockback' => ['hit' => 12, 'block' => 8, 'settle_ticks' => 2],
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
        // D-61 … D-63: critical hits and injuries. A critical (strong) hit is a heavy attack that lands and deals
        // damage; only critical hits may injure. Injury rolls use their own random stream derived from the battle
        // seed, so the fight itself (every other event) is exactly what it would be without injuries.
        //
        // BALANCE PARAMETERS — all values below are PROVISIONAL placeholders, not approved final numbers.
        'injuries' => [
            // Injury chance per landed critical hit, in per mille (‰): base + per_damage × damage dealt, at most max.
            // The defender's protection of the body part hit then lowers it by that many percent.
            'chance' => ['base' => 40, 'per_damage' => 5, 'max' => 300],
            // Where a critical hit lands (relative weights) and which injury that part receives.
            'body_parts' => [
                'head' => ['weight' => 10, 'injury' => 'concussion'],
                'torso' => ['weight' => 35, 'injury' => 'broken_ribs'],
                'arm' => ['weight' => 30, 'injury' => 'arm_wound'],
                'leg' => ['weight' => 25, 'injury' => 'leg_wound'],
            ],
            // Injury types. penalty = maximum health lost until a doctor treats it. No other effects (none are
            // specified); `effects` is left for later rules (e.g. attack or movement penalties).
            'types' => [
                'concussion' => ['name' => 'Concussion', 'description' => 'A heavy blow to the head.', 'penalty' => 10],
                'broken_ribs' => ['name' => 'Broken ribs', 'description' => 'Cracked ribs from a heavy blow to the body.', 'penalty' => 15],
                'arm_wound' => ['name' => 'Arm wound', 'description' => 'A deep cut to the arm.', 'penalty' => 10],
                'leg_wound' => ['name' => 'Leg wound', 'description' => 'A deep cut to the leg.', 'penalty' => 15],
            ],
            // Protection per body part and class, in percent: how much the standard kit lowers the injury chance
            // there (helmet, arm guard, greaves, chest plate). Forge sets raise it (head and leg protection bonuses, D-68).
            'protection' => [
                'murmillo' => ['head' => 60, 'torso' => 0, 'arm' => 40, 'leg' => 30],
                'secutor' => ['head' => 70, 'torso' => 0, 'arm' => 40, 'leg' => 30],
                'dimachaerus' => ['head' => 40, 'torso' => 0, 'arm' => 20, 'leg' => 20],
                'thraex' => ['head' => 60, 'torso' => 0, 'arm' => 40, 'leg' => 50],
                'hoplomachus' => ['head' => 60, 'torso' => 0, 'arm' => 40, 'leg' => 50],
                'retiarius' => ['head' => 0, 'torso' => 0, 'arm' => 40, 'leg' => 0],
                'provocator' => ['head' => 60, 'torso' => 40, 'arm' => 40, 'leg' => 30],
            ],
            // Injuries never take maximum health below this percent of the base (the excess penalty is dropped).
            'min_max_health_percent' => 25,
        ],
        // D-34: the three strategy presets. Percentages; rest thresholds are percent of maximum energy.
        'strategies' => [
            // protect: chance (percent) of covering an ally when it is physically possible (D-51).
            // observe / retreat: chance (percent) of choosing that intent when a new movement intent is picked.
            'aggressive' => ['defend' => 60, 'heavy' => 40, 'rest_below' => 15, 'rest_until' => 40, 'counter' => 40, 'stance' => 20, 'observe' => 8, 'retreat' => 4, 'protect' => 20],
            'balanced' => ['defend' => 80, 'heavy' => 25, 'rest_below' => 25, 'rest_until' => 55, 'counter' => 25, 'stance' => 40, 'observe' => 18, 'retreat' => 10, 'protect' => 40],
            'defensive' => ['defend' => 95, 'heavy' => 15, 'rest_below' => 35, 'rest_until' => 70, 'counter' => 35, 'stance' => 70, 'observe' => 28, 'retreat' => 16, 'protect' => 60],
        ],
    ],
];
