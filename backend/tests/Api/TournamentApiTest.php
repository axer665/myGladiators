<?php

declare(strict_types=1);

namespace Tests\Api;

use App\Core\Clock;
use App\Core\Database;
use App\Domain\Combat\Strategy;
use App\Domain\Gladiators\GladiatorClass;
use App\Domain\Gladiators\HealthRecovery;
use App\Domain\Gladiators\Traits;
use App\Repositories\GladiatorRepository;
use App\Repositories\SchoolRepository;
use App\Repositories\TournamentRepository;
use App\Services\Tournaments\TournamentService;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ApiTestCase;
use Tests\Support\Browser;

/**
 * Tournaments end to end against the test database: registration and locking over HTTP, group formation and rounds
 * through TournamentService::tick() with a controlled clock (the same call the scheduler makes).
 */
final class TournamentApiTest extends ApiTestCase
{
    private const array CLASSES = [GladiatorClass::Murmillo, GladiatorClass::Secutor, GladiatorClass::Thraex, GladiatorClass::Retiarius];

    private int $schools = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock->set('2026-12-08 12:05:00'); // Registration of the 12:00 cycle is open.
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param array{winner?: int|null, runner_up?: int|null} $rewards
     */
    private function service(array $rewards = []): TournamentService
    {
        $config = $this->config;
        $config['balance']['tournaments']['rewards'] = [...$config['balance']['tournaments']['rewards'], ...$rewards];
        $container = (require dirname(__DIR__, 2) . '/bootstrap/services.php')($config);
        $container->instance(Database::class, $this->db);
        $container->instance(Clock::class, $this->clock);

        return $container->get(TournamentService::class);
    }

    private function repository(): TournamentRepository
    {
        return new TournamentRepository($this->db);
    }

    /**
     * A school created directly in the database (much faster than registering hundreds of players over HTTP).
     *
     * @return array{user: int, school: int, gladiators: list<int>}
     */
    private function school(int $gladiators = 4): array
    {
        $n = ++$this->schools;
        $user = (int) $this->db->fetchValue(
            'INSERT INTO users (username, username_normalized, email, password_hash) VALUES (?, ?, ?, ?) RETURNING id',
            ["school_{$n}", "school_{$n}", "school{$n}@example.com", 'not-a-hash'],
        );
        $school = (new SchoolRepository($this->db))->createForUser($user, 1000)->id;

        return ['user' => $user, 'school' => $school, 'gladiators' => $this->gladiators($school, $gladiators)];
    }

    /**
     * @return list<int>
     */
    private function gladiators(int $schoolId, int $count): array
    {
        $repository = new GladiatorRepository($this->db);
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $traits = new Traits(40 + ($schoolId * 7 + $i * 13) % 40, 50, 45 + ($schoolId + $i) % 30, 55);
            $ids[] = $repository->create($schoolId, "G{$schoolId}x{$i}", self::CLASSES[$i % 4], $traits, 100)->id;
        }

