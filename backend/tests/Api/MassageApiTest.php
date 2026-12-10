<?php

declare(strict_types=1);

namespace Tests\Api;

use App\Core\Response;
use App\Domain\Gladiators\GladiatorClass;
use App\Domain\Gladiators\Traits;
use App\Repositories\GladiatorRepository;
use App\Repositories\InjuryRepository;
use Tests\Support\ApiTestCase;
use Tests\Support\Browser;

/**
 * The massage room (D-65) against the test database.
 */
final class MassageApiTest extends ApiTestCase
{
    private Browser $alice;

    protected function setUp(): void
    {
        parent::setUp();
        // Known regeneration rates for these tests; the configured ones are placeholders (not approved).
        $this->config['balance']['massage_room']['energy_per_hour_by_level'] = array_fill(1, 10, 20);
        $this->alice = $this->player('Alice');
    }

    // ---------------------------------------------------------------- helpers

    private function gladiator(string $owner = 'Alice', string $name = 'Felix', int $health = 50): int
    {
        $id = (new GladiatorRepository($this->db))
            ->create($this->schoolId($owner), $name, GladiatorClass::Secutor, new Traits(61, 37, 83, 29), 100)->id;
        $this->setHealth($id, $health);

        return $id;
    }

    private function setHealth(int $gladiatorId, int $health): void
    {
        $this->db->execute('UPDATE gladiators SET current_health = ?, health_updated_at = ? WHERE id = ?', [$health, $this->clock->now()->format(DATE_ATOM), $gladiatorId]);
    }

    private function injure(int $gladiatorId, int $penalty): void
    {
        $injuries = new InjuryRepository($this->db);
        $injuries->add($gladiatorId, null, 'leg_wound', 'leg', $penalty, $this->clock->now());
        $total = $injuries->activePenalty($gladiatorId);
        $health = (int) $this->db->fetchValue('SELECT current_health FROM gladiators WHERE id = ?', [$gladiatorId]);
        (new GladiatorRepository($this->db))->updateHealthAndPenalty($gladiatorId, min($health, 100 - $total), $total, $this->clock->now());
    }

    private function setLevel(int $level, string $owner = 'Alice'): void
    {
        $this->db->execute("UPDATE school_buildings SET level = ? WHERE school_id = ? AND type = 'massage_room'", [$level, $this->schoolId($owner)]);
    }

    private function setEnergy(int $energy, string $owner = 'Alice'): void
    {
        $this->db->execute(
            "UPDATE school_buildings SET masseur_energy_milli = ?, masseur_energy_updated_at = ? WHERE school_id = ? AND type = 'massage_room'",
            [$energy * 1000, $this->clock->now()->format(DATE_ATOM), $this->schoolId($owner)],
        );
    }

    private function heal(int $gladiatorId, int $health, ?Browser $player = null): Response
    {
        return ($player ?? $this->alice)->postJson('/api/massage-room/treatments', ['gladiatorId' => $gladiatorId, 'health' => $health]);
    }

    /** @return array<string, mixed> */
    private function healed(int $gladiatorId, int $health): array
    {
        $response = $this->heal($gladiatorId, $health);
        self::assertSame(200, $response->status(), $response->body());

        return $response->decodedJson()['data'];
    }

    private function assertRefused(string $code, int $gladiatorId, int $health): void
    {
        $response = $this->heal($gladiatorId, $health);
        self::assertSame(409, $response->status(), $response->body());
        self::assertSame($code, $response->decodedJson()['error']['code']);
    }

    private function health(int $gladiatorId): int
    {
        return (int) $this->db->fetchValue('SELECT current_health FROM gladiators WHERE id = ?', [$gladiatorId]);
    }

    private function energy(): int
    {
        return $this->data($this->alice, '/api/massage-room')['therapist']['energy'];
    }

    // ---------------------------------------------------------------- screen

