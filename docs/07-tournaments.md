# 07 — Tournaments

Implementation notes for the 8-player single-elimination tournaments (approved request of 2026-12-10;
decisions D-54 – D-60). Numbers live in `backend/config/balance.php` → `tournaments`.

## 1. Format

- 8 players per tournament, single elimination, 1v1 matches only: 4 quarterfinals, 2 semifinals, 1 final (7 matches).
- Every match uses the ordinary combat engine (`BattleSimulator`, format `1x1`) and is stored as a normal battle
  (`battles.tournament_match_id`), so it is replayed on `/arena/battles/{id}` like any arena battle.
- Tournaments of the same cycle are fully separate: own entrants, bracket, matches, winner.

## 2. Cycle timetable (UTC)

A cycle starts every 4 hours: 00:00, 04:00, 08:00, 12:00, 16:00, 20:00. With S = cycle start:

| Time | Stage |
|---|---|
| S – S+30 | Registration |
| S+30 | Registration closes, groups are formed |
| S+30 – S+45 | Quarterfinal preparation |
| S+45 | Quarterfinals fought |
| S+55 – S+70 | Semifinal preparation |
| S+70 | Semifinals fought |
| S+80 – S+90 | Final preparation |
| S+90 | Final fought, tournament completed |

Interval check: a match is simulated synchronously in one transaction (well under a second); the replay is at most
1800 ticks = 3 minutes long (D-32). Even if a player watches the whole replay, it ends long before the next
preparation window (10 minutes later). No overlap is possible.

## 3. Registration

- Open during S – S+30 only. One active registration per school per cycle (partial unique index; a cancelled one
  does not count, so a school may cancel and register again before the deadline).
- The player picks **exactly 4** different own gladiators (validated → 422). Each must be active, have health ≥ 1,
  not stand in an ordinary arena request and not be locked by another registration (→ 409 with a code).
- Registration locks all 4 gladiators (`tournament_roster.locked`, partial unique index on `gladiator_id WHERE locked`:
  the database itself refuses a second lock). Locked gladiators cannot enter arena lineups or be released
  (`gladiator_in_tournament`).
- Locks are released on: cancellation before the deadline, exclusion at formation, completion of the tournament.
  A player knocked out early keeps the lock until the tournament is completed (the tournament's state is "frozen"
  until it ends; unlocking earlier was not requested).

## 4. Group formation

At S+30 the scheduler orders the cycle's registrations by `registered_at`, then by id (stable tie-breaker), and cuts
them into consecutive groups of 8. Seeds 1–8 follow that order. The remainder (< 8) is marked `excluded`, unlocked and
told so on the tournament screen; nothing is carried into the next cycle. No byes.

| Registered | Tournaments | Excluded |
|---|---|---|
| 8 | 1 | 0 |
| 16 | 2 | 0 |
| 200 | 25 | 0 |
| 205 | 25 | 5 |
| 5 | 0 | 5 |

Bracket: quarterfinals seed 1–2, 3–4, 5–6, 7–8; semifinal 1 = winners of QF1 and QF2, semifinal 2 = QF3 and QF4;
final = the two semifinal winners. Seeds come from registration order (no ranking exists).

## 5. Preparation and match rules

- In each preparation window an advancing player chooses one of its 4 registered gladiators and a strategy and
  confirms. The choice is final once confirmed. The same gladiator may fight every round.
- Health carries over between rounds (natural recovery of 10/hour keeps running, D-39). Energy is full at the start
  of every match (D-32). Injuries from earlier rounds stay and lower maximum health (D-63); the roster lists them.
- No confirmation by the deadline: the server picks the gladiator with the most current health (ties: earlier roster
  position) with the Balanced strategy, and marks the selection `automatic`.
- A confirmed gladiator who can no longer fight (health 0) is replaced by the automatic pick.
- Nobody of the 4 can fight → technical defeat (no battle). Both sides unable → the earlier registrant advances
  (`double_technical`).
- Draw at the time limit → higher remaining health in percent of maximum wins (`health`); equal → the earlier
  registrant (`tiebreak`). Owner's choices of 2026-12-10.
- Tournament battles pay no arena reward.

## 6. Rewards

Not approved: `tournaments.rewards.winner` and `runner_up` are `null`, so nothing is paid. Once amounts are set,
the final pays them in the same transaction, recorded in `tournament_rewards` (primary key tournament + place) and in
the ledger as `tournament_reward`; a repeated run cannot pay twice.

## 7. Scheduling

`backend/bin/scheduler.php` runs in its own container (`scheduler` service in `docker-compose.yml`) and calls
`TournamentService::tick()` every 15 s (`TOURNAMENT_TICK_SECONDS`). Each tick:

1. forms every cycle whose registration has closed and is not yet formed (cycle row `FOR UPDATE`, status flip
   `registration → formed`);
2. plays every due round of every running tournament, in order (tournament row `FOR UPDATE`, `rounds_played`
   counter; matches are decided with `WHERE status = 'pending'`).

Every step is its own transaction and checks its state under a row lock, so a second scheduler, a restart or a manual
`php bin/scheduler.php --once` never repeats work. A scheduler that was down catches up in order on its next tick.
Nothing depends on a browser being open. The page does not poll: it loads the screen once per visit and reloads it
only when the timetable reaches its next stage (`cycle.nextChangeAt` + 20 s for the scheduler tick) or after the
player's own action. It shows a ticking server clock (UTC, with the player's local time): the offset between
`serverTime` and the device clock is measured once, from the first screen, and the page counts on from there.
The "Current cycle" block is shown only while registration is open or tournaments of the cycle are still running.

## 8. Data model (migration `0008_tournaments.sql`)

`tournament_cycles`, `tournaments`, `tournament_registrations`, `tournament_roster`, `tournament_matches`,
`tournament_selections`, `tournament_rewards`; `battles.request_id` becomes nullable with a new unique
`tournament_match_id` (exactly one of the two is set).

## 9. API

| Method | Path | Body | Result |
|---|---|---|---|
| GET | `/api/tournaments` | — | Tournament screen of the current cycle |
| POST | `/api/tournaments/registration` | `{"gladiatorIds": [4 ids]}` | Screen |
| POST | `/api/tournaments/registration/cancel` | — | Screen |
| POST | `/api/tournaments/selection` | `{"gladiatorId": id, "strategy": "balanced"}` | Screen |

Rule errors: 409 with `registration_closed`, `already_registered`, `not_enough_gladiators`, `gladiator_busy`,
`gladiator_in_tournament`, `gladiator_exhausted`, `not_in_tournament`, `tournament_over`, `selection_closed`,
`eliminated`, `not_in_roster`, `selection_confirmed`; 422 for malformed input.

The screen shows a school's registration in the current cycle, or else its tournament that is still running (a final
at 13:30 is visible until it ends even if the user opens the page later in the cycle). Opponents' strategies stay
hidden; their gladiators are shown after the match (name, class, health before/after).
