# Combat and Arena Design (MVP)

Status: **Implemented** (simulator `backend/app/Domain/Combat`, arena `Services/Arena`, replay `frontend/src/features/battle`).
Rules marked **[A]** were approved by the project owner on 2026-12-08 and 2026-12-10 (see `decisions.md` D-32–D-53). Everything marked
**[P]** is a provisional value or interpretation made so the simulator can run; all such numbers live in
`backend/config/balance.php` under `combat` and `arena`. **[spec]** marks rules taken from `03-combat-system.md`.

## 1. Scope

- Formats: **1x1 and 2x2** [A]. One engine runs teams of any equal size up to 5 (`arena.max_team_size`); 3x3–5x5
  run in tests only and are not offered in the arena yet (§2.2, D-49 – D-53).
- Injuries (D-61 – D-63): only landed heavy attacks (critical hits) may injure; injuries lower maximum health after
  the battle and are treated by the doctor. Details in `08-injuries-and-doctor.md`.
- Gladiators fight with their **standard class kit** [A] (§5). Forge equipment will improve on it later.

## 2. Time and space

- Fixed ticks of **100 ms** [A]. Every event carries the tick it happens on.
- Time limit: 1800 ticks = 3 minutes of fight time [A value P].
- Side view: `x` = 0…1000 along the arena, `y` = 0…100 depth [P]. In 1x1 fighters start at x = 300 and 700, each at
  a random depth 20…80 [P]. In team fights each lineup slot gets its own depth band (20…80 split in equal bands, at
  least one body apart) and later slots start 25 units further back (x = 275, 250, … and 725, 750, …) [P].
- An attack needs the target within weapon reach on the `x` axis and within **12** depth units (same lane) [P].
- Movement is planned in steps of 3 ticks. Speed = 6 + agility/12 units per tick; lane change 6 units per tick [P].

### 2.1 Movement behaviour (D-46 – D-48) [P]

- **Depth alignment.** A fighter aims at the opponent's destination depth plus a small personal offset (−3…+3,
  rolled again at each new approach), and corrects any difference above 2 units while walking, so X and depth
  change in the same step. When the opponent is within 160 units on X but more than the lane tolerance away in
  depth, the step changes depth only: lining up comes before closing in. In practice fighters within 120 units of
  each other are always in the same lane (average depth gap about 1.7).
- **Intents.** When nothing is in reach, a fighter follows one of three intents, each held for a rolled number of
  ticks: **approach** (6–18 ticks; walk in and line up), **observe** (5–20 ticks; stand still and watch; logged as
  `observe`), **retreat** (3–9 ticks; back away at 70% speed, still keeping level in depth). Chances per strategy:
  observe 8 / 18 / 28%, retreat 4 / 10 / 16% (Aggressive / Balanced / Defensive). Limits: no two pauses or two
  retreats in a row; observe only within 300 units; retreat only within reach + 60, with at least 60 units of room
  behind, and at most once per 50 ticks; retreat chance doubles when the fighter trails by 15% health or is below
  40% energy; observe chance doubles against a Murmillo in stance. An observing fighter still strikes if the
  opponent walks into reach and stops watching when the opponent rests, is netted or off balance. If nobody has
  started an attack for 40 ticks, only approach is chosen, so pauses and retreats can never stall a fight.
- **Light knockback.** An ordinary hit (normal, counter, second strike) pushes the target 12 units straight away
  from the attacker; a successful shield block or parry of a non-heavy melee attack pushes the defender 8 units.
  A pushed fighter does not act for 2 ticks. Pushes stop at the arena walls and only ever widen the gap, so
  fighters cannot leave the arena or overlap. A Murmillo in stance is not moved by ordinary strikes (unchanged).
  Follow-ups (second strike, shield bash, counters) and strikes being wound up when the push lands step back in
  during their windup (at most 24 units, logged as a `move` with intent `press`), so trading blows does not make
  them miss more often than before.

### 2.2 Team fights (D-49 – D-52) [P]

One simulator runs 1x1 and team fights alike. Fighters are numbered slot by slot, side 0 first (2x2: A1 = 0,
B1 = 1, A2 = 2, B2 = 3), so in 1x1 the numbering and every 1x1 log are exactly as before team fights existed.

- **Team.** A fighter's team is its side; allies are the other living fighters of that side, enemies those of the
  other side. Each fighter keeps one **target**, its position and its current movement.
