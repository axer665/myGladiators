# 08 — Critical hits, injuries and the doctor

Implementation notes for injuries and the Doctor building (approved request of 2026-12-10; decisions D-61 – D-64).
Every number below is a **balance parameter** in `backend/config/balance.php` and is **provisional**, not a final value.

## 1. Critical hits (D-61)

A critical (strong) hit is a **heavy attack that lands and deals damage** (owner's choice: the existing heavy
attack, ×1.8 damage, is the strong hit). No separate critical roll was added, so fight balance is unchanged.

- Logged on the `hit` event as `"critical": true`.
- Not critical: normal attacks, counterattacks, the Dimachaerus second strike, kicks, shield bashes, thrown spears,
  nets, blocked or dodged attacks, heavy attacks against a Murmillo in stance (no damage), movement.
- How often a critical hit happens is the strategy's heavy-attack chance (`combat.strategies.*.heavy`) combined with
  the ordinary defence and hit rolls.

## 2. Injuries (D-62)

Only a critical hit can injure. For each critical hit the simulator:

1. rolls the body part hit, by weight (`combat.injuries.body_parts`: head 10, torso 35, arm 30, leg 25);
2. computes the chance in per mille: `min(max, base + per_damage × damage)` (`chance`: 40 + 5 per damage point,
   at most 300), lowered by the defender's **protection of that body part** in percent
   (`combat.injuries.protection`, per class: e.g. the Secutor's helmet 70 %, the Retiarius' bare head 0 %);
3. rolls against it; on success logs an `injury` event right after the hit.

| Body part | Injury | Max health penalty |
|---|---|---|
| head | Concussion | 10 |
| torso | Broken ribs | 15 |
| arm | Arm wound | 10 |
| leg | Leg wound | 15 |

Injury rolls use **their own random stream** (seeded from the battle seed), so the fight itself — every other event —
is byte-identical to a fight without injuries (verified against the golden 1x1 logs). Same seed, same injuries.

With the provisional numbers, about 8 % of critical hits injure: roughly 0.4 injuries per 1x1 battle (both fighters
together), the torso most often.

Injuries have **no other effect** than lowering maximum health: no attack or movement penalties are specified. The
injury type table is the place to add them later.

## 3. Effect on health (D-63)

- The injury is shown during playback when it happens, but the fight continues unchanged (owner's choice). When the
  battle result is saved, each injury is stored and maximum health drops; current health is capped at the new maximum.
- Maximum health = base − sum of active injury penalties. Several injuries stack (100 − 10 − 15 = 75).
- Maximum health never falls below 25 % of the base (`min_max_health_percent`): the excess penalty is not applied.
- Injuries never heal on their own. Natural recovery (10/hour) refills current health only up to the lower maximum.
- Arena and tournament battles both apply injuries; tournament rounds carry them over like health.

## 4. The doctor (D-64)

The existing `healer` building, shown as **Doctor** (levels 1–10).

- Capacity = building level (1 … 10 procedures, `doctor.procedures_by_level`).
- One procedure removes one injury of the player's choice, instantly. Maximum health is recalculated at once;
  current health is **not** raised. (Natural recovery up to that moment is stored first, so the higher maximum
  does not retroactively apply to the time before the treatment.)
- Each used procedure is available again exactly 60 minutes after it was used (`doctor.regeneration_minutes`), on
  its own timer. Nothing but the time of each treatment is stored, so procedures regenerate while the player is
  offline, nothing accumulates at full capacity, and a level change keeps running timers.
- No procedure available → the server refuses (`409 no_procedures`) and the page says when the next one is ready.

### Concurrency

A treatment locks the school row first, so two treatments of one school run one after the other and see each other's
used procedures. The injury row is then locked and only marked treated if still active (`409 injury_treated`
otherwise). A test runs four PHP processes at once: one procedure → exactly one treatment.

## 5. Data model (migration `0009_injuries_and_doctor.sql`)

- `gladiator_injuries`: gladiator, battle, type, body part, applied penalty, received_at, treated_at,
  treated_by_school_id. Active = `treated_at IS NULL`. Treated rows are the doctor's used procedures.
- `gladiators.injury_penalty`: sum of active penalties, updated in the same transaction as every injury change, with
  checks `0 ≤ penalty < base` and `current_health ≤ base − penalty`.
- `school_buildings`: the healer has at most 10 levels.

## 6. API and screens

| Method | Path | Body | Result |
|---|---|---|---|
| GET | `/api/doctor` | — | Doctor screen: building, procedures (available, capacity, nextAt, regenerating), injured gladiators with their injuries |
| POST | `/api/doctor/treatments` | `{"injuryId": id}` | Screen after the treatment |

- `/school/doctor` (School → Doctor tab; also linked from the school overview): procedures with a countdown to the
  next one (server time, counted in the browser, reloaded once when it is due), injured gladiators (class, health,
  maximum, number of injuries), the selected gladiator's injuries (name, description, body part, penalty), maximum
  health now and after treating the chosen injury, confirmation.
- Gladiator health everywhere (roster, arena, tournaments) shows the reduced maximum; the tournament roster lists
  active injuries.
- Battle replay: critical hits float as "Critical −N", injuries as "Injured: Arm wound", with a feed line each.

## 7. Open balance parameters

All provisional: injury chance (base, per damage, cap), body part weights, injury types and penalties, protection per
class and body part (until equipment exists), the 25 % floor, procedures per level, the 60-minute regeneration (the
last two were specified by the owner), the heavy attack chance per strategy (already existing). Doctor upgrades have
no action yet (G-4).
