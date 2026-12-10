<?php

declare(strict_types=1);

namespace Tests\Api;

use Tests\Support\ApiTestCase;

final class SchoolApiTest extends ApiTestCase
{
    public function testNewSchoolStartsWithCoinsBuildingsAndNoGladiators(): void
    {
        $school = $this->data($this->player(), '/api/school');

        self::assertSame(1000, $school['balance']);
        self::assertSame('denarii', $school['currency']);
        self::assertSame(['capacity' => 4, 'occupied' => 0], $school['barracks']);
        self::assertSame(
            [
                ['type' => 'barracks', 'name' => 'Barracks', 'level' => 1],
                ['type' => 'massage_room', 'name' => 'Massage room', 'level' => 1],
                ['type' => 'healer', 'name' => 'Doctor', 'level' => 1],
                ['type' => 'forge', 'name' => 'Forge', 'level' => 1],
                ['type' => 'slave_trader', 'name' => 'Slave trader', 'level' => 1],
            ],
            $school['buildings'],
        );
        self::assertSame([], $this->data($this->newBrowserFor('Spartacus'), '/api/gladiators'));
    }

    public function testStartingGrantIsRecordedInLedger(): void
    {
        $this->player();

        $rows = $this->db->fetchAll('SELECT kind, amount, balance_after FROM school_ledger');

        self::assertSame([['kind' => 'starting_grant', 'amount' => 1000, 'balance_after' => 1000]], $rows);
    }

    public function testGameApisRequireLogin(): void
    {
        $guest = $this->newBrowser();

        foreach (['/api/school', '/api/gladiators', '/api/gladiators/1', '/api/trader/offers'] as $uri) {
            self::assertSame(401, $guest->get($uri)->status(), $uri);
        }
        self::assertSame(401, $guest->postJson('/api/trader/offers/1/purchase')->status());
        self::assertSame(401, $guest->postJson('/api/gladiators/1/release')->status());
    }

    public function testShellRoutesForNewSectionsAreProtected(): void
    {
        $guest = $this->newBrowser();
        $player = $this->player();

        foreach (['/school/gladiators', '/school/gladiators/5', '/school/trader'] as $path) {
            self::assertSame('/login', $guest->get($path)->header('Location'), $path);
            self::assertSame(200, $player->get($path)->status(), $path);
        }
    }

    private function newBrowserFor(string $username): \Tests\Support\Browser
    {
        $browser = $this->newBrowser();
        $browser->post('/login', ['login' => $username, 'password' => 'correct horse battery']);

        return $browser;
    }
}