- **Target choice (D-49).** The nearest living enemy, measured as |dx| + 2·|dy| (a depth gap counts double, since
  closing it is slower). The current target is kept unless another enemy is at least 40 closer, so fighters do not
  flip between two enemies. The choice is checked whenever the fighter decides what to do; a defeated target is
  replaced at once. Ties go to the lower index (deterministic). Counters always answer whoever attacked. Every change
  is logged as `target`. The scoring sits in one method (`TargetSelector`), the place to add later rules (threat,
  health, strategy).
- **Bodies (D-50).** A body is 30 wide on X (`min_separation`, as in 1x1) and 10 deep (`body_depth`): two fighters
  overlap when |dx| < 30 and |dy| < 10. No move, press step or knockback may end inside another body or pass
  through one: every planned step is checked tick by tick against where the others will be at that tick, and is
  shortened (or swapped for a depth-only or X-only step) when it would touch someone. Knockbacks stop against a
  body behind and never land in an ally's path. Defeated fighters lie down and no longer block. In 1x1 the existing
  rule (never closer than 30 on X to the opponent) applies unchanged.
- **Positioning around an enemy.** Allies going after the same enemy from the same side take lane slots 6 above and
  below its depth (in their current top-to-bottom order, so they never cross), and both stay within the 12-unit
  striking lane. Allies on opposite sides of an enemy flank it from both ends. A fighter whose way is blocked by an
  ally steps around it in depth. A fighter attacked by two enemies who flank it this way keeps its own depth instead
  of lining up with one of them (otherwise the group would slide sideways to the wall). Depth alignment, intents and
  light knockback (§2.1) work as in 1x1.
- **Shield cover (D-51).** Fighters with a shield bonus of at least 12 (Murmillo +20, Secutor +12; also the
  Provocator, which the trader does not sell) may step in front of an ally:
  - Every attack that starts its windup (melee strike, spear, net) is noted with its source position, lane and the
    tick it lands or is released.
  - A free bearer (not in stance, not resting, not netted, no cover in the last 20 ticks) considers each attack on
    an ally once. A planner checks that there is a spot on the attack's line, at least one body from both the ally
    and the attacker, that the bearer can reach in whole steps at his normal speed before the attack arrives, without
    walking through either of them. Only then does his strategy decide: Aggressive 20%, Balanced 40%, Defensive 60%.
  - He walks there in normal steps (`move` intent `protect`, logged with a `protect` event naming ally, attacker and
    attack) and re-plans each step as the ally moves; he gives up when the spot can no longer be reached in time.
  - The interception is decided when the attack lands, from real positions only: the bearer must stand strictly
    between attacker and ally on X, within the attack's lane, and for melee within the weapon's reach. Then the
    attack is resolved against the bearer (who blocks, dodges or is hit as usual; no follow-up strikes) and an
    `intercepted` event is logged. Otherwise the attack goes to the ally as normal.
  - Since two bodies must fit between attacker and ally, interceptions in practice happen against spears, nets and
    long strikes (the trident); close sword fights leave no room. About one battle in ten sees one in 2x2.
- **End.** A defeated fighter stops acting and blocking; the others fight on. A side wins when nobody on the other
  side is standing; time limit as in 1x1.

## 3. Health, energy, ending

- Current health carries into the fight [A]; a gladiator at 0 health cannot enter a lineup [A].
- **0 health = defeated** (no death). The other side wins. If nobody is defeated by the time limit: **draw** [A].
- Energy is stored in tenths (1000 = 100.0). Maximum = 600 + 4 × endurance; every fight starts at full energy [P].
- Energy recovers each tick when the fighter is not attacking: 4 + endurance/25 tenths; ×3 while resting [P].
- Resting [spec]: below the strategy's rest threshold the fighter stops, cannot attack, and defends at 60% of the
  usual chance. Below 8.0 energy no defence is possible [P]. Resting ends at the strategy's resume threshold.
- After the fight, natural recovery restores **10 health per hour** of real time until the massage room exists [A].

## 4. Actions and resolution

| Action | Windup | Recovery | Energy | Notes |
|---|---|---|---|---|
| Normal attack | 4 | 3 | 8.0 | damage × 1.0 |
| Heavy attack | 7 | 5 | 16.0 | damage × 1.8 |
| Kick | 4 | 3 | 6.0 | 3 damage, knockback 70, off balance 0.4 s; cannot be blocked or parried, only dodged [spec] |
| Counterattack | 2 | 3 | 8.0 | normal attack right after a successful defence against a melee strike |

When the windup ends the attack is resolved against the defender's state **at that tick**:

1. Out of reach or lane → `missed`.
2. Defender immobilized → automatic hit.
3. Murmillo in stance → stance rules (§5).
4. If the defender is free (not attacking, not off balance, energy ≥ 8.0) it attempts a defence with its strategy's
   probability (×0.6 while resting):
   - **shield block**: 55% + shield bonus + (defender strength − attacker strength)/4, limited to 15–90%;
   - **weapon parry** for fighters without a shield [A]: 30% + same strength term, limited to 10–60%;
   - **dodge**: 30% + (defender agility − attacker accuracy)/2, limited to 5–70%; +10 against heavy attacks.
   Kicks and the net can only be dodged; thrown spears can be blocked by a shield or dodged [P].
   Energy cost: block 3.0, parry 5.0, dodge 5.0.
5. Blocking a heavy attack pushes the defender back 40 and costs 8.0 extra energy [spec]. Dodging a heavy attack costs
   the attacker 15.0 energy [spec].
6. Undefended attack: hit chance 75% + (accuracy − agility)/3, limited to 50–95% [P].
7. Damage = weapon damage × (70 + 0.6 × strength)% × attack multiplier × (100 − armour)%, at least 1 [P].

Traits never decide a fight alone: every chance is capped (strength does not guarantee victory, agility does not
guarantee a dodge) [spec].

## 5. Classes

| Class | Kit [A: spec, values P] | Mechanic |
|---|---|---|
| Murmillo | gladius (reach 60, dmg 10), tower shield (+20), armour 15 | **Stance** [A]: 0.2 s to enter; normal attacks and spears do no damage; heavy attacks and the shield bash only push back 30 and cost him 10.0 energy; a **kick** hits, knocks back and ends the stance. In stance he cannot move or attack; drains 0.6 energy per tick; leaves stance below 25.0 energy. The net still entangles him [A]. |
| Secutor | sword (60, 10), round shield (+12), armour 20 | The net slips off after **0.5 s** instead of 5 s [spec, value P]. No stance. |
| Dimachaerus | two short swords (55, 8), parry only, armour 10 | **Double attack** [spec]: a second strike with the other hand 0.2 s after the first resolves; costs 6.0; defended separately. |
| Thraex | sica (50, 9), small shield (+6), armour 15 | **Shield bash** [spec] 0.3 s after a weapon strike: 12.0 energy, 6 damage, knockback 60, off balance 0.6 s. |
| Hoplomachus | 2 throwing spears (range 200–450, dmg 16), dagger (45, 7), parry only, armour 10 | Throws only at range; at close range uses the dagger even with spears left [spec]. Spears fly at 60 units per tick. |
| Retiarius | trident (90, 11), dagger (45, 7), net, parry only, armour 5 | One **net** [spec], range 60–160 (shorter than spears): on a hit the target is immobilized for **5 s** (cannot move, attack or defend). A missed net is gone. Uses the dagger when closer than 50, otherwise the trident [P]. |
| Provocator | sword (60, 10), medium shield (+12), armour 20 | No unique mechanic (not approved). Not offered by the trader [A]. |

## 6. Strategies [A]

| | Aggressive | Balanced | Defensive |
|---|---|---|---|
| Defend when attacked | 60% | 80% | 95% |
| Heavy attack share | 40% | 25% | 15% |
| Rest below / resume at energy | 15% / 40% | 25% / 55% | 35% / 70% |
| Counterattack after a defence | 40% | 25% | 35% |
| Murmillo stance chance | 20% | 40% | 70% |
| Observe (pause) when picking an intent | 8% | 18% | 28% |
| Retreat briefly when picking an intent | 4% | 10% | 16% |
| Shield cover for an ally (team fights, §2.2) | 20% | 40% | 60% |

Attackers facing a Murmillo in stance prefer kicks (80%).

## 7. Arena flow [A]

1. A player creates a request: format (1x1 or 2x2) and allowed classes.
2. Another player joins. Both choose their lineup: one gladiator per slot (1 or 2), each with its own strategy;
   each sees the other's lineup. In 2x2 the allowed classes apply to both gladiators, the same class may appear twice,
   and the same gladiator cannot fill both slots (D-53).
3. Both confirm ready. **Any lineup change by either player clears both confirmations.**
4. The second confirmation runs the battle in the same transaction: inputs frozen, simulation, result, event log,
   health changes, rewards (**win 150, draw 50, loss 0** denarii [A, values P]; paid once per school, also in 2x2),
   request closed.
5. Before the battle the creator may cancel; the joiner may leave (the request reopens). No expiry.
6. A gladiator can be in only one open request (enforced by a unique index) and cannot be released while committed.

## 7a. Forge equipment (D-66 – D-69)

