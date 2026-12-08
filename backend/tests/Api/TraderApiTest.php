<?php

declare(strict_types=1);

namespace Tests\Api;

use App\Domain\Gladiators\GladiatorClass;
use App\Domain\Gladiators\Traits;
use App\Repositories\GladiatorRepository;
use Tests\Support\ApiTestCase;
use Tests\Support\Browser;

final class TraderApiTest extends ApiTestCase
{
    /**
     * @return list<array<string, mixed>>
     */
    private function offers(Browser $browser): array
    {
        return $this->data($browser, '/api/trader/offers')['offers'];
    }

    public function testBatchHasTwoOffersWithHiddenTraits(): void
    {
        $batch = $this->data($this->player(), '/api/trader/offers');

        self::assertSame('2026-12-08T09:00:00+00:00', $batch['batchStartedAt']);
        self::assertSame('2026-12-08T12:00:00+00:00', $batch['nextBatchAt']);
        self::assertCount(2, $batch['offers']);

        foreach ($batch['offers'] as $offer) {
            self::assertFalse($offer['sold']);
            self::assertNotSame('provocator', $offer['class']['id']);
            self::assertSame(['strength', 'agility', 'accuracy', 'endurance'], array_keys($offer['traits']));
            foreach ($offer['traits'] as $descriptor) {
                self::assertContains($descriptor, ['weak', 'average', 'strong', 'exceptional'], 'Traits are words, not numbers');
            }
            self::assertGreaterThan(100, $offer['price']);
        }
    }

    public function testBatchIsStableWithinItsSlot(): void
    {
        $player = $this->player();
        $first = $this->offers($player);

        $this->clock->advance('+1 hour 59 minutes');

        self::assertSame($first, $this->offers($player));
        self::assertSame(2, (int) $this->db->fetchValue('SELECT count(*) FROM trader_offers'));
    }

    public function testNewSlotReplacesUnsoldOffersAndKeepsSoldOnes(): void
    {
        $player = $this->player();
        $old = $this->offers($player);
        $player->postJson('/api/trader/offers/' . $old[0]['id'] . '/purchase');

        $this->clock->advance('+2 hours');
        $new = $this->offers($player);

        self::assertCount(2, $new);
        self::assertSame([], array_intersect(array_column($old, 'id'), array_column($new, 'id')));
        self::assertSame(
            [$old[0]['id']],
            array_map('intval', array_column($this->db->fetchAll('SELECT id FROM trader_offers WHERE purchased_at IS NOT NULL'), 'id')),
            'The sold offer is kept; the unsold one is deleted',
        );
        self::assertSame(3, (int) $this->db->fetchValue('SELECT count(*) FROM trader_offers'));
    }

    public function testEachSchoolHasItsOwnOffers(): void
    {
        $alice = $this->offers($this->player('Alice'));
        $bob = $this->offers($this->player('Bob'));

        self::assertSame([], array_intersect(array_column($alice, 'id'), array_column($bob, 'id')));
    }

    public function testPurchaseAddsGladiatorDeductsPriceAndRecordsLedger(): void
    {
        $player = $this->player();
        $offer = $this->offers($player)[0];

        $response = $player->postJson('/api/trader/offers/' . $offer['id'] . '/purchase');

        self::assertSame(200, $response->status(), $response->body());
        $gladiator = $response->decodedJson()['data']['gladiator'];
        self::assertSame($offer['name'], $gladiator['name']);
        self::assertSame($offer['class'], $gladiator['class']);
        self::assertSame($offer['traits'], $gladiator['traits']);
        self::assertSame(['current' => 100, 'max' => 100], $gladiator['health']);

        $school = $this->data($player, '/api/school');
        self::assertSame(1000 - $offer['price'], $school['balance']);
        self::assertSame(1, $school['barracks']['occupied']);

        $roster = $this->data($player, '/api/gladiators');
        self::assertSame([$gladiator['id']], array_column($roster, 'id'));

        self::assertTrue($this->offers($player)[0]['sold']);

        $ledger = $this->db->fetchAll("SELECT amount, balance_after, reference_id FROM school_ledger WHERE kind = 'gladiator_purchase'");
        self::assertSame(
            [['amount' => -$offer['price'], 'balance_after' => 1000 - $offer['price'], 'reference_id' => $gladiator['id']]],
            $ledger,
        );
    }

    public function testOfferCannotBeBoughtTwice(): void
    {
        $player = $this->player();
        $offerId = $this->offers($player)[0]['id'];

        $player->postJson("/api/trader/offers/{$offerId}/purchase");
        $response = $player->postJson("/api/trader/offers/{$offerId}/purchase");

        self::assertSame(409, $response->status());
        self::assertSame('offer_sold', $response->decodedJson()['error']['code']);
        self::assertSame(1, (int) $this->db->fetchValue('SELECT count(*) FROM gladiators'));
    }

    public function testExpiredOfferCannotBeBought(): void
    {
        $player = $this->player();
        $offerId = $this->offers($player)[0]['id'];

        // The next slot starts, but nobody has opened the trader yet: the old row still exists.
        $this->clock->advance('+2 hours');
        $response = $player->postJson("/api/trader/offers/{$offerId}/purchase");

        self::assertSame(409, $response->status());
        self::assertSame('offer_expired', $response->decodedJson()['error']['code']);
        self::assertSame(1000, $this->data($player, '/api/school')['balance']);
    }

    public function testInsufficientFunds(): void
    {
        $player = $this->player();
        $offerId = $this->offers($player)[0]['id'];
        $this->db->execute('UPDATE schools SET balance = 5');

        $response = $player->postJson("/api/trader/offers/{$offerId}/purchase");

        self::assertSame(409, $response->status());
        self::assertSame('insufficient_funds', $response->decodedJson()['error']['code']);
        self::assertSame(0, (int) $this->db->fetchValue('SELECT count(*) FROM gladiators'));
        self::assertSame(5, $this->data($player, '/api/school')['balance']);
    }

    public function testFullBarracksBlocksPurchase(): void
    {
        $player = $this->player();
        $schoolId = $this->schoolId('Spartacus');
        $repository = new GladiatorRepository($this->db);
        for ($i = 0; $i < 4; $i++) {
            $repository->create($schoolId, "Filler{$i}", GladiatorClass::Secutor, new Traits(50, 50, 50, 50), 100);
        }
        $offerId = $this->offers($player)[0]['id'];

        $response = $player->postJson("/api/trader/offers/{$offerId}/purchase");

        self::assertSame(409, $response->status());
        self::assertSame('barracks_full', $response->decodedJson()['error']['code']);
        self::assertSame(1000, $this->data($player, '/api/school')['balance']);
    }

    public function testCannotBuyAnotherSchoolsOffer(): void
    {
        $alice = $this->player('Alice');
        $aliceOfferId = $this->offers($alice)[0]['id'];
        $bob = $this->player('Bob');

        $response = $bob->postJson("/api/trader/offers/{$aliceOfferId}/purchase");

        self::assertSame(404, $response->status());
        self::assertFalse($this->offers($alice)[0]['sold']);
    }

    public function testUnknownOfferIs404(): void
    {
        $response = $this->player()->postJson('/api/trader/offers/999999/purchase');

        self::assertSame(404, $response->status());
    }

    public function testPurchaseRequiresCsrfToken(): void
    {
        $player = $this->player();
        $offerId = $this->offers($player)[0]['id'];

        $response = $player->postJson("/api/trader/offers/{$offerId}/purchase", withCsrf: false);

        self::assertSame(403, $response->status());
        self::assertSame(0, (int) $this->db->fetchValue('SELECT count(*) FROM gladiators'));
    }
}
