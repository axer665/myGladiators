# Combat and Arena Design (MVP)

Status: **Implemented** (simulator `backend/app/Domain/Combat`, arena `Services/Arena`, replay `frontend/src/features/battle`).
Rules marked **[A]** were approved by the project owner on 2026-12-08 (see `decisions.md` D-32–D-45). Everything marked
**[P]** is a provisional value or interpretation made so the simulator can run; all such numbers live in
`backend/config/balance.php` under `combat` and `arena`. **[spec]** marks rules taken from `03-combat-system.md`.

## 1. Scope

- Format: **1x1 only** [A]. 2x2 is listed in the UI as coming later; its targeting rules are still open (C-7).
- No injuries yet [A]: fights reduce current health only. Injuries arrive together with the healer.
- Gladiators fight with their **standard class kit** [A] (§5). Forge equipment will improve on it later.

## 2. Time and space

- Fixed ticks of **100 ms** [A]. Every event carries the tick it happens on.
- Time limit: 1800 ticks = 3 minutes of fight time [A value P].
- Side view: `x` = 0…1000 along the arena, `y` = 0…100 depth [P]. Fighters start at x = 300 and 700, each at a
  random depth 20…80 [P].
- An attack needs the target within weapon reach on the `x` axis and within **12** depth units (same lane) [P].
- Movement is planned in steps of 3 ticks. Speed = 6 + agility/12 units per tick; lane change 4 units per tick [P].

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
| Waits instead of approaching | 0% | 10% | 30% |

Attackers facing a Murmillo in stance prefer kicks (80%).

## 7. Arena flow [A]

1. A player creates a request: format (1x1) and allowed classes.
2. Another player joins. Both choose their gladiator and strategy; each sees the other's lineup.
3. Both confirm ready. **Any lineup change by either player clears both confirmations.**
4. The second confirmation runs the battle in the same transaction: inputs frozen, simulation, result, event log,
   health changes, rewards (**win 150, draw 50, loss 0** denarii [A, values P]), request closed.
5. Before the battle the creator may cancel; the joiner may leave (the request reopens). No expiry.
6. A gladiator can be in only one open request (enforced by a unique index) and cannot be released while committed.

## 8. Event log, schema version 1

`{ "schemaVersion": 1, "tickMs": 100, "timeLimitTicks", "arena": { width, depth, laneTolerance }, "fighters": [...], "events": [...] }`.
Each fighter in the header: `index, side, gladiatorId, name, class, strategy, health, maxHealth, energy (100), x, y,
weapon, closeWeapon, shield, spears, net`. No traits, no seed, no maximum energy (D-44). Every event has `t` (tick)
and `type`; fighters are referenced by index `f` (and target `target`).

| Type | Fields |
|---|---|
| `start` | — (fighters, positions, health, energy are in the header) |
| `move` | `f`, `from` [x,y], `to` [x,y], `ticks` |
| `windup` | `f`, `target`, `attack` (normal, heavy, kick, counter, second_strike, shield_bash, spear, net), `weapon`, `ticks` |
| `projectile` | `f`, `target`, `kind` (spear, net), `from` x, `to` x, `ticks` |
| `hit` | `f`, `target`, `attack`, `damage`, `health` (target's health after) |
| `blocked` | `f`, `target`, `attack`, `by` (shield, parry, stance) |
| `dodged` / `missed` | `f`, `target`, `attack` |
| `knockback` | `f` (pushed fighter), `from` x, `to` x |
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
