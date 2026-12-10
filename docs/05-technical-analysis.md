# Technical Analysis and Implementation Roadmap

Status: **Approved 2026-12-08** for phases 1–4. Gameplay questions in §7 remain open.
Resolved since approval (see `decisions.md` D-20–D-69): G-1, G-2, G-3, G-5, G-6, G-7, G-10 (standard kits), G-11, G-12, G-13, G-14, C-1–C-12, M-1, M-3–M-6. Phases 5, 6 and 8–13 (school, trader, combat, arena, replay, 2x2), tournaments (`07-tournaments.md`) injuries with the doctor (`08-injuries-and-doctor.md`) the massage room (`09-massage-room.md`) and the forge with equipment (`10-forge-and-equipment.md`) are implemented; tournament reward amounts (D-60), massage energy regeneration rates, forge offer counts, quality odds and prices, and all injury numbers (provisional) stay open.
Implementation-time changes to this plan are recorded in `decisions.md` (notably D-12: the router lives in `app/Core/Routing/`; D-13: a small explicit service registry is used).
Sources: `README.md`, `01-technical-architecture.md`, `02-application-and-gameplay.md`, `03-combat-system.md`, `04-public-site-authentication.md`.

Labels used throughout (same as `README.md`):
- **[C] Confirmed** — stated as a requirement in the spec.
- **[P] Proposed** — my recommendation; requires approval.
- **[T] Technical decision** — minor, no gameplay/architecture impact; I will take it unless you object.
- **[U] Undecided** — open question; must not be invented.

---

## 1. System Architecture Summary

### 1.1. Runtime topology

```text
Browser ──HTTP──► nginx ──FastCGI──► php-fpm (PHP 8.4, custom MVC) ──PDO──► PostgreSQL
                    │
                    └── serves static frontend assets (JS/CSS/images) directly
```

- Three containers via Docker Compose: `nginx`, `php`, `postgres` **[C stack / P exact layout]**.
- Configuration via `.env`, secrets never committed **[C]**.
- No Redis, queues, WebSockets, or workers. Arena status updates via HTTP polling **[C: "polling if required"]**.

### 1.2. Request model (hybrid: server pages + game shell SPA) **[P]**

The spec has two requirements that shape this:
- the frontend has its own router, VDOM, and state (an SPA-style client) **[C]**;
- a guest who types `/school` or `/arena` must be redirected or refused **by the server** **[C]**.

Therefore:
1. **Public pages** (`/`, `/register`, `/login`) are rendered by PHP views (the "V" in MVC). They work without JavaScript.
2. **The game shell** (`/school…`, `/arena…`, `/battles/{id}`) is an HTML page returned by PHP **only after the session middleware passes**; otherwise `302 → /login`. The shell loads the JS application, whose client-side router handles sub-sections using the History API.
3. **All game data** flows through `/api/*` JSON endpoints, each protected by session + CSRF + ownership checks. Unauthenticated API calls get `401`.

This resolves the gap between the proposed `frontend/index.html` (a static file nginx would serve to anyone) and the auth requirement (see §7, item A-1).

### 1.3. Backend layering

| Layer | Responsibility | Must not contain |
|---|---|---|
| Router | method + URI → handler, path params, 404/405 | business logic, SQL |
| Middleware | session auth, CSRF, JSON body parsing, error mapping | game rules |
| Controller | read/validate input, call one service, build response | game rules, SQL |
| Service (use case) | orchestration, transactions, authorization of ownership | HTTP objects |
| Domain | pure game rules: combat simulator, generators, building rules | HTTP, PDO, rendering |
| Repository | parameterized SQL via PDO | game rules |
| View | PHP templates for public pages and the shell | game rules |

Key property: **`Domain/Combat` is a pure library**. Input = frozen snapshot + seed; output = result + consequences + event log. It is unit-testable without DB or HTTP **[C]**.

### 1.4. Frontend layering

```text
core/vdom   → h(), createElement, diff/patch, event listener lifecycle
core/state  → stores (session, school, arena, replay) with actions + subscriptions
core/http   → fetch wrapper: JSON, CSRF header, 401 → redirect to /login
app/router  → client routing inside the authenticated shell
features/*  → DOM UI built with VDOM (school, gladiators, equipment, arena)
game/*      → Canvas replay player; consumes event log only, no VDOM, no rules
```

DOM UI and Canvas are separate subsystems **[C]**. The replay player never computes hits, damage, or winners **[C]**.

