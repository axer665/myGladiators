<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Combat;

use App\Domain\Combat\BattleResult;
use App\Domain\Combat\BattleSimulator;
use App\Domain\Combat\CombatRules;
use App\Domain\Combat\CoverPlanner;
use App\Domain\Combat\FighterSetup;
use App\Domain\Combat\Strategy;
use App\Domain\Combat\TargetSelector;
use App\Domain\Gladiators\GladiatorClass;
use App\Domain\Gladiators\Traits;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tests\Support\LogPositions;

/**
 * Team battles (D-49 – D-53): one engine for 1x1, 2x2 and larger teams.
 */
final class TeamBattleTest extends TestCase
{
    private const array CLASSES = ['murmillo', 'secutor', 'dimachaerus', 'thraex', 'hoplomachus', 'retiarius'];

    /** @var array<string, mixed> */
    private static array $config;
    /** @var list<BattleResult> 2x2 battles over many class mixes, strategies and seeds */
    private static array $battles = [];

    public static function setUpBeforeClass(): void
    {
        self::$config = (require __DIR__ . '/../../../../config/balance.php')['combat'];
        $simulator = self::simulator();
        for ($n = 0; $n < 90; $n++) {
            self::$battles[] = $simulator->run(self::lineups($n, 2), 7000 + $n);
        }
    }

    private static function simulator(?array $config = null): BattleSimulator
    {
        return (new BattleSimulator(new CombatRules($config ?? self::$config)))->withTrace();
    }

