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
use PHPUnit\Framework\TestCase;
use Tests\Support\LogPositions;

/**
 * Depth alignment (D-46), movement intents (D-47) and light knockback (D-48), checked on whole battles.
 */
final class MovementTest extends TestCase
{
    private const array PLAYABLE = ['murmillo', 'secutor', 'dimachaerus', 'thraex', 'hoplomachus', 'retiarius'];

    /** @var array<string, mixed> */
    private static array $config;
    /** @var list<BattleResult> */
    private static array $battles = [];

    public static function setUpBeforeClass(): void
    {
        self::$config = (require __DIR__ . '/../../../../config/balance.php')['combat'];
        $simulator = (new BattleSimulator(new CombatRules(self::$config)))->withTrace();
        foreach (self::PLAYABLE as $a) {
            foreach (self::PLAYABLE as $b) {
                foreach (Strategy::cases() as $i => $strategy) {
                    self::$battles[] = $simulator->run([
                        new FighterSetup(0, 1, 'A', GladiatorClass::from($a), new Traits(50, 50, 50, 50), 100, 100, $strategy),
                        new FighterSetup(1, 2, 'B', GladiatorClass::from($b), new Traits(55, 45, 50, 60), 100, 100, Strategy::cases()[2 - $i]),
                    ], 1000 + 37 * count(self::$battles));
                }
            }
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function events(BattleResult $battle, string $type): array
    {
        return array_values(array_filter($battle->log['events'], static fn (array $e): bool => $e['type'] === $type));
    }

    public function testTheEventLogAloneReproducesEveryServerPosition(): void
    {
        foreach (self::$battles as $n => $battle) {
            $rebuilt = LogPositions::rebuild($battle->log, count($battle->trace));
            self::assertSame($battle->trace, $rebuilt, "battle {$n}: positions rebuilt from the log differ from the simulation");
        }
    }

    public function testFightersLineUpInDepthBeforeTheyFight(): void
    {
        $tolerance = self::$config['arena']['lane_tolerance'];
        $engaged = 0;
        $gapSum = 0;
        foreach (self::$battles as $battle) {
            foreach ($battle->trace as [$a, $b]) {
                if (abs($a[0] - $b[0]) <= 120) {
                    $engaged++;
                    $gapSum += abs($a[1] - $b[1]);
                    self::assertLessThanOrEqual($tolerance, abs($a[1] - $b[1]), 'close on X but out of lane');
                }
            }
            // Every melee strike is started from the same lane (that is what alignment is for).
            foreach (self::events($battle, 'windup') as $windup) {
                [$a, $b] = $battle->trace[$windup['t']];
                self::assertLessThanOrEqual($tolerance, abs($a[1] - $b[1]));
            }
        }
        // Nearly level, but not rigidly identical (personal depth offset of up to ±3).
        $average = $gapSum / $engaged;
        self::assertLessThan(3.0, $average);
        self::assertGreaterThan(0.3, $average);
    }

    public function testLargeDepthGapsAreClosedBeforeAdvancingWhenNear(): void
    {
        // Normal starts are too far apart for this to happen (fighters line up on the way), so start them close
        // and spread out in depth.
        $config = self::$config;
        $config['arena'] = ['start_x' => [440, 600], 'start_y_min' => 5, 'start_y_max' => 95] + $config['arena'];
        $simulator = (new BattleSimulator(new CombatRules($config)))->withTrace();
        $battles = [];
        foreach (range(1, 40) as $seed) {
            $battles[] = $simulator->run([
                new FighterSetup(0, 1, 'A', GladiatorClass::Secutor, new Traits(50, 50, 50, 50), 100, 100, Strategy::Aggressive),
                new FighterSetup(1, 2, 'B', GladiatorClass::Thraex, new Traits(50, 50, 50, 50), 100, 100, Strategy::Aggressive),
            ], $seed);
        }
        $m = $config['movement'];
        $tolerance = $config['arena']['lane_tolerance'];
        $checked = 0;
        foreach ($battles as $battle) {
            foreach (self::events($battle, 'move') as $move) {
                if ($move['intent'] !== 'approach') {
                    continue;
                }
                [$a, $b] = $battle->trace[$move['t']];
                $other = $move['f'] === 0 ? $b : $a;
                $dx = abs($move['from'][0] - $other[0]);
                if (abs($move['from'][1] - $other[1]) > $tolerance && $dx <= $m['depth_priority_distance']) {
                    $checked++;
                    self::assertSame($move['from'][0], $move['to'][0], 'only depth changes while out of lane and near');
                    self::assertNotSame($move['from'][1], $move['to'][1]);
                }
            }
        }
        self::assertGreaterThan(0, $checked, 'the situation occurs in the sample');
    }

    public function testDepthIsCorrectedWhileApproachingFromAfar(): void
    {
        $both = 0;
        foreach (self::$battles as $battle) {
            foreach (self::events($battle, 'move') as $move) {
                if ($move['intent'] === 'approach' && $move['from'][0] !== $move['to'][0] && $move['from'][1] !== $move['to'][1]) {
                    $both++;
                }
            }
        }
        self::assertGreaterThan(count(self::$battles), $both, 'approach steps change X and depth together');
    }

    public function testObservePausesVaryAndKeepTheFighterStill(): void
    {
        $b = self::$config['behaviour'];
        $durations = [];
        foreach (self::$battles as $battle) {
            $observes = self::events($battle, 'observe');
            foreach ($observes as $observe) {
                $length = $observe['until'] - $observe['t'];
                $durations[$length] = true;
                self::assertGreaterThanOrEqual($b['observe_ticks'][0], $length);
                self::assertLessThanOrEqual($b['observe_ticks'][1], $length);
                // No walking while watching, unless the opponent becomes open (resting, netted, off balance),
                // which ends the pause early. Strikes may still start if the opponent walks into reach.
                foreach (self::events($battle, 'move') as $move) {
                    if ($move['f'] === $observe['f'] && $move['t'] > $observe['t'] && $move['t'] < $observe['until']
                        && $move['intent'] !== 'press') {
                        self::assertSame('approach', $move['intent']);
                        self::assertTrue(self::wasOpen($battle, 1 - $move['f'], $move['t']), 'an observing fighter walked');
                    }
                }
            }
            // Never two pauses in a row without doing something else in between.
            $last = [null, null];
            foreach ($battle->log['events'] as $e) {
                if (!isset($e['f']) || !in_array($e['type'], ['observe', 'move', 'windup'], true)) {
                    continue;
                }
                if ($e['type'] === 'observe') {
                    self::assertNotSame('observe', $last[$e['f']], 'back-to-back pauses');
                }
                $last[$e['f']] = $e['type'];
            }
        }
        self::assertGreaterThan(5, count($durations), 'pause lengths vary');
    }

    /**
     * Whether the fighter was resting, netted or off balance at some tick since the opponent's last step decision
     * (from the log alone).
     */
    private static function wasOpen(BattleResult $battle, int $f, int $tick): bool
    {
        $resting = false;
        $openUntil = -1;
        $openAt = -1;
        foreach ($battle->log['events'] as $e) {
            if ($e['t'] > $tick) {
                break;
            }
            if (($e['f'] ?? null) !== $f) {
                continue;
            }
            if ($e['type'] === 'rest_start') {
                $resting = true;
                $openAt = $e['t'];
            } elseif ($e['type'] === 'rest_end') {
                $resting = false;
            } elseif ($e['type'] === 'immobilized' || $e['type'] === 'off_balance') {
                $openUntil = max($openUntil, $e['until']);
                $openAt = $e['t'];
            }
        }

        return $resting || $openUntil >= $tick - 3 || $openAt >= $tick - 3;
    }

    public function testRetreatsAreShortRareAndMoveAway(): void
    {
        $b = self::$config['behaviour'];
        $retreats = 0;
        foreach (self::$battles as $battle) {
            $lastStart = [null, null];
            $previous = [null, null];
            foreach (self::events($battle, 'move') as $move) {
                $f = $move['f'];
                if ($move['intent'] === 'retreat') {
                    $other = $battle->trace[$move['t']][1 - $f];
                    self::assertGreaterThan(abs($move['from'][0] - $other[0]), abs($move['to'][0] - $other[0]), 'a retreat increases the distance');
                    if ($previous[$f] !== 'retreat') {
                        $retreats++;
                        if ($lastStart[$f] !== null) {
                            self::assertGreaterThanOrEqual($b['retreat_cooldown_ticks'], $move['t'] - $lastStart[$f], 'retreats are not repeated quickly');
                        }
                        $lastStart[$f] = $move['t'];
                    }
                }
                $previous[$f] = $move['intent'];
            }
        }
        self::assertGreaterThan(count(self::$battles) / 4, $retreats, 'retreats happen');
    }

    public function testPausesAndRetreatsNeverStopTheFight(): void
    {
        foreach (self::$battles as $n => $battle) {
            $last = 0;
            foreach (self::events($battle, 'windup') as $windup) {
                self::assertLessThanOrEqual(90, $windup['t'] - $last, "battle {$n}: nobody attacked for too long");
                $last = $windup['t'];
            }
            self::assertSame(BattleResult::WIN, $battle->outcome, "battle {$n} ended without a winner");
        }
    }

    public function testLightKnockbackFromOrdinaryHitsAndBlocks(): void
    {
        $light = self::$config['light_knockback'];
        $arena = self::$config['arena'];
        $causes = [];
        foreach (self::$battles as $battle) {
            $events = $battle->log['events'];
            foreach ($events as $i => $e) {
                if ($e['type'] !== 'knockback') {
                    continue;
                }
                $causes[$e['cause']] = true;
                $distance = abs($e['to'] - $e['from']);
                self::assertGreaterThan(0, $distance, 'zero-length pushes are not logged');
                self::assertGreaterThanOrEqual($arena['wall_margin'], $e['to']);
                self::assertLessThanOrEqual($arena['width'] - $arena['wall_margin'], $e['to']);
                if ($e['cause'] === 'hit') {
                    self::assertLessThanOrEqual($light['hit'], $distance);
                    $cause = $events[$i - 1];
                    self::assertSame('hit', $cause['type']);
                    self::assertContains($cause['attack'], ['normal', 'counter', 'second_strike']);
                } elseif ($e['cause'] === 'block') {
                    self::assertLessThanOrEqual($light['block'], $distance);
                    self::assertSame('blocked', $events[$i - 1]['type']);
                    self::assertNotSame('stance', $events[$i - 1]['by'], 'a Murmillo in stance is not moved by ordinary strikes');
                }
                // Pushed straight away from the opponent, and not walked back in the same or next tick.
                $other = $battle->trace[$e['t']][$e['f'] === 0 ? 1 : 0];
                self::assertGreaterThan(abs($e['from'] - $other[0]), abs($e['to'] - $other[0]));
                foreach ($events as $later) {
                    if ($later['type'] === 'move' && $later['f'] === $e['f'] && $later['intent'] !== 'press'
                        && $later['t'] >= $e['t'] && $later['t'] < $e['t'] + $light['settle_ticks']) {
                        self::fail('a pushed fighter walked within the settle time');
                    }
                }
            }
        }
        foreach (['hit', 'block', 'heavy_block', 'kick'] as $cause) {
            self::assertArrayHasKey($cause, $causes);
        }
    }

    public function testFightersStayInsideTheArenaAndNeverOverlap(): void
    {
        $arena = self::$config['arena'];
        foreach (self::$battles as $battle) {
            $leftSide = null;
            foreach ($battle->trace as [$a, $b]) {
                foreach ([$a, $b] as $p) {
                    self::assertGreaterThanOrEqual($arena['wall_margin'], $p[0]);
                    self::assertLessThanOrEqual($arena['width'] - $arena['wall_margin'], $p[0]);
                    self::assertGreaterThanOrEqual(0, $p[1]);
                    self::assertLessThanOrEqual(100, $p[1]);
                }
                self::assertGreaterThanOrEqual($arena['min_separation'], abs($a[0] - $b[0]), 'fighters overlap');
                $leftSide ??= $a[0] < $b[0];
                self::assertSame($leftSide, $a[0] < $b[0], 'fighters passed through each other');
            }
        }
    }
}