### 1.5. System dependency graph

```text
Auth/Users ─► School (1:1 per user) ─► Buildings (levels)
                                       ├─► Barracks capacity ─► Slave Trader purchase
                                       ├─► Forge offers ─► Equipment inventory ─► Equip on Gladiator
                                       ├─► Massage Room ─► restores current health
                                       └─► Healer ─► treats injuries (max health)
Gladiators + Equipment + Strategy ─► Arena lineup ─► Readiness ─► Battle start
Battle start ─► Combat Simulator (pure) ─► Result + Event Log + Consequences
Consequences ─► Gladiator health / injuries ─► Massage Room / Healer
Event Log ─► Canvas Replay
Economy (currency, prices, rewards) ─► every purchase/service  ← currently UNDEFINED
```

The two critical paths are **Economy** (blocks purchases being meaningful) and **Combat numerics/time model** (blocks the simulator).

---

## 2. Proposed Project Directory Structure **[P]**

```text
/                                   project root
  docker-compose.yml
  .env.example                      (real .env is git-ignored)
  docker/
    nginx/default.conf
    php/Dockerfile                  PHP 8.4-fpm + pdo_pgsql
    php/php.ini
  docs/                             specs + this analysis + decision log
  backend/
    composer.json                   PSR-4 autoload; PHPUnit as dev dependency only
    public/index.php                single front controller
    bootstrap/app.php               config, error handler, DB, route loading
    config/
      app.php
      balance.php                   ALL provisional numeric game constants in one place
    routes/
      web.php                       public pages + protected shell routes
      api.php                       JSON API
    app/
      Core/                         Router, Route, Request, Response, JsonResponse,
                                    View, Database (PDO + transaction helper),
                                    Session, Csrf, Clock, ErrorHandler, Exceptions/
      Middleware/                   Authenticate, VerifyCsrf, RedirectIfAuthenticated
      Controllers/
        Web/                        LandingController, AuthController, ShellController
        Api/                        SchoolController, GladiatorController, TraderController,
                                    ForgeController, EquipmentController, MassageController,
                                    HealerController, ArenaController, BattleController
      Services/                     use cases, transactional
        Auth/  School/  Gladiators/  Equipment/  Arena/  Battles/
      Domain/                       pure rules, no I/O
        Combat/                     BattleSimulator, BattleState, FighterState,
                                    ActionResolver, MovementResolver, AttackResolver,
                                    DefenseResolver, EnergySystem, InjurySystem, EventLog,
                                    Classes/ (one file per class mechanic), Rng
        Gladiators/                 GladiatorGenerator, GladiatorClass enum, Traits
        Equipment/                  EquipmentGenerator, Quality, compatibility rules
        School/                     BuildingType enum, building level rules
        Arena/                      MatchFormat, lineup validation rules
      Models/                       plain typed entities/DTOs returned by repositories
      Repositories/                 one per aggregate, PDO only
      Validators/                   input validation helpers
      Views/                        layout.php, landing.php, login.php, register.php, shell.php
    database/
      migrations/                   0001_create_users.sql, ... (plain SQL, ordered)
      seeds/                        dev-only seed data
      migrate.php                   minimal migration runner (tracks applied files)
    tests/
      Unit/                         Domain + Core
      Integration/                  services + repositories against a test DB
      Api/                          HTTP-level tests through the front controller
      Fixtures/combat/              golden event logs for determinism tests
  frontend/
    assets/                         images, sprites (static placeholders for MVP)
    src/
      app/        bootstrap.js, router.js
      core/       vdom/, state/, events/, http/
      components/ reusable UI pieces (button, card, modal, list)
      pages/      shell pages per route
      features/   school/, gladiators/, equipment/, arena/, battle/
      game/       canvas/, renderer/, animation/, battle-player/
      styles/
    tests/                          JS unit tests (vdom, state, replay timeline)
```

Deviations from the spec's proposed layout, with reasons:
1. **`app/Domain/` added; Combat moved from `Services/Combat` to `Domain/Combat`.** `01` §4 lists Combat under Services but §4 "Backend Layers" says Domain/Combat must be independent of HTTP and DB. A separate folder makes that boundary enforceable.
2. **`app/Views/` added.** MVC needs a view layer for public pages and the protected shell (§1.2).
3. **`config/balance.php` added.** Every number the spec leaves undecided lives in one file, clearly marked provisional, so balance changes never require code changes.
4. **`frontend/index.html` removed** in favour of `Views/shell.php`, so the server can refuse guests (§7 A-1).
5. **`docker/` added** for container config.

