<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Combat;

use App\Domain\Combat\BattleResult;
use App\Domain\Combat\BattleSimulator;
use App\Domain\Combat\CombatRules;
use App\Domain\Combat\FighterSetup;
use App\Domain\Combat\Strategy;
use App\Domain\Gladiators\GladiatorClass;
use App\Domain\Gladiators\InjuryCatalog;
use App\Domain\Gladiators\Traits;
use PHPUnit\Framework\TestCase;

/**
 * Critical hits and injuries in the combat engine (D-61 … D-63).
 */
final class InjuryTest extends TestCase
{
    /**
     * @param array<string, mixed> $injuries overrides of combat.injuries
     * @param array<string, int> $strategy overrides for every strategy preset
     * @return array<string, mixed>
     */
    private static function config(array $injuries = [], array $strategy = []): array
    {
        $c = (require dirname(__DIR__, 4) . '/config/balance.php')['combat'];
        $c['injuries'] = array_replace_recursive($c['injuries'], $injuries);
        foreach ($c['strategies'] as $name => $preset) {
            $c['strategies'][$name] = [...$preset, ...$strategy];
        }

        return $c;
    }

    /**
     * Fights between every pair of classes with varied traits and seeds.
     *
     * @return list<BattleResult>
     */
    private static function battles(array $config, int $perPair = 2): array
    {
        $simulator = new BattleSimulator(new CombatRules($config));
        $results = [];
        $seed = 11;
        foreach (GladiatorClass::cases() as $a) {
            foreach (GladiatorClass::cases() as $b) {
                for ($i = 0; $i < $perPair; $i++) {
                    $results[] = $simulator->run([
                        new FighterSetup(0, 1, 'A', $a, new Traits(45 + $i * 9, 50, 55, 50), 100, 100, Strategy::Aggressive),
                        new FighterSetup(1, 2, 'B', $b, new Traits(55, 45 + $i * 7, 50, 60), 100, 100, Strategy::cases()[$i % 3]),
                    ], ($seed += 7919));
                }
            }
        }

        return $results;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function events(array $results, string $type): array
    {
        $events = [];
        foreach ($results as $result) {
            foreach ($result->log['events'] as $event) {
                if ($event['type'] === $type) {
                    $events[] = $event;
                }
            }
        }

        return $events;
    }

    public function testOnlyLandedHeavyAttacksAreCriticalHits(): void
    {
        $results = self::battles(self::config());
        $hits = self::events($results, 'hit');
        $critical = array_filter($hits, static fn (array $e): bool => !empty($e['critical']));
        self::assertNotEmpty($critical);
        foreach ($hits as $hit) {
            self::assertSame($hit['attack'] === 'heavy' && $hit['damage'] > 0, !empty($hit['critical']), json_encode($hit));
        }
    }

    public function testEveryInjuryComesRightAfterACriticalHitOnThatFighter(): void
    {
        $injuries = 0;
        foreach (self::battles(self::config()) as $result) {
            $events = $result->log['events'];
            foreach ($events as $i => $event) {
                if ($event['type'] !== 'injury') {
                    continue;
                }
                $injuries++;
                // Ordinary attacks, kicks, shield bashes, counters, spears, nets, blocks, dodges and movement never
                // injure: the event right before is always the critical hit that caused it.
                $cause = $events[$i - 1];
                self::assertSame('hit', $cause['type']);
                self::assertTrue($cause['critical'] ?? false);
                self::assertSame('heavy', $cause['attack']);
                self::assertSame([$cause['t'], $cause['target'], $cause['f']], [$event['t'], $event['f'], $event['by']]);
            }
        }
        self::assertGreaterThan(0, $injuries);
    }

    public function testWithoutCriticalHitsThereAreNoInjuries(): void
    {
        // No heavy attacks at all, and the injury chance at its maximum: still no injury.
        $results = self::battles(self::config(['chance' => ['base' => 1000, 'max' => 1000]], ['heavy' => 0]));
        self::assertGreaterThan(1000, count(self::events($results, 'hit')), 'plenty of ordinary hits, kicks, bashes');
        self::assertCount(0, self::events($results, 'injury'));
        self::assertCount(0, array_filter(self::events($results, 'hit'), static fn (array $e): bool => !empty($e['critical'])));
    }

    public function testCriticalHitsCanButDoNotAlwaysInjure(): void
    {
        $results = self::battles(self::config());
        $critical = count(array_filter(self::events($results, 'hit'), static fn (array $e): bool => !empty($e['critical'])));
        $injuries = count(self::events($results, 'injury'));
        self::assertGreaterThan(0, $injuries);
        self::assertLessThan($critical, $injuries);

        // With the chance at 100% and no protection, every critical hit injures.
        $none = array_fill_keys(['head', 'torso', 'arm', 'leg'], 0);
        $certain = self::battles(self::config([
            'chance' => ['base' => 1000, 'max' => 1000],
            'protection' => array_fill_keys(array_map(static fn (GladiatorClass $c): string => $c->value, GladiatorClass::cases()), $none),
        ]));
        $critical = count(array_filter(self::events($certain, 'hit'), static fn (array $e): bool => !empty($e['critical'])));
        self::assertSame($critical, count(self::events($certain, 'injury')));
    }

    public function testArmourOnTheHitBodyPartLowersTheInjuryChance(): void
    {
        $rules = new CombatRules(self::config());
        // 15 damage: 40 + 5 × 15 = 115 ‰ before protection.
        self::assertSame(115, $rules->injuryChance(15, GladiatorClass::Secutor, 'torso'), 'no chest armour');
        self::assertSame(34, $rules->injuryChance(15, GladiatorClass::Secutor, 'head'), 'helmet: 70% less');
        self::assertSame(115, $rules->injuryChance(15, GladiatorClass::Retiarius, 'head'), 'no helmet');
        self::assertSame(69, $rules->injuryChance(15, GladiatorClass::Provocator, 'torso'), 'chest plate: 40% less');
        self::assertGreaterThan($rules->injuryChance(10, GladiatorClass::Thraex, 'arm'), $rules->injuryChance(20, GladiatorClass::Thraex, 'arm'), 'stronger hit, higher chance');
        self::assertSame(300, $rules->injuryChance(500, GladiatorClass::Retiarius, 'leg'), 'capped');

        // Full protection everywhere: certain injuries become impossible.
        $full = array_fill_keys(['head', 'torso', 'arm', 'leg'], 100);
        $results = self::battles(self::config([
            'chance' => ['base' => 1000, 'max' => 1000],
            'protection' => array_fill_keys(array_map(static fn (GladiatorClass $c): string => $c->value, GladiatorClass::cases()), $full),
        ]), 1);
        self::assertNotEmpty(array_filter(self::events($results, 'hit'), static fn (array $e): bool => !empty($e['critical'])));
        self::assertCount(0, self::events($results, 'injury'));
    }

    public function testInjuryEventsCarryWhatThePlaybackShowsAndTheBattleResultLists(): void
    {
        $results = self::battles(self::config());
        $types = self::config()['injuries']['types'];
        foreach (self::events($results, 'injury') as $event) {
            self::assertContains($event['part'], ['head', 'torso', 'arm', 'leg']);
            self::assertSame($types[$event['injury']]['name'], $event['name']);
            self::assertSame($types[$event['injury']]['penalty'], $event['penalty']);
        }
        foreach ($results as $result) {
            $listed = array_sum(array_map('count', $result->injuriesByGladiator()));
            self::assertSame(count(array_filter($result->log['events'], static fn (array $e): bool => $e['type'] === 'injury')), $listed);
        }
    }

    public function testTheSameSeedGivesTheSameInjuries(): void
    {
        $a = self::battles(self::config(), 1);
        $b = self::battles(self::config(), 1);
        foreach ($a as $i => $result) {
            self::assertSame(json_encode($result->log), json_encode($b[$i]->log));
        }
    }

    public function testInjuriesNeverTakeMaximumHealthBelowTheFloor(): void
    {
        $catalog = new InjuryCatalog(self::config()['injuries']); // floor 25% of the base
        self::assertSame(15, $catalog->applicablePenalty(15, 100, 0));
        self::assertSame(15, $catalog->applicablePenalty(15, 100, 60), '100 - 75 = 25: exactly at the floor');
        self::assertSame(5, $catalog->applicablePenalty(15, 100, 70));
        self::assertSame(0, $catalog->applicablePenalty(15, 100, 75));
        self::assertSame(['name' => 'Arm wound', 'description' => 'A deep cut to the arm.'], $catalog->describe('arm_wound'));
    }
}
