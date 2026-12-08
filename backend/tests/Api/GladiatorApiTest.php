<?php

declare(strict_types=1);

namespace Tests\Api;

use App\Domain\Gladiators\GladiatorClass;
use App\Domain\Gladiators\Traits;
use App\Repositories\GladiatorRepository;
use Tests\Support\ApiTestCase;

final class GladiatorApiTest extends ApiTestCase
{
    private function giveGladiator(string $username, string $name = 'Felix'): int
    {
        return (new GladiatorRepository($this->db))
            ->create($this->schoolId($username), $name, GladiatorClass::Retiarius, new Traits(10, 60, 80, 100), 100)
            ->id;
    }

    public function testListAndDetailsShowDescriptorsOnly(): void
    {
        $player = $this->player();
        $id = $this->giveGladiator('Spartacus');

        $list = $this->data($player, '/api/gladiators');
        $details = $this->data($player, "/api/gladiators/{$id}");

        self::assertSame([$details], $list);
        self::assertSame('Felix', $details['name']);
        self::assertSame('retiarius', $details['class']['id']);
        self::assertSame('Retiarius', $details['class']['name']);
        self::assertSame(
            ['strength' => 'weak', 'agility' => 'strong', 'accuracy' => 'exceptional', 'endurance' => 'exceptional'],
            $details['traits'],
        );
        self::assertSame(['current' => 100, 'max' => 100], $details['health']);
        self::assertStringNotContainsString('"strength":10', json_encode($details));
    }

    public function testAnotherPlayersGladiatorIsNotFound(): void
    {
        $this->player('Alice');
        $aliceGladiator = $this->giveGladiator('Alice');
        $bob = $this->player('Bob');

        self::assertSame(404, $bob->get("/api/gladiators/{$aliceGladiator}")->status());
        self::assertSame(404, $bob->postJson("/api/gladiators/{$aliceGladiator}/release")->status());
        self::assertSame([], $this->data($bob, '/api/gladiators'));
        self::assertSame('active', $this->db->fetchValue('SELECT status FROM gladiators WHERE id = ?', [$aliceGladiator]));
    }

    public function testReleaseRemovesGladiatorFromRosterWithoutRefund(): void
    {
        $player = $this->player();
        $id = $this->giveGladiator('Spartacus');
        $keep = $this->giveGladiator('Spartacus', 'Magnus');

        $response = $player->postJson("/api/gladiators/{$id}/release");

        self::assertSame(200, $response->status(), $response->body());
        self::assertSame([$keep], array_column($this->data($player, '/api/gladiators'), 'id'));
        self::assertSame(404, $player->get("/api/gladiators/{$id}")->status());
        self::assertSame(1000, $this->data($player, '/api/school')['balance']);
        self::assertSame(1, $this->data($player, '/api/school')['barracks']['occupied']);

        $row = $this->db->fetchOne('SELECT status, released_at FROM gladiators WHERE id = ?', [$id]);
        self::assertSame('released', $row['status']);
        self::assertNotNull($row['released_at']);
    }

    public function testReleasingTwiceIsNotFound(): void
    {
        $player = $this->player();
        $id = $this->giveGladiator('Spartacus');

        $player->postJson("/api/gladiators/{$id}/release");

        self::assertSame(404, $player->postJson("/api/gladiators/{$id}/release")->status());
    }

    public function testReleaseFreesBarracksSpaceForAPurchase(): void
    {
        $player = $this->player();
        $ids = [];
        for ($i = 0; $i < 4; $i++) {
            $ids[] = $this->giveGladiator('Spartacus', "Filler{$i}");
        }
        $offerId = $this->data($player, '/api/trader/offers')['offers'][0]['id'];
        self::assertSame(409, $player->postJson("/api/trader/offers/{$offerId}/purchase")->status());

        $player->postJson("/api/gladiators/{$ids[0]}/release");

        self::assertSame(200, $player->postJson("/api/trader/offers/{$offerId}/purchase")->status());
    }

    public function testNonNumericIdIsNotARoute(): void
    {
        self::assertSame(404, $this->player()->get('/api/gladiators/abc')->status());
    }
}
