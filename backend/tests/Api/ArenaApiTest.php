<?php

declare(strict_types=1);

namespace Tests\Api;

use App\Domain\Gladiators\GladiatorClass;
use App\Domain\Gladiators\Traits;
use App\Repositories\GladiatorRepository;
use Tests\Support\ApiTestCase;
use Tests\Support\Browser;

final class ArenaApiTest extends ApiTestCase
{
    private const array ALL = ['murmillo', 'secutor', 'dimachaerus', 'thraex', 'hoplomachus', 'retiarius'];

    private Browser $alice;
    private Browser $bob;

    protected function setUp(): void
    {
        parent::setUp();
        $this->alice = $this->player('Alice');
        $this->bob = $this->player('Bob');
    }

    private function gladiator(string $owner, GladiatorClass $class = GladiatorClass::Secutor, ?int $health = null, string $name = 'Felix'): int
    {
        $repository = new GladiatorRepository($this->db);
        $id = $repository->create($this->schoolId($owner), $name, $class, new Traits(61, 37, 83, 29), 100)->id;
        if ($health !== null) {
            $repository->updateHealth($id, $health, $this->clock->now());
        }

        return $id;
    }

    /**
     * @param list<string> $classes
     */
    private function createRequest(Browser $player, array $classes = self::ALL, string $format = '1x1'): int
    {
        $response = $player->postJson('/api/arena/requests', ['format' => $format, 'allowedClasses' => $classes]);
        self::assertSame(201, $response->status(), $response->body());

        return $response->decodedJson()['data']['id'];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function ok(Browser $player, string $uri, array $body = []): array
    {
        $response = $player->postJson($uri, $body);
        self::assertSame(200, $response->status(), $response->body());

        return $response->decodedJson()['data'];
    }

    private function assertRule(string $code, Browser $player, string $uri, array $body = []): void
    {
        $response = $player->postJson($uri, $body);
        self::assertSame(409, $response->status(), $response->body());
        self::assertSame($code, $response->decodedJson()['error']['code']);
    }

    /**
     * Alice creates, Bob joins, both pick a gladiator. Returns [requestId, aliceGladiator, bobGladiator].
     *
     * @return array{int, int, int}
     */
    private function matchedRequest(): array
    {
        $request = $this->createRequest($this->alice);
        $this->ok($this->bob, "/api/arena/requests/{$request}/join");
        $aliceGladiator = $this->gladiator('Alice', GladiatorClass::Murmillo, name: 'Aulus');
        $bobGladiator = $this->gladiator('Bob', GladiatorClass::Retiarius, name: 'Brutus');
        $this->ok($this->alice, "/api/arena/requests/{$request}/lineup", ['gladiatorId' => $aliceGladiator, 'strategy' => 'defensive']);
        $this->ok($this->bob, "/api/arena/requests/{$request}/lineup", ['gladiatorId' => $bobGladiator, 'strategy' => 'aggressive']);

        return [$request, $aliceGladiator, $bobGladiator];
    }

    public function testOverviewListsFormatsStrategiesAndRewards(): void
    {
        $data = $this->data($this->alice, '/api/arena');
        self::assertSame(['1x1', '2x2'], $data['formats']);
        self::assertSame([], $data['upcomingFormats']);
        self::assertSame(['aggressive', 'balanced', 'defensive'], array_column($data['strategies'], 'id'));
        self::assertSame(self::ALL, array_column($data['classes'], 'id'));
        self::assertSame(['win' => 150, 'draw' => 50, 'loss' => 0], $data['rewards']);
        self::assertSame([], $data['joinable']);
        self::assertSame([], $data['mine']);
        self::assertSame([], $data['battles']);
    }

    public function testCreateValidatesFormatAndClasses(): void
    {
        foreach ([
            ['format' => '3x3', 'allowedClasses' => ['thraex']],
            ['format' => '1x1', 'allowedClasses' => []],
            ['format' => '1x1', 'allowedClasses' => ['gladiator']],
            ['format' => '1x1'],
        ] as $body) {
            self::assertSame(422, $this->alice->postJson('/api/arena/requests', $body)->status(), json_encode($body));
        }
        self::assertSame(0, (int) $this->db->fetchValue('SELECT count(*) FROM arena_requests'));
    }

    public function testRequestIsListedForOthersUntilSomeoneJoins(): void
    {
        $request = $this->createRequest($this->alice, ['thraex', 'secutor', 'thraex']);

        $mine = $this->data($this->alice, '/api/arena')['mine'];
        self::assertSame('creator', $mine[0]['role']);
        self::assertSame(['thraex', 'secutor'], array_column($mine[0]['allowedClasses'], 'id'));
        self::assertSame([], $this->data($this->alice, '/api/arena')['joinable']);

        $joinable = $this->data($this->bob, '/api/arena')['joinable'];
        self::assertSame([$request], array_column($joinable, 'id'));
        self::assertSame('Alice', $joinable[0]['creator']);
        self::assertSame('visitor', $this->data($this->bob, "/api/arena/requests/{$request}")['role']);

        $this->assertRule('own_request', $this->alice, "/api/arena/requests/{$request}/join");
        $joined = $this->ok($this->bob, "/api/arena/requests/{$request}/join");
        self::assertSame('joiner', $joined['role']);
        self::assertSame('Bob', $joined['joiner']);
        $this->assertRule('already_joined', $this->bob, "/api/arena/requests/{$request}/join");

        $carol = $this->player('Carol');
        self::assertSame([], $this->data($carol, '/api/arena')['joinable']);
        self::assertSame(404, $carol->get("/api/arena/requests/{$request}")->status());
        self::assertSame(404, $carol->postJson("/api/arena/requests/{$request}/join")->status());
    }

    public function testLineupsComeAfterJoiningAndRespectTheRequest(): void
    {
        $request = $this->createRequest($this->alice, ['secutor']);
        $secutor = $this->gladiator('Alice');
        $this->assertRule('waiting_for_opponent', $this->alice, "/api/arena/requests/{$request}/lineup", ['gladiatorId' => $secutor, 'strategy' => 'balanced']);

        $this->ok($this->bob, "/api/arena/requests/{$request}/join");
        $thraex = $this->gladiator('Alice', GladiatorClass::Thraex);
        $this->assertRule('class_not_allowed', $this->alice, "/api/arena/requests/{$request}/lineup", ['gladiatorId' => $thraex, 'strategy' => 'balanced']);

        $exhausted = $this->gladiator('Alice', health: 0);
        $this->assertRule('gladiator_exhausted', $this->alice, "/api/arena/requests/{$request}/lineup", ['gladiatorId' => $exhausted, 'strategy' => 'balanced']);

        $bobs = $this->gladiator('Bob');
        self::assertSame(404, $this->alice->postJson("/api/arena/requests/{$request}/lineup", ['gladiatorId' => $bobs, 'strategy' => 'balanced'])->status());
        self::assertSame(422, $this->alice->postJson("/api/arena/requests/{$request}/lineup", ['gladiatorId' => $secutor, 'strategy' => 'reckless'])->status());
        self::assertSame(422, $this->alice->postJson("/api/arena/requests/{$request}/lineup", ['gladiatorId' => (string) $secutor, 'strategy' => 'balanced'])->status());

        $view = $this->ok($this->alice, "/api/arena/requests/{$request}/lineup", ['gladiatorId' => $secutor, 'strategy' => 'balanced']);
        self::assertSame($secutor, $view['sides'][0]['lineup'][0]['gladiator']['id']);
        self::assertSame('balanced', $view['sides'][0]['lineup'][0]['strategy']['id']);

        // A gladiator stands in one open request at a time.
        $other = $this->createRequest($this->bob, ['secutor']);
        $carol = $this->player('Carol');
        $this->ok($this->alice, "/api/arena/requests/{$other}/join");
        $this->assertRule('gladiator_busy', $this->alice, "/api/arena/requests/{$other}/lineup", ['gladiatorId' => $secutor, 'strategy' => 'balanced']);
        self::assertSame(404, $carol->postJson("/api/arena/requests/{$other}/lineup", ['gladiatorId' => $secutor, 'strategy' => 'balanced'])->status());
    }

    public function testOpponentSeesTheGladiatorButNotItsStrategyOrTraits(): void
    {
        [$request] = $this->matchedRequest();
        $view = $this->data($this->bob, "/api/arena/requests/{$request}");

        $opponent = $view['sides'][0];
        self::assertFalse($opponent['mine']);
        self::assertSame('Aulus', $opponent['lineup'][0]['gladiator']['name']);
        self::assertSame('murmillo', $opponent['lineup'][0]['gladiator']['class']['id']);
        self::assertSame(['current' => 100, 'max' => 100], $opponent['lineup'][0]['gladiator']['health']);
        self::assertNull($opponent['lineup'][0]['strategy']);
        self::assertArrayNotHasKey('traits', $opponent['lineup'][0]['gladiator']);
        self::assertSame('aggressive', $view['sides'][1]['lineup'][0]['strategy']['id']);
        self::assertStringNotContainsString('"strength":61', json_encode($view));
    }

    public function testAnyLineupChangeClearsBothReadyFlags(): void
    {
        [$request, $aliceGladiator] = $this->matchedRequest();

        $first = $this->ok($this->alice, "/api/arena/requests/{$request}/ready");
        self::assertNull($first['battleId']);
        self::assertTrue($first['request']['sides'][0]['ready']);
        self::assertFalse($first['request']['sides'][1]['ready']);

        // Bob changes strategy: Alice must confirm again.
        $this->ok($this->bob, "/api/arena/requests/{$request}/lineup", ['gladiatorId' => $this->gladiator('Bob'), 'strategy' => 'balanced']);
        $view = $this->data($this->alice, "/api/arena/requests/{$request}");
        self::assertFalse($view['sides'][0]['ready']);

        self::assertNull($this->ok($this->bob, "/api/arena/requests/{$request}/ready")['battleId']);
        $this->ok($this->alice, "/api/arena/requests/{$request}/lineup", ['gladiatorId' => $aliceGladiator, 'strategy' => 'aggressive']);
        self::assertFalse($this->data($this->bob, "/api/arena/requests/{$request}")['sides'][1]['ready']);
    }

    public function testReadyNeedsBothLineups(): void
    {
        $request = $this->createRequest($this->alice);
        $this->assertRule('lineups_incomplete', $this->alice, "/api/arena/requests/{$request}/ready");
        $this->ok($this->bob, "/api/arena/requests/{$request}/join");
        $this->ok($this->alice, "/api/arena/requests/{$request}/lineup", ['gladiatorId' => $this->gladiator('Alice'), 'strategy' => 'balanced']);
        $this->assertRule('lineups_incomplete', $this->alice, "/api/arena/requests/{$request}/ready");
    }

    public function testSecondConfirmationRunsTheBattleAndSettlesEverything(): void
    {
        [$request, $aliceGladiator, $bobGladiator] = $this->matchedRequest();
        $this->ok($this->alice, "/api/arena/requests/{$request}/ready");
        $result = $this->ok($this->bob, "/api/arena/requests/{$request}/ready");

        $battleId = $result['battleId'];
        self::assertIsInt($battleId);
        self::assertSame('fought', $result['request']['status']);
        self::assertSame($battleId, $result['request']['battleId']);

        $battle = $this->data($this->alice, "/api/battles/{$battleId}");
        self::assertSame($battle['log'], $this->data($this->bob, "/api/battles/{$battleId}")['log']);
        self::assertSame(404, $this->player('Carol')->get("/api/battles/{$battleId}")->status());

        self::assertSame(0, $battle['viewerSide']);
        self::assertSame(['Alice', 'Bob'], array_column($battle['sides'], 'school'));
        self::assertSame('defensive', $battle['sides'][0]['fighters'][0]['strategy']['id']);
        self::assertNull($battle['sides'][1]['fighters'][0]['strategy']);
        self::assertSame(1, $battle['log']['schemaVersion']);
        self::assertSame('end', $battle['log']['events'][array_key_last($battle['log']['events'])]['type']);
        $json = json_encode($battle);
        foreach (['"strength"', '"agility"', '"accuracy"', '"endurance"', '"seed"', '"inputs"'] as $secret) {
            self::assertStringNotContainsString($secret, $json);
        }

        // Results and rewards match the outcome; health is written back.
        $rewards = ['win' => 150, 'draw' => 50, 'loss' => 0];
        foreach ($battle['sides'] as $side) {
            $expected = $battle['outcome'] === 'draw' ? 'draw' : ($battle['winnerSide'] === $side['side'] ? 'win' : 'loss');
            self::assertSame($expected, $side['result']);
            self::assertSame($rewards[$expected], $side['reward']);
            self::assertSame(100, $side['fighters'][0]['health']['before']);
        }
        $healthAfter = array_map(static fn (array $side): int => $side['fighters'][0]['health']['after'], $battle['sides']);
        self::assertSame($healthAfter[0], (int) $this->db->fetchValue('SELECT current_health FROM gladiators WHERE id = ?', [$aliceGladiator]));
        self::assertSame($healthAfter[1], (int) $this->db->fetchValue('SELECT current_health FROM gladiators WHERE id = ?', [$bobGladiator]));

        foreach (['Alice' => 0, 'Bob' => 1] as $name => $side) {
            $reward = $battle['sides'][$side]['reward'];
            self::assertSame(1000 + $reward, (int) $this->db->fetchValue('SELECT balance FROM schools WHERE id = ?', [$this->schoolId($name)]));
            self::assertSame($reward > 0 ? 1 : 0, (int) $this->db->fetchValue(
                "SELECT count(*) FROM school_ledger WHERE school_id = ? AND kind = 'arena_reward' AND reference_id = ?",
                [$this->schoolId($name), $battleId],
            ));
        }

        // The request is closed, its lineups are freed, and the battle shows in both histories.
        self::assertSame(0, (int) $this->db->fetchValue('SELECT count(*) FROM arena_entries'));
        $this->assertRule('request_closed', $this->alice, "/api/arena/requests/{$request}/ready");
        $history = $this->data($this->bob, '/api/arena')['battles'];
        self::assertSame([$battleId], array_column($history, 'id'));
        self::assertSame('Alice', $history[0]['opponent']);
        self::assertSame('Aulus', $history[0]['opponentGladiator']);
        self::assertSame([], $this->data($this->bob, '/api/arena')['mine']);
    }

    public function testCurrentHealthCarriesIntoTheBattle(): void
    {
        $request = $this->createRequest($this->alice);
        $this->ok($this->bob, "/api/arena/requests/{$request}/join");
        $weak = $this->gladiator('Alice', health: 1);
        $this->ok($this->alice, "/api/arena/requests/{$request}/lineup", ['gladiatorId' => $weak, 'strategy' => 'balanced']);
        $this->ok($this->bob, "/api/arena/requests/{$request}/lineup", ['gladiatorId' => $this->gladiator('Bob'), 'strategy' => 'balanced']);
        $this->ok($this->alice, "/api/arena/requests/{$request}/ready");
        $battleId = $this->ok($this->bob, "/api/arena/requests/{$request}/ready")['battleId'];

        $battle = $this->data($this->alice, "/api/battles/{$battleId}");
        self::assertSame(1, $battle['log']['fighters'][0]['health']);
        self::assertSame(1, $battle['sides'][0]['fighters'][0]['health']['before']);
    }

    public function testJoinerLeavesAndTheRequestReopens(): void
    {
        [$request] = $this->matchedRequest();
        $this->ok($this->alice, "/api/arena/requests/{$request}/ready");
        $this->assertRule('creator_cannot_leave', $this->alice, "/api/arena/requests/{$request}/leave");

        $this->ok($this->bob, "/api/arena/requests/{$request}/leave");
        $view = $this->data($this->alice, "/api/arena/requests/{$request}");
        self::assertNull($view['joiner']);
        self::assertNull($view['sides'][1]['lineup']);
        self::assertFalse($view['sides'][0]['ready']);
        self::assertSame([$request], array_column($this->data($this->bob, '/api/arena')['joinable'], 'id'));
    }

    public function testOnlyTheCreatorCancelsAndThatFreesTheGladiators(): void
    {
        [$request, $aliceGladiator] = $this->matchedRequest();
        $this->assertRule('only_creator_can_cancel', $this->bob, "/api/arena/requests/{$request}/cancel");
        $this->assertRule('gladiator_in_arena', $this->alice, "/api/gladiators/{$aliceGladiator}/release");

        $this->ok($this->alice, "/api/arena/requests/{$request}/cancel");
        self::assertSame('cancelled', $this->db->fetchValue('SELECT status FROM arena_requests WHERE id = ?', [$request]));
        self::assertSame(0, (int) $this->db->fetchValue('SELECT count(*) FROM arena_entries'));
        $this->assertRule('request_closed', $this->bob, "/api/arena/requests/{$request}/ready");
        self::assertSame('cancelled', $this->data($this->bob, "/api/arena/requests/{$request}")['status']);
        self::assertSame(200, $this->alice->postJson("/api/gladiators/{$aliceGladiator}/release")->status());
    }

    public function testHealthRecoversNaturallyOverTime(): void
    {
        $id = $this->gladiator('Alice', health: 20);
        self::assertSame(20, $this->data($this->alice, "/api/gladiators/{$id}")['health']['current']);
        $this->clock->advance('+2 hours +59 minutes');
        self::assertSame(49, $this->data($this->alice, "/api/gladiators/{$id}")['health']['current']);
        $this->clock->advance('+1 day');
        self::assertSame(100, $this->data($this->alice, '/api/gladiators')[0]['health']['current']);
    }

    public function testGuestsCannotUseTheArena(): void
    {
        $guest = $this->newBrowser();
        self::assertSame(401, $guest->get('/api/arena')->status());
        self::assertSame(401, $guest->get('/api/battles/1')->status());
    }

    public function testTwoByTwoLineupsBattleAndSettlement(): void
    {
        $request = $this->createRequest($this->alice, self::ALL, '2x2');
        $this->ok($this->bob, "/api/arena/requests/{$request}/join");
        $a1 = $this->gladiator('Alice', GladiatorClass::Murmillo, name: 'Aulus');
        $a2 = $this->gladiator('Alice', GladiatorClass::Retiarius, name: 'Albus');
        $b1 = $this->gladiator('Bob', GladiatorClass::Secutor, name: 'Brutus');
        $b2 = $this->gladiator('Bob', GladiatorClass::Thraex, name: 'Balbus');
        $member = static fn (int $id, string $strategy = 'balanced'): array => ['gladiatorId' => $id, 'strategy' => $strategy];

        // The lineup must have exactly two different gladiators of the school.
        $this->assertRule('lineup_size', $this->alice, "/api/arena/requests/{$request}/lineup", ['gladiatorId' => $a1, 'strategy' => 'balanced']);
        self::assertSame(422, $this->alice->postJson("/api/arena/requests/{$request}/lineup", ['fighters' => [$member($a1), $member($a1)]])->status());
        self::assertSame(404, $this->alice->postJson("/api/arena/requests/{$request}/lineup", ['fighters' => [$member($a1), $member($b1)]])->status());
        $this->assertRule('lineups_incomplete', $this->alice, "/api/arena/requests/{$request}/ready");

        $view = $this->ok($this->alice, "/api/arena/requests/{$request}/lineup", ['fighters' => [$member($a1, 'defensive'), $member($a2)]]);
        self::assertSame(2, $view['teamSize']);
        self::assertSame(['Aulus', 'Albus'], array_map(static fn (array $m): string => $m['gladiator']['name'], $view['sides'][0]['lineup']));
        self::assertSame('defensive', $view['sides'][0]['lineup'][0]['strategy']['id']);
        $this->ok($this->bob, "/api/arena/requests/{$request}/lineup", ['fighters' => [$member($b1), $member($b2, 'aggressive')]]);
        self::assertNull($this->data($this->alice, "/api/arena/requests/{$request}")['sides'][1]['lineup'][1]['strategy']);

        $this->ok($this->alice, "/api/arena/requests/{$request}/ready");
        $battleId = $this->ok($this->bob, "/api/arena/requests/{$request}/ready")['battleId'];
        $battle = $this->data($this->alice, "/api/battles/{$battleId}");

        // Four fighters in the log, two per side; each school's reward is paid once.
        self::assertSame('2x2', $battle['format']);
        self::assertSame([0, 1, 0, 1], array_column($battle['log']['fighters'], 'side'));
        self::assertSame([$a1, $b1, $a2, $b2], array_column($battle['log']['fighters'], 'gladiatorId'));
        $rewards = ['win' => 150, 'draw' => 50, 'loss' => 0];
        foreach ($battle['sides'] as $side) {
            self::assertCount(2, $side['fighters']);
            self::assertSame($rewards[$side['result']], $side['reward']);
            foreach ($side['fighters'] as $fighter) {
                self::assertSame($fighter['health']['after'], (int) $this->db->fetchValue(
                    'SELECT current_health FROM gladiators WHERE id = ?', [$fighter['gladiator']['id']]));
            }
        }
        foreach (['Alice' => 0, 'Bob' => 1] as $name => $side) {
            self::assertSame(1000 + $battle['sides'][$side]['reward'], (int) $this->db->fetchValue('SELECT balance FROM schools WHERE id = ?', [$this->schoolId($name)]));
        }
        self::assertNull($battle['sides'][1]['fighters'][0]['strategy']);
        $history = $this->data($this->bob, '/api/arena')['battles'];
        self::assertSame('Aulus & Albus', $history[0]['opponentGladiator']);
        self::assertSame('Brutus & Balbus', $history[0]['gladiator']);
        self::assertSame('2x2', $history[0]['format']);
    }
}
