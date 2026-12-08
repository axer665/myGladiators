# Technical Architecture

## 1. Purpose

An online gladiator-school management game. Players acquire gladiators and equipment, prepare their fighters, and send them into the arena. Combat is calculated entirely on the server. The client receives an event log and replays it on Canvas.

## 2. Technology Stack

### DevOps

**Confirmed:**
- Docker Compose
- Nginx
- PHP 8.4
- PostgreSQL

Proposed minimal container setup:
- `nginx` — HTTP handling, static files, and reverse proxy;
- `php` — PHP-FPM running the application;
- `postgres` — database.

Use `.env` for configuration; do not commit secrets. Do not add Redis, RabbitMQ, a WebSocket server, or other services without a demonstrated need. HTTP API is sufficient for the MVP, with periodic polling if required.

### Backend

**Confirmed:**
- PHP 8.4;
- a custom lightweight framework;
- MVC architecture;
- a custom router;
- support for GET and POST, route parameters, and query parameters;
- PostgreSQL.

Do not use Laravel, Symfony, or another full-featured backend framework.

### Frontend

**Confirmed:**
- plain JavaScript, HTML, and CSS;
- no React, Vue, Angular, or other frontend frameworks;
- HTML5 Canvas for combat rendering;
- a small custom Virtual DOM utility;
- a custom state-management utility;
- clear separation of application layers.

The Virtual DOM handles the dynamic DOM interface: menus, lists, gladiator cards, inventory, match requests, and panels. Canvas handles the arena scene and combat replay. Do not use the Virtual DOM to render the Canvas scene.

## 3. Architectural Principles

1. Simplicity and explicit separation of responsibilities are more important than abstractions for their own sake.
2. Game rules must not live in controllers, DOM components, or Canvas code.
3. The backend is the source of truth for accounts, schools, gladiators, items, match requests, and battle results.
4. The client must not assign items to itself, change attributes, or calculate battle outcomes.
5. The combat simulator must not depend on HTTP, PostgreSQL, or rendering.
6. The event log must make it possible to replay a battle without running the game rules again.
7. Implement an MVP vertical slice first.

## 4. Proposed Backend Structure

```text
backend/
  public/index.php
  app/
    Core/
      Router.php
      Request.php
      Response.php
      Database.php
    Controllers/
    Models/
    Services/
      School/
      Gladiators/
      Equipment/
      Arena/
      Combat/
    Repositories/
    Middleware/
    Validators/
  routes/
    web.php
    api.php
  database/
    migrations/
    seeds/
  tests/
```

### Backend Layers

- **Router** — matches the HTTP method and URI to a handler and extracts parameters.
- **Request/Response** — provides a consistent interface for reading requests and building responses.
- **Controller** — validates input, calls a service, and creates the HTTP response. It contains no game rules.
- **Service** — implements application use cases such as purchasing a gladiator, equipping an item, creating a match request, and confirming readiness.
- **Domain/Combat** — contains entities and game rules. The simulator is independent of HTTP and the database.
- **Repository** — provides access to PostgreSQL.
- **Validator** — validates input and business constraints.
- **Middleware** — handles authentication, authorization, and cross-cutting concerns.

### Router

Minimum requirements:
- register routes by HTTP method and URI pattern;
- support GET and POST;
- support path parameters, for example `/api/gladiators/{id}`;
- provide access to query parameters;
- parse the POST body according to Content-Type; JSON is preferred for the API;
- return appropriate 404 and 405 responses;
- handle exceptions and errors;
- keep business logic and SQL out of the router.

Preliminary route examples:

```text
GET  /api/school
GET  /api/gladiators
POST /api/gladiators/{id}/release
POST /api/gladiators/{id}/equipment
GET  /api/arena/matches
POST /api/arena/matches
POST /api/arena/matches/{id}/join
POST /api/arena/matches/{id}/ready
GET  /api/battles/{id}/log
```

These are examples, not a finalized API contract.

## 5. Proposed Frontend Structure

```text
frontend/
  index.html
  assets/
  src/
    app/
      bootstrap.js
      router.js
    core/
      vdom/
      state/
      events/
      http/
    components/
    pages/
    features/
      school/
      gladiators/
      equipment/
      arena/
      battle/
    game/
      canvas/
      renderer/
      animation/
      battle-player/
    styles/
```

### Virtual DOM

The custom lightweight module should support:
- creating virtual nodes;
- creating real DOM nodes;
- comparing previous and next virtual trees;
- applying only the changes that are necessary;
- handling attributes, classes, text, child nodes, and events;
- removing obsolete event handlers when nodes are removed or replaced.

There is no need to reproduce all of React's functionality. Implement only what the project requires.

### State Management

The custom state module should provide:
- state storage;
- subscriptions for UI modules to state changes;
- explicit actions or update functions;
- access to the current state;
- predictable updates of dependent components.

Keep session, school, arena, and battle-replay state separate. Server data does not become authoritative merely because it is stored in the client-side store.

### Canvas

The Canvas module is responsible for:
- the arena scene and fighter positions;
- rendering fighters, weapons, shields, and effects;
- replaying movement, attacks, blocks, dodges, hits, and state changes;
- the timeline, pause, and playback speed, if these features are included.

Canvas does not determine hits, blocks, damage, or the winner. It displays server-generated events.

## 6. Server-Side Combat Simulator

Proposed module separation:

```text
Combat/
  BattleSimulator.php
  BattleState.php
  FighterState.php
  ActionResolver.php
  MovementResolver.php
  AttackResolver.php
  DefenseResolver.php
  EnergySystem.php
  InjurySystem.php
  EventLog.php
```

The simulator receives fixed input data:
- team lineups;
- gladiator traits and skills;
- classes and class mechanics;
- equipment;
- pre-battle settings;
- a random-number-generator seed.

It returns:
- the winner and battle result;
- the final state of the gladiators;
- changes to health, injuries, and other consequences;
- an ordered event log.

For reproducibility, save the seed and use a deterministic random-number generator. The event log must always be saved: the client replays the log rather than running the simulator again.

## 7. Transactions and Data Integrity

Purchasing gladiators, purchasing/transferring equipment, confirming readiness, and recording battle results must be protected against duplicate requests and race conditions.

A purchase should run in a single transaction:
1. verify ownership and offer availability;
2. verify currency and other constraints;
3. deduct currency and create/transfer the object;
4. record the operation;
5. return the current state.

Starting a battle:
1. verify both lineups and both players' readiness;
2. freeze the battle's input data;
3. run the simulation;
4. save the result and event log;
5. apply consequences to the gladiators;
6. close the match request.

Saving the event log, result, and consequences must be atomic and protected against running the same battle more than once.

## 8. Testing

Minimum test coverage:
- unit tests for game rules and combat resolvers;
- tests for class abilities;
- inventory and equipment tests;
- gladiator purchase and release tests;
- match-request and readiness-state tests;
- API and transaction integration tests;
- event-log replay tests.

## 9. Undecided

Do not invent the following without approval:
- registration and authentication details;
- WebSocket versus HTTP polling;
- specific PHP libraries and migration tools;
- the exact database schema and API contract;
- production hosting, backups, and monitoring;
- target resolutions and responsive behavior;
- an admin panel.
