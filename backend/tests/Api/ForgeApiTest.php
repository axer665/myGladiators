<?php

declare(strict_types=1);

namespace Tests\Api;

use App\Core\Response;
use App\Domain\Gladiators\GladiatorClass;
use App\Domain\Gladiators\Traits;
use App\Repositories\GladiatorRepository;
use PDOException;
use Tests\Support\ApiTestCase;
use Tests\Support\Browser;

/**
 * The forge, its storage and gladiator equipment (D-66 … D-69) against the test database.
 */
final class ForgeApiTest extends ApiTestCase
{
    private Browser $alice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->alice = $this->player('Alice');
    }

    // ---------------------------------------------------------------- helpers

    private function gladiator(GladiatorClass $class = GladiatorClass::Secutor, string $name = 'Felix', string $owner = 'Alice'): int
    {
        return (new GladiatorRepository($this->db))->create($this->schoolId($owner), $name, $class, new Traits(61, 37, 83, 29), 100)->id;
    }

    private function setForgeLevel(int $level, string $owner = 'Alice'): void
    {
        $this->db->execute("UPDATE school_buildings SET level = ? WHERE school_id = ? AND type = 'forge'", [$level, $this->schoolId($owner)]);
    }

    private function setBalance(int $balance, string $owner = 'Alice'): void
    {
        $this->db->execute('UPDATE schools SET balance = ? WHERE id = ?', [$balance, $this->schoolId($owner)]);
    }

    private function balance(string $owner = 'Alice'): int
    {
        return (int) $this->db->fetchValue('SELECT balance FROM schools WHERE id = ?', [$this->schoolId($owner)]);
    }

    /** Puts a bought set straight into storage (as an earlier purchase would have). */
    private function storedSet(GladiatorClass $class = GladiatorClass::Secutor, array $bonuses = ['strike_damage' => 7], string $owner = 'Alice'): int
    {
        static $position = 100;
        $position++;

        return (int) $this->db->fetchValue(
            "INSERT INTO equipment_sets (school_id, class, quality, bonuses, price, offer_batch_starts_at, offer_position, location, purchased_at)
             VALUES (?, ?, 'common', ?, 150, '2026-12-01T00:00:00+00:00', ?, 'storage', '2026-12-01T00:10:00+00:00') RETURNING id",
            [$this->schoolId($owner), $class->value, json_encode($bonuses), $position],
        );
    }

    private function fillStorage(int $sets): void
    {
        for ($i = 0; $i < $sets; $i++) {
            $this->storedSet(GladiatorClass::Murmillo);
        }
    }

    /** @return array<string, mixed> */
    private function forge(?Browser $player = null): array
    {
        return $this->data($player ?? $this->alice, '/api/forge');
    }

    private function buy(int $setId, ?Browser $player = null): Response
    {
        return ($player ?? $this->alice)->postJson("/api/forge/offers/{$setId}/purchase");
    }

    private function equip(int $gladiatorId, int $setId): Response
    {
        return $this->alice->postJson("/api/gladiators/{$gladiatorId}/equipment", ['setId' => $setId]);
    }

    private function unequip(int $gladiatorId): Response
    {
        return $this->alice->postJson("/api/gladiators/{$gladiatorId}/equipment/remove");
    }

    private function assertRefused(string $code, Response $response): void
    {
        self::assertSame(409, $response->status(), $response->body());
        self::assertSame($code, $response->decodedJson()['error']['code']);
    }

    /** @return array<string, mixed> */
    private function ok(Response $response): array
    {
        self::assertSame(200, $response->status(), $response->body());

        return $response->decodedJson()['data'];
    }

    /** @return array{location: string, gladiator_id: int|null} */
    private function where(int $setId): array
    {
        $row = $this->db->fetchOne('SELECT location, gladiator_id FROM equipment_sets WHERE id = ?', [$setId]);

        return ['location' => $row['location'], 'gladiator_id' => $row['gladiator_id'] === null ? null : (int) $row['gladiator_id']];
    }

    private function stored(): int
    {
        return (int) $this->db->fetchValue("SELECT count(*) FROM equipment_sets WHERE location = 'storage' AND school_id = ?", [$this->schoolId('Alice')]);
    }

    // ---------------------------------------------------------------- offers

    public function testLevelOneOffersTwoCompleteSetsThatStayTheSameUntilTheNextBatch(): void
    {
        $forge = $this->forge();
        self::assertSame(['type' => 'forge', 'name' => 'Forge', 'level' => 1], $forge['building']);
        self::assertCount(2, $forge['offers']);
        self::assertSame('2026-12-08T09:00:00+00:00', $forge['batchStartedAt']);
        self::assertSame('2026-12-08T12:00:00+00:00', $forge['nextBatchAt']);
        foreach ($forge['offers'] as $offer) {
            self::assertContains($offer['quality']['id'], ['common', 'good', 'excellent']);
            self::assertNotEmpty($offer['components']);
            self::assertNotEmpty($offer['bonuses']);
            self::assertSame(['common' => 150, 'good' => 300, 'excellent' => 500][$offer['quality']['id']], $offer['price']);
            self::assertFalse($offer['sold']);
            self::assertNull($offer['unavailableReason']);
        }

        // Reloads, a new login and time within the slot change nothing.
        $this->clock->advance('+1 hour 59 minutes'); // 11:59, still the 09:00 slot
        self::assertSame($forge['offers'], $this->forge()['offers']);
        $again = $this->newBrowser();
        $again->post('/login', ['login' => 'Alice', 'password' => 'correct horse battery']);
        self::assertSame($forge['offers'], $this->forge($again)['offers']);
        self::assertSame(2, (int) $this->db->fetchValue('SELECT count(*) FROM equipment_sets'));

        // The bonuses shown are the ones stored when the offer was generated.
        foreach ($forge['offers'] as $offer) {
            $stored = json_decode((string) $this->db->fetchValue('SELECT bonuses FROM equipment_sets WHERE id = ?', [$offer['id']]), true);
            self::assertEquals($stored, array_column($offer['bonuses'], 'percent', 'attribute'));
        }
    }

    public function testANewBatchArrivesOnTheServerScheduleAndUnsoldOffersExpire(): void
    {
        $first = $this->forge()['offers'];
        $bought = $first[0]['id'];
        $this->ok($this->buy($bought));

        // Nobody looks for hours (the player is offline): the next look still sees exactly the current slot.
        $this->clock->advance('+7 hours');
        $later = $this->forge();
        self::assertSame('2026-12-08T15:00:00+00:00', $later['batchStartedAt']);
        self::assertCount(2, $later['offers']);
        self::assertEmpty(array_intersect(array_column($first, 'id'), array_column($later['offers'], 'id')));
        self::assertSame('storage', $this->where($bought)['location'], 'bought sets are kept');
        self::assertNull($this->db->fetchOne('SELECT id FROM equipment_sets WHERE id = ?', [$first[1]['id']]), 'unsold offer expired');

        // An expired offer cannot be bought.
        self::assertSame(404, $this->buy($first[1]['id'])->status());
    }

    public function testHigherLevelsUseTheConfiguredOfferCountsAndQualityOdds(): void
    {
        $this->config['balance']['forge']['quality_weights_by_level'][6] = ['common' => 0, 'good' => 0, 'excellent' => 1];
        $bob = $this->player('Bob');
        $this->setForgeLevel(6, 'Bob');
        $offers = $this->forge($bob)['offers'];
        self::assertCount($this->config['balance']['forge']['offers_by_level'][6], $offers);
        self::assertSame(['excellent'], array_values(array_unique(array_map(static fn (array $o): string => $o['quality']['id'], $offers))));
        foreach ($offers as $offer) {
            foreach ($offer['bonuses'] as $bonus) {
                self::assertGreaterThanOrEqual(9, $bonus['percent']);
                self::assertLessThanOrEqual(20, $bonus['percent']);
            }
        }
    }

    public function testAnUpgradeDuringABatchAddsTheMissingOffers(): void
    {
        $first = array_column($this->forge()['offers'], 'id');
        $this->setForgeLevel(3);
        $offers = array_column($this->forge()['offers'], 'id');
        self::assertCount($this->config['balance']['forge']['offers_by_level'][3], $offers);
        self::assertSame($first, array_slice($offers, 0, 2), 'existing offers are kept');
    }

    // ---------------------------------------------------------------- purchases

    public function testBuyingASetPaysOnceAndPutsTheWholeSetIntoStorage(): void
    {
        $offer = $this->forge()['offers'][0];
        $data = $this->ok($this->buy($offer['id']));

        self::assertSame(1000 - $offer['price'], $this->balance());
        self::assertSame(1000 - $offer['price'], $data['balance']);
        self::assertSame(['capacity' => 4, 'used' => 1, 'free' => 3], array_diff_key($data['storage'], ['sets' => 0]));
        self::assertSame($offer['id'], $data['storage']['sets'][0]['id'], 'the same set, with its own id');
        self::assertSame($offer['bonuses'], $data['storage']['sets'][0]['bonuses'], 'bonuses unchanged by the purchase');
        self::assertTrue($data['offers'][0]['sold']);
        self::assertSame('Already bought.', $data['offers'][0]['unavailableReason']);
        $ledger = $this->db->fetchOne("SELECT amount, reference_type, reference_id FROM school_ledger WHERE kind = 'equipment_purchase'");
        self::assertSame([-$offer['price'], 'equipment_set', $offer['id']], [(int) $ledger['amount'], $ledger['reference_type'], (int) $ledger['reference_id']]);

        // Buying it again changes nothing.
        $this->assertRefused('offer_sold', $this->buy($offer['id']));
        self::assertSame(1000 - $offer['price'], $this->balance());
        self::assertSame(1, (int) $this->db->fetchValue("SELECT count(*) FROM school_ledger WHERE kind = 'equipment_purchase'"));

        // Both offers of a batch can be bought.
        $this->ok($this->buy($this->forge()['offers'][1]['id']));
        self::assertSame(2, $this->stored());
    }

    public function testNotEnoughMoneyOrStorageRefusesThePurchase(): void
    {
        $offer = $this->forge()['offers'][0];
        $this->setBalance($offer['price'] - 1);
        self::assertSame('Not enough denarii.', $this->forge()['offers'][0]['unavailableReason']);
        $this->assertRefused('insufficient_funds', $this->buy($offer['id']));
        self::assertSame($offer['price'] - 1, $this->balance());

        $this->setBalance(10_000);
        $this->fillStorage(4);
        self::assertSame('The forge storage is full.', $this->forge()['offers'][0]['unavailableReason']);
        $this->assertRefused('storage_full', $this->buy($offer['id']));
        self::assertSame(10_000, $this->balance());
        self::assertSame('offer', $this->where($offer['id'])['location']);
    }

    public function testOffersArePerSchool(): void
    {
        $bob = $this->player('Bob');
        $offer = $this->forge()['offers'][0];
        self::assertSame(404, $this->buy($offer['id'], $bob)->status());
        self::assertSame(401, $this->newBrowser()->get('/api/forge')->status());
    }

    // ---------------------------------------------------------------- storage

    public function testStorageCapacityGrowsWithTheForgeAndKeepsEverySet(): void
    {
        $this->fillStorage(4);
        self::assertSame(['capacity' => 4, 'used' => 4, 'free' => 0], array_diff_key($this->forge()['storage'], ['sets' => 0]));
        $this->setForgeLevel(2);
        $storage = $this->forge()['storage'];
        self::assertSame(['capacity' => 6, 'used' => 4, 'free' => 2], array_diff_key($storage, ['sets' => 0]));
        self::assertCount(4, $storage['sets']);
        $this->setForgeLevel(10);
        self::assertSame(22, $this->forge()['storage']['capacity']);
        $this->ok($this->buy($this->forge()['offers'][0]['id']));
    }

    // ---------------------------------------------------------------- equipment

    public function testACompatibleSetIsEquippedAndLeavesStorage(): void
    {
        $felix = $this->gladiator();
        $set = $this->storedSet();
        $this->storedSet(GladiatorClass::Murmillo);

        $view = $this->data($this->alice, "/api/gladiators/{$felix}/equipment");
        self::assertNull($view['equipped']);
        self::assertSame([$set], array_column($view['compatible'], 'id'), 'only Secutor sets are offered');

        $data = $this->ok($this->equip($felix, $set));
        self::assertSame($set, $data['equipped']['id']);
        self::assertSame([], $data['compatible']);
        self::assertSame(['capacity' => 4, 'used' => 1, 'free' => 3], $data['storage']);
        self::assertSame(['location' => 'equipped', 'gladiator_id' => $felix], $this->where($set));

        $forge = $this->forge();
        self::assertSame(1, $forge['storage']['used'], 'worn sets take no slot');
        self::assertSame([['id' => $felix, 'name' => 'Felix']], array_column($forge['equipped'], 'gladiator'));

        // It stays after logging in again.
        $again = $this->newBrowser();
        $again->post('/login', ['login' => 'Alice', 'password' => 'correct horse battery']);
        self::assertSame($set, $this->data($again, "/api/gladiators/{$felix}/equipment")['equipped']['id']);
    }

    public function testAnIncompatibleOrUnavailableSetCannotBeEquipped(): void
    {
        $felix = $this->gladiator();
        $rex = $this->gladiator(name: 'Rex');
        $murmillo = $this->storedSet(GladiatorClass::Murmillo);
        $this->assertRefused('wrong_class', $this->equip($felix, $murmillo));
        self::assertSame('storage', $this->where($murmillo)['location']);

        $set = $this->storedSet();
        $this->ok($this->equip($felix, $set));
        $this->assertRefused('already_equipped', $this->equip($felix, $set));
        $this->assertRefused('set_not_in_storage', $this->equip($rex, $set), 'worn by another gladiator');
        self::assertSame($felix, $this->where($set)['gladiator_id']);

        $offer = $this->forge()['offers'][0]['id'];
        $this->assertRefused('set_not_in_storage', $this->equip($rex, $offer));

        // Other schools' sets and gladiators do not exist for this player.
        $this->player('Bob');
        $bobsSet = $this->storedSet(owner: 'Bob');
        $bobsGladiator = $this->gladiator(name: 'Bobby', owner: 'Bob');
        self::assertSame(404, $this->equip($rex, $bobsSet)->status());
        self::assertSame(404, $this->equip($bobsGladiator, $set)->status());
        self::assertSame(422, $this->alice->postJson("/api/gladiators/{$rex}/equipment", ['setId' => 'x'])->status());
    }

    public function testRemovingReturnsTheSetToStorageOnlyWhenThereIsAFreeSlot(): void
    {
        $felix = $this->gladiator();
        $set = $this->storedSet();
        $this->ok($this->equip($felix, $set));
        $this->fillStorage(4);

        $this->assertRefused('storage_full', $this->unequip($felix));
        self::assertSame(['location' => 'equipped', 'gladiator_id' => $felix], $this->where($set), 'still worn, not lost');

        $this->setForgeLevel(2);
        $data = $this->ok($this->unequip($felix));
        self::assertNull($data['equipped']);
        self::assertSame(['location' => 'storage', 'gladiator_id' => null], $this->where($set));
        self::assertSame(5, $this->stored());
        $this->assertRefused('not_equipped', $this->unequip($felix));
    }

    public function testReplacingSwapsBothSetsAtomicallyEvenWhenStorageIsFull(): void
    {
        $felix = $this->gladiator();
        $old = $this->storedSet(bonuses: ['strike_damage' => 3]);
        $this->ok($this->equip($felix, $old));
        $new = $this->storedSet(bonuses: ['strike_damage' => 9]);
        $this->fillStorage(3);
        self::assertSame(4, $this->stored(), 'full');

        $data = $this->ok($this->equip($felix, $new));
        self::assertSame($new, $data['equipped']['id']);
        self::assertSame([$old], array_column($data['compatible'], 'id'));
        self::assertSame(['location' => 'equipped', 'gladiator_id' => $felix], $this->where($new));
        self::assertSame(['location' => 'storage', 'gladiator_id' => null], $this->where($old));
        self::assertSame(4, $this->stored(), 'occupied slots unchanged');
        self::assertSame(9, $data['equipped']['bonuses'][0]['percent'], 'bonuses never change');
    }

    public function testTheDatabaseRejectsInvalidEquipmentStates(): void
    {
        $felix = $this->gladiator();
        $rex = $this->gladiator(name: 'Rex');
        $murmillo = $this->storedSet(GladiatorClass::Murmillo);
        $a = $this->storedSet();
        $b = $this->storedSet();
        $this->ok($this->equip($felix, $a));

        $invalid = [
            'incompatible class' => ["UPDATE equipment_sets SET location = 'equipped', gladiator_id = ? WHERE id = ?", [$rex, $murmillo]],
            'two sets on one gladiator' => ["UPDATE equipment_sets SET location = 'equipped', gladiator_id = ? WHERE id = ?", [$felix, $b]],
            'stored and equipped' => ["UPDATE equipment_sets SET location = 'storage' WHERE id = ?", [$a]],
            'equipped without a wearer' => ["UPDATE equipment_sets SET gladiator_id = NULL WHERE id = ?", [$a]],
        ];
        foreach ($invalid as $case => [$sql, $params]) {
            try {
                $this->db->execute($sql, $params);
                self::fail("accepted: {$case}");
            } catch (PDOException) {
                // expected
            }
        }
        self::assertSame(['location' => 'equipped', 'gladiator_id' => $felix], $this->where($a));
    }

    public function testReleasingAGladiatorReturnsItsSetOrIsRefused(): void
    {
        $felix = $this->gladiator();
        $rex = $this->gladiator(name: 'Rex');
        $this->ok($this->equip($felix, $this->storedSet()));
        $rexSet = $this->storedSet();
        $this->ok($this->equip($rex, $rexSet));
        $this->fillStorage(4);

        $this->assertRefused('storage_full', $this->alice->postJson("/api/gladiators/{$rex}/release"));
        self::assertSame('active', $this->db->fetchValue('SELECT status FROM gladiators WHERE id = ?', [$rex]));

        $this->setForgeLevel(2);
        self::assertContains($this->alice->postJson("/api/gladiators/{$rex}/release")->status(), [200, 204]);
        self::assertSame(['location' => 'storage', 'gladiator_id' => null], $this->where($rexSet));
    }

    // ---------------------------------------------------------------- combat

    public function testOnlyTheWornSetIsFrozenIntoTheBattleInputs(): void
    {
        $classes = array_map(static fn (GladiatorClass $c): string => $c->value, GladiatorClass::cases());
        $bob = $this->player('Bob');
        $a = $this->gladiator(name: 'Aulus');
        $b = $this->gladiator(GladiatorClass::Thraex, 'Brutus', 'Bob');
        $worn = $this->storedSet(bonuses: ['strike_damage' => 12, 'body_protection' => 8]);
        $this->ok($this->equip($a, $worn));
        $this->storedSet(GladiatorClass::Thraex, ['strike_damage' => 20], 'Bob'); // stored, not worn

        $request = $this->alice->postJson('/api/arena/requests', ['format' => '1x1', 'allowedClasses' => $classes])->decodedJson()['data']['id'];
        $bob->postJson("/api/arena/requests/{$request}/join");
        $this->alice->postJson("/api/arena/requests/{$request}/lineup", ['gladiatorId' => $a, 'strategy' => 'aggressive']);
        $bob->postJson("/api/arena/requests/{$request}/lineup", ['gladiatorId' => $b, 'strategy' => 'aggressive']);
        $this->alice->postJson("/api/arena/requests/{$request}/ready");
        self::assertSame(200, $bob->postJson("/api/arena/requests/{$request}/ready")->status());

        $battle = $this->db->fetchOne('SELECT inputs, log, seed FROM battles');
        $inputs = json_decode($battle['inputs'], true)['fighters'];
        // JSONB stores keys in its own order; the simulator reads them by name.
        self::assertEquals(['setId' => $worn, 'quality' => 'common', 'bonuses' => ['strike_damage' => 12, 'body_protection' => 8]], $inputs[0]['equipment']);
        self::assertArrayNotHasKey('equipment', $inputs[1], "Bob's stored set has no effect");
        $log = json_decode($battle['log'], true);
        self::assertEquals(['quality' => 'common', 'bonuses' => ['strike_damage' => 12, 'body_protection' => 8]], $log['fighters'][0]['equipment']);
        self::assertArrayNotHasKey('equipment', $log['fighters'][1]);
    }

    // ---------------------------------------------------------------- concurrency

    /**
     * @param list<array{string, string}> $jobs [action, target]
     * @return list<string> answers, sorted
     */
    private function inParallel(array $jobs): array
    {
        $userId = (int) $this->db->fetchValue("SELECT id FROM users WHERE username = 'Alice'");
        $startAt = sprintf('%.6F', microtime(true) + 1.5);
        $worker = dirname(__DIR__) . '/Support/forge-worker.php';
        $processes = [];
        foreach ($jobs as $i => [$action, $target]) {
            $command = [PHP_BINARY, $worker, (string) $userId, $action, $target, '2026-12-08 10:00:00', $startAt];
            $processes[$i] = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
        }
        $answers = [];
        foreach ($processes as $i => $process) {
            $answers[] = trim(stream_get_contents($pipes[$i][1])) . trim(stream_get_contents($pipes[$i][2]));
            proc_close($process);
        }
        sort($answers);

        return $answers;
    }

    public function testParallelPurchasesOfOneOfferPayOnce(): void
    {
        $offer = $this->forge()['offers'][0];
        self::assertSame(['offer_sold', 'offer_sold', 'offer_sold', 'ok'], $this->inParallel(array_fill(0, 4, ['buy', (string) $offer['id']])));
        self::assertSame(1000 - $offer['price'], $this->balance());
        self::assertSame(1, $this->stored());
        self::assertSame(1, (int) $this->db->fetchValue("SELECT count(*) FROM school_ledger WHERE kind = 'equipment_purchase'"), 'paid once');
    }

    public function testParallelPurchasesCannotOverfillStorage(): void
    {
        $this->setForgeLevel(3); // 4 offers, 8 slots
        $this->fillStorage(7);
        $offers = array_column($this->forge()['offers'], 'id');
        $answers = $this->inParallel(array_map(static fn (int $id): array => ['buy', (string) $id], $offers));
        self::assertSame(['ok', 'storage_full', 'storage_full', 'storage_full'], $answers);
        self::assertSame(8, $this->stored());
    }

    public function testOneSetCannotBeEquippedByTwoGladiatorsAtOnce(): void
    {
        $set = $this->storedSet();
        $gladiators = array_map(fn (string $n): int => $this->gladiator(name: $n), ['A', 'B', 'C', 'D', 'E', 'F']);
        $answers = $this->inParallel(array_map(static fn (int $g): array => ['equip', "{$g}:{$set}"], $gladiators));
        self::assertSame(['ok', 'set_not_in_storage', 'set_not_in_storage', 'set_not_in_storage', 'set_not_in_storage', 'set_not_in_storage'], $answers);
        self::assertSame(1, (int) $this->db->fetchValue("SELECT count(*) FROM equipment_sets WHERE location = 'equipped'"));
    }
}