        return $ids;
    }

    /**
     * Registers $count fresh schools, one second apart.
     *
     * @return list<array{user: int, school: int, gladiators: list<int>}>
     */
    private function registerSchools(TournamentService $service, int $count): array
    {
        $schools = [];
        for ($i = 0; $i < $count; $i++) {
            $school = $this->school();
            $service->register($school['user'], $school['gladiators']);
            $schools[] = $school;
            $this->clock->advance('+1 second');
        }

        return $schools;
    }

    private function rows(string $sql, array $params = []): int
    {
        return (int) $this->db->fetchValue($sql, $params);
    }

    private function locked(int $gladiatorId): bool
    {
        return $this->repository()->lockingRegistration($gladiatorId) !== null;
    }

    private function registrationOf(int $schoolId): array
    {
        return $this->db->fetchOne(
            "SELECT * FROM tournament_registrations WHERE school_id = ? AND status <> 'cancelled' ORDER BY id DESC LIMIT 1",
            [$schoolId],
        );
    }

    private function playerWithGladiators(string $name, int $count = 4, int $health = 100): array
    {
        $browser = $this->player($name);
        $ids = $this->gladiators($this->schoolId($name), $count);
        if ($health !== 100) {
            foreach ($ids as $id) {
                (new GladiatorRepository($this->db))->updateHealth($id, $health, $this->clock->now());
            }
        }

        return [$browser, $ids];
    }

    private function assertRule(string $code, Browser $player, string $uri, array $body = []): void
    {
        $response = $player->postJson($uri, $body);
        self::assertSame(409, $response->status(), $response->body());
        self::assertSame($code, $response->decodedJson()['error']['code']);
    }

    private function selectFor(TournamentService $service, array $school, int $gladiatorId, Strategy $strategy = Strategy::Balanced): void
    {
        $service->select($school['user'], $gladiatorId, $strategy);
    }

    /** Plays a whole 8-player tournament; every player sends its first gladiator whenever it can. */
    private function playThrough(TournamentService $service, array $schools): void
    {
        $this->clock->set('2026-12-08 12:30:00');
        $service->tick();
        foreach ([1 => '12:31', 2 => '12:56', 3 => '13:21'] as $round => $prep) {
            $this->clock->set("2026-12-08 {$prep}:00");
            foreach ($schools as $school) {
                $registration = $this->registrationOf($school['school']);
                if ($this->repository()->matchOf((int) $registration['id'], $round) !== null) {
                    $this->selectFor($service, $school, $school['gladiators'][0]);
                }
            }
            $this->clock->set('2026-12-08 ' . [1 => '12:45', 2 => '13:10', 3 => '13:30'][$round] . ':00');
            $service->tick();
        }
    }

    // ---------------------------------------------------------------- registration and locking

    public function testRegistrationWithExactlyFourGladiatorsLocksAllFour(): void
    {
        [$alice, $ids] = $this->playerWithGladiators('Alice', 5);
        $response = $alice->postJson('/api/tournaments/registration', ['gladiatorIds' => array_slice($ids, 0, 4)]);
        self::assertSame(200, $response->status(), $response->body());
        $data = $response->decodedJson()['data'];

        self::assertSame('registered', $data['registration']['status']);
        self::assertCount(4, $data['roster']);
        self::assertTrue($data['roster'][0]['locked']);
        self::assertSame(1, $data['cycle']['registered']);
        self::assertSame(['00:00', '04:00', '08:00', '12:00', '16:00', '20:00'], $data['schedule']['dailyStarts']);
        foreach (array_slice($ids, 0, 4) as $id) {
            self::assertTrue($this->locked($id), 'all four are locked, not just one');
        }
        self::assertFalse($this->locked($ids[4]));

        // Locked on the server: no ordinary arena lineup, no release.
        $request = $alice->postJson('/api/arena/requests', ['format' => '1x1', 'allowedClasses' => ['murmillo', 'secutor', 'thraex', 'retiarius']]);
        $requestId = $request->decodedJson()['data']['id'];
        $bob = $this->player('Bob');
        $bob->postJson("/api/arena/requests/{$requestId}/join");
        $this->assertRule('gladiator_in_tournament', $alice, "/api/arena/requests/{$requestId}/lineup", ['gladiatorId' => $ids[0], 'strategy' => 'balanced']);
        $this->assertRule('gladiator_in_tournament', $alice, "/api/gladiators/{$ids[1]}/release");
        self::assertSame(200, $alice->postJson("/api/arena/requests/{$requestId}/lineup", ['gladiatorId' => $ids[4], 'strategy' => 'balanced'])->status());

        // The database refuses a second lock on the same gladiator even without the service's checks.
        $other = $this->repository()->createRegistration(new DateTimeImmutable('2026-12-08 12:00:00+00:00'), $this->schoolId('Bob'), $this->clock->now());
        $this->expectException(\PDOException::class);
        $this->repository()->addToRoster($other, 0, $ids[0]);
    }

    public function testRegistrationNeedsExactlyFourDifferentGladiators(): void
    {
        [$alice, $ids] = $this->playerWithGladiators('Alice', 5);
        foreach ([array_slice($ids, 0, 3), $ids, [$ids[0], $ids[0], $ids[1], $ids[2]], []] as $choice) {
            $response = $alice->postJson('/api/tournaments/registration', ['gladiatorIds' => $choice]);
            self::assertSame(422, $response->status(), $response->body());
        }
        self::assertSame(0, $this->rows('SELECT count(*) FROM tournament_registrations'));
        self::assertSame(0, $this->rows('SELECT count(*) FROM tournament_roster'));
    }

    public function testRegistrationNeedsFourAvailableGladiators(): void
    {
        [$alice, $ids] = $this->playerWithGladiators('Alice', 3);
        $this->assertRule('not_enough_gladiators', $alice, '/api/tournaments/registration', ['gladiatorIds' => [...$ids, 999]]);

        [$bob, $bobIds] = $this->playerWithGladiators('Bob', 4);
        (new GladiatorRepository($this->db))->updateHealth($bobIds[2], 0, $this->clock->now());
        $this->assertRule('gladiator_exhausted', $bob, '/api/tournaments/registration', ['gladiatorIds' => $bobIds]);

        // A gladiator waiting in an ordinary arena request cannot be registered either.
        [$carol, $carolIds] = $this->playerWithGladiators('Carol', 4);
        $request = $carol->postJson('/api/arena/requests', ['format' => '1x1', 'allowedClasses' => ['murmillo', 'secutor', 'thraex', 'retiarius']]);
        $requestId = $request->decodedJson()['data']['id'];
        $bob->postJson("/api/arena/requests/{$requestId}/join");
        $carol->postJson("/api/arena/requests/{$requestId}/lineup", ['gladiatorId' => $carolIds[0], 'strategy' => 'balanced']);
        $this->assertRule('gladiator_busy', $carol, '/api/tournaments/registration', ['gladiatorIds' => $carolIds]);

        // Someone else's gladiator is not found.
        $this->assertRule('not_enough_gladiators', $alice, '/api/tournaments/registration', ['gladiatorIds' => [...$ids, $carolIds[1]]]);
        $response = $bob->postJson('/api/tournaments/registration', ['gladiatorIds' => [$bobIds[0], $bobIds[1], $bobIds[3], $carolIds[1]]]);
        self::assertSame(404, $response->status());
        self::assertSame(0, $this->rows('SELECT count(*) FROM tournament_registrations'));
    }

    public function testASchoolRegistersOncePerCycle(): void
    {
        [$alice, $ids] = $this->playerWithGladiators('Alice', 8);
        self::assertSame(200, $alice->postJson('/api/tournaments/registration', ['gladiatorIds' => array_slice($ids, 0, 4)])->status());
        $this->assertRule('already_registered', $alice, '/api/tournaments/registration', ['gladiatorIds' => array_slice($ids, 4, 4)]);
        $this->assertRule('already_registered', $alice, '/api/tournaments/registration', ['gladiatorIds' => array_slice($ids, 0, 4)]);
        self::assertSame(1, $this->rows('SELECT count(*) FROM tournament_registrations'));

        // The partial unique index backs this up in the database.
        $this->expectException(\PDOException::class);
        $this->repository()->createRegistration(new DateTimeImmutable('2026-12-08 12:00:00+00:00'), $this->schoolId('Alice'), $this->clock->now());
    }

    public function testCancellingBeforeTheDeadlineUnlocksTheGladiators(): void
    {
        [$alice, $ids] = $this->playerWithGladiators('Alice', 4);
        $alice->postJson('/api/tournaments/registration', ['gladiatorIds' => $ids]);
        $data = $alice->postJson('/api/tournaments/registration/cancel')->decodedJson()['data'];
        self::assertNull($data['registration']);
        self::assertSame(0, $data['cycle']['registered']);
        foreach ($ids as $id) {
            self::assertFalse($this->locked($id));
        }
        // Registering again in the same cycle is allowed after a cancellation.
        self::assertSame(200, $alice->postJson('/api/tournaments/registration', ['gladiatorIds' => $ids])->status());

        // After registration closes there is no cancelling and no registering.
        $this->clock->set('2026-12-08 12:30:00');
        $this->assertRule('registration_closed', $alice, '/api/tournaments/registration/cancel');
        [$bob, $bobIds] = $this->playerWithGladiators('Bob', 4);
        $this->assertRule('registration_closed', $bob, '/api/tournaments/registration', ['gladiatorIds' => $bobIds]);
    }

    // ---------------------------------------------------------------- group formation

    /**
     * @return array<string, array{int, int, int}>
     */
    public static function distributions(): array
    {
        return [
            '8 players' => [8, 1, 0],
            '16 players' => [16, 2, 0],
            '200 players' => [200, 25, 0],
            '205 players' => [205, 25, 5],
            '5 players' => [5, 0, 5],
        ];
    }

    #[DataProvider('distributions')]
    public function testRegisteredPlayersAreFormedIntoTournamentsOfEight(int $players, int $tournaments, int $excluded): void
    {
        $service = $this->service();
        $schools = $this->registerSchools($service, $players);
        $this->clock->set('2026-12-08 12:29:59');
        self::assertSame(['formed' => 0, 'rounds' => 0], $service->tick(), 'nothing before registration closes');

        $this->clock->set('2026-12-08 12:30:00');
        self::assertSame(1, $service->tick()['formed']);
        self::assertSame($tournaments, $this->rows('SELECT count(*) FROM tournaments'));
        self::assertSame($tournaments * 4, $this->rows('SELECT count(*) FROM tournament_matches WHERE round = 1'));
        self::assertSame($tournaments * 8, $this->rows("SELECT count(*) FROM tournament_registrations WHERE status = 'placed'"));
        self::assertSame($excluded, $this->rows("SELECT count(*) FROM tournament_registrations WHERE status = 'excluded'"));
        self::assertSame(0, $this->rows('SELECT count(*) FROM (SELECT tournament_id FROM tournament_registrations WHERE tournament_id IS NOT NULL GROUP BY 1 HAVING count(*) <> 8) x'));

        // Groups follow registration order; the latest registrants are the ones excluded, and they are free again.
        foreach ($schools as $i => $school) {
            $registration = $this->registrationOf($school['school']);
            if ($i < $tournaments * 8) {
                self::assertSame(intdiv($i, 8) + 1, (int) $this->db->fetchValue('SELECT group_number FROM tournaments WHERE id = ?', [$registration['tournament_id']]));
                self::assertSame($i % 8 + 1, (int) $registration['seed']);
                self::assertTrue($this->locked($school['gladiators'][3]));
            } else {
                self::assertSame('excluded', $registration['status']);
                foreach ($school['gladiators'] as $id) {
                    self::assertFalse($this->locked($id), 'excluded players get their gladiators back');
                }
            }
        }

        self::assertSame(['formed' => 0, 'rounds' => 0], $service->tick(), 'a second tick forms nothing');
        self::assertSame($tournaments, $this->rows('SELECT count(*) FROM tournaments'));
    }

    public function testExcludedPlayersAreToldAndNotCarriedIntoTheNextCycle(): void
    {
        $service = $this->service();
        $schools = $this->registerSchools($service, 5);
        $this->clock->set('2026-12-08 12:30:00');
        $service->tick();

        $browser = $this->player('Alice');
        // Alice did not register; one of the excluded schools looks at its screen through the service.
        $view = $service->overview($schools[0]['user']);
        self::assertSame('excluded', $view['registration']['status']);
        self::assertSame(0, $view['preview']['tournaments']);
        self::assertSame(5, $view['preview']['remaining']);

        // The next cycle starts empty: nobody is registered for them.
        $this->clock->set('2026-12-08 16:05:00');
        $next = $service->overview($schools[0]['user']);
        self::assertNull($next['registration']);
        self::assertSame(0, $next['registered']);
        self::assertCount(4, array_filter($next['candidates'], static fn (array $c): bool => $c['reason'] === null));
        $service->register($schools[0]['user'], $schools[0]['gladiators']);
        self::assertSame(1, $this->rows("SELECT count(*) FROM tournament_registrations WHERE cycle_starts_at = '2026-12-08 16:00:00+00'"));
        self::assertSame(200, $browser->get('/api/tournaments')->status());
    }

    public function testRegistrationOrderUsesTheIdWhenTimesAreEqual(): void
    {
        $service = $this->service();
        $schools = [];
        for ($i = 0; $i < 8; $i++) {
            $schools[] = $school = $this->school();
            $service->register($school['user'], $school['gladiators']); // all at 12:05:00
        }
        $this->clock->set('2026-12-08 12:30:00');
        $service->tick();
        foreach ($schools as $i => $school) {
            self::assertSame($i + 1, (int) $this->registrationOf($school['school'])['seed']);
        }
    }

    // ---------------------------------------------------------------- bracket and rounds

    public function testAFullTournamentPlaysFourTwoAndOneMatchesAndEndsWithItsWinner(): void
    {
        $service = $this->service();
        $schools = $this->registerSchools($service, 8);
        $this->playThrough($service, $schools);

        $tournament = $this->db->fetchOne('SELECT * FROM tournaments');
        self::assertSame('completed', $tournament['status']);
        $matches = $this->repository()->matches((int) $tournament['id']);
        self::assertSame([1, 1, 1, 1, 2, 2, 3], array_map(static fn (array $m): int => (int) $m['round'], $matches));
        $winners = array_map(static fn (array $m): int => (int) $m['winner_registration_id'], $matches);
        $seeds = $this->db->fetchAll('SELECT id FROM tournament_registrations ORDER BY seed');
        $bySeed = array_map(static fn (array $r): int => (int) $r['id'], $seeds);

        // Quarterfinals 1–2, 3–4, 5–6, 7–8; semifinals and final pair the winners in bracket order.
        foreach ([0, 1, 2, 3] as $p) {
            self::assertSame([$bySeed[2 * $p], $bySeed[2 * $p + 1]], [(int) $matches[$p]['registration_a'], (int) $matches[$p]['registration_b']]);
        }
        self::assertSame([$winners[0], $winners[1]], [(int) $matches[4]['registration_a'], (int) $matches[4]['registration_b']]);
        self::assertSame([$winners[2], $winners[3]], [(int) $matches[5]['registration_a'], (int) $matches[5]['registration_b']]);
        self::assertSame([$winners[4], $winners[5]], [(int) $matches[6]['registration_a'], (int) $matches[6]['registration_b']]);
        self::assertSame($winners[6], (int) $tournament['winner_registration_id']);
        foreach ($matches as $m) {
            self::assertSame('fight', $m['decided_by'] === 'fight' || $m['decided_by'] === 'health' || $m['decided_by'] === 'tiebreak' ? 'fight' : $m['decided_by']);
            self::assertNotNull($m['battle_id']);
        }
        self::assertSame(7, $this->rows('SELECT count(*) FROM battles WHERE tournament_match_id IS NOT NULL'));
        self::assertSame(0, $this->rows('SELECT count(*) FROM tournament_roster WHERE locked'), 'all gladiators unlocked at the end');
        self::assertSame(0, $this->rows('SELECT count(*) FROM battle_participants WHERE reward <> 0'));

        // Every match result is in the screen, with the gladiators who fought.
        $view = $service->overview($schools[0]['user']);
        self::assertSame('completed', $view['tournament']['row']['status']);
        self::assertCount(7, $view['tournament']['matches']);
        self::assertCount(2, $view['tournament']['matches'][6]['fighters']);
    }

    public function testRoundsHappenOnlyAtTheirTimesAndEveryStepRunsOnce(): void
    {
        $service = $this->service();
        $this->registerSchools($service, 8);
        $steps = [
            '12:30:00' => [1, 0, 0], '12:44:59' => [0, 0, 0], '12:45:00' => [0, 1, 4],
            '13:09:59' => [0, 0, 4], '13:10:00' => [0, 1, 6], '13:29:59' => [0, 0, 6], '13:30:00' => [0, 1, 7],
        ];
        foreach ($steps as $time => [$formed, $rounds, $decided]) {
            $this->clock->set("2026-12-08 {$time}");
            self::assertSame(['formed' => $formed, 'rounds' => $rounds], $service->tick(), $time);
            self::assertSame(['formed' => 0, 'rounds' => 0], $service->tick(), "{$time}: running it again changes nothing");
            self::assertSame($decided, $this->rows("SELECT count(*) FROM tournament_matches WHERE status = 'decided'"), $time);
        }
        $id = (int) $this->db->fetchValue('SELECT id FROM tournaments');
        self::assertFalse($service->playRound($id, 3));
        self::assertFalse($service->playRound($id, 1));
        self::assertFalse($service->formCycle(new DateTimeImmutable('2026-12-08 12:00:00+00:00')));
        self::assertSame(7, $this->rows('SELECT count(*) FROM battles'));
        self::assertSame(7, $this->rows('SELECT count(*) FROM tournament_matches'));
    }

    public function testALateSchedulerCatchesUpInOrder(): void
    {
        $service = $this->service();
        $this->registerSchools($service, 16);
        $this->clock->set('2026-12-08 14:00:00');
        self::assertSame(['formed' => 1, 'rounds' => 6], $service->tick());
        self::assertSame(2, $this->rows("SELECT count(*) FROM tournaments WHERE status = 'completed'"));
    }

    public function testTwoTournamentsOfOneCycleStaySeparate(): void
    {
        $service = $this->service();
        $schools = $this->registerSchools($service, 16);
        $this->playThrough($service, $schools);

        foreach ($this->db->fetchAll('SELECT id FROM tournaments') as $row) {
            $id = (int) $row['id'];
            $entrants = array_map(static fn (array $r): int => (int) $r['id'], $this->repository()->entrants($id));
            self::assertCount(8, $entrants);
            foreach ($this->repository()->matches($id) as $match) {
                self::assertContains((int) $match['registration_a'], $entrants);
                self::assertContains((int) $match['registration_b'], $entrants);
            }
            $winner = (int) $this->db->fetchValue('SELECT winner_registration_id FROM tournaments WHERE id = ?', [$id]);
            self::assertContains($winner, $entrants);
        }
        self::assertSame(0, $this->rows(
            'SELECT count(*) FROM battle_participants p JOIN battles b ON b.id = p.battle_id
             JOIN tournament_matches m ON m.id = b.tournament_match_id
             JOIN tournament_registrations r ON r.school_id = p.school_id AND r.cycle_starts_at = \'2026-12-08 12:00:00+00\'
             WHERE r.tournament_id <> m.tournament_id',
        ), 'no school fights in the other tournament');
    }

    // ---------------------------------------------------------------- selection

    public function testSelectionIsFromTheRosterOnlyAndFinalOnceConfirmed(): void
    {
        $service = $this->service();
        $schools = $this->registerSchools($service, 8);
        $first = $schools[0];
        $extra = $this->gladiators($first['school'], 1)[0];

        $this->clock->set('2026-12-08 12:30:00');
        $service->tick();
        $this->expectRule('not_in_roster', fn () => $this->selectFor($service, $first, $extra));
        $this->selectFor($service, $first, $first['gladiators'][2], Strategy::Defensive);
        $this->expectRule('selection_confirmed', fn () => $this->selectFor($service, $first, $first['gladiators'][1]));
        $this->expectRule('selection_confirmed', fn () => $this->selectFor($service, $first, $first['gladiators'][2], Strategy::Aggressive));

        $selection = $this->repository()->selection((int) $this->registrationOf($first['school'])['id'], 1);
        self::assertSame([$first['gladiators'][2], 'defensive', false], [(int) $selection['gladiator_id'], $selection['strategy'], (bool) $selection['automatic']]);

        // Outside the preparation window: closed.
        $this->clock->set('2026-12-08 12:45:00');
        $service->tick();
        $this->expectRule('selection_closed', fn () => $this->selectFor($service, $schools[2], $schools[2]['gladiators'][0]));
        $fought = $this->db->fetchOne('SELECT gladiator_id, strategy FROM battle_participants WHERE school_id = ?', [$first['school']]);
        self::assertSame([$first['gladiators'][2], 'defensive'], [(int) $fought['gladiator_id'], $fought['strategy']]);
    }

    public function testMissingTheDeadlineSendsTheHealthiestRegisteredGladiator(): void
    {
        $service = $this->service();
        $schools = $this->registerSchools($service, 8);
        $first = $schools[0];
        $repository = new GladiatorRepository($this->db);
        $repository->updateHealth($first['gladiators'][0], 70, $this->clock->now());
        $repository->updateHealth($first['gladiators'][1], 95, $this->clock->now());
        $repository->updateHealth($first['gladiators'][2], 95, $this->clock->now());
        $repository->updateHealth($first['gladiators'][3], 80, $this->clock->now());
        $this->clock->set('2026-12-08 12:30:00');
        $service->tick();
        $this->clock->set('2026-12-08 12:45:00');
        $service->tick();

        $selection = $this->repository()->selection((int) $this->registrationOf($first['school'])['id'], 1);
        self::assertTrue((bool) $selection['automatic']);
        self::assertSame($first['gladiators'][1], (int) $selection['gladiator_id'], 'most health (recovered), ties to the earlier roster position');
        self::assertSame('balanced', $selection['strategy']);
        self::assertSame($first['gladiators'][1], (int) $this->db->fetchValue('SELECT gladiator_id FROM battle_participants WHERE school_id = ?', [$first['school']]));
    }

    public function testTechnicalDefeatsWhenNobodyCanFight(): void
    {
        $service = $this->service();
        $schools = $this->registerSchools($service, 8);
        $this->clock->set('2026-12-08 12:30:00');
        $service->tick();

        // Seed 2 cannot fight at all; seeds 3 and 4 neither (both sides out: the earlier registrant, seed 3, advances).
        $this->clock->set('2026-12-08 12:45:00');
        $repository = new GladiatorRepository($this->db);
        foreach ([1, 2, 3] as $i) {
            foreach ($schools[$i]['gladiators'] as $id) {
                $repository->updateHealth($id, 0, $this->clock->now());
            }
        }
        $service->tick();
        [$qf1, $qf2] = $this->db->fetchAll('SELECT * FROM tournament_matches WHERE round = 1 ORDER BY position');
        self::assertSame(['technical', (int) $this->registrationOf($schools[0]['school'])['id']], [$qf1['decided_by'], (int) $qf1['winner_registration_id']]);
        self::assertNull($qf1['battle_id']);
        self::assertSame(['double_technical', (int) $this->registrationOf($schools[2]['school'])['id']], [$qf2['decided_by'], (int) $qf2['winner_registration_id']]);
        self::assertSame(0, $this->rows('SELECT count(*) FROM battle_participants WHERE school_id IN (?, ?, ?)', [
            $schools[1]['school'], $schools[2]['school'], $schools[3]['school'],
        ]), 'no injured gladiator is sent, and nobody from outside the roster');
    }

    public function testTheSameGladiatorFightsAgainWithItsHealthCarriedOverAndFullEnergy(): void
    {
        $service = $this->service();
        $schools = $this->registerSchools($service, 8);
        $this->playThrough($service, $schools);

        $recovery = new HealthRecovery($this->config['balance']['arena']['recovery_per_hour']);
        $checked = 0;
        foreach ($schools as $school) {
            $fights = $this->db->fetchAll(
                'SELECT p.gladiator_id, p.health_before, p.health_after, b.fought_at, b.log->\'fighters\' AS fighters
                 FROM battle_participants p JOIN battles b ON b.id = p.battle_id WHERE p.school_id = ? ORDER BY b.id',
                [$school['school']],
            );
            for ($i = 1; $i < count($fights); $i++) {
                self::assertSame($school['gladiators'][0], (int) $fights[$i]['gladiator_id'], 'same gladiator in consecutive rounds');
                $expected = $recovery->current((int) $fights[$i - 1]['health_after'], 100,
                    new DateTimeImmutable($fights[$i - 1]['fought_at']), new DateTimeImmutable($fights[$i]['fought_at']));
                self::assertSame($expected, (int) $fights[$i]['health_before'], 'health carries over (plus natural recovery)');
                self::assertLessThan(100, (int) $fights[$i]['health_before']);
                foreach (json_decode($fights[$i]['fighters'], true) as $fighter) {
                    self::assertSame(100, $fighter['energy'], 'energy is full again');
                }
                $checked++;
            }
        }
        self::assertSame(6, $checked, 'semifinalists (4) and finalists (2) fought again');
        self::assertSame(
            (int) $this->db->fetchValue('SELECT health_after FROM battle_participants ORDER BY battle_id DESC, side LIMIT 1'),
            (int) $this->db->fetchValue('SELECT current_health FROM gladiators WHERE id = (SELECT gladiator_id FROM battle_participants ORDER BY battle_id DESC, side LIMIT 1)'),
            'the result is stored on the gladiator',
        );
    }

    // ---------------------------------------------------------------- rewards

    public function testNoRewardIsPaidWhileNoAmountsAreApproved(): void
    {
        $service = $this->service();
        $this->playThrough($service, $this->registerSchools($service, 8));
        self::assertSame(0, $this->rows('SELECT count(*) FROM tournament_rewards'));
        self::assertSame(0, $this->rows("SELECT count(*) FROM school_ledger WHERE kind = 'tournament_reward'"));
    }

    public function testConfiguredRewardsArePaidExactlyOnce(): void
    {
        $service = $this->service(['winner' => 500, 'runner_up' => 120]);
        $schools = $this->registerSchools($service, 8);
        $this->playThrough($service, $schools);
        $id = (int) $this->db->fetchValue('SELECT id FROM tournaments');

        // Run everything again: the tick, the final, and the reward record itself.
        $service->tick();
        self::assertFalse($service->playRound($id, 3));
        $winner = (int) $this->db->fetchValue('SELECT winner_registration_id FROM tournaments');
        self::assertFalse($this->repository()->recordReward($id, 'winner', $winner, 500, $this->clock->now()));

        self::assertSame(2, $this->rows('SELECT count(*) FROM tournament_rewards'));
        self::assertSame(2, $this->rows("SELECT count(*) FROM school_ledger WHERE kind = 'tournament_reward'"));
        $winnerSchool = (int) $this->db->fetchValue('SELECT school_id FROM tournament_registrations WHERE id = ?', [$winner]);
        self::assertSame(1500, (int) $this->db->fetchValue('SELECT balance FROM schools WHERE id = ?', [$winnerSchool]));
        self::assertSame(620, $this->rows('SELECT sum(amount) - 0 FROM tournament_rewards'));
    }

    // ---------------------------------------------------------------- screen

    public function testTheScreenShowsTheBracketOpponentsAndDeadlines(): void
    {
        [$alice, $ids] = $this->playerWithGladiators('Alice', 4);
        $alice->postJson('/api/tournaments/registration', ['gladiatorIds' => $ids]);
        $service = $this->service();
        $this->registerSchools($service, 8); // 9 registered: 1 tournament, 1 left over (the last one)

        $data = $this->data($alice, '/api/tournaments');
        self::assertSame(['registered' => 9, 'tournaments' => 1, 'remaining' => 1], [
            'registered' => $data['cycle']['registered'], 'tournaments' => $data['cycle']['tournaments'], 'remaining' => $data['cycle']['remaining'],
        ]);
        self::assertSame('registration', $data['cycle']['stage']);
        self::assertSame('2026-12-08T12:30:00+00:00', $data['cycle']['registrationClosesAt']);

        $this->clock->set('2026-12-08 12:31:00');
        $service->tick();
        $data = $this->data($alice, '/api/tournaments');
        $tournament = $data['tournament'];
        self::assertSame(1, $data['registration']['seed']);
        self::assertCount(8, $tournament['entrants']);
        self::assertSame([4, 2, 1], array_column($tournament['rounds'], 'slots'));
        self::assertSame('school_1', $tournament['next']['opponent']);
        self::assertTrue($tournament['next']['preparing']);
        self::assertSame('2026-12-08T12:45:00+00:00', $tournament['next']['fightAt']);
        self::assertNull($tournament['next']['selection']);

        $response = $alice->postJson('/api/tournaments/selection', ['gladiatorId' => $ids[1], 'strategy' => 'aggressive']);
        self::assertSame(200, $response->status(), $response->body());
        self::assertSame($ids[1], $response->decodedJson()['data']['tournament']['next']['selection']['gladiatorId']);
        self::assertSame(422, $alice->postJson('/api/tournaments/selection', ['gladiatorId' => $ids[1], 'strategy' => 'reckless'])->status());
    }

    /**
     * @param callable(): void $action
     */
    private function expectRule(string $code, callable $action): void
    {
        try {
            $action();
            self::fail("Expected rule {$code}.");
        } catch (\App\Core\Exceptions\BusinessRuleException $e) {
            self::assertSame($code, $e->errorCode());
        }
    }
}
