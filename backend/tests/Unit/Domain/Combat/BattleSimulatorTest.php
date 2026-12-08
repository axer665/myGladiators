<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Combat;

use App\Domain\Combat\BattleResult;
use App\Domain\Combat\BattleSimulator;
use App\Domain\Combat\CombatRules;
use App\Domain\Combat\FighterSetup;
use App\Domain\Combat\Strategy;
use App\Domain\Gladiators\GladiatorClass;
use App\Domain\Gladiators\Traits;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BattleSimulatorTest extends TestCase
{
    private const array PLAYABLE = ['murmillo', 'secutor', 'dimachaerus', 'thraex', 'hoplomachus', 'retiarius'];

    /**
     * @param array<string, mixed> $overrides merged into balance.php `combat`
     */
    private static function simulator(array $overrides = []): BattleSimulator
    {
        $config = array_replace((require __DIR__ . '/../../../../config/balance.php')['combat'], $overrides);
        return new BattleSimulator(new CombatRules($config));
    }

    private static function fighter(int $side, string $class, Strategy $strategy = Strategy::Balanced, int $health = 100, ?Traits $traits = null): FighterSetup
    {
        return new FighterSetup($side, $side + 1, "F{$side}", GladiatorClass::from($class), $traits ?? new Traits(50, 50, 50, 50), $health, 100, $strategy);
    }

    /** @return list<FighterSetup> */
    private static function pair(string $a, string $b, Strategy $sa = Strategy::Balanced, Strategy $sb = Strategy::Balanced): array
    {
        return [self::fighter(0, $a, $sa), self::fighter(1, $b, $sb)];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function eventsOf(BattleResult $result, string $type): array
    {
        return array_values(array_filter($result->log['events'], static fn (array $e): bool => $e['type'] === $type));
    }

    public function testSameInputAndSeedGiveAnIdenticalLog(): void
    {
        $first = self::simulator()->run(self::pair('retiarius', 'murmillo'), 12345);
        $second = self::simulator()->run(self::pair('retiarius', 'murmillo'), 12345);
        self::assertSame(json_encode($first->log), json_encode($second->log));
        self::assertSame($first->finalHealth, $second->finalHealth);
    }

    public function testOneSimulatorCanRunSeveralBattlesWithoutLeakingState(): void
    {
        $simulator = self::simulator();
        $first = $simulator->run(self::pair('thraex', 'secutor'), 7);
        $simulator->run(self::pair('hoplomachus', 'dimachaerus'), 8);
        self::assertSame(json_encode($first->log), json_encode($simulator->run(self::pair('thraex', 'secutor'), 7)->log));
    }

    public function testDifferentSeedsGiveDifferentFights(): void
    {
        $logs = [];
        foreach ([1, 2, 3, 4] as $seed) {
            $logs[] = json_encode(self::simulator()->run(self::pair('secutor', 'thraex'), $seed)->log);
        }
        self::assertCount(4, array_unique($logs));
    }

    public function testInputOrderDoesNotMatter(): void
    {
        $setups = self::pair('dimachaerus', 'retiarius');
        $forward = self::simulator()->run($setups, 99);
        $reversed = self::simulator()->run(array_reverse($setups), 99);
        self::assertSame(json_encode($forward->log), json_encode($reversed->log));
    }

    /** @return iterable<string, array{string, string}> */
    public static function pairings(): iterable
    {
        foreach (self::PLAYABLE as $a) {
            foreach (self::PLAYABLE as $b) {
                yield "{$a} vs {$b}" => [$a, $b];
            }
        }
    }

    #[DataProvider('pairings')]
    public function testEveryPairingProducesAConsistentLog(string $a, string $b): void
    {
        foreach (Strategy::cases() as $strategy) {
            $result = self::simulator()->run(self::pair($a, $b, $strategy, Strategy::Defensive), 2024);
            $log = $result->log;
            $events = $log['events'];

            self::assertSame(1, $log['schemaVersion']);
            self::assertSame(100, $log['tickMs']);
            self::assertSame('start', $events[0]['type']);
            self::assertSame('end', $events[array_key_last($events)]['type']);
            self::assertSame($result->ticks, $events[array_key_last($events)]['t']);

            $health = [100, 100];
            $previous = 0;
            foreach ($events as $event) {
                self::assertGreaterThanOrEqual($previous, $event['t'], 'events are in tick order');
                self::assertLessThanOrEqual($log['timeLimitTicks'], $event['t']);
                $previous = $event['t'];
                if ($event['type'] === 'hit') {
                    $health[$event['target']] -= $event['damage'];
                    self::assertSame(max(0, $health[$event['target']]), $event['health']);
                }
                if ($event['type'] === 'energy') {
                    foreach ($event['values'] as $i => $energy) {
                        self::assertGreaterThanOrEqual(0, $energy);
                        self::assertLessThanOrEqual(100, $energy, 'energy is reported in percent');
                    }
                }
            }
            self::assertSame(array_map(static fn (int $h): int => max(0, $h), $health), $result->finalHealth);

            if ($result->outcome === BattleResult::WIN) {
                $loser = 1 - $result->winnerSide;
                self::assertSame(0, $result->finalHealth[$loser]);
                self::assertGreaterThan(0, $result->finalHealth[$result->winnerSide]);
                self::assertSame([['t' => $result->ticks, 'type' => 'defeated', 'f' => $loser]], self::eventsOf($result, 'defeated'));
            } else {
                self::assertNull($result->winnerSide);
                self::assertSame([], self::eventsOf($result, 'defeated'));
            }
        }
    }

    public function testFightReachingTheTimeLimitIsADraw(): void
    {
        $result = self::simulator(['time_limit_ticks' => 30])->run(self::pair('murmillo', 'secutor'), 5);
        self::assertSame(BattleResult::DRAW, $result->outcome);
        self::assertNull($result->winnerSide);
        self::assertSame(30, $result->ticks);
        self::assertSame(['t' => 30, 'type' => 'end', 'outcome' => 'draw', 'winnerSide' => null, 'reason' => 'time_limit'], $result->log['events'][array_key_last($result->log['events'])]);
    }

    public function testCurrentHealthCarriesIntoTheFight(): void
    {
        $result = self::simulator()->run([self::fighter(0, 'secutor', health: 4), self::fighter(1, 'secutor')], 3);
        self::assertSame(4, $result->log['fighters'][0]['health']);
        self::assertSame(1, $result->winnerSide);
    }

    public function testStanceStopsNormalAttacksAndSpearsButNotKicksOrTheNet(): void
    {
        $stanceBlocked = [];
        $hitInStance = [];
        foreach (range(1, 30) as $seed) {
            foreach (['secutor', 'hoplomachus', 'retiarius'] as $attacker) {
                $result = self::simulator()->run(self::pair($attacker, 'murmillo', Strategy::Balanced, Strategy::Defensive), $seed);
                foreach (self::eventsOf($result, 'blocked') as $e) {
                    if ($e['by'] === 'stance') {
                        $stanceBlocked[$e['attack']] = true;
                    }
                }
                $inStance = false;
                foreach ($result->log['events'] as $e) {
                    if ($e['type'] === 'stance_start') {
                        $inStance = true;
                    } elseif ($e['type'] === 'stance_end') {
                        $inStance = false;
                    } elseif ($inStance && $e['type'] === 'hit') {
                        $hitInStance[] = $e['attack'];
                    }
                }
            }
        }
        self::assertArrayHasKey('normal', $stanceBlocked);
        self::assertArrayHasKey('spear', $stanceBlocked);
        self::assertArrayNotHasKey('kick', $stanceBlocked);
        self::assertArrayNotHasKey('net', $stanceBlocked);
        // Inside a stance only the net lands; a kick ends the stance before it hits.
        self::assertSame([], array_values(array_diff($hitInStance, ['net'])));
    }

    public function testNetImmobilizesForFiveSecondsButASecutorSlipsItAfterHalfASecond(): void
    {
        $durations = ['secutor' => [], 'thraex' => []];
        foreach (range(1, 40) as $seed) {
            foreach (array_keys($durations) as $target) {
                $result = self::simulator()->run(self::pair('retiarius', $target), $seed);
                foreach (self::eventsOf($result, 'immobilized') as $e) {
                    $durations[$target][] = $e['until'] - $e['t'];
                }
            }
        }
        self::assertNotEmpty($durations['secutor']);
        self::assertNotEmpty($durations['thraex']);
        self::assertSame([5], array_values(array_unique($durations['secutor'])));
        self::assertSame([50], array_values(array_unique($durations['thraex'])));
    }

    public function testClassMechanicsAppearOnlyForTheirClass(): void
    {
        $attacks = [];
        foreach (self::PLAYABLE as $class) {
            foreach (range(1, 5) as $seed) {
                $result = self::simulator()->run(self::pair($class, 'provocator'), $seed);
                foreach (self::eventsOf($result, 'windup') as $e) {
                    if ($e['f'] === 0) {
                        $attacks[$class][$e['attack']] = true;
                    }
                }
            }
        }
        self::assertArrayHasKey('second_strike', $attacks['dimachaerus']);
        self::assertArrayHasKey('shield_bash', $attacks['thraex']);
        self::assertArrayHasKey('spear', $attacks['hoplomachus']);
        self::assertArrayHasKey('net', $attacks['retiarius']);
        foreach (self::PLAYABLE as $class) {
            self::assertSame($class === 'dimachaerus', isset($attacks[$class]['second_strike']), $class);
            self::assertSame($class === 'thraex', isset($attacks[$class]['shield_bash']), $class);
            self::assertSame($class === 'hoplomachus', isset($attacks[$class]['spear']), $class);
            self::assertSame($class === 'retiarius', isset($attacks[$class]['net']), $class);
        }
    }

    public function testAHoplomachusThrowsAtMostTwoSpearsAndARetiariusOneNet(): void
    {
        foreach (range(1, 20) as $seed) {
            $result = self::simulator()->run(self::pair('hoplomachus', 'retiarius'), $seed);
            $kinds = array_count_values(array_map(static fn (array $e): string => $e['kind'], self::eventsOf($result, 'projectile')));
            self::assertLessThanOrEqual(2, $kinds['spear'] ?? 0);
            self::assertLessThanOrEqual(1, $kinds['net'] ?? 0);
        }
    }

    public function testRejectsAnythingButOneFighterPerSide(): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::simulator()->run([self::fighter(0, 'thraex'), self::fighter(0, 'secutor')], 1);
    }

    public function testRejectsADefeatedGladiator(): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::fighter(0, 'thraex', health: 0);
    }

    public function testTheLogRevealsNoHiddenTraitsOrSeed(): void
    {
        $setups = [self::fighter(0, 'thraex', traits: new Traits(91, 17, 63, 38)), self::fighter(1, 'secutor')];
        $log = self::simulator()->run($setups, 4242)->log;
        $json = json_encode($log);
        foreach (['strength', 'agility', 'accuracy', 'endurance', 'seed', 'maxEnergy', '4242'] as $secret) {
            self::assertStringNotContainsString($secret, $json);
        }
        self::assertSame(100, $log['fighters'][0]['energy']);
    }
}
