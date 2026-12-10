<?php

declare(strict_types=1);

namespace Tests\Api;

use App\Domain\Gladiators\GladiatorClass;
use App\Domain\Gladiators\Traits;
use App\Repositories\GladiatorRepository;
use App\Repositories\InjuryRepository;
use Tests\Support\ApiTestCase;
use Tests\Support\Browser;

/**
 * The doctor (D-64) and injuries from battles (D-61 … D-63) against the test database.
 */
final class DoctorApiTest extends ApiTestCase
{
    private Browser $alice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->alice = $this->player('Alice');
    }

    // ---------------------------------------------------------------- helpers

    private function gladiator(string $owner = 'Alice', GladiatorClass $class = GladiatorClass::Secutor, string $name = 'Felix'): int
    {
        return (new GladiatorRepository($this->db))
            ->create($this->schoolId($owner), $name, $class, new Traits(61, 37, 83, 29), 100)->id;
    }

    /** Gives a gladiator an injury the way a battle does (penalty added, health capped). */
    private function injure(int $gladiatorId, string $type, string $part, int $penalty): int
    {
        $injuries = new InjuryRepository($this->db);
        $id = $injuries->add($gladiatorId, null, $type, $part, $penalty, $this->clock->now());
        $total = $injuries->activePenalty($gladiatorId);
        $health = (int) $this->db->fetchValue('SELECT current_health FROM gladiators WHERE id = ?', [$gladiatorId]);
        (new GladiatorRepository($this->db))->updateHealthAndPenalty($gladiatorId, min($health, 100 - $total), $total, $this->clock->now());

        return $id;
    }

    private function setHealth(int $gladiatorId, int $health): void
    {
        $this->db->execute('UPDATE gladiators SET current_health = ?, health_updated_at = ? WHERE id = ?', [$health, $this->clock->now()->format(DATE_ATOM), $gladiatorId]);
    }

    private function setDoctorLevel(string $owner, int $level): void
    {
        $this->db->execute("UPDATE school_buildings SET level = ? WHERE school_id = ? AND type = 'healer'", [$level, $this->schoolId($owner)]);
    }

    private function treat(int $injuryId, ?Browser $player = null): \App\Core\Response
    {
        return ($player ?? $this->alice)->postJson('/api/doctor/treatments', ['injuryId' => $injuryId]);
    }

    /** @return array<string, mixed> */
    private function treated(int $injuryId): array
    {
        $response = $this->treat($injuryId);
        self::assertSame(200, $response->status(), $response->body());

        return $response->decodedJson()['data'];
    }

    private function assertRefused(string $code, int $injuryId): void
    {
        $response = $this->treat($injuryId);
        self::assertSame(409, $response->status(), $response->body());
        self::assertSame($code, $response->decodedJson()['error']['code']);
    }

    private function gladiatorRow(int $id): array
    {
        return $this->db->fetchOne('SELECT current_health, injury_penalty, health_updated_at FROM gladiators WHERE id = ?', [$id]);
    }

    // ---------------------------------------------------------------- screen

    public function testTheDoctorScreenWithoutInjuries(): void
    {
        $this->gladiator();
        $data = $this->data($this->alice, '/api/doctor');
        self::assertSame(['type' => 'healer', 'name' => 'Doctor', 'level' => 1], $data['building']);
        self::assertSame(['available' => 1, 'capacity' => 1, 'nextAt' => null, 'regenerating' => []], $data['procedures']);
        self::assertSame([], $data['gladiators']);
        self::assertSame('2026-12-08T10:00:00+00:00', $data['serverTime']);
    }

    public function testSeveralInjuriesAddUpAndOnlyInjuredGladiatorsAreListed(): void
    {
        $felix = $this->gladiator();
        $this->gladiator(name: 'Unhurt');
        $this->injure($felix, 'arm_wound', 'arm', 10);
        $this->injure($felix, 'leg_wound', 'leg', 15);

        $data = $this->data($this->alice, '/api/doctor');
        self::assertCount(1, $data['gladiators']);
        $g = $data['gladiators'][0];
        self::assertSame(['Felix', 'Secutor'], [$g['name'], $g['class']['name']]);
        self::assertSame(['current' => 75, 'max' => 75, 'base' => 100], $g['health'], '100 - 10 - 15');
        self::assertSame(['Arm wound', 'Leg wound'], array_column($g['injuries'], 'name'));
        self::assertSame([10, 15], array_column($g['injuries'], 'penalty'));
        self::assertSame('A deep cut to the arm.', $g['injuries'][0]['description']);

        // The rest of the game sees the lower maximum too.
        $roster = $this->data($this->alice, "/api/gladiators/{$felix}");
        self::assertSame(['current' => 75, 'max' => 75], $roster['health']);
    }

    // ---------------------------------------------------------------- treatment

    public function testAnyChosenInjuryIsTreatedInstantlyWithOneProcedure(): void
    {
        $felix = $this->gladiator();
        $arm = $this->injure($felix, 'arm_wound', 'arm', 10);
        $leg = $this->injure($felix, 'leg_wound', 'leg', 15);
        $this->setHealth($felix, 40);

        // Not the most severe one: the player chooses.
        $data = $this->treated($arm);
        $g = $data['gladiators'][0];
        self::assertSame(['Leg wound'], array_column($g['injuries'], 'name'), 'exactly the chosen injury is gone');
        self::assertSame(['current' => 40, 'max' => 85, 'base' => 100], $g['health'], 'maximum back up, current health unchanged');
        self::assertSame(['available' => 0, 'capacity' => 1, 'nextAt' => '2026-12-08T11:00:00+00:00', 'regenerating' => ['2026-12-08T11:00:00+00:00']], $data['procedures']);

        self::assertSame(15, (int) $this->gladiatorRow($felix)['injury_penalty']);
        $row = $this->db->fetchOne('SELECT treated_at, treated_by_school_id FROM gladiator_injuries WHERE id = ?', [$arm]);
        self::assertSame([$this->schoolId('Alice')], [(int) $row['treated_by_school_id']]);
        self::assertNull($this->db->fetchValue('SELECT treated_at FROM gladiator_injuries WHERE id = ?', [$leg]));
    }

    public function testTreatmentDoesNotRestoreCurrentHealth(): void
    {
        $felix = $this->gladiator();
        $leg = $this->injure($felix, 'leg_wound', 'leg', 15);
        $this->setHealth($felix, 70);

        // Two hours of natural recovery (10/hour) reach the old maximum of 85; the treatment must not hand out the
        // extra 5 that a higher maximum would have allowed over those two hours.
        $this->clock->advance('+2 hours');
        $g = $this->treated($leg)['gladiators'];
        self::assertSame([], $g);
        $row = $this->gladiatorRow($felix);
        self::assertSame([85, 0], [(int) $row['current_health'], (int) $row['injury_penalty']]);
        self::assertSame(['current' => 85, 'max' => 100], $this->data($this->alice, "/api/gladiators/{$felix}")['health']);
        $this->clock->advance('+30 minutes');
        self::assertSame(['current' => 90, 'max' => 100], $this->data($this->alice, "/api/gladiators/{$felix}")['health'], 'recovery goes on at its usual pace');
    }

    public function testWithoutAProcedureNothingCanBeTreatedUntilOneHourHasPassed(): void
    {
        $felix = $this->gladiator();
        $first = $this->injure($felix, 'arm_wound', 'arm', 10);
        $second = $this->injure($felix, 'concussion', 'head', 10);

        $this->treated($first);
        $this->assertRefused('no_procedures', $second);
        $this->clock->advance('+59 minutes 59 seconds');
        $this->assertRefused('no_procedures', $second);
        self::assertSame(0, $this->data($this->alice, '/api/doctor')['procedures']['available']);

        $this->clock->advance('+1 second');
        self::assertSame(1, $this->data($this->alice, '/api/doctor')['procedures']['available'], 'regenerated with nobody watching');
        $this->treated($second);
        self::assertSame(0, (int) $this->gladiatorRow($felix)['injury_penalty']);
    }

    public function testRequestsAreValidatedAndOnlyActiveOwnInjuriesCanBeTreated(): void
    {
        $this->setDoctorLevel('Alice', 3);
        $felix = $this->gladiator();
        $arm = $this->injure($felix, 'arm_wound', 'arm', 10);
        $bob = $this->player('Bob');
        $bobs = $this->injure($this->gladiator('Bob'), 'leg_wound', 'leg', 15);

        self::assertSame(422, $this->alice->postJson('/api/doctor/treatments', ['injuryId' => 'x'])->status());
        self::assertSame(422, $this->alice->postJson('/api/doctor/treatments', [])->status());
        self::assertSame(404, $this->treat($bobs)->status(), "another school's injury");
        self::assertSame(404, $this->treat(999)->status());

        $this->treated($arm);
        $this->assertRefused('injury_treated', $arm);
        self::assertSame(2, $this->data($this->alice, '/api/doctor')['procedures']['available'], 'the repeated request used nothing');
        self::assertSame(1, (int) $this->db->fetchValue('SELECT count(*) FROM gladiator_injuries WHERE treated_at IS NOT NULL'));
        self::assertSame(1, $this->data($bob, '/api/doctor')['procedures']['available'], 'procedures are per school');
        self::assertSame(401, $this->newBrowser()->get('/api/doctor')->status());
    }

    public function testAnUpgradeAddsAProcedureAndKeepsRunningTimers(): void
    {
        $felix = $this->gladiator();
        $a = $this->injure($felix, 'arm_wound', 'arm', 10);
        $b = $this->injure($felix, 'leg_wound', 'leg', 15);
        $c = $this->injure($felix, 'concussion', 'head', 10);
        $this->treated($a);                       // 10:00, back at 11:00

        $this->clock->set('2026-12-08 10:30:00');
        $this->setDoctorLevel('Alice', 2);
        $procedures = $this->data($this->alice, '/api/doctor')['procedures'];
        self::assertSame([1, 2, '2026-12-08T11:00:00+00:00'], [$procedures['available'], $procedures['capacity'], $procedures['nextAt']]);
        $this->treated($b);                       // 10:30, back at 11:30
        $this->assertRefused('no_procedures', $c);

        $this->clock->set('2026-12-08 11:00:00');
        $procedures = $this->treated($c)['procedures'];
        self::assertSame(['2026-12-08T11:30:00+00:00', '2026-12-08T12:00:00+00:00'], $procedures['regenerating']);
    }

    // ---------------------------------------------------------------- concurrency

    /**
     * Starts one PHP process per injury id, all treating at the same moment on their own database connections.
     *
     * @param list<int> $injuryIds
     * @return list<string> each process's answer
     */
    private function treatInParallel(array $injuryIds): array
    {
        $userId = (int) $this->db->fetchValue("SELECT id FROM users WHERE username = 'Alice'");
        $startAt = sprintf('%.6F', microtime(true) + 1.5);
        $worker = dirname(__DIR__) . '/Support/doctor-worker.php';
        $processes = [];
        foreach ($injuryIds as $i => $injuryId) {
            $command = [PHP_BINARY, $worker, (string) $userId, (string) $injuryId, '2026-12-08 10:00:00', $startAt];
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

    public function testParallelRequestsCannotUseOneProcedureTwice(): void
    {
        $felix = $this->gladiator();
        $injuries = [];
        foreach (['arm_wound' => 'arm', 'leg_wound' => 'leg', 'concussion' => 'head', 'broken_ribs' => 'torso'] as $type => $part) {
            $injuries[] = $this->injure($felix, $type, $part, 5);
        }

        self::assertSame(['no_procedures', 'no_procedures', 'no_procedures', 'ok'], $this->treatInParallel($injuries));
        self::assertSame(1, (int) $this->db->fetchValue('SELECT count(*) FROM gladiator_injuries WHERE treated_at IS NOT NULL'));
        self::assertSame(15, (int) $this->gladiatorRow($felix)['injury_penalty']);
    }

    public function testParallelDuplicatesTreatOneInjuryOnce(): void
    {
        $this->setDoctorLevel('Alice', 5);
        $felix = $this->gladiator();
        $arm = $this->injure($felix, 'arm_wound', 'arm', 10);
        $this->injure($felix, 'leg_wound', 'leg', 15);

        self::assertSame(['injury_treated', 'injury_treated', 'injury_treated', 'ok'], $this->treatInParallel([$arm, $arm, $arm, $arm]));
        self::assertSame(4, $this->data($this->alice, '/api/doctor')['procedures']['available'], 'one procedure used');
        self::assertSame(15, (int) $this->gladiatorRow($felix)['injury_penalty'], 'the other injury is untouched');
    }

    // ---------------------------------------------------------------- battles

    public function testInjuriesFromABattleAreStoredAndLowerMaximumHealth(): void
    {
        // Make every critical hit injure and every attack heavy, so this battle certainly has injuries.
        $classes = array_map(static fn (GladiatorClass $c): string => $c->value, GladiatorClass::cases());
        $this->config['balance']['combat']['injuries']['chance'] = ['base' => 1000, 'per_damage' => 0, 'max' => 1000];
        $this->config['balance']['combat']['injuries']['protection'] = array_fill_keys($classes, ['head' => 0, 'torso' => 0, 'arm' => 0, 'leg' => 0]);
        foreach (array_keys($this->config['balance']['combat']['strategies']) as $strategy) {
            $this->config['balance']['combat']['strategies'][$strategy]['heavy'] = 100;
        }
        $alice = $this->player('Alicia');
        $bob = $this->player('Bob');
        $a = $this->gladiator('Alicia', GladiatorClass::Secutor, 'Aulus');
        $b = $this->gladiator('Bob', GladiatorClass::Thraex, 'Brutus');

        $request = $alice->postJson('/api/arena/requests', ['format' => '1x1', 'allowedClasses' => $classes])->decodedJson()['data']['id'];
        $bob->postJson("/api/arena/requests/{$request}/join");
        $alice->postJson("/api/arena/requests/{$request}/lineup", ['gladiatorId' => $a, 'strategy' => 'aggressive']);
        $bob->postJson("/api/arena/requests/{$request}/lineup", ['gladiatorId' => $b, 'strategy' => 'aggressive']);
        $alice->postJson("/api/arena/requests/{$request}/ready");
        self::assertSame(200, $bob->postJson("/api/arena/requests/{$request}/ready")->status());

        $battle = $this->db->fetchOne('SELECT id, log FROM battles');
        $log = json_decode($battle['log'], true);
        $events = array_filter($log['events'], static fn (array $e): bool => $e['type'] === 'injury');
        $critical = array_filter($log['events'], static fn (array $e): bool => !empty($e['critical']));
        self::assertNotEmpty($events);
        self::assertCount(count($critical), $events, 'every critical hit injured');

        $stored = $this->db->fetchAll('SELECT gladiator_id, type, body_part, penalty, battle_id FROM gladiator_injuries ORDER BY id');
        self::assertCount(count($events), $stored);
        // Stored per gladiator (the log is in fight order): compare as sorted lists.
        $byIndex = array_column($log['fighters'], 'gladiatorId', 'index');
        $fromLog = array_map(static fn (array $e): string => "{$byIndex[$e['f']]}:{$e['injury']}:{$e['part']}", array_values($events));
        $fromDb = array_map(static fn (array $r): string => "{$r['gladiator_id']}:{$r['type']}:{$r['body_part']}", $stored);
        sort($fromLog);
        sort($fromDb);
        self::assertSame($fromLog, $fromDb);
        self::assertSame([(int) $battle['id']], array_values(array_unique(array_map('intval', array_column($stored, 'battle_id')))));
        foreach ([$a, $b] as $id) {
            $row = $this->gladiatorRow($id);
            $penalty = (int) $this->db->fetchValue('SELECT COALESCE(SUM(penalty), 0) FROM gladiator_injuries WHERE gladiator_id = ?', [$id]);
            self::assertSame($penalty, (int) $row['injury_penalty']);
            self::assertGreaterThanOrEqual(25, 100 - $penalty, 'never below the floor');
            self::assertLessThanOrEqual(100 - $penalty, (int) $row['current_health']);
        }

        // Injuries persist: a day of rest restores current health only up to the lower maximum.
        $this->clock->advance('+1 day');
        $health = $this->data($alice, "/api/gladiators/{$a}")['health'];
        self::assertSame(100 - (int) $this->gladiatorRow($a)['injury_penalty'], $health['max']);
        self::assertSame($health['max'], $health['current']);

        // The doctor lists every stored injury with the battle it came from.
        $listed = [];
        foreach ([$alice, $bob] as $player) {
            foreach ($this->data($player, '/api/doctor')['gladiators'] as $g) {
                foreach ($g['injuries'] as $injury) {
                    self::assertSame((int) $battle['id'], $injury['battleId']);
                    $listed[] = $injury['id'];
                }
            }
        }
        self::assertCount(count($stored), $listed);
    }
}
