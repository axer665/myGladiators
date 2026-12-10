# Gladiator School

An online gladiator-school management game. PHP 8.4 (custom MVC), PostgreSQL, nginx, Docker Compose,
and a vanilla JavaScript frontend with a small custom virtual DOM and state store.

- Specification: [`docs/`](docs/README.md)
- Analysis and roadmap: [`docs/05-technical-analysis.md`](docs/05-technical-analysis.md)
- Decisions taken during implementation: [`docs/decisions.md`](docs/decisions.md)

## Status

| Phase | Scope | State |
|---|---|---|
| 1 | Docker Compose (nginx, php-fpm, postgres), Composer, migrations, `/health` | Done |
| 2 | Core framework: router, request/response, middleware, views, DB, errors | Done |
| 3 | Registration, login, logout, sessions, CSRF, landing page, protected shell | Done |
| 4 | Frontend core: virtual DOM, state stores, HTTP client, client router, shell | Done |
| 5 | School: denarii balance and ledger, five buildings at level 1, barracks capacity, roster, release | Done |
| 6 | Slave trader: per-school 3-hour batches, trait-based prices, purchase | Done |
| 7 | Forge and equipment | Blocked on G-8, G-9, G-10 |
| 8 | Combat design: 100 ms ticks, event log schema v1, provisional numbers (`docs/06-combat-design.md`) | Done |
| 9–10 | Deterministic 1x1 simulator with all six class mechanics and three strategy presets | Done |
| 11 | Arena 1x1: requests, join/leave/cancel, lineups, ready reset, battle in one transaction, rewards, natural health recovery | Done |
| 12 | Canvas replay of the server event log (play, pause, seek, speed, combat feed) | Done |
| 13 | 2x2 battles: one engine for teams up to 5, targeting, body collisions, lane slots, shield cover, 2x2 arena lineups and replay | Done (3x3–5x5 engine-only, not offered) |
| 14 | Critical hits, injuries, doctor (one procedure per level, 1-hour regeneration), doctor page, injuries in replay (`docs/08-injuries-and-doctor.md`) | Done (injury numbers provisional) |
| 14b | Massage room: therapist energy with server-side regeneration, instant healing with a slider (`docs/09-massage-room.md`) | Done (regeneration rates provisional) |
| 15 | Tournaments: 8-player single elimination every 4 h, registration with 4 locked gladiators, server scheduler, bracket UI (`docs/07-tournaments.md`) | Done (reward amounts not approved) |
| 16 | Forge: offers every 3 hours, storage, buying, equipping/replacing/removing class sets, bonuses in combat (`docs/10-forge-and-equipment.md`) | Done (offer counts, quality odds, prices provisional) |

All balance numbers are provisional and live in `backend/config/balance.php`.
Local test accounts used for browser checks are listed in `backend/database/seeds/dev-accounts.md`.

## Requirements

Docker Desktop (or Docker Engine with the Compose plugin). Nothing else needs to be installed on the host.

## First run

```powershell
Copy-Item .env.example .env
```

Edit `.env` and set `DB_PASSWORD`. Then:

```powershell
docker compose up -d --build
```

The first start installs Composer packages and applies migrations. Open http://localhost:8080
(or the `APP_PORT` you set). Health check: http://localhost:8080/health

## Tests

Backend (PHPUnit; unit, integration, and API tests against the separate test database):

```powershell
docker compose exec php vendor/bin/phpunit
```

Frontend (Node's built-in test runner, no npm packages):

```powershell
docker compose run --rm node
```

## Useful commands

```powershell
docker compose exec php php database/migrate.php
```

```powershell
docker compose logs -f php
```

The `scheduler` service runs tournament transitions every 15 s. Its log, and one tick by hand:

```powershell
docker compose logs -f scheduler
```

```powershell
docker compose exec php php bin/scheduler.php --once
```

The test database is created only when the postgres volume is first initialised. If you created the
volume before that script existed, create it once:

```powershell
docker compose exec postgres sh -c 'createdb -U "$POSTGRES_USER" "$DB_TEST_DATABASE"'
```

## Layout

```text
backend/    PHP application (app/Core = framework, Controllers, Services, Repositories, Views)
frontend/   static JS/CSS served by nginx under /static/ (src/core = vdom, state, http)
docker/     nginx, php, and postgres configuration
docs/       specification, analysis, decision log
```