    /**
     * @return list<FighterSetup>
     */
    private static function lineups(int $n, int $size): array
    {
        $setups = [];
        foreach ([0, 1] as $side) {
            for ($slot = 0; $slot < $size; $slot++) {
                $class = self::CLASSES[($n * 7 + $side * 3 + $slot * 5) % 6];
                $setups[] = new FighterSetup(
                    $side,
                    100 * $side + $slot + 1,
                    "G{$side}{$slot}",
                    GladiatorClass::from($class),
                    new Traits(40 + ($n + $slot) % 30, 50, 45 + ($n * 3) % 20, 55),
                    100,
                    100,
                    Strategy::cases()[($n + $slot + $side) % 3],
                );
            }
        }

        return $setups;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function events(BattleResult $battle, string $type): array
    {
        return array_values(array_filter($battle->log['events'], static fn (array $e): bool => $e['type'] === $type));
    }

    /**
     * @return array<int, int> fighter index => tick of defeat
     */
    private static function defeats(BattleResult $battle): array
    {
        return array_column(self::events($battle, 'defeated'), 't', 'f');
    }

    private static function overlap(array $a, array $b): bool
    {
        return abs($a[0] - $b[0]) < self::$config['arena']['min_separation'] && abs($a[1] - $b[1]) < self::$config['arena']['body_depth'];
    }

    // ---------------------------------------------------------------- 1. teams

    public function testEveryFighterKnowsItsTeamAlliesAndEnemies(): void
    {
        foreach (self::$battles as $battle) {
            $sides = array_column($battle->log['fighters'], 'side');
            self::assertSame([0, 1, 0, 1], $sides, 'fighters are indexed slot by slot, side 0 first');
            self::assertSame([0, 0, 1, 1], array_column($battle->log['fighters'], 'slot'));
            foreach ($battle->log['events'] as $e) {
                if (in_array($e['type'], ['target', 'windup', 'hit', 'blocked', 'dodged', 'missed', 'projectile'], true)) {
                    self::assertNotSame($sides[$e['f']], $sides[$e['target']], "{$e['type']} against an ally");
                }
                if (in_array($e['type'], ['protect', 'intercepted'], true)) {
                    self::assertSame($sides[$e['f']], $sides[$e['ally']], 'covering an enemy');
                    self::assertNotSame($e['f'], $e['ally']);
                    self::assertNotSame($sides[$e['f']], $sides[$e['attacker']]);
                }
            }
        }
    }

    public function testSidesMustBeEqualAndWithinTheTeamLimit(): void
    {
        $simulator = self::simulator();
        $setups = self::lineups(0, 2);
        $this->expectException(InvalidArgumentException::class);
        $simulator->run(array_slice($setups, 0, 3), 1);
    }

    // ---------------------------------------------------------------- 2, 3. targets

    public function testTheDefaultTargetIsTheNearestEnemyOnBothAxes(): void
    {
        $selector = new TargetSelector(2, 40);
        // Nearer on X but far in depth loses to an enemy a little further on X in the same lane.
        self::assertSame(3, $selector->choose([300, 50], [1 => [400, 90], 3 => [430, 52]], null));
        self::assertSame(1, $selector->choose([300, 50], [1 => [400, 50], 3 => [430, 52]], null));
        // Equal distances: the lower index, so the choice never depends on anything random.
        self::assertSame(1, $selector->choose([300, 50], [3 => [400, 50], 1 => [200, 50]], null));

        // In battles, the first choice of every fighter is the nearest enemy at the start.
        foreach (self::$battles as $battle) {
            $fighters = $battle->log['fighters'];
            $seen = [];
            foreach (self::events($battle, 'target') as $e) {
                if (isset($seen[$e['f']]) || $e['t'] !== 0) {
                    continue;
                }
                $seen[$e['f']] = true;
                $me = $fighters[$e['f']];
                $enemies = [];
                foreach ($fighters as $other) {
                    if ($other['side'] !== $me['side']) {
                        $enemies[$other['index']] = $battle->trace[0][$other['index']];
                    }
                }
                self::assertSame($selector->choose([$me['x'], $me['y']], $enemies, null), $e['target']);
            }
        }
    }

    public function testATargetIsKeptUnlessAnotherEnemyIsClearlyCloser(): void
    {
        $selector = new TargetSelector(2, 40);
        self::assertSame(3, $selector->choose([300, 50], [1 => [400, 50], 3 => [430, 50]], 3), 'only 30 closer: keep');
        self::assertSame(1, $selector->choose([300, 50], [1 => [400, 50], 3 => [450, 50]], 3), '50 closer: switch');

        // No fighter flips between the same two targets within a second.
        foreach (self::$battles as $battle) {
            $history = [];
            foreach (self::events($battle, 'target') as $e) {
                $h = $history[$e['f']] ?? [];
                if (count($h) >= 2) {
                    [$t2, $target2] = $h[count($h) - 2];
                    self::assertFalse($target2 === $e['target'] && $e['t'] - $t2 < 10, 'target flapping');
                }
                $history[$e['f']][] = [$e['t'], $e['target']];
            }
        }
    }

    public function testAFighterTakesANewTargetWhenItsTargetIsDefeated(): void
    {
        self::assertSame(3, (new TargetSelector(2, 40))->choose([300, 50], [3 => [600, 50]], 1), 'current target gone');

        $checked = 0;
        foreach (self::$battles as $battle) {
            $defeats = self::defeats($battle);
            $end = self::events($battle, 'end')[0]['t'];
            $current = [];
            foreach ($battle->log['events'] as $e) {
                if ($e['type'] === 'target') {
                    $current[$e['f']] = $e['target'];
                }
                // Strikes always go at a living enemy; whoever walks after its target fell has already switched.
                // (Counters and the steps in before a strike follow the attack's own target, not the chosen one.)
                if ($e['type'] === 'windup' && isset($defeats[$e['target']])) {
                    self::assertLessThanOrEqual($defeats[$e['target']], $e['t']);
                }
                if ($e['type'] === 'move' && $e['intent'] !== 'press' && isset($current[$e['f']])) {
                    $target = $current[$e['f']];
                    if (isset($defeats[$target]) && $defeats[$target] < $e['t']) {
                        self::fail("fighter {$e['f']} still goes after defeated fighter {$target} at tick {$e['t']}");
                    }
                    if (isset($defeats[$target]) && $e['t'] > $defeats[$target] && $e['t'] < $end) {
                        $checked++;
                    }
                }
            }
            foreach (self::events($battle, 'target') as $e) {
                if (isset($defeats[$e['target']])) {
                    self::assertLessThan($defeats[$e['target']], $e['t'], 'a defeated fighter is never chosen');
                }
            }
        }
        $switches = 0;
        foreach (self::$battles as $battle) {
            $defeats = self::defeats($battle);
            foreach (self::events($battle, 'target') as $e) {
                foreach ($defeats as $t) {
                    if ($e['t'] > $t && $e['t'] <= $t + 5) {
                        $switches++;
                    }
                }
            }
        }
        self::assertGreaterThan(30, $switches, 'switching after a defeat happens in the sample');
    }

    // ---------------------------------------------------------------- 4, 5, 6. bodies and positions

    public function testNoTwoFightersEverOverlapAndAllStayInTheArena(): void
    {
        $arena = self::$config['arena'];
        foreach (self::$battles as $n => $battle) {
            $defeats = self::defeats($battle);
            foreach ($battle->trace as $t => $positions) {
                foreach ($positions as $i => $a) {
                    self::assertGreaterThanOrEqual($arena['wall_margin'], $a[0]);
                    self::assertLessThanOrEqual($arena['width'] - $arena['wall_margin'], $a[0]);
                    foreach ($positions as $j => $b) {
                        if ($j <= $i || (isset($defeats[$i]) && $defeats[$i] <= $t) || (isset($defeats[$j]) && $defeats[$j] <= $t)) {
                            continue;
                        }
                        self::assertFalse(self::overlap($a, $b), "battle {$n} tick {$t}: fighters {$i} and {$j} overlap");
                    }
                }
            }
        }
    }

    public function testAlliesOnTheSameEnemySpreadOutAndBothReachIt(): void
    {
        $tolerance = self::$config['arena']['lane_tolerance'];
        $together = 0;
        $bothInLane = 0;
        $bothStriking = 0;
        foreach (self::$battles as $battle) {
            $sides = array_column($battle->log['fighters'], 'side');
            $current = [];
            $byTick = [];
            foreach ($battle->log['events'] as $e) {
                $byTick[$e['t']][] = $e;
            }
            foreach ($battle->trace as $t => $positions) {
                foreach ($byTick[$t] ?? [] as $e) {
                    if ($e['type'] === 'target') {
                        $current[$e['f']] = $e['target'];
                    }
                }
                $defeats = self::defeats($battle);
                foreach ([[0, 2], [1, 3]] as [$i, $j]) {
                    if (!isset($current[$i], $current[$j]) || $current[$i] !== $current[$j]
                        || ($defeats[$i] ?? PHP_INT_MAX) <= $t || ($defeats[$j] ?? PHP_INT_MAX) <= $t
                        || ($defeats[$current[$i]] ?? PHP_INT_MAX) <= $t) {
                        continue;
                    }
                    $enemy = $positions[$current[$i]];
                    if (abs($positions[$i][0] - $enemy[0]) > 70 || abs($positions[$j][0] - $enemy[0]) > 70) {
                        continue;
                    }
                    $together++;
                    $inLane = abs($positions[$i][1] - $enemy[1]) <= $tolerance && abs($positions[$j][1] - $enemy[1]) <= $tolerance;
                    $bothInLane += $inLane ? 1 : 0;
                    self::assertFalse(self::overlap($positions[$i], $positions[$j]));
                }
            }
            // Both allies of a pair landing strikes on the same enemy within a short time: no pile, both get in.
            $strikes = [];
            foreach (self::events($battle, 'windup') as $e) {
                $strikes[$e['target']][] = [$e['t'], $e['f']];
            }
            foreach ($strikes as $list) {
                foreach ($list as [$t1, $f1]) {
                    foreach ($list as [$t2, $f2]) {
                        if ($f1 < $f2 && $sides[$f1] === $sides[$f2] && abs($t1 - $t2) <= 5) {
                            $bothStriking++;
                        }
                    }
                }
            }
        }
        self::assertGreaterThan(1000, $together, 'pairs often go after the same enemy');
        self::assertGreaterThan(0.6, $bothInLane / $together, 'most of that time both can strike it');
        self::assertGreaterThan(100, $bothStriking, 'two allies attack the same enemy at about the same time');
    }

    /**
     * A fighter attacked by two enemies holds its depth while they flank it from the lanes beside it; lining up with
     * one of them would drag the whole group sideways to the wall (seen in replays before this rule).
     */
    public function testAFlankedFighterHoldsItsDepthSoTheFightDoesNotDriftToTheWall(): void
    {
        $atEdge = $alive = 0;
        foreach (self::$battles as $battle) {
            $defeats = self::defeats($battle);
            foreach ($battle->trace as $t => $positions) {
                foreach ($positions as $i => [, $y]) {
                    if (($defeats[$i] ?? PHP_INT_MAX) > $t) {
                        $alive++;
                        $atEdge += $y <= 10 || $y >= 90 ? 1 : 0;
                    }
                }
            }
        }
        self::assertLessThan(0.04, $atEdge / $alive, 'fighters spend little time against the top or bottom wall');
    }

    public function testAFighterGoesAroundAnAllyStandingInItsWay(): void
    {
        // Both lineups start in the same lane, one fighter behind the other.
        $config = self::$config;
        $config['arena'] = ['start_y_min' => 50, 'start_y_max' => 50, 'team_start_stagger' => 40] + $config['arena'];
        $simulator = self::simulator($config);
        $around = 0;
        foreach (range(1, 20) as $seed) {
            $setups = [];
            foreach ([0, 1] as $side) {
                foreach ([GladiatorClass::Murmillo, GladiatorClass::Secutor] as $slot => $class) {
                    $setups[] = new FighterSetup($side, 10 * $side + $slot + 1, "G{$side}{$slot}", $class, new Traits(50, 50, 50, 50), 100, 100, Strategy::Aggressive);
                }
            }
            $battle = $simulator->run($setups, $seed);
            self::assertSame(50, $battle->trace[0][0][1]);
            self::assertSame(50, $battle->trace[0][2][1]);
            // The back fighter (index 2) must leave the shared lane to get past or beside its ally (index 0) …
            $left = false;
            foreach ($battle->trace as $positions) {
                if (abs($positions[2][1] - $positions[0][1]) >= $config['arena']['body_depth']) {
                    $left = true;
                    break;
                }
            }
            // … and it does reach an enemy, without ever overlapping anyone.
            $struck = array_filter(self::events($battle, 'windup'), static fn (array $e): bool => $e['f'] === 2);
            if ($left && $struck !== []) {
                $around++;
            }
            $defeats = self::defeats($battle);
            foreach ($battle->trace as $t => $positions) {
                if (($defeats[0] ?? PHP_INT_MAX) > $t && ($defeats[2] ?? PHP_INT_MAX) > $t) {
                    self::assertFalse(self::overlap($positions[0], $positions[2]));
                }
            }
        }
        self::assertGreaterThanOrEqual(18, $around);
    }

    // ---------------------------------------------------------------- 7, 8. shield cover

    public function testAShieldBearerRecognisesWhenCoveringIsPossible(): void
    {
        $cover = self::cover();
        // Spear thrown from x = 700 at an ally at x = 400 in lane 50; the bearer stands at 430, depth 60.
        $spot = $cover->plan([430, 60], 10, [400, 50], 700, 50, 4, 40);
        self::assertNotNull($spot);
        [$x, $y] = $spot;
        self::assertGreaterThanOrEqual(430, $x, 'on the line between attacker and ally, with room for his body');
        self::assertLessThanOrEqual(670, $x);
        self::assertLessThanOrEqual(10, abs($y - 50), 'in the attack lane');
        self::assertTrue($cover->blocks($spot, 700, 400, 50));

        // A long trident strike (reach 90) leaves room for a body in between.
        self::assertNotNull($cover->plan([470, 40], 10, [400, 50], 490, 50, 6, 0));
    }

    public function testAShieldBearerOutOfPositionCannotCover(): void
    {
        $cover = self::cover();
        // Too far away for the time left.
        self::assertNull($cover->plan([100, 50], 10, [400, 50], 700, 50, 2, 40));
        // Behind the ally in the same lane: he would have to walk through the ally.
        self::assertNull($cover->plan([360, 50], 10, [400, 50], 700, 50, 20, 40));
        // An adjacent sword strike: no room for a body between attacker and ally.
        self::assertNull($cover->plan([430, 70], 10, [400, 50], 450, 50, 6, 0));
        // Standing beside the line, or in another lane, blocks nothing.
        self::assertFalse($cover->blocks([380, 50], 700, 400, 50));
        self::assertFalse($cover->blocks([500, 75], 700, 400, 50));
    }

    public function testOnlyShieldBearersCoverAndInterceptionsArePhysicallyPossible(): void
    {
        $intercepted = 0;
        $covers = 0;
        foreach (self::$battles as $battle) {
            $fighters = $battle->log['fighters'];
            $events = $battle->log['events'];
            foreach ($events as $i => $e) {
                if ($e['type'] === 'protect') {
                    $covers++;
                    self::assertContains($fighters[$e['f']]['class'], ['murmillo', 'secutor'], 'large shields only');
                }
                if ($e['type'] !== 'intercepted') {
                    continue;
                }
                $intercepted++;
                self::assertContains($fighters[$e['f']]['class'], ['murmillo', 'secutor']);
                // The attack then resolves against the bearer.
                self::assertSame($e['f'], $events[$i + 1]['target']);
                self::assertSame($e['attacker'], $events[$i + 1]['f']);
                // He covered that ally before, and he really stands between attacker and ally, in the attack's lane.
                $decided = array_filter($events, static fn (array $p): bool => $p['type'] === 'protect' && $p['f'] === $e['f']
                    && $p['ally'] === $e['ally'] && $p['t'] <= $e['t']);
                self::assertNotEmpty($decided);
                // Positions when the attack lands: everything logged before this tick, played forward to it.
                $before = $battle->log;
                $before['events'] = array_values(array_filter($events, static fn (array $x): bool => $x['t'] < $e['t']));
                $positions = LogPositions::rebuild($before, $e['t'] + 1)[$e['t']];
                $source = $positions[$e['attacker']][0];
                if (in_array($e['attack'], ['spear', 'net'], true)) {
                    $throws = array_filter($events, static fn (array $p): bool => $p['type'] === 'projectile' && $p['f'] === $e['attacker'] && $p['t'] <= $e['t']);
                    $source = end($throws)['from'];
                }
                $bearer = $positions[$e['f']][0];
                $ally = $positions[$e['ally']][0];
                self::assertTrue($bearer > min($source, $ally) && $bearer < max($source, $ally), 'between attacker and ally');
            }
        }
        self::assertGreaterThan(10, $covers);
        self::assertGreaterThan(0, $intercepted);
        self::assertLessThan($covers, $intercepted, 'not every cover works out');
    }

    private static function cover(): CoverPlanner
    {
        $arena = self::$config['arena'];

        return new CoverPlanner($arena['min_separation'], $arena['body_depth'], $arena['lane_tolerance'],
            self::$config['movement']['step_ticks'], self::$config['movement']['lane_speed']);
    }

    // ---------------------------------------------------------------- 9, 10. defeat and the end

    public function testADefeatedFighterTakesNoFurtherPart(): void
    {
        foreach (self::$battles as $battle) {
            $defeats = self::defeats($battle);
            foreach ($battle->log['events'] as $e) {
                foreach (['f', 'target', 'ally'] as $field) {
                    if (!isset($e[$field]) || !isset($defeats[$e[$field]]) || $e['type'] === 'defeated') {
                        continue;
                    }
                    self::assertLessThanOrEqual($defeats[$e[$field]], $e['t'], "{$e['type']} involves fighter {$e[$field]} after its defeat");
                }
            }
        }
    }

    public function testTheBattleEndsOnlyWhenOneTeamHasNobodyStanding(): void
    {
        $fightOn = 0;
        foreach (self::$battles as $battle) {
            $sides = array_column($battle->log['fighters'], 'side');
            $defeats = self::defeats($battle);
            $end = self::events($battle, 'end')[0];
            $fallen = [0 => 0, 1 => 0];
            foreach ($defeats as $f => $t) {
                $fallen[$sides[$f]]++;
            }
            if ($end['outcome'] === BattleResult::DRAW) {
                self::assertLessThan(2, max($fallen));
                continue;
            }
            $loser = 1 - $end['winnerSide'];
            self::assertSame($end['winnerSide'], $battle->winnerSide);
            self::assertSame(2, $fallen[$loser], 'the whole losing team is down');
            self::assertLessThan(2, $fallen[$end['winnerSide']]);
            self::assertSame(max(array_map(static fn (int $f): int => $defeats[$f], array_keys(array_filter($sides, static fn (int $s): bool => $s === $loser)))), $end['t']);
            // The first defeat did not end it.
            if (min($defeats) < $end['t']) {
                $fightOn++;
            }
            self::assertSame(0, $battle->finalHealth[array_search($loser, $sides, true)]);
        }
        self::assertGreaterThan(30, $fightOn, 'battles go on after the first defeat');
    }

    // ---------------------------------------------------------------- 11, 12. compatibility and determinism

    public function testOneVersusOneIsExactlyAsBeforeTeamBattles(): void
    {
        $golden = json_decode((string) file_get_contents(__DIR__ . '/../../../Fixtures/one-v-one-golden.json'), true);
        $simulator = new BattleSimulator(new CombatRules(self::$config));
        foreach ($golden['cases'] as $case) {
            $i = $case['strategy'];
            $seed = $case['seed'];
            $battle = $simulator->run([
                new FighterSetup(0, 1, 'A', GladiatorClass::from($case['a']), new Traits(40 + $seed, 55, 60, 45), 100, 100, Strategy::cases()[$i]),
                new FighterSetup(1, 2, 'B', GladiatorClass::from($case['b']), new Traits(50, 45 + $seed, 50, 60), 90, 100, Strategy::cases()[2 - $i]),
            ], $seed * 1013 + $i);
            $log = $battle->log;
            foreach ($log['fighters'] as $k => $fighter) {
                self::assertSame(0, $fighter['slot']);
                unset($log['fighters'][$k]['slot']);
            }
            // D-52 added `target`, D-61/D-62 the `critical` flag and `injury` events. Without them, nothing changed:
            // injury rolls use their own random stream and never alter the fight.
            $log['events'] = array_values(array_filter($log['events'], static fn (array $e): bool => !in_array($e['type'], ['target', 'injury'], true)));
            $log['events'] = array_map(static function (array $e): array {
                unset($e['critical']);
                return $e;
            }, $log['events']);
            self::assertSame($case['md5'], md5(json_encode($log)), "1x1 {$case['a']} vs {$case['b']} changed");
            self::assertCount(2, self::events($battle, 'target'), 'each fighter picks its only opponent once');
        }
    }

    public function testTheSameInputsAndSeedGiveTheSameTeamBattle(): void
    {
        foreach ([2, 3, 5] as $size) {
            $a = self::simulator()->run(self::lineups(4, $size), 99);
            $b = self::simulator()->run(self::lineups(4, $size), 99);
            self::assertSame(json_encode($a->log), json_encode($b->log));
            self::assertSame($a->trace, $b->trace);
            self::assertNotSame(json_encode($a->log), json_encode(self::simulator()->run(self::lineups(4, $size), 100)->log));
        }
    }

    public function testTheLogAloneReproducesEveryPositionInTeamBattles(): void
    {
        foreach (self::$battles as $n => $battle) {
            self::assertSame($battle->trace, LogPositions::rebuild($battle->log, count($battle->trace)), "battle {$n}");
        }
    }

    public function testLargerTeamsRunOnTheSameEngine(): void
    {
        foreach ([3, 5] as $size) {
            $battle = self::simulator()->run(self::lineups(1, $size), 31);
            self::assertCount(2 * $size, $battle->log['fighters']);
            self::assertSame('end', $battle->log['events'][array_key_last($battle->log['events'])]['type']);
            self::assertSame($battle->trace, LogPositions::rebuild($battle->log, count($battle->trace)));
        }
    }
}