---

## 3. Application Modules and Responsibilities

| # | Module | Responsibilities | Spec |
|---|---|---|---|
| M1 | **Core framework** | Router (GET/POST, path + query params, 404/405), Request/Response, JSON body parsing, View rendering, PDO wrapper with transactions, centralized safe error handling, Clock abstraction | 01 §2, §4 |
| M2 | **Auth & Accounts** | Registration, login (username or email), logout, session lifecycle (regenerate id), CSRF tokens, `Authenticate` middleware, user repository | 04 |
| M3 | **Public site** | Landing page with 5 sections, register/login forms, error display | 04 §3 |
| M4 | **School** | One school per user, created at registration; summary; building levels; currency balance and operation ledger | 02 §2 |
| M5 | **Barracks** | Capacity = 4 + 2·(level−1), max level 10 (=22); enforced on every acquisition | 02 §2.2 [C] |
| M6 | **Gladiators / Roster** | Gladiator entity, class, natural traits (strength, agility, accuracy, endurance), skills, health, injuries, list/details, release | 02 §3 |
| M7 | **Slave Trader** | Per-batch random offers (2 by default, more with level), 3-hour refresh, purchase transaction | 02 §2.5 |
| M8 | **Forge** | Per-batch class-specific equipment set offers (2 by default), quality distribution by level, 3-hour refresh, purchase | 02 §2.4 |
| M9 | **Equipment / Inventory** | School-owned equipment, equip/unequip, class compatibility, show current gear | 02 §4 |
| M10 | **Massage Room** | Restores current health using masseur energy; masseur energy recovers over time; level raises capacity and recovery | 02 §2.1 |
| M11 | **Healer** | Treats injuries, restoring max health | 02 §2.3 |
| M12 | **Arena / Match requests** | Create (format + allowed classes), list, join, lineups, strategies, readiness, cancel; gladiator commitment locks | 02 §5, 03 §2 |
| M13 | **Battle orchestration** | Freeze inputs, run simulator, persist result + log + consequences atomically and once | 01 §7 |
| M14 | **Combat simulator (Domain)** | Deterministic simulation: space (X/Y), movement, attacks, defense, energy, injuries, class mechanics, event log | 03 |
| M15 | **Frontend core** | VDOM, state stores, HTTP client, client router | 01 §5 |
| M16 | **Frontend features** | School, roster, buildings, forge, trader, inventory, arena screens | 02 §6 |
| M17 | **Canvas replay player** | Load event log, timeline, render fighters/effects, health/energy bars, pause/speed | 01 §5, 03 §10 |

---

## 4. Database Entities and Relationships **[P]**

The exact schema is explicitly undecided in the spec (01 §9). Below is the proposed logical model; tables marked ⚠ depend on open questions in §7.

```text
users 1──1 schools 1──* school_buildings
                  1──* gladiators 1──* gladiator_injuries
                  1──* equipment_sets ⚠ 1──* equipment_items ⚠
                  1──* trader_offers
                  1──* forge_offers
                  1──* school_ledger
users 1──* match_requests (creator)
match_requests 1──* match_allowed_classes
match_requests 1──2 match_sides 1──* match_lineup_slots *──1 gladiators
match_requests 1──0..1 battles 1──* battle_participants *──1 gladiators
battles 1──1 battle_logs
```