    public function testTheScreenShowsTheTherapistAndGladiatorsWhoNeedHealing(): void
    {
        $felix = $this->gladiator();
        $this->gladiator(name: 'Unhurt', health: 100);
        $this->injure($felix, 15);

        $data = $this->data($this->alice, '/api/massage-room');
        self::assertSame(['type' => 'massage_room', 'name' => 'Massage room', 'level' => 1], $data['building']);
        self::assertSame(
            ['energy' => 100, 'energyExact' => 100, 'maxEnergy' => 100, 'energyPerHour' => 20, 'healthPerEnergy' => 1, 'nextPointAt' => null],
            $data['therapist'],
        );
        self::assertCount(1, $data['gladiators'], 'only gladiators below their maximum');
        $g = $data['gladiators'][0];
        self::assertSame(['Felix', 'Secutor'], [$g['name'], $g['class']['name']]);
        self::assertSame(['current' => 50, 'max' => 85, 'base' => 100], $g['health']);
        self::assertSame(['Leg wound'], array_column($g['injuries'], 'name'));
    }

    // ---------------------------------------------------------------- treatment

    public function testHealingIsInstantAndCostsEnergy(): void
    {
        $felix = $this->gladiator();
        $data = $this->healed($felix, 10);

        // Nothing queued: the health and energy are already stored when the response arrives, at the same moment.
        self::assertSame(60, $this->health($felix));
        self::assertSame(90, $data['therapist']['energy'], 'level 1: 10 HP cost 10 energy');
        self::assertSame(60, $data['gladiators'][0]['health']['current']);
        self::assertSame('2026-12-08T10:03:00.000+00:00', $data['therapist']['nextPointAt'], '3 minutes per point at 20/hour');
        self::assertSame(90, $this->energy());
    }

    public function testCostFollowsTheBuildingLevel(): void
    {
        // The owner's examples for 10 HP: level 3 → 5, level 5 → 4, level 7 → 3, level 10 → 2.
        foreach ([3 => 5, 5 => 4, 7 => 3, 10 => 2] as $level => $cost) {
            $this->setLevel($level);
            $this->setEnergy(100);
            $felix = $this->gladiator(name: "Felix{$level}");
            $data = $this->healed($felix, 10);
            self::assertSame(100 - $cost, $data['therapist']['energy'], "level {$level}");
            self::assertSame(60, $this->health($felix));
        }
    }

    public function testNotEnoughEnergyChangesNothing(): void
    {
        $felix = $this->gladiator();
        $this->setEnergy(9);
        $this->assertRefused('not_enough_energy', $felix, 10);
        self::assertSame(50, $this->health($felix));
        self::assertSame(9, $this->energy());

        $this->healed($felix, 9);
        self::assertSame([59, 0], [$this->health($felix), $this->energy()], 'all remaining energy can be spent');
    }

    public function testAGladiatorAtFullHealthCannotBeTreated(): void
    {
        $felix = $this->gladiator(health: 100);
        $this->assertRefused('full_health', $felix, 1);
        self::assertSame(100, $this->energy());
    }

    public function testInjuredGladiatorsAreHealedOnlyUpToTheirReducedMaximum(): void
    {
        $felix = $this->gladiator();
        $this->injure($felix, 25); // maximum 75

        $this->assertRefused('too_much_healing', $felix, 26);
        $this->healed($felix, 25);
        self::assertSame(75, $this->health($felix), 'exactly to the maximum');
        $this->assertRefused('full_health', $felix, 1);

        // The massage neither removes injuries nor raises the maximum (that is the doctor).
        self::assertSame(25, (int) $this->db->fetchValue('SELECT injury_penalty FROM gladiators WHERE id = ?', [$felix]));
        self::assertSame(1, (int) $this->db->fetchValue('SELECT count(*) FROM gladiator_injuries WHERE treated_at IS NULL'));
        self::assertSame(75, $this->data($this->alice, "/api/gladiators/{$felix}")['health']['max']);
    }

    public function testHealingExactlyToTheMaximum(): void
    {
        $felix = $this->gladiator();
        $this->assertRefused('too_much_healing', $felix, 51);
        $data = $this->healed($felix, 50);
        self::assertSame(100, $this->health($felix));
        self::assertSame(50, $data['therapist']['energy']);
        self::assertSame([], $data['gladiators'], 'healed gladiators leave the list');
    }

    public function testNaturalRecoveryIsCountedBeforeTheMassage(): void
    {
        $felix = $this->gladiator();
        $this->clock->advance('+1 hour'); // natural recovery: 50 → 60
        $this->assertRefused('too_much_healing', $felix, 41);
        $this->healed($felix, 40);
        self::assertSame(100, $this->health($felix));
    }