A gladiator may wear one forge set made for its class. Its bonuses raise the standard kit values above by a
percentage (strike damage, block chance, body protection, head/leg protection) or lower the injury chance
(injury resistance). Without a set every formula is exactly the standard kit's. The set worn at set-up is frozen into
the fighter setup and the log header (`fighters[].equipment`). Details in `10-forge-and-equipment.md`.

## 8. Event log, schema version 1

`{ "schemaVersion": 1, "tickMs": 100, "timeLimitTicks", "arena": { width, depth, laneTolerance }, "fighters": [...], "events": [...] }`.
Each fighter in the header: `index, side, slot, gladiatorId, name, class, strategy, health, maxHealth, energy (100),
x, y, weapon, closeWeapon, shield, spears, net`. No traits, no seed, no maximum energy (D-44). Every event has `t`
(tick) and `type`; fighters are referenced by index `f` (and target `target`). Team fights use the same schema
version: `slot`, `target`, `protect`, `intercepted` and the `protect` intent are additions an older replay ignores.

| Type | Fields |
|---|---|
| `start` | — (fighters, positions, health, energy are in the header) |
| `move` | `f`, `from` [x,y], `to` [x,y], `ticks`, `intent` (approach, retreat, press, protect) |
| `target` | `f`, `target` — the enemy `f` now goes after (at tick 0 and whenever it changes) |
| `protect` | `f` (shield bearer), `ally`, `attacker`, `attack` — the bearer starts covering the ally against that attack |
| `intercepted` | `f` (shield bearer), `ally`, `attacker`, `attack` — the attack lands on the bearer instead; its result (`hit`, `blocked`, …) follows with `target` = the bearer |
| `observe` | `f`, `until` — the fighter stands and watches until that tick (or until it acts) |
| `windup` | `f`, `target`, `attack` (normal, heavy, kick, counter, second_strike, shield_bash, spear, net), `weapon`, `ticks` |
| `projectile` | `f`, `target`, `kind` (spear, net), `from` x, `to` x, `ticks` |
| `hit` | `f`, `target`, `attack`, `damage`, `health` (target's health after), `critical: true` on a landed heavy attack (D-61) |
| `injury` | `f` (injured), `by`, `part` (head/torso/arm/leg), `injury` (type), `name`, `penalty` (max health lost after the battle) — right after the critical `hit` (D-62) |
| `blocked` | `f`, `target`, `attack`, `by` (shield, parry, stance) |
| `dodged` / `missed` | `f`, `target`, `attack` |
| `knockback` | `f` (pushed fighter), `from` x, `to` x, `cause` (hit, block, heavy_block, stance, kick, shield_bash). Instant on the server; the client slides it over 2 ticks |
| `off_balance` | `f`, `until` |
| `immobilized` / `freed` | `f`, `until` |
| `stance_start` / `stance_end` | `f` |
| `rest_start` / `rest_end` | `f` |
| `interrupted` | `f` — a windup (or stance entry) was cut short by a knockback or the net |
| `energy` | `values` [energy per fighter, in percent] — every 5 ticks |
| `defeated` | `f` |
| `end` | `outcome` (win, draw), `winnerSide`, `reason` (defeat, time_limit) |

The client only replays these events; it never recomputes hits, damage or the winner. Unknown event types are
ignored by the replay, so the schema can grow; a log with another `schemaVersion` is refused with a message.

## 9. Balance observations (for the owner, nothing changed)

A run of all 36 class pairings × 3 strategies × 6 seeds with equal traits (50) gave no draws and fights of about
23 seconds on average. Wins by class: Secutor 161, Murmillo 136, Retiarius 130, Thraex 108, Dimachaerus 78,
Hoplomachus 35. The Hoplomachus is clearly weakest with the provisional numbers: few spears land before
opponents close in, and its dagger is the weakest weapon. Tuning is a balance decision and is left open.

After the movement changes of §2.1 (same run): fights last about 25 seconds, still no draws. Wins by class:
Secutor 156, Retiarius 156, Murmillo 142, Thraex 101, Dimachaerus 70, Hoplomachus 23. Retreats and the light
pushes help ranged kits (Retiarius net) and hurt the Hoplomachus further. The knockback distances (12 / 8),
pause and retreat chances, and the engage deadline are the main new values to tune.

Team fights (120 simulated 2x2 battles, mixed classes and strategies): no draws, about 29 seconds on average, no two
living fighters ever overlapping, fighters against the top or bottom wall 1.9% of the time (1x1: 1.8%), 14
interceptions. When two allies go after the same enemy, both are in striking lane about three quarters of that time.
3x3 and 5x5 run on the same engine (5x5 fights more often reach the time limit); they need tuning before release.
