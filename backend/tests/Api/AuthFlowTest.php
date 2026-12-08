<?php

declare(strict_types=1);

namespace Tests\Api;

use Tests\Support\Browser;
use Tests\Support\DatabaseTestCase;

/**
 * Covers the MVP acceptance criteria in docs/04-public-site-authentication.md §9.
 */
final class AuthFlowTest extends DatabaseTestCase
{
    private const string PASSWORD = 'correct horse battery';

    private function browser(): Browser
    {
        return new Browser($this->config, $this->db);
    }

    private function register(Browser $browser, string $username = 'Spartacus', string $email = 'spartacus@example.com'): void
    {
        $response = $browser->post('/register', [
            'username' => $username,
            'email' => $email,
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ]);

        self::assertSame(302, $response->status(), $response->body());
    }

    // --- Public pages -------------------------------------------------------

    public function testGuestCanOpenLandingPage(): void
    {
        $response = $this->browser()->get('/');

        self::assertSame(200, $response->status());
        self::assertStringContainsString('href="/register"', $response->body());
        self::assertStringContainsString('href="/login"', $response->body());
    }

    public function testGuestCanOpenRegistrationAndLoginForms(): void
    {
        $browser = $this->browser();

        self::assertSame(200, $browser->get('/register')->status());
        self::assertSame(200, $browser->get('/login')->status());
    }

    public function testHealthEndpoint(): void
    {
        $response = $this->browser()->get('/health');

        self::assertSame(200, $response->status());
        self::assertSame(['status' => 'ok', 'database' => 'ok'], $response->decodedJson());
    }

    // --- Registration -------------------------------------------------------

    public function testRegistrationCreatesAccountSchoolAndLogsIn(): void
    {
        $browser = $this->browser();

        $response = $browser->post('/register', [
            'username' => 'Spartacus',
            'email' => 'Spartacus@Example.com',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ]);

        self::assertSame(302, $response->status());
        self::assertSame('/school', $response->header('Location'));

        $user = $this->db->fetchOne('SELECT * FROM users WHERE username = ?', ['Spartacus']);
        self::assertNotNull($user);
        self::assertSame('spartacus@example.com', $user['email']);
        self::assertNotSame(self::PASSWORD, $user['password_hash']);
        self::assertTrue(password_verify(self::PASSWORD, $user['password_hash']));

        self::assertSame(1, (int) $this->db->fetchValue('SELECT count(*) FROM schools WHERE user_id = ?', [$user['id']]));

        self::assertSame(200, $browser->get('/school')->status());
    }

    public function testRegistrationValidationErrorsAreShownWithoutPassword(): void
    {
        $response = $this->browser()->post('/register', [
            'username' => 'ab',
            'email' => 'nope',
            'password' => 'short-pw',
            'password_confirmation' => 'different-pw',
        ]);

        self::assertSame(422, $response->status());
        self::assertStringContainsString('The username must be 3 to 24 characters long.', $response->body());
        self::assertStringContainsString('Enter a valid email address.', $response->body());
        self::assertStringContainsString('The passwords do not match.', $response->body());
        self::assertStringNotContainsString('short-pw', $response->body());
        self::assertStringNotContainsString('different-pw', $response->body());
        self::assertSame(0, (int) $this->db->fetchValue('SELECT count(*) FROM users'));
    }

    public function testUsernameIsUniqueCaseInsensitively(): void
    {
        $this->register($this->browser(), 'Spartacus', 'one@example.com');

        $response = $this->browser()->post('/register', [
            'username' => 'SPARTACUS',
            'email' => 'two@example.com',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ]);

        self::assertSame(422, $response->status());
        self::assertStringContainsString('This username is already taken.', $response->body());
        self::assertSame(1, (int) $this->db->fetchValue('SELECT count(*) FROM users'));
    }

    public function testEmailIsUniqueCaseInsensitively(): void
    {
        $this->register($this->browser(), 'First', 'same@example.com');

        $response = $this->browser()->post('/register', [
            'username' => 'Second',
            'email' => 'SAME@example.com',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ]);

        self::assertSame(422, $response->status());
        self::assertStringContainsString('This email address is already registered.', $response->body());
    }

    // --- Login / logout -----------------------------------------------------

    public function testLoginWithUsernameOrEmail(): void
    {
        $this->register($this->browser());

        foreach (['Spartacus', 'spartacus', 'SPARTACUS@example.com'] as $login) {
            $browser = $this->browser();
            $response = $browser->post('/login', ['login' => $login, 'password' => self::PASSWORD]);

            self::assertSame(302, $response->status(), "Login as {$login}");
            self::assertSame('/school', $response->header('Location'));
            self::assertSame(200, $browser->get('/school')->status());
        }
    }

