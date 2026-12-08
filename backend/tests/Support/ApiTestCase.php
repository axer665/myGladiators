<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * API tests with registered players and a controllable clock.
 */
abstract class ApiTestCase extends DatabaseTestCase
{
    protected FixedClock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new FixedClock('2026-12-08 10:00:00');
    }

    protected function newBrowser(): Browser
    {
        return new Browser($this->config, $this->db, $this->clock);
    }

    /**
     * Registers a player and returns their logged-in browser.
     */
    protected function player(string $username = 'Spartacus'): Browser
    {
        $browser = $this->newBrowser();
        $response = $browser->post('/register', [
            'username' => $username,
            'email' => strtolower($username) . '@example.com',
            'password' => 'correct horse battery',
            'password_confirmation' => 'correct horse battery',
        ]);
        self::assertSame(302, $response->status(), $response->body());

        return $browser;
    }

    /**
     * @return array<string, mixed>
     */
    protected function data(Browser $browser, string $uri): array
    {
        $response = $browser->get($uri);
        self::assertSame(200, $response->status(), $response->body());

        return $response->decodedJson()['data'];
    }

    protected function schoolId(string $username): int
    {
        return (int) $this->db->fetchValue(
            'SELECT s.id FROM schools s JOIN users u ON u.id = s.user_id WHERE u.username = ?',
            [$username],
        );
    }
}