| Entity | Key columns | Notes |
|---|---|---|
| `users` | id, username, username_normalized (unique), email (unique, lower-cased), password_hash, created_at | `password_hash()` / `password_verify()` [C] |
| `schools` | id, user_id (unique FK), currency ⚠, created_at | 1:1 with user; created in the registration transaction |
| `school_buildings` | school_id, type (barracks/massage/healer/forge/trader), level, state JSONB or typed cols (e.g. masseur_energy, energy_updated_at), PK(school_id,type) | upgrade mechanism ⚠ |
| `gladiators` | id, school_id, name, class, strength, agility, accuracy, endurance, skills ⚠, base_max_health, current_health, status (active/released), created_at, released_at | traits are hidden numbers rendered qualitatively ⚠ |
| `gladiator_injuries` | id, gladiator_id, battle_id, kind ⚠, max_health_penalty, status (active/in_treatment/healed), treatment_started_at, healed_at | effective max health = base − Σ active penalties |
| `trader_offers` | id, school_id ⚠, batch_started_at, generated gladiator data JSONB, price ⚠, purchased_at, gladiator_id | unique per (school, batch, slot) |
| `forge_offers` | id, school_id ⚠, batch_started_at, class, quality, set data JSONB, price ⚠, purchased_at | |
| `equipment_sets` ⚠ | id, school_id, class, quality, source_offer_id | exists only if sets are a unit — see §7 G-8 |
| `equipment_items` ⚠ | id, school_id, set_id, class, slot (weapon/offhand/shield/helmet/greave/armor/…), quality, stats JSONB, equipped_by_gladiator_id (nullable) | partial unique index (gladiator, slot) where equipped |
| `school_ledger` | id, school_id, operation, amount, reference_type, reference_id, created_at | "record the operation" [C 01 §7] |
| `match_requests` | id, creator_user_id, format (1x1/2x2), status (open/assembling/battling/completed/cancelled), version, created_at, closed_at | `version` supports cheap polling |
| `match_allowed_classes` | match_request_id, class | the request's class restriction [C] |
| `match_sides` | id, match_request_id, user_id, side (1/2), strategy data, ready_at (nullable) | unique (match_request_id, side) and (match_request_id, user_id) |
| `match_lineup_slots` | match_side_id, slot, gladiator_id, strategy ⚠ | **partial unique index on gladiator_id over active matches** — DB-level guarantee a gladiator is not committed twice [C 02 §5] |
| `battles` | id, match_request_id (unique), seed, simulator_version, input_snapshot JSONB, outcome (win/draw ⚠), winner_side, duration_ticks, created_at | unique FK prevents running a battle twice [C 01 §7] |
| `battle_participants` | battle_id, gladiator_id, side, snapshot JSONB, health_before/after, injuries_applied JSONB | frozen copy of traits/equipment/strategy |
| `battle_logs` | battle_id (PK), schema_version, events JSONB | stored as one document; the client always loads the whole log |

Sessions: PHP's native file session handler on a Docker volume **[T]**. No DB table needed for MVP.

---

## 5. MVP API Endpoints **[P]**

Conventions **[T]**:
- Router supports GET/POST only [C], so "remove" and "cancel" actions are explicit POST sub-resources.
- Success: `200 {"data": …}`. Error: `{"error": {"code": "…", "message": "…", "fields": {…}}}` with 401/403/404/405/409 (conflict/race)/422 (validation)/500.
- All state-changing requests require `X-CSRF-Token` (API) or a hidden `_csrf` field (forms).
- All `/api/*` except `GET /api/session` require authentication; every resource access is ownership-checked. Other players' resources return **404** (no existence disclosure) **[T]**, except arena matches, which are visible by design.

### 5.1. Pages (server-rendered)

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/` | public | Landing page |
| GET | `/register` | guest | Registration form |
| POST | `/register` | guest | Create account → auto-login → redirect `/school` [T, see §7 A-3] |
| GET | `/login` | guest | Login form |
| POST | `/login` | guest | Verify, regenerate session id, redirect `/school` |
| POST | `/logout` | user | Destroy session, clear cookie, redirect `/` (POST, not GET, so it is CSRF-protected) |
| GET | `/school`, `/school/{section}`, `/arena`, `/arena/{id}`, `/battles/{id}` | user | Game shell; guests → `302 /login` |

### 5.2. JSON API

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/session` | Current user (or null) + CSRF token |
| GET | `/api/school` | School summary: currency, buildings + levels, capacity used/total |
| POST | `/api/buildings/{type}/upgrade` | ⚠ only if upgrades are in MVP (§7 G-4) |
| GET | `/api/gladiators` | Roster |
| GET | `/api/gladiators/{id}` | Details: class, traits, skills, health, injuries, equipment |
| POST | `/api/gladiators/{id}/release` | Release (fails if committed to a match) |
| POST | `/api/gladiators/{id}/equipment` | Equip set/item `{equipment_id}` |
| POST | `/api/gladiators/{id}/equipment/remove` | Unequip `{equipment_id}` or all |
| GET | `/api/trader/offers` | Current batch + next refresh time |
| POST | `/api/trader/offers/{id}/purchase` | Purchase gladiator (capacity + currency check) |
| GET | `/api/forge/offers` | Current batch + next refresh time |
| POST | `/api/forge/offers/{id}/purchase` | Purchase equipment set |
| GET | `/api/equipment` | School inventory |
| GET | `/api/massage` | Masseur energy, capacity, recovery |
| POST | `/api/massage/treatments` | Restore health `{gladiator_id, …}` ⚠ |
| GET | `/api/healer` | Injured gladiators, treatments in progress |
| POST | `/api/healer/treatments` | Treat injury `{injury_id}` ⚠ |
| GET | `/api/arena/matches` | Open requests (+ my active ones) |
| POST | `/api/arena/matches` | Create `{format, allowed_classes[], lineup?}` |
| GET | `/api/arena/matches/{id}` | Full state incl. `version` (polled) |
| POST | `/api/arena/matches/{id}/join` | Join as side 2 |
| POST | `/api/arena/matches/{id}/lineup` | Set lineup + strategies (resets own ready) |
| POST | `/api/arena/matches/{id}/ready` | Confirm ready; second confirmation runs the battle |
| POST | `/api/arena/matches/{id}/unready` | Withdraw readiness |
| POST | `/api/arena/matches/{id}/cancel` | Creator cancels / player leaves (rules ⚠) |
| GET | `/api/battles` | My battle history |
| GET | `/api/battles/{id}` | Result summary (participants only) |
| GET | `/api/battles/{id}/log` | Full event log (participants only) |
| GET | `/api/meta/classes` | Static class descriptions for UI |