    public function testLoginRegeneratesSessionIdAndCsrfToken(): void
    {
        $this->register($this->browser());
        $browser = $this->browser();
        $browser->get('/login');
        $sessionIdBefore = $browser->session->id();
        $tokenBefore = $browser->csrfToken();

        $browser->post('/login', ['login' => 'Spartacus', 'password' => self::PASSWORD]);

        self::assertNotSame($sessionIdBefore, $browser->session->id());
        self::assertNotSame($tokenBefore, $browser->csrfToken());
    }

    public function testWrongPasswordAndUnknownUserGiveTheSameGenericError(): void
    {
        $this->register($this->browser());

        $wrongPassword = $this->browser()->post('/login', ['login' => 'Spartacus', 'password' => 'wrong password']);
        $unknownUser = $this->browser()->post('/login', ['login' => 'Nobody', 'password' => 'wrong password']);

        foreach ([$wrongPassword, $unknownUser] as $response) {
            self::assertSame(422, $response->status());
            self::assertStringContainsString('Invalid username/email or password.', $response->body());
            self::assertStringNotContainsString('wrong password', $response->body());
        }
    }

    public function testLogoutMakesProtectedResourcesInaccessible(): void
    {
        $browser = $this->browser();
        $this->register($browser);
        self::assertSame(200, $browser->get('/school')->status());

        $response = $browser->post('/logout');

        self::assertSame(302, $response->status());
        self::assertSame('/', $response->header('Location'));
        self::assertSame('/login', $browser->get('/school')->header('Location'));
        self::assertSame(401, $browser->get('/api/school')->status());
    }

    public function testLoggedInUserIsRedirectedAwayFromLoginAndRegister(): void
    {
        $browser = $this->browser();
        $this->register($browser);

        self::assertSame('/school', $browser->get('/login')->header('Location'));
        self::assertSame('/school', $browser->get('/register')->header('Location'));
    }

    // --- Access control -----------------------------------------------------

    public function testGuestCannotOpenGamePagesByUrl(): void
    {
        $browser = $this->browser();

        foreach (['/school', '/arena'] as $path) {
            $response = $browser->get($path);
            self::assertSame(302, $response->status(), $path);
            self::assertSame('/login', $response->header('Location'), $path);
            self::assertStringNotContainsString('csrf-token', $response->body());
        }
    }

    public function testGuestCannotReadGameDataThroughApi(): void
    {
        $response = $this->browser()->get('/api/school');

        self::assertSame(401, $response->status());
        self::assertSame('unauthenticated', $response->decodedJson()['error']['code']);
    }

    public function testSessionEndpointIsPublicAndRevealsOnlyOwnUser(): void
    {
        $guest = $this->browser()->get('/api/session')->decodedJson()['data'];
        self::assertNull($guest['user']);
        self::assertNotEmpty($guest['csrfToken']);

        $browser = $this->browser();
        $this->register($browser);
        $user = $browser->get('/api/session')->decodedJson()['data']['user'];

        self::assertSame(['id' => 1, 'username' => 'Spartacus'], $user);
    }

    public function testEachUserSeesOnlyTheirOwnSchool(): void
    {
        $alice = $this->browser();
        $this->register($alice, 'Alice', 'alice@example.com');
        $bob = $this->browser();
        $this->register($bob, 'Bob', 'bob@example.com');

        $aliceSchool = $alice->get('/api/school')->decodedJson()['data'];
        $bobSchool = $bob->get('/api/school')->decodedJson()['data'];

        self::assertSame('Alice', $aliceSchool['owner']['username']);
        self::assertSame('Bob', $bobSchool['owner']['username']);
        self::assertNotSame($aliceSchool['id'], $bobSchool['id']);
    }

    // --- CSRF ---------------------------------------------------------------

    public function testPostWithoutCsrfTokenIsRejected(): void
    {
        $browser = $this->browser();
        $browser->get('/register');

        $response = $browser->post('/register', [
            'username' => 'Spartacus',
            'email' => 'spartacus@example.com',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ], withCsrf: false);

        self::assertSame(403, $response->status());
        self::assertSame(0, (int) $this->db->fetchValue('SELECT count(*) FROM users'));
    }

    public function testLogoutRequiresCsrfToken(): void
    {
        $browser = $this->browser();
        $this->register($browser);

        $response = $browser->post('/logout', withCsrf: false);

        self::assertSame(403, $response->status());
        self::assertSame(200, $browser->get('/school')->status());
    }

    public function testApiRejectsWrongCsrfHeader(): void
    {
        $browser = $this->browser();
        $this->register($browser);

        $response = $browser->send(\App\Core\Request::create(
            'POST',
            '/logout',
            [],
            ['Content-Type' => 'application/json', 'Accept' => 'application/json', 'X-CSRF-Token' => 'forged'],
        ));

        self::assertSame(403, $response->status());
        self::assertSame('csrf_token_mismatch', $response->decodedJson()['error']['code']);
        self::assertSame(200, $browser->get('/school')->status());
    }
}
