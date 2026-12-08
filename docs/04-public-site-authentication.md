# Public Website: Landing Page, Registration, and Authentication

## 1. Purpose

Before logging in, visitors see a public landing page for the game. It introduces the game world, the core gameplay loop, and the features of a gladiator school.

Registration and login are available to all visitors. The game itself — the gladiator school and arena — is available only to authenticated users.

This requirement applies to both the interface and the backend API. Hiding navigation items is not sufficient. The server must check authentication on every request to protected resources.

## 2. Access Types

### Guest

A guest can:
- open the landing page;
- view public information about the game;
- open the registration form;
- open the login form.

A guest cannot:
- open the gladiator school;
- view their own gladiators or inventory;
- purchase or release gladiators;
- view or purchase forge sets;
- use the massage room or healer services;
- create arena match requests or join them;
- confirm readiness or view private game data.

### Authenticated User

An authenticated user can:
- open the gladiator-school interface;
- manage gladiators and equipment they are authorized to access;
- use the school's buildings;
- open the arena;
- create match requests and join available requests;
- confirm readiness and view the results of battles they participate in or are otherwise authorized to access.

A user may access only their own account data and data belonging to other players that they are explicitly allowed to access. Authentication alone does not grant permission to modify another player's school or gladiators.

## 3. Landing Page

The landing page is the public entry point to the game. It should explain what the game is and why a visitor might want to register.

Proposed page structure:

1. **Hero section**
   - game title and a short tagline;
   - atmospheric image or illustration of the arena;
   - brief description: the player manages their own gladiator school, selects fighters and equipment, and enters them into server-simulated battles;
   - prominent **Play Now** or **Register** button;
   - **Log In** link for existing users.

2. **Gladiator School**
   - briefly explain that each player owns a school;
   - describe acquiring gladiators and assembling a roster;
   - introduce the five MVP buildings: barracks, massage room, healer, forge, and slave trader.

3. **Gladiators and Equipment**
   - show the variety of gladiator classes;
   - explain that each class has its own combat characteristics;
   - describe selecting and equipping weapon and armor sets.

4. **Arena**
   - explain the `1x1` and `2x2` battle formats;
   - describe creating a match request or joining an existing one;
   - explain that once both players confirm readiness, the server calculates the battle and the players watch its replay.

5. **Registration call to action**
   - another registration button;
   - a login link for existing users.

This is a recommended structure, not a requirement to build a complex marketing website. A single responsive page with clear sections and working registration/login links is sufficient for the MVP.

Do not display private player information, their gladiators, inventory, or pending match requests on the landing page. Public screenshots and illustrations may be static.

## 4. Registration

The registration page allows a visitor to create an account.

Minimum MVP fields:
- username;
- email address;
- password;
- password confirmation.

Exact username, password, and uniqueness rules must be defined during implementation. At a minimum:
- username and email must be validated on the server;
- email and username must be unique according to the selected rules;
- passwords must never be stored in plain text;
- passwords must be hashed using PHP's `password_hash` and verified using `password_verify`;
- validation errors must be returned in an understandable format;
- after successful registration, the user should either receive an authenticated session or be redirected to the login page — choose one consistent flow during implementation.

Undecided: email verification, password recovery, CAPTCHA, registration rate limits, and additional login methods. Do not add these as mandatory MVP features without approval.

## 5. Login and Logout

The login form accepts a user identifier (username or email, according to the selected rule) and password.

After successful verification:
- the server creates a protected session;
- the session ID must be regenerated after login to prevent session fixation;
- the user is redirected to the school interface;
- subsequent requests to protected pages and APIs run in the context of this session.

Users must be able to log out. On logout, the server destroys the session and clears the session cookie.

Prefer server-side PHP sessions and cookies with `HttpOnly`, `Secure` (when using HTTPS), and an appropriate `SameSite` setting. Do not store passwords or session identifiers in `localStorage`.

## 6. Separation of Public and Protected Pages

Proposed page routes:

```text
/                  public landing page
/register          registration
/login             login
/logout            logout
/school            player school — authenticated users only
/arena             arena — authenticated users only
```

Additional school and arena pages must also be protected.

If a guest manually enters `/school` or `/arena`, the server must not return game data. Acceptable behavior is to redirect to `/login` or return an API error of `401 Unauthorized`.

For the API:
- `401 Unauthorized` — the user is not authenticated;
- `403 Forbidden` — the user is authenticated but does not have access to the requested resource;
- `404 Not Found` — the resource does not exist, or its existence should not be disclosed to the user under the chosen security model.

Access checks must be implemented on the backend (middleware or a shared authorization mechanism), not only in the frontend router.

## 7. Architecture Changes

Add the following to the backend:
- registration controller;
- login and logout controller;
- account/authentication service;
- user repository;
- session-check middleware;
- resource ownership and access-control checks.

Add the following public pages to the frontend:
- landing page;
- registration page;
- login page.

After login, load the game shell with the school and arena sections. Do not load private game data for guests.

## 8. Security

Minimum requirements:
- password hashing using PHP's built-in functions;
- parameterized SQL queries through PDO;
- CSRF protection for state-changing requests when using cookie-based session authentication;
- session verification on every protected backend endpoint;
- ownership checks for gladiators, items, match requests, and other resources;
- server-side validation of all input;
- safe error handling that does not expose passwords, tokens, SQL, or internal paths;
- session cookies with appropriate `HttpOnly`, `Secure`, and `SameSite` settings;
- HTTPS in production.

Hiding a menu item or checking access only in the frontend is not sufficient security.

## 9. MVP Acceptance Criteria

- An unauthenticated visitor can open the landing page.
- A guest can open registration and create an account.
- A registered user can log in and log out.
- After login, the user is taken to their school.
- A guest cannot open the school or arena by entering a URL directly.
- A guest cannot retrieve school or arena data through a direct API request.
- An authenticated user cannot read or modify another user's private data without appropriate permission.
- After logout, protected pages and APIs become inaccessible until the next login.
- Registration and login errors are displayed clearly and do not expose sensitive information.

## 10. Undecided

Do not treat the following as approved until separately decided:
- final landing-page copy, game title, and visual style;
- email verification;
- password recovery;
- third-party login;
- CAPTCHA and anti-bot protection;
- public player profiles;
- guest access to public match replays or tournament tables.