---

## 6. Implementation Roadmap

Each phase ends with a runnable application, green tests, and updated docs. Phases marked 🔒 cannot start until the listed questions in §7 are answered.

| Phase | Objective | Deliverables | Tests | Blocked by |
|---|---|---|---|---|
| **0** | Approval | Sign-off on this document + answers to §7 | — | you |
| **1** | Infrastructure | docker-compose (nginx, php 8.4-fpm, postgres), `.env.example`, Composer autoload, health route, migration runner, test DB | `docker compose up` works; PHPUnit runs; migrations apply | — |
| **2** | Core framework | Router, Request/Response, middleware pipeline, View, Database + transaction helper, ErrorHandler, Clock | Router unit tests (params, query, 404/405, JSON body), error-handler tests | — |
| **3** | Auth + public site | users/schools migrations, register/login/logout, sessions, CSRF, `Authenticate` middleware, landing/register/login views, empty protected shell | All 9 acceptance criteria of `04` §9 as API/integration tests | A-2, A-3 (I'll use defaults if not answered) |
| **4** | Frontend core | VDOM, state stores, HTTP client, client router, shell layout with navigation | JS unit tests: diff/patch, listener cleanup, store subscriptions | J-1 |
| **5** 🔒 | School + roster | Buildings at level 1, barracks capacity, gladiator generator, roster list/details, release | Capacity rule, generator ranges, release + ownership tests | G-1, G-2, G-3, G-5 |
| **6** 🔒 | Slave Trader | Lazy batch generation, offers UI, purchase transaction | Purchase atomicity, double-purchase race, capacity full, insufficient currency | G-1, G-6, G-7 |
| **7** 🔒 | Forge + equipment | Offers, purchase, inventory, equip/unequip, compatibility | Class compatibility, equipped-elsewhere, ownership | G-8, G-9, G-10 |
| **8** 🔒 | Combat design spec | Written: time model, arena units, event-log JSON schema v1, provisional `balance.php`, action-selection outline, victory rules | Review only (doc phase) | C-1…C-8 |
| **9** | Simulator core (1x1, generic) | Deterministic RNG, movement/depth, normal+heavy attacks, block, dodge, kick, knockback, balance loss, energy/rest, damage, victory, event log | Resolver unit tests; **same input + seed ⇒ byte-identical log**; golden-log fixtures; termination guaranteed | Phase 8 |
| **10** | Class mechanics | Murmillo stance (+kick exception), Secutor net resistance, Dimachaerus double, Thraex shield bash, Hoplomachus spears→dagger, Retiarius net (single, 5 s, miss = no retry) | One test per mechanic + every interaction in `03` §8 | C-3…C-6 |
| **11** 🔒 | Arena 1x1 | Match create/list/join/lineup/ready/unready/cancel, commitment locks, battle-start transaction, consequences applied, idempotency | Readiness reset, double-ready race runs battle once, committed gladiator rejected, rollback on failure | M-1…M-5 |
| **12** | Canvas replay | Log loader, timeline, renderer (primitive shapes), health/energy bars, pause + speed | Pure-function tests for event→timeline mapping; manual browser check | Phase 8 schema |
| **13** 🔒 | 2x2 | Lineups of two, targeting, simulator multi-fighter support | 2x2 simulation tests, lineup validation | C-7 |
| **14** 🔒 | Massage room + Healer | Masseur energy (lazy time recovery), health restoration, injury treatment | Health/injury separation (100/100 → 45/80 → 80/80 → 100/100 example from `02` §2.3) | G-11, G-12 |
| **15** | Hardening | Security pass (CSRF, XSS, authz), error pages, perf check of simulation in-request, docs update | Full regression; e2e smoke script | — |

Phases 1–4 can proceed immediately after approval. Phases 5+ need the gameplay answers.

---

## 7. Contradictions, Ambiguities, and Missing Requirements

### 7.1. Architecture / Auth

| ID | Issue | Type | Proposed resolution |
|---|---|---|---|
| A-1 | `01` §5 proposes a static `frontend/index.html`, but `04` §6/§9 require the server to refuse guests on `/school` and `/arena`. A static file served by nginx cannot do that. | Contradiction | Serve the shell from PHP behind auth middleware (§1.2). [P] |
| A-2 | Login identifier: "username or email, according to the selected rule". | Choice required | Accept either; username unique case-insensitively. Username 3–24 chars `[A-Za-z0-9_]`; password ≥ 8 chars. [T] |
| A-3 | After registration: auto-login **or** redirect to login. | Choice required | Auto-login and redirect to `/school`. [T] |
| A-4 | `/logout` listed as a page route; a GET logout is CSRF-vulnerable. | Ambiguity | `POST /logout` with CSRF token. [T] |
| A-5 | Battle result visibility: "battles they participate in **or are otherwise authorized to access**" — no other access rule exists. | Missing | MVP: participants only. [P] |
| A-6 | Instructions mention a `gladiator_claude_spec` directory; the files are in `docs/`. | Inconsistency | Treated `docs/` as the spec. |
| A-7 | Router "GET and POST" — no PUT/PATCH/DELETE. | Clarification | Keep GET/POST only; use POST sub-actions. [T] |

### 7.2. Economy and School (largest gap)

| ID | Issue | Why it blocks |
|---|---|---|
| **G-1** | **Currency is undefined** (`02` §6: "currency, prices… have not yet been defined"), but purchases must "deduct currency" (`01` §7). No starting balance, no income source, no prices. | Trader, forge, massage, healer, and upgrades all depend on it. **Options:** (a) define a single currency + starting balance + battle rewards; (b) MVP with free purchases limited only by offers and capacity; (c) placeholder currency with provisional values in `balance.php`. |
| **G-2** | **Starting state of a new school**: starting gladiators? starting equipment? all buildings at level 1? | Without starting gladiators or currency, a new player cannot do anything. |
| **G-3** | **Natural traits are "qualitative"**, yet the simulator needs numbers, and numeric *assignable* points are forbidden. | Proposal: store hidden integer values (e.g. 1–100), show players qualitative descriptors ("weak/average/strong/exceptional"). Needs approval, since what the player sees is a design choice. |
| **G-4** | **Building upgrades**: levels are confirmed for barracks (1–10) and implied for the others, but there is no upgrade action, cost, time, or max level for massage/healer/forge/trader. | Are upgrades in the MVP? If yes, how are they paid for? |
| **G-5** | **Skills**: listed in the roster view and as simulator input, but "the specific training system has not been defined". Do skills exist at all in MVP? Are they generated at purchase and static? Do they grow from battles? | Affects gladiator schema and simulator input. Proposal: omit skills from MVP or keep a fixed per-class proficiency. |
| G-6 | **Offers: per-player or shared market?** "Verify offer availability" hints at shared stock; "player's school building level" sets the count, which implies per-school. | Proposal: per-school offers. |
| G-7 | **3-hour refresh**: global clock (00:00, 03:00…) or per-school since last refresh? Unsold offers on refresh (undecided in spec)? | Proposal: global 3-hour slots, unsold offers replaced. Implemented lazily (generated on first read of a new slot, no cron). |
| G-8 | **Set divisibility** is explicitly undecided, but it decides the inventory schema and equip API. | Proposal for MVP: a set is equipped/removed as one unit, stored as set + pieces so pieces can be separated later without migration. |
| G-9 | **Equipment effects**: quality tiers, and how quality affects defense, durability, and weight, are undecided. Does durability wear down in battle? Does weight affect energy? | Simulator input. Proposal: 3 provisional tiers (basic/good/excellent) as multipliers in `balance.php`; no durability loss in MVP. |
| G-10 | **Can a gladiator fight without equipment?** What weapons does a gladiator without a set use? Does a Hoplomachus without a forge set have spears? Are spears/net consumed or reusable across battles? | Proposal: a gladiator must have a full class set equipped to enter a lineup; spears and net are reusable each battle. |
| G-11 | **Massage room flow**: is treatment instant (spend masseur energy, gain health) or over time? Player-triggered or automatic? How many simultaneously? | Undecided in spec; needed for Phase 14. |
| G-12 | **Healer flow**: duration, cost, simultaneous treatments, and the injury list are all undecided. Does max health always return fully ("may return to 100")? | Needed for Phase 14. |
| G-13 | **Releasing a gladiator**: any refund? What happens to equipped items (proposal: returned to inventory)? Forbidden while committed to a match (proposal: yes). | |
| G-14 | **Health regeneration**: "does not regenerate, or regenerates very slowly" — which? | Proposal: no regeneration in MVP. |
| G-15 | Gladiator names, age, lifespan. Age/lifespan undecided; a name is needed for UI. | Proposal: random names from a fictional list; no age in MVP. |

### 7.3. Arena / Match requests

| ID | Issue | Proposal |
|---|---|---|
| M-1 | When does the **creator** pick their lineup: at creation, or after someone joins? | At creation (joiners see the opponent before committing) or after a player joins (lineups stay hidden until both sides are set). Needs a decision because it affects fairness. Related: can each player see the other's lineup before confirming readiness? |
| M-2 | Do the **allowed classes** apply to both players' lineups? Can the same class appear twice in 2x2? | Apply to both; duplicates allowed. |
| M-3 | Readiness reset on lineup change is "preferred", not confirmed. Should a change by one player also reset the **other** player's readiness (they agreed to a different opponent)? | Confirm it; reset both. |
| M-4 | **Cancel / leave / timeout**: can the creator cancel? Can the joiner leave? Do requests expire? | Creator can cancel before battle; joiner can leave before both are ready; no expiry in MVP. |
| M-5 | **Eligibility to fight**: can a damaged or injured gladiator (e.g. 5/80 health) enter? Does current health carry into battle? | Current health carries in; minimum health threshold ⚠. |
| M-6 | Can a player join their own request? Can one user have several open requests? | No self-join; multiple requests allowed as long as gladiators are not double-committed. |

### 7.4. Combat (needed for Phase 8)

| ID | Issue |
|---|---|
| **C-1** | **Time model.** The only concrete number is "net immobilizes for 5 seconds", which implies simulated time. Proposal: fixed tick simulation (e.g. 100 ms ticks), integer positions, every event stamped with a tick. Needs approval because it shapes everything. |
| **C-2** | **Victory/draw conditions** are undecided: health reaches 0? a knockdown threshold? a time limit? A hard cap on ticks is technically necessary to guarantee termination — what result applies at the cap (draw? health %)? |
| C-3 | **Murmillo stance**: are ordinary attacks fully nullified or reduced? Heavy attacks? Thrown spears? Net? Is the Thraex shield bash an "ordinary attack" or kick-like? Energy cost, movement, and exit conditions are undecided (and the spec forbids making it free/unlimited). |
| C-4 | **Blocking without a shield**: Dimachaerus, Hoplomachus, and Retiarius have no shield — can they block with weapons? "Attack directions" are undecided, yet blocking depends on them. Proposal: no direction system in MVP; block chance depends on shield/equipment. |
| C-5 | **Kicks**: available to all classes? Net-immobilized fighters "cannot defend" — so every hit lands? |
| C-6 | **Retiarius**: when trident vs dagger? Secutor's "almost immediately" needs a number. **Hoplomachus**: spear and net ranges (only their relative order is known: spear range > net range). |
| C-7 | **2x2**: target selection, ally behaviour, whether a defeated fighter's partner fights on alone. **Resolved 2026-12-10** (D-49 – D-53): nearest-enemy targeting with hysteresis, lane slots and shield cover, partners fight on until the whole team is down. |
| C-8 | **Strategies**: the player must choose one per gladiator [C], but no strategies exist. Proposal: 3 presets (Aggressive / Balanced / Defensive) that only shift action-selection weights. Or a single default until designed. |
| C-9 | **Injuries**: probability, kinds, and size of max-health reduction are undecided. |
| C-10 | **Provocator**: unique mechanic not approved. Should the class exist in MVP with only general actions, or be excluded from the trader/forge until designed? |
| C-11 | **Energy at battle start**: always full? Max energy derived from endurance? |
| C-12 | **Arena dimensions, distances, attack ranges, depth-lane tolerance**: all undecided; provisional values will go in `balance.php`. |

### 7.5. Tooling

| ID | Issue | Proposal |
|---|---|---|
| J-1 | JS tests need a runner, and no framework is allowed. | Node's built-in `node:test` in a dev-only `tools` Compose profile (no npm dependencies). |
| J-2 | Migration tool undecided. | Plain ordered `.sql` files plus a ~50-line PHP runner. No library. |
| J-3 | PHP libraries undecided. | Composer for PSR-4 autoload and **PHPUnit (dev only)**. Nothing in production `require`. |
| J-4 | Project is not a git repository. | `git init` with `.gitignore` (`.env`, vendor, volumes) and `.gitattributes` (LF line endings — Windows host). |

---

## 8. Technical Risks and Recommendations

| Risk | Impact | Mitigation |
|---|---|---|
| **Combat is heavily under-specified** (numbers, time, AI, victory) | Simulator rework; replay rework | Dedicated design phase (8) before code; all numbers in `balance.php`; `simulator_version` and `schema_version` stored with every battle; old logs stay replayable because the client never re-simulates. |
| **Non-determinism** (floats, global RNG, iteration order, time calls) | Same seed gives different battles; tests flaky | Use PHP 8.2+ `\Random\Randomizer` with a seeded `Xoshiro256StarStar` engine owned by the simulator (no `mt_rand`/`rand`); integer fixed-point math for positions and damage; no clock or DB calls inside the simulator; deterministic fighter iteration order; golden-log tests. |
| **Synchronous simulation in the HTTP request** that confirms readiness | Slow response or timeout on long 2x2 battles | Hard tick cap; log only state changes; measure in Phase 11; if needed later, use a "pending" status + polling. No worker added until there is a measured need. |
| **Race conditions** (double purchase, double ready, gladiator in two matches) | Duplicated items, currency, or battles | `SELECT … FOR UPDATE` on school/match rows; unique constraints (`battles.match_request_id`, offer purchased once); partial unique index for gladiator commitment; integration tests that fire concurrent requests. |
| **Time-based mechanics without cron** (3-hour stock, masseur energy, healing) | Drift; hard to test | Lazy evaluation from stored timestamps on read/write; inject a `Clock` so tests control time. |
| **Custom framework scope creep** | Time spent on infrastructure instead of the game | Build only what the routes need; no DI container, ORM, or event bus. |
| **Custom VDOM bugs** (listener leaks, keyed lists, XSS) | Memory leaks, broken UI, security | Keyed children only where needed; text set via `textContent`, never `innerHTML`; unit tests for listener removal. |
| **Event-log size** (2x2, long battles) | Large payloads | Emit events on state change, not every tick; JSONB; gzip in nginx. |
| **Balance is unknown** | Unfun or broken fights | Provisional constants clearly labelled; a dev-only CLI to run N simulations between class pairs and print win rates. |
| **Security** | Account/data compromise | Session id regeneration, `HttpOnly` + `SameSite=Lax` (+ `Secure` behind HTTPS) cookies, CSRF on every POST, PDO prepared statements only, ownership checks in services (not only controllers), generic auth error messages, no stack traces in responses. |
| **Windows host + Docker volumes** | Slow file I/O, CRLF issues in shell scripts | `.gitattributes` with LF; keep vendor inside the container. |
| **Unapproved mechanics leaking in** | Violates the spec | Every provisional rule gets a `// PROVISIONAL (see docs/decisions.md #N)` marker and an entry in a decision log. |

### Recommendations

1. Answer the **blocking questions first**: G-1, G-2, G-3, G-8, G-10, C-1, C-2, M-1. They unlock most of the roadmap.
2. Approve phases 1–4 now. They are independent of the open gameplay questions.
3. Keep a `docs/decisions.md` log recording each answer and each [T] decision, so the spec stays the single source of truth.
4. Build combat as **1x1 with generic actions first**, then add class mechanics one at a time, each with its own interaction tests.
