# 09 — Massage room

Implementation notes for the massage room (approved request of 2026-12-10; decision D-65).

## 1. Rules

- The massage therapist spends energy to restore a gladiator's **current health**, instantly. No queue or timer.
- The player chooses a gladiator, the amount (slider) and confirms.
- Healing never goes above the gladiator's current maximum (base − injuries). It never removes injuries or raises
  maximum health (that is the doctor, `08-injuries-and-doctor.md`), and it does not train or change attributes.
- A gladiator at full health cannot be treated.
- Health restored per 1 energy, by level (owner's table): 1–2 → 1, 3–4 → 2, 5–6 → 3, 7–9 → 4, 10 → 5.
- Cost: `energy_cost = ceil(health / efficiency)`; e.g. 10 HP costs 10 / 5 / 4 / 3 / 2 energy at levels 1 / 3 / 5 / 7 / 10.

## 2. Therapist energy

- Maximum 100 (per level in config, all 100 for now) and current energy are tracked separately.
- Stored on the school's `massage_room` row as energy in thousandths plus the time it was stored
  (`masseur_energy_milli`, `masseur_energy_updated_at`; NULL = never used = full). Regeneration since then is computed
  on the server from elapsed time on every read, so it continues offline, keeps progress toward the next point and
  stops at the maximum. Only whole points can be spent.
- **Regeneration per level is NOT APPROVED.** `balance.php` `massage_room.energy_per_hour_by_level` holds placeholders
  (20, 24, 28, 32, 36, 40, 45, 50, 55, 60 per hour) that only respect "each level regenerates faster".

## 3. Server processing

`POST /api/massage-room/treatments {"gladiatorId", "health"}` in one transaction:
lock the school row, then the massage room row, then the gladiator row (ownership: only the school's active
gladiators; others → 404) → energy recomputed with regeneration → health recomputed with natural recovery and the
injury-reduced maximum → amount checked (`409 full_health`, `too_much_healing`) → cost from the current level
(`409 not_enough_energy`) → energy and health written. The client's numbers are never trusted.

Parallel requests run one after the other because of the locks: four processes healing four gladiators with energy
for one → one succeeds; four healing the same missing 10 health → one succeeds, paid once.

## 4. API and screen

| Method | Path | Result |
|---|---|---|
| GET | `/api/massage-room` | building level; therapist energy (whole and exact), maximum, per hour, health per energy, next point time; gladiators below their maximum with class, health and injuries |
| POST | `/api/massage-room/treatments` | the same screen after the treatment |

`/school/massage-room` (School → Massage room tab, linked from the overview): therapist panel with energy, rate and a
progress bar toward the next point (counted on in the browser from the server time, display only); the list of
gladiators needing healing; for the selected one a slider limited by missing health and affordable healing, showing
amount, resulting health, energy cost and energy left; confirmation button.
