# Gladiator School — Project Documentation

These documents are intended for Claude Code and serve as the project's initial specification.

## Contents

- `01-technical-architecture.md` — technology stack, backend/frontend, DevOps, and architecture.
- `02-application-and-gameplay.md` — user flows, school, buildings, gladiators, equipment, and arena.
- `03-combat-system.md` — gladiator classes, combat rules, server-side simulation, and battle event log.
- `04-public-site-authentication.md` — landing page, registration, login, and access control.
- `05-technical-analysis.md` — architecture analysis, roadmap, and open questions (approved 2026-12-08).
- `06-combat-design.md` — implemented combat and arena design: time model, rules, numbers, event-log schema v1.
- `07-tournaments.md` — tournaments: cycle timetable, registration and locks, groups, bracket, match rules, scheduler, API.
- `08-injuries-and-doctor.md` — critical hits, injury rolls and penalties, the doctor's procedures, treatment, API.
- `09-massage-room.md` — therapist energy and regeneration, healing efficiency and cost, treatment API.
- `10-forge-and-equipment.md` — forge offers, storage, equipment sets, equip/replace/remove, bonuses in combat.
- `decisions.md` — decisions taken during implementation.

## Development Rules

1. Do not add frontend or backend frameworks without approval.
2. Do not use Phaser or a game engine. Use HTML5 Canvas for combat visualization.
3. The server is the source of truth for combat. The client only replays the saved event log.
4. Do not introduce conventional gladiator levels or assignable numeric attribute points.
5. Distinguish confirmed requirements, proposals, and unresolved questions. Never present assumptions as approved rules.
6. The DOM interface and the Canvas scene are separate subsystems.
7. Implement an MVP vertical slice first. Do not build a universal platform prematurely.

Requirement labels:
- **Confirmed** — explicitly agreed.
- **Proposed** — an option that still requires approval.
- **Undecided** — no decision has been made; do not invent a mandatory rule.