    public function testEnergyRegeneratesOverTimeOnTheServer(): void
    {
        $felix = $this->gladiator(health: 1);
        $this->healed($felix, 99);
        $this->setEnergy(0);
        self::assertSame(0, $this->energy());

        $this->clock->advance('+30 minutes');
        self::assertSame(10, $this->energy(), '20 per hour');
        $this->clock->advance('+1 minute');
        $data = $this->data($this->alice, '/api/massage-room');
        self::assertSame(10, $data['therapist']['energy']);
        self::assertEqualsWithDelta(10.333, $data['therapist']['energyExact'], 0.001, 'progress toward the next point');

        $this->clock->advance('+1 day');
        self::assertSame(100, $this->energy(), 'never above the maximum');
        $this->clock->advance('+1 day');
        self::assertSame(100, $this->energy(), 'nothing accumulates while full');
    }

    public function testRequestsAreValidatedAndOnlyOwnGladiatorsCanBeHealed(): void
    {
        $felix = $this->gladiator();
        $bob = $this->player('Bob');
        $bobs = $this->gladiator('Bob', 'Bobs');

        foreach ([[], ['gladiatorId' => $felix], ['gladiatorId' => $felix, 'health' => 0], ['gladiatorId' => $felix, 'health' => '10'], ['gladiatorId' => 'x', 'health' => 1]] as $body) {
            self::assertSame(422, $this->alice->postJson('/api/massage-room/treatments', $body)->status(), json_encode($body));
        }
        self::assertSame(404, $this->heal($bobs, 10)->status(), "another school's gladiator");
        self::assertSame(404, $this->heal(999_999, 10)->status());
        self::assertSame(401, $this->newBrowser()->postJson('/api/massage-room/treatments', ['gladiatorId' => $felix, 'health' => 1])->status());
        self::assertSame(401, $this->newBrowser()->get('/api/massage-room')->status());

        self::assertSame(200, $this->heal($bobs, 10, $bob)->status());
        self::assertSame(100, $this->energy(), "Bob's therapist is his own");
        self::assertSame(50, $this->health($felix));
    }

    // ---------------------------------------------------------------- concurrency

    /**
     * Runs one massage per entry in separate PHP processes, all starting at the same moment.
     *
     * @param list<array{int, int}> $treatments [gladiatorId, health]
     * @return list<string> each process's answer, sorted
     */
    private function healInParallel(array $treatments): array
    {
        $userId = (int) $this->db->fetchValue("SELECT id FROM users WHERE username = 'Alice'");
        $startAt = sprintf('%.6F', microtime(true) + 1.5);
        $worker = dirname(__DIR__) . '/Support/massage-worker.php';
        $processes = [];
        foreach ($treatments as $i => [$gladiatorId, $health]) {
            $command = [PHP_BINARY, $worker, (string) $userId, (string) $gladiatorId, (string) $health, '2026-12-08 10:00:00', $startAt];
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

    public function testParallelRequestsCannotSpendTheSameEnergyTwice(): void
    {
        $this->setEnergy(15);
        $gladiators = [];
        foreach (['A', 'B', 'C', 'D'] as $name) {
            $gladiators[] = $this->gladiator(name: $name);
        }

        $answers = $this->healInParallel(array_map(fn (int $id): array => [$id, 10], $gladiators));
        self::assertSame(['not_enough_energy', 'not_enough_energy', 'not_enough_energy', 'ok'], $answers);
        self::assertSame(5, $this->energy());
        self::assertSame(1, (int) $this->db->fetchValue('SELECT count(*) FROM gladiators WHERE current_health = 60'));
    }

    public function testParallelRequestsCannotRestoreTheSameMissingHealthTwice(): void
    {
        $felix = $this->gladiator(health: 90);

        $answers = $this->healInParallel(array_fill(0, 4, [$felix, 10]));
        self::assertSame(['full_health', 'full_health', 'full_health', 'ok'], $answers);
        self::assertSame(100, $this->health($felix));
        self::assertSame(90, $this->energy(), 'paid once');
    }
}
