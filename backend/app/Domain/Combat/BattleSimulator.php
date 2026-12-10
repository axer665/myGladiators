<?php

declare(strict_types=1);

namespace App\Domain\Combat;

use App\Domain\Forge\EquipmentAttribute;
use InvalidArgumentException;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * Deterministic team battle simulator (docs/06). The only place where fight outcomes are decided.
 *
 * One model for every format: two teams (sides 0 and 1) of equal size, 1 to `arena.max_team_size` fighters
 * each. 1x1 is simply a battle with one fighter per team (D-52).
 *
 * Same setups + same seed = byte-identical event log: all math is integer, randomness comes from one
 * seeded engine, and fighters always act in index order. Fighters are indexed slot by slot, side 0 first
 * (A1, B1, A2, B2, …), so in 1x1 index = side. No clock, database, or HTTP access.
 */
final class BattleSimulator
{
    public const int SCHEMA_VERSION = 1;
    public const int TICK_MS = 100;

    private const array WEAPON_ATTACKS = ['normal', 'heavy', 'counter'];
    /** Ordinary weapon strikes that push the target back a little on a hit (D-48). */
    private const array ORDINARY_ATTACKS = ['normal', 'counter', 'second_strike'];

    /** @var array<string, mixed> */
    private readonly array $c;
    private Randomizer $rng;
    /** Separate stream for injury rolls (D-62), so injuries never change the rest of the fight. */
    private ?Randomizer $injuryRng = null;
    /** @var list<Fighter> */
    private array $fighters = [];
    /** @var list<array<string, mixed>> */
    private array $events = [];
    /** @var array<int, list<array<string, mixed>>> */
    private array $schedule = [];
    private int $nextAttackId = 0;
    private bool $tracing = false;
    /** Tick at which any fighter last started an attack or throw (engage deadline, D-47). */
    private int $lastAttackTick = 0;
    /** @var list<list<array{int, int}>>|null */
    private ?array $trace = null;
    /**
     * Attacks under way that a shield bearer could cover against (D-51), by attack id, in start order.
     *
     * @var array<int, array{id: int, attacker: int, target: int, attack: string, sourceX: int, laneY: int, releaseAt: int, speed: int, launched: bool}>
     */
    private array $threats = [];
    private readonly TargetSelector $targets;
    private readonly CoverPlanner $cover;

    public function __construct(private readonly CombatRules $rules)
    {
        $this->c = $rules->config;
        $arena = $this->c['arena'];
        $this->targets = new TargetSelector((int) $this->c['targeting']['depth_weight'], (int) $this->c['targeting']['switch_margin']);
        $this->cover = new CoverPlanner(
            (int) $arena['min_separation'],
            (int) $arena['body_depth'],
            (int) $arena['lane_tolerance'],
            (int) $this->c['movement']['step_ticks'],
            (int) $this->c['movement']['lane_speed'],
        );
    }

    /**
     * Records every fighter's server-side position after each tick in BattleResult::$trace.
     * Used by tests to check that the event log alone reproduces the movement.
     */
    public function withTrace(): self
    {
        $clone = clone $this;
        $clone->tracing = true;

        return $clone;
    }

    /**
     * @param list<FighterSetup> $setups the same number of fighters on each side; within a side, lineup order
     */
    public function run(array $setups, int $seed): BattleResult
    {
        $teams = [0 => [], 1 => []];
        foreach ($setups as $setup) {
            $teams[$setup->side][] = $setup;
        }
        $size = count($teams[0]);
        if ($size < 1 || $size !== count($teams[1]) || $size > (int) $this->c['arena']['max_team_size']) {
            throw new InvalidArgumentException('A battle needs the same number of fighters (1 to '
                . $this->c['arena']['max_team_size'] . ') on each side.');
        }

        $this->rng = new Randomizer(new Xoshiro256StarStar($seed));
        $this->injuryRng = isset($this->c['injuries'])
            ? new Randomizer(new Xoshiro256StarStar(hash('sha256', 'injuries:' . $seed, true)))
            : null;
        $this->events = [];
        $this->schedule = [];
        $this->threats = [];
        $this->nextAttackId = 0;
        $this->lastAttackTick = 0;
        $this->trace = $this->tracing ? [] : null;
        $this->fighters = [];
        for ($slot = 0; $slot < $size; $slot++) {
            foreach ([0, 1] as $side) {
                $setup = $teams[$side][$slot];
                [$x, $y] = $this->startPosition($side, $slot, $size);
                $this->fighters[] = new Fighter(
                    count($this->fighters),
                    $setup,
                    $this->rules->kit($setup->class),
                    $this->rules->strategy($setup->strategy),
                    $this->rules->maxEnergy($setup->traits->endurance),
                    $x,
                    $y,
                    $slot,
                );
            }
        }
        $jitter = (int) $this->c['movement']['depth_jitter'];
        foreach ($this->fighters as $fighter) {
            $fighter->depthOffset = $this->rng->getInt(-$jitter, $jitter);
        }
        $header = $this->header();

        $limit = (int) $this->c['time_limit_ticks'];
        $snapshotEvery = (int) $this->c['energy']['snapshot_every_ticks'];
        $this->emit(0, 'start');

        for ($t = 0; $t < $limit; $t++) {
            $this->processSchedule($t);
            $winner = $this->winnerSide();
            if ($winner !== null) {
                if ($this->trace !== null) {
                    $this->trace[] = array_map(static fn (Fighter $f): array => $f->positionAt($t), $this->fighters);
                }
                $this->emit($t, 'end', ['outcome' => BattleResult::WIN, 'winnerSide' => $winner, 'reason' => 'defeat']);
                return $this->result(BattleResult::WIN, $winner, $t, $header);
            }
            $this->expireStatuses($t);
            $this->tickEnergy($t);
            foreach ($this->fighters as $fighter) {
                $this->decide($t, $fighter);
            }
            if ($t > 0 && $t % $snapshotEvery === 0) {
                $this->emitEnergy($t);
            }
            if ($this->trace !== null) {
                $this->trace[] = array_map(static fn (Fighter $f): array => $f->positionAt($t), $this->fighters);
            }
        }

        $this->emit($limit, 'end', ['outcome' => BattleResult::DRAW, 'winnerSide' => null, 'reason' => 'time_limit']);
        return $this->result(BattleResult::DRAW, null, $limit, $header);
    }

    // ---------------------------------------------------------------- decisions

    /**
     * One fighter's decision for this tick. Everything below is relative to its current target (the enemy it goes
     * after); other fighters matter for stance (any enemy close enough), shield cover (threatened allies) and
     * collisions (everyone's body).
     */
    private function decide(int $t, Fighter $f): void
    {
        if ($f->defeated || $t < $f->busyUntil || $f->isAttacking() || $f->enteringStance
            || $f->isImmobilized($t) || $t < $f->offBalanceUntil) {
            return;
        }
        $o = $this->selectTarget($t, $f);
        if ($o === null) {
            return;
        }
        [$fx, $fy] = $f->positionAt($t);
        [$ox, $oy] = $o->positionAt($t);
        $dist = abs($fx - $ox);
        $laneOk = abs($fy - $oy) <= $this->c['arena']['lane_tolerance'];
        $s = $f->strategy;

        if ($f->resting) {
            if ($f->energy * 100 < $s['rest_until'] * $f->maxEnergy) {
                $f->busyUntil = $t + 1;
                return;
            }
            $f->resting = false;
            $this->emit($t, 'rest_end', ['f' => $f->index]);
        }

        $stance = $this->c['stance'];
        if ($f->inStance) {
            if ($f->energy >= $stance['exit_below'] && $this->threatened($t, $f) && $this->roll($s['stance'])) {
                $f->busyUntil = $t + $stance['review_ticks'];
                return;
            }
            $this->endStance($t, $f);
        }

        if ($f->energy * 100 < $s['rest_below'] * $f->maxEnergy) {
            $this->startRest($t, $f);
            return;
        }

        if ($this->cover($t, $f)) {
            return;
        }

        if (!empty($f->kit['stance']) && $t >= $f->stanceCooldownUntil && $this->threatened($t, $f)
            && $f->energy > $stance['exit_below'] + $stance['drain_per_tick'] * $stance['review_ticks']) {
            if ($this->roll($s['stance'])) {
                $f->stopAt($t);
                $f->enteringStance = true;
                $f->busyUntil = $t + $stance['enter_ticks'];
                $this->schedule[$t + $stance['enter_ticks']][] = ['type' => 'stance', 'f' => $f->index];
                return;
            }
            $f->stanceCooldownUntil = $t + $stance['cooldown_ticks'];
        }

        // A retreat runs for its full (short) duration; the fighter does not attack while backing away.
        if ($f->intent === 'retreat') {
            if ($t < $f->intentUntil && $this->move($t, $f, $o, $fx, $fy, $ox, $oy, $dist, retreat: true)) {
                return;
            }
            $this->endIntent($f);
        }

        $spear = $this->c['spear'];
        if ($f->spears > 0 && $laneOk && $dist >= $spear['min'] && $dist <= $spear['max'] && $f->energy >= $spear['energy']) {
            $this->startThrow($t, $f, $o, 'spear', $fy);
            return;
        }
        $net = $this->c['net'];
        if ($f->hasNet && $laneOk && $dist >= $net['min'] && $dist <= $net['max'] && $f->energy >= $net['energy']) {
            $this->startThrow($t, $f, $o, 'net', $fy);
            return;
        }

        $weapon = $this->meleeWeapon($f, $dist);
        if ($laneOk && $dist <= $weapon['reach']) {
            $attack = $this->chooseAttack($f, $o);
            if ($f->energy < $this->c['attacks'][$attack]['energy']) {
                $attack = 'normal';
            }
            if ($f->energy < $this->c['attacks'][$attack]['energy']) {
                $this->startRest($t, $f);
                return;
            }
            $a = $this->c['attacks'][$attack];
            $this->startAttack($t, $f, $o, $attack, $weapon, $a['windup'], $a['recovery'], $a['energy']);
            return;
        }

        // Nothing in reach: follow the movement intent (docs/06 §2.1).
        if ($f->intent === null || $t >= $f->intentUntil) {
            $this->chooseIntent($t, $f, $o, $fx, $dist);
        }
        if ($f->intent === 'observe' && ($o->resting || $o->isImmobilized($t) || $t < $o->offBalanceUntil)) {
            $this->endIntent($f);
            $this->startIntent($t, $f, 'approach', $this->c['behaviour']['approach_ticks']);
        }
        if ($f->intent === 'observe') {
            $f->busyUntil = $t + 1; // Stands and watches; re-checks every tick so it can still strike or react.
            return;
        }
        if ($f->intent === 'retreat') {
            if ($this->move($t, $f, $o, $fx, $fy, $ox, $oy, $dist, retreat: true)) {
                return;
            }
            $this->endIntent($f);
            $this->startIntent($t, $f, 'approach', $this->c['behaviour']['approach_ticks']);
        }
        if (!$this->move($t, $f, $o, $fx, $fy, $ox, $oy, $dist)) {
            $f->busyUntil = $t + 1;
        }
    }

    /**
     * Picks the next movement intent (D-47). Deterministic: every random choice uses the battle's seeded engine.
     *
     *  - approach: walk toward the opponent and line up in depth;
     *  - observe: stand and watch for a few ticks (not twice in a row, only at moderate distance);
     *  - retreat: back away briefly (only when close, with room behind, and after a cooldown).
     *
     * Only approach is allowed when nobody has attacked for a while (the fight must go on) or when the opponent is
     * open (resting, netted, off balance). The chosen intent holds for a rolled number of ticks, which prevents
     * flickering between approaching and retreating.
     */
    private function chooseIntent(int $t, Fighter $f, Fighter $o, int $fx, int $dist): void
    {
        $b = $this->c['behaviour'];
        $s = $f->strategy;
        $previous = $f->intent ?? $f->lastIntent;
        $forced = $t - $this->lastAttackTick > $b['engage_deadline_ticks'];
        $opportunity = $o->resting || $o->isImmobilized($t) || $t < $o->offBalanceUntil;

        if (!$forced && !$opportunity) {
            $arena = $this->c['arena'];
            $awayDir = $fx >= $o->positionAt($t)[0] ? 1 : -1;
            $spaceBehind = $awayDir > 0 ? $arena['width'] - $arena['wall_margin'] - $fx : $fx - $arena['wall_margin'];
            $canRetreat = $previous !== 'retreat' && $t >= $f->retreatCooldownUntil
                && $dist <= (int) $f->kit['weapon'][1] + $b['retreat_margin'] && $spaceBehind >= $b['retreat_wall_space'];
            $canObserve = $previous !== 'observe' && $dist <= $b['observe_max_distance'];

            $pressured = $f->health * 100 * $o->setup->maxHealth < ($o->health * 100 - $b['pressure_health_gap'] * $o->setup->maxHealth) * $f->setup->maxHealth
                || $f->energy * 100 < $b['pressure_energy_percent'] * $f->maxEnergy;
            $retreatChance = $canRetreat ? $s['retreat'] * ($pressured ? 2 : 1) : 0;
            // Waiting out a Murmillo's stance drains his energy, so observing is likelier against one.
            $observeChance = $canObserve ? $s['observe'] * ($o->inStance ? 2 : 1) : 0;

            $roll = $this->rng->getInt(1, 100);
            if ($roll <= $retreatChance) {
                $this->startIntent($t, $f, 'retreat', $b['retreat_ticks']);
                $f->retreatCooldownUntil = $t + $b['retreat_cooldown_ticks'];
                return;
            }
            if ($roll <= $retreatChance + $observeChance) {
                $this->startIntent($t, $f, 'observe', $b['observe_ticks']);
                $this->emit($t, 'observe', ['f' => $f->index, 'until' => $f->intentUntil]);
                return;
            }
        }
        $this->startIntent($t, $f, 'approach', $b['approach_ticks']);
        // A fresh approach also picks a fresh preferred depth offset.
        $jitter = (int) $this->c['movement']['depth_jitter'];
        $f->depthOffset = $this->rng->getInt(-$jitter, $jitter);
    }

    /**
     * @param array{int, int} $ticks [min, max]
     */
    private function startIntent(int $t, Fighter $f, string $intent, array $ticks): void
    {
        $f->intent = $intent;
        $f->intentUntil = $t + $this->rng->getInt($ticks[0], $ticks[1]);
    }

    private function endIntent(Fighter $f): void
    {
        $f->lastIntent = $f->intent;
        $f->intent = null;
    }

    // ---------------------------------------------------------------- teams

    /**
     * The enemy $f goes after (D-49): nearest living enemy on both axes, kept unless another is clearly closer.
     * Logs a `target` event whenever it changes (also the first choice).
     */
    private function selectTarget(int $t, Fighter $f): ?Fighter
    {
        $enemies = [];
        foreach ($this->fighters as $g) {
            if ($g->team() !== $f->team() && !$g->defeated) {
                $enemies[$g->index] = $g->positionAt($t);
            }
        }
        $chosen = $this->targets->choose($f->positionAt($t), $enemies, $f->target);
        if ($chosen !== null && $chosen !== $f->target) {
            $f->target = $chosen;
            $this->emit($t, 'target', ['f' => $f->index, 'target' => $chosen]);
        }

        return $chosen === null ? null : $this->fighters[$chosen];
    }

    /** Whether any living enemy is close enough for a Murmillo to consider his stance. */
    private function threatened(int $t, Fighter $f): bool
    {
        [$fx] = $f->positionAt($t);
        foreach ($this->fighters as $g) {
            if ($g->team() !== $f->team() && !$g->defeated && abs($fx - $g->positionAt($t)[0]) <= $this->threat($g)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Shield cover (D-51). A fighter whose shield is at least `protect.min_shield` may step between an ally and an
     * attack meant for that ally, instead of pursuing its own target:
     *
     *  - each attack is considered once, and only if the bearer can physically reach a spot on the attack's line
     *    before it lands (CoverPlanner); then the strategy's `protect` chance decides;
     *  - the bearer walks there in normal steps (`move` intent protect) and holds until the attack is over;
     *  - whether the attack is really taken on the shield is decided when it lands, from actual positions.
     *
     * @return bool true when the fighter spent this decision on cover
     */
    private function cover(int $t, Fighter $f): bool
    {
        $p = $this->c['protect'];
        if ((int) ($f->kit['shield'] ?? 0) < $p['min_shield']) {
            return false;
        }
        if ($f->covering !== null) {
            $threat = $this->threats[$f->covering['threat']] ?? null;
            if ($threat === null || !$this->threatLive($threat) || $f->inStance || $f->resting) {
                $this->endCover($t, $f);
                return false;
            }
            // The ally may have moved: plan again from the current situation, and give up once it is out of reach.
            $spot = $this->coverSpot($t, $f, $this->fighters[$f->covering['ally']], $threat);
            if ($spot === null) {
                $this->endCover($t, $f);
                return false;
            }
            [$fx, $fy] = $f->positionAt($t);
            if (!$this->stepToward($t, $f, $fx, $fy, $spot[0], $spot[1], 'protect')) {
                $f->busyUntil = $t + 1; // In position: hold the shield up.
            }
            return true;
        }
        if ($t < $f->coverCooldownUntil || $f->inStance || $f->resting) {
            return false;
        }
        foreach ($this->threats as $id => $threat) {
            $ally = $this->fighters[$threat['target']];
            if (isset($f->consideredThreats[$id]) || $ally === $f || $ally->team() !== $f->team() || !$this->threatLive($threat)) {
                continue;
            }
            $f->consideredThreats[$id] = true;
            $spot = $this->coverSpot($t, $f, $ally, $threat);
            if ($spot === null || !$this->roll($f->strategy['protect'])) {
                continue;
            }
            $f->covering = ['threat' => $id, 'ally' => $ally->index];
            $this->emit($t, 'protect', ['f' => $f->index, 'ally' => $ally->index, 'attacker' => $threat['attacker'], 'attack' => $threat['attack']]);
            [$fx, $fy] = $f->positionAt($t);
            if (!$this->stepToward($t, $f, $fx, $fy, $spot[0], $spot[1], 'protect')) {
                $f->busyUntil = $t + 1;
            }
            return true;
        }

        return false;
    }

    /**
     * Where $f must stand to cover $ally against $threat, if he can get there in time. The ally is taken where it is
     * heading (the end of its current step), since an ally walking toward the attacker moves the spot along.
     *
     * @param array{id: int, attacker: int, target: int, attack: string, sourceX: int, laneY: int, releaseAt: int, speed: int, launched: bool} $threat
     * @return array{int, int}|null
     */
    private function coverSpot(int $t, Fighter $f, Fighter $ally, array $threat): ?array
    {
        return $this->cover->plan(
            $f->positionAt($t),
            $this->rules->speed($f->setup->traits->agility),
            [$ally->toX, $ally->toY],
            $threat['sourceX'],
            $threat['laneY'],
            $threat['releaseAt'] - $t,
            $threat['speed'],
        );
    }

    private function endCover(int $t, Fighter $f): void
    {
        $f->covering = null;
        $f->coverCooldownUntil = $t + (int) $this->c['protect']['cooldown_ticks'];
    }

    /**
     * @param array{id: int, attacker: int, target: int, attack: string, sourceX: int, laneY: int, releaseAt: int, speed: int, launched: bool} $threat
     */
    private function threatLive(array $threat): bool
    {
        if ($this->fighters[$threat['target']]->defeated) {
            return false;
        }
        $attacker = $this->fighters[$threat['attacker']];
        return $threat['launched'] || (!$attacker->defeated && $attacker->pendingAttack === $threat['id']);
    }

    /**
     * One step (step_ticks long, normal speeds) toward a point, with body collisions. False when already there or
     * blocked.
     */
    private function stepToward(int $t, Fighter $f, int $fx, int $fy, int $x, int $y, string $intent): bool
    {
        $m = $this->c['movement'];
        $steps = (int) $m['step_ticks'];
        $speed = $this->rules->speed($f->setup->traits->agility) * $steps;
        $lane = $m['lane_speed'] * $steps;
        $nx = $fx + CombatRules::clamp($x - $fx, -$speed, $speed);
        $ny = $fy + CombatRules::clamp($y - $fy, -$lane, $lane);
        [$nx, $ny] = $this->clipStep($t, $f, $fx, $fy, $nx, $ny, null);
        [$nx, $ny] = $this->clearStep($t, $f, $fx, $fy, $nx, $ny, $steps);

        return $this->startMove($t, $f, $fx, $fy, $nx, $ny, $steps, $intent);
    }

    /**
     * The living shield bearer covering $d who stands in the way of an attack from $sourceX in lane $laneY,
     * if any (lowest index first). His cover ends either way once the attack lands.
     */
    private function interceptor(int $t, Fighter $d, int $sourceX, int $laneY): ?Fighter
    {
        [$dx] = $d->positionAt($t);
        foreach ($this->fighters as $g) {
            if ($g->defeated || $g->covering === null || $g->covering['ally'] !== $d->index || $g->isImmobilized($t)) {
                continue;
            }
            if ($this->cover->blocks($g->positionAt($t), $sourceX, $dx, $laneY)) {
                return $g;
            }
        }

        return null;
    }

    /**
     * Starting spot of a fighter. 1x1: x from start_x, random depth (unchanged). Teams: each lineup slot gets its own
     * depth band (bands at least body_depth apart), and later slots stand a little further back.
     *
     * @return array{int, int}
     */
    private function startPosition(int $side, int $slot, int $size): array
    {
        $arena = $this->c['arena'];
        if ($size === 1) {
            return [$arena['start_x'][$side], $this->rng->getInt($arena['start_y_min'], $arena['start_y_max'])];
        }
        $band = intdiv($arena['start_y_max'] - $arena['start_y_min'], $size);
        $low = $arena['start_y_min'] + $slot * $band;
        $outward = $side === 0 ? -1 : 1;

        return [
            $arena['start_x'][$side] + $outward * $slot * (int) $arena['team_start_stagger'],
            $this->rng->getInt($low, $low + max(0, $band - (int) $arena['body_depth'])),
        ];
    }

    /** The side that has won (the other side has nobody standing), or null while both sides fight on. */
    private function winnerSide(): ?int
    {
        $standing = [0 => 0, 1 => 0];
        foreach ($this->fighters as $f) {
            if (!$f->defeated) {
                $standing[$f->team()]++;
            }
        }
        foreach ([0, 1] as $side) {
            if ($standing[$side] === 0) {
                return 1 - $side;
            }
        }

        return null;
    }

    private function chooseAttack(Fighter $f, Fighter $o): string
    {
        if ($o->inStance && $this->roll($this->c['kick_vs_stance_percent'])) {
            return 'kick';
        }
        if ($this->roll($f->strategy['heavy'])) {
            return 'heavy';
        }
        return $this->roll($this->c['kick_percent']) ? 'kick' : 'normal';
    }

    /**
     * Plans one movement step (step_ticks long) and logs it as a `move` event.
     *
     * Depth (D-46): the fighter aims at the opponent's destination depth plus its small personal offset, and
     * corrects any difference larger than the dead band, while walking. When the opponent is near on X but
     * out of lane, the step only changes depth: lining up comes before closing in.
     * Retreat (D-47): backs away on X at reduced speed, still keeping level with the opponent in depth.
     *
     * @return bool false when there is nothing to move (already in place, or no room to back away)
     */
    private function move(int $t, Fighter $f, Fighter $o, int $fx, int $fy, int $ox, int $oy, int $dist, bool $retreat = false): bool
    {
        $m = $this->c['movement'];
        $arena = $this->c['arena'];
        $steps = (int) $m['step_ticks'];
        $toward = $ox > $fx ? 1 : -1;
        $speed = $this->rules->speed($f->setup->traits->agility) * $steps;

        $preferredY = $this->holdsDepth($t, $f, $o, $fy, $ox, $oy)
            ? $fy
            : CombatRules::clamp($o->toY + $this->laneOffset($t, $f, $o, $fx), $m['depth_min'], $m['depth_max']);
        $depthGap = $preferredY - $fy;
        $outOfLane = abs($oy - $fy) > $arena['lane_tolerance'];
        $advancing = false;

        $newX = $fx;
        if ($retreat) {
            $newX = $fx - $toward * intdiv($speed * $m['retreat_speed_percent'], 100);
        } elseif ($dist < $arena['min_separation']) {
            // Team fights only (in 1x1 fighters never get this close): ended up beside the target after passing it
            // in another lane. Make room on X first, then line up.
            $newX = $fx - $toward * min($speed, $arena['min_separation'] - $dist);
        } elseif (!($outOfLane && $dist <= $m['depth_priority_distance'])) {
            $desired = (int) $f->kit['weapon'][1] - 5;
            $spear = $this->c['spear'];
            $net = $this->c['net'];
            if ($f->spears > 0 && $dist >= $spear['min']) {
                $desired = min($dist, $spear['max'] - 10);
            } elseif ($f->hasNet && $dist >= $net['min']) {
                $desired = min($dist, $net['max'] - 10);
            }
            $need = $dist - $desired;
            if ($need > 0) {
                $advancing = true;
                $newX = $fx + $toward * min($need, $speed);
                // Never walk into or past the opponent (also where the opponent is heading).
                $newX = $toward > 0
                    ? max($fx, min($newX, min($ox, $o->toX) - $arena['min_separation']))
                    : min($fx, max($newX, max($ox, $o->toX) + $arena['min_separation']));
            }
        }
        $newX = CombatRules::clamp($newX, $arena['wall_margin'], $arena['width'] - $arena['wall_margin']);

        $newY = $fy;
        $laneStep = $m['lane_speed'] * $steps;
        if (abs($depthGap) > $m['depth_deadband']) {
            $newY = $fy + CombatRules::clamp($depthGap, -$laneStep, $laneStep);
        }

        // Bodies (D-50): never end a step inside, or pass through, another fighter. The target is already handled
        // above (never closer than min_separation on X), exactly as in 1x1.
        [$newX, $newY, $blocker] = $this->clipStep($t, $f, $fx, $fy, $newX, $newY, $o);
        if ($blocker !== null && $advancing && abs($newX - $fx) < intdiv($speed, 2)) {
            // Someone else stands in the way: step around them in depth, toward the preferred side.
            [$bx, $by] = $blocker->positionAt($t);
            $side = $preferredY !== $by ? ($preferredY > $by ? 1 : -1) : ($fy >= $by ? 1 : -1);
            $aroundY = $by + $side * $arena['body_depth'];
            if ($aroundY < $m['depth_min'] || $aroundY > $m['depth_max']) {
                $aroundY = $by - $side * $arena['body_depth']; // No room on that side: go round the other way.
            }
            $sideY = $fy + CombatRules::clamp($aroundY - $fy, -$laneStep, $laneStep);
            [$sideX, $sideY] = $this->clipStep($t, $f, $fx, $fy, $newX, $sideY, $o);
            if ($sideY !== $fy) {
                $newX = $sideX;
                $newY = $sideY;
            }
        }

        [$newX, $newY] = $this->clearStep($t, $f, $fx, $fy, $newX, $newY, $steps);
        if ($retreat && $newX === $fx) {
            return false; // Against the wall (or an ally): a retreat ends.
        }

        return $this->startMove($t, $f, $fx, $fy, $newX, $newY, $steps, $retreat ? 'retreat' : 'approach');
    }

    /**
     * Starts a step from [$fx, $fy] to [$x, $y] and logs it. False when there is nothing to move.
     */
    private function startMove(int $t, Fighter $f, int $fx, int $fy, int $x, int $y, int $ticks, string $intent): bool
    {
        if ($x === $fx && $y === $fy) {
            return false;
        }
        $f->fromX = $fx;
        $f->fromY = $fy;
        $f->toX = $x;
        $f->toY = $y;
        $f->moveStart = $t;
        $f->moveEnd = $t + $ticks;
        $f->busyUntil = $t + $ticks;
        $this->emit($t, 'move', ['f' => $f->index, 'from' => [$fx, $fy], 'to' => [$x, $y], 'ticks' => $ticks, 'intent' => $intent]);

        return true;
    }

    /**
     * Shortens a planned step so that the mover's body (min_separation wide, body_depth deep) does not end inside,
     * or pass through, the body of any other living fighter, where it stands now or where it is heading. A depth
     * change that would slide into someone standing alongside is dropped. $ignore (the mover's target) is skipped
     * because callers keep their own, stricter rule for it.
     *
     * @return array{int, int, Fighter|null} clipped X and Y, and the fighter that stopped the step on X
     */
    private function clipStep(int $t, Fighter $f, int $fx, int $fy, int $x, int $y, ?Fighter $ignore): array
    {
        $sep = (int) $this->c['arena']['min_separation'];
        $depth = (int) $this->c['arena']['body_depth'];
        $blocker = null;
        foreach ($this->fighters as $g) {
            if ($g === $f || $g === $ignore || $g->defeated) {
                continue;
            }
            foreach ([$g->positionAt($t), [$g->toX, $g->toY]] as [$gx, $gy]) {
                if (abs($y - $gy) >= $depth) {
                    continue;
                }
                $dir = $x <=> $fx;
                if ($dir === 0 || ($gx - $fx) * $dir <= 0) {
                    // Not walking toward g on X: only a sideways slide into it is a problem.
                    if (abs($x - $gx) < $sep && abs($fy - $gy) >= $depth) {
                        $y = $fy;
                    }
                    continue;
                }
                $limit = $gx - $dir * $sep;
                if (($x - $limit) * $dir > 0) {
                    $x = ($limit - $fx) * $dir > 0 ? $limit : $fx;
                    $blocker = $g;
                }
            }
        }

        return [$x, $y, $blocker];
    }

    /**
     * Makes sure a planned step does not cut through anyone on the way: the mover's position on every tick of the
     * step is checked against where each other living fighter will be on that tick (by its own current plan; a
     * fighter that plans later checks against this one). Falls back to the step without the depth change, then to
     * half the X distance, then to standing still. Bodies already overlapping at the start are left to separate.
     *
     * @return array{int, int}
     */
    private function clearStep(int $t, Fighter $f, int $fx, int $fy, int $x, int $y, int $ticks, ?Fighter $ignore = null): array
    {
        $halfX = $fx + intdiv($x - $fx, 2);
        foreach ([[$x, $y], [$x, $fy], [$halfX, $y], [$halfX, $fy], [$fx, $y]] as [$cx, $cy]) {
            if ($this->pathClear($t, $f, $fx, $fy, $cx, $cy, $ticks, $ignore)) {
                return [$cx, $cy];
            }
        }

        return [$fx, $fy];
    }

    private function pathClear(int $t, Fighter $f, int $fx, int $fy, int $x, int $y, int $ticks, ?Fighter $ignore = null): bool
    {
        $sep = (int) $this->c['arena']['min_separation'];
        $depth = (int) $this->c['arena']['body_depth'];
        foreach ($this->fighters as $g) {
            if ($g === $f || $g === $ignore || $g->defeated) {
                continue;
            }
            [$gx, $gy] = $g->positionAt($t);
            if (abs($fx - $gx) < $sep && abs($fy - $gy) < $depth) {
                continue;
            }
            for ($k = 1; $k <= $ticks; $k++) {
                [$gx, $gy] = $g->positionAt($t + $k);
                if (abs($fx + intdiv(($x - $fx) * $k, $ticks) - $gx) < $sep && abs($fy + intdiv(($y - $fy) * $k, $ticks) - $gy) < $depth) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Depth offset from the target's depth this fighter aims for (D-50). Alone on its side of the target it uses its
     * personal offset (as in 1x1). When allies go after the same enemy from the same side, they spread over lanes
     * `shared_lane_offset` apart in their current top-to-bottom order, so they flank it without crossing paths and
     * both stay within striking lane.
     */
    private function laneOffset(int $t, Fighter $f, Fighter $o, int $fx): int
    {
        $group = $this->laneGroup($t, $f, $o, $fx);
        if (count($group) < 2) {
            return $f->depthOffset;
        }
        $rank = array_search($f->index, array_column($group, 1), true);
        $step = (int) $this->c['teams']['shared_lane_offset'];

        return CombatRules::clamp(($rank * 2 - (count($group) - 1)) * $step, -$this->maxLaneOffset(), $this->maxLaneOffset());
    }

    /**
     * $f and its allies going after $o from $f's side of it, as [depth, index] sorted top to bottom.
     *
     * @return list<array{int, int}>
     */
    private function laneGroup(int $t, Fighter $f, Fighter $o, int $fx): array
    {
        [$ox] = $o->positionAt($t);
        $mySide = $fx <=> $ox;
        $group = [];
        foreach ($this->fighters as $g) {
            if ($g->team() === $f->team() && !$g->defeated && $g->target === $o->index) {
                [$gx, $gy] = $g->positionAt($t);
                if (($gx <=> $ox) === $mySide) {
                    $group[] = [$gy, $g->index];
                }
            }
        }
        sort($group);

        return $group;
    }

    /** Never so far out of the target's depth that a strike from there would be out of lane. */
    private function maxLaneOffset(): int
    {
        return (int) $this->c['arena']['lane_tolerance'] - (int) $this->c['movement']['depth_deadband'] - 1;
    }

    /**
     * Whether $f should keep its depth instead of lining up with $o (D-50): $o comes at $f together with an ally
     * from the same side, so $o deliberately stands a lane slot above or below $f. Following it would make the
     * pair walk sideways together until they reach the wall. Never true in 1x1 (nobody shares a lane there).
     */
    private function holdsDepth(int $t, Fighter $f, Fighter $o, int $fy, int $ox, int $oy): bool
    {
        return $o->target === $f->index
            && abs($oy - $fy) <= $this->maxLaneOffset()
            && count($this->laneGroup($t, $o, $f, $ox)) >= 2;
    }

    // ---------------------------------------------------------------- starting actions

    /**
     * @param array{name: string, reach: int, damage: int} $weapon
     */
    private function startAttack(int $t, Fighter $f, Fighter $o, string $attack, array $weapon, int $windup, int $recovery, int $energy): void
    {
        $f->stopAt($t);
        $f->spend($energy);
        $f->pendingAttack = ++$this->nextAttackId;
        $f->busyUntil = $f->attackBusyUntil = $t + $windup + $recovery;
        $this->lastAttackTick = $t;
        $f->pendingReach = $weapon['reach'];
        $f->pendingResolveAt = $t + $windup;
        $this->schedule[$t + $windup][] = [
            'type' => 'attack', 'id' => $f->pendingAttack, 'f' => $f->index, 'target' => $o->index,
            'attack' => $attack, 'weapon' => $weapon,
        ];
        [$ax, $ay] = $f->positionAt($t);
        $this->threats[$f->pendingAttack] = [
            'id' => $f->pendingAttack, 'attacker' => $f->index, 'target' => $o->index, 'attack' => $attack,
            'sourceX' => $ax, 'laneY' => $ay, 'releaseAt' => $t + $windup, 'speed' => 0, 'launched' => false,
        ];
        $this->emit($t, 'windup', [
            'f' => $f->index, 'target' => $o->index, 'attack' => $attack, 'weapon' => $weapon['name'], 'ticks' => $windup,
        ]);
        $this->pressForward($t, $f, $o, $weapon['reach'], $windup);
    }

    /**
     * Follow-up strikes and counters start right after a light knockback (D-48) and may begin just out of reach.
     * The attacker then steps in during the windup, by at most the light hit knockback distance, so the push does
     * not cancel the Dimachaerus second strike, the Thraex shield bash, or counters. Also used when a fighter is pushed
     * lightly during its own windup. Steps in by at most twice the light hit knockback. Logged as a `move` (intent press).
     */
    private function pressForward(int $t, Fighter $f, Fighter $o, int $reach, int $ticks): void
    {
        $arena = $this->c['arena'];
        [$fx, $fy] = $f->positionAt($t);
        [$ox] = $o->positionAt($t);
        $gap = abs($ox - $fx) - ($reach - 2);
        if ($gap <= 0) {
            return;
        }
        $toward = $ox > $fx ? 1 : -1;
        $step = min($gap, 2 * (int) $this->c['light_knockback']['hit']);
        $newX = $toward > 0
            ? min($fx + $step, $ox - $arena['min_separation'])
            : max($fx - $step, $ox + $arena['min_separation']);
        [$newX] = $this->clipStep($t, $f, $fx, $fy, $newX, $fy, $o);
        // Everyone is checked tick by tick. In 1x1 the target is left to the X rule above, which keeps 1x1 logs
        // exactly as before team battles existed (it may let a press end a few units into a moving target for a tick).
        [$newX] = $this->clearStep($t, $f, $fx, $fy, $newX, $fy, $ticks, count($this->fighters) === 2 ? $o : null);
        if ($newX === $fx || ($newX - $fx) * $toward < 0) {
            return;
        }
        if ($this->threats[$f->pendingAttack] ?? null) {
            $this->threats[$f->pendingAttack]['sourceX'] = $newX;
        }
        $f->fromX = $fx;
        $f->fromY = $fy;
        $f->toX = $newX;
        $f->toY = $fy;
        $f->moveStart = $t;
        $f->moveEnd = $t + $ticks;
        $this->emit($t, 'move', ['f' => $f->index, 'from' => [$fx, $fy], 'to' => [$newX, $fy], 'ticks' => $ticks, 'intent' => 'press']);
    }

    private function startThrow(int $t, Fighter $f, Fighter $o, string $kind, int $fromY): void
    {
        $p = $this->c[$kind];
        $f->stopAt($t);
        $f->spend($p['energy']);
        $f->pendingAttack = ++$this->nextAttackId;
        $f->busyUntil = $f->attackBusyUntil = $t + $p['windup'] + $p['recovery'];
        $this->lastAttackTick = $t;
        $this->schedule[$t + $p['windup']][] = [
            'type' => 'throw', 'id' => $f->pendingAttack, 'f' => $f->index, 'target' => $o->index, 'attack' => $kind,
            'fromY' => $fromY,
        ];
        $this->threats[$f->pendingAttack] = [
            'id' => $f->pendingAttack, 'attacker' => $f->index, 'target' => $o->index, 'attack' => $kind,
            'sourceX' => $f->positionAt($t)[0], 'laneY' => $fromY, 'releaseAt' => $t + $p['windup'],
            'speed' => (int) $p['speed'], 'launched' => false,
        ];
        $this->emit($t, 'windup', [
            'f' => $f->index, 'target' => $o->index, 'attack' => $kind, 'weapon' => $kind, 'ticks' => $p['windup'],
        ]);
    }

    private function startRest(int $t, Fighter $f): void
    {
        $f->stopAt($t);
        $f->resting = true;
        $f->busyUntil = $t + 1;
        $this->emit($t, 'rest_start', ['f' => $f->index]);
    }

    // ---------------------------------------------------------------- scheduled actions

    private function processSchedule(int $t): void
    {
        $items = $this->schedule[$t] ?? [];
        unset($this->schedule[$t]);
        foreach ($items as $item) {
            $f = $this->fighters[$item['f']];
            if ($item['type'] === 'stance') {
                if ($f->enteringStance && !$f->defeated) {
                    $f->enteringStance = false;
                    $f->inStance = true;
                    $this->emit($t, 'stance_start', ['f' => $f->index]);
                }
                continue;
            }
            $target = $this->fighters[$item['target']];
            if ($item['type'] !== 'throw') {
                unset($this->threats[$item['id']]); // A strike or a thrown weapon gets where it was going now.
            }
            if ($f->defeated || $target->defeated) {
                continue;
            }
            if ($item['type'] === 'arrive') {
                $this->arrive($t, $f, $target, $item['attack'], $item['fromX'], $item['fromY']);
                continue;
            }
            if ($f->pendingAttack !== $item['id']) {
                continue; // interrupted
            }
            $f->pendingAttack = 0;
            if ($item['type'] === 'throw') {
                $this->launch($t, $item['id'], $f, $target, $item['attack'], $item['fromY']);
            } else {
                $this->resolveMelee($t, $f, $target, $item['attack'], $item['weapon']);
            }
        }
    }

    /**
     * @param array{name: string, reach: int, damage: int} $weapon
     */
    private function resolveMelee(int $t, Fighter $a, Fighter $d, string $attack, array $weapon): void
    {
        [$ax, $ay] = $a->positionAt($t);
        [$dx, $dy] = $d->positionAt($t);
        $guard = $this->interceptor($t, $d, $ax, $ay);
        if ($guard !== null && abs($ax - $guard->positionAt($t)[0]) <= $weapon['reach']) {
            // The strike lands on the shield bearer who stepped in front of the ally (D-51). No follow-ups.
            $this->emit($t, 'intercepted', ['f' => $guard->index, 'ally' => $d->index, 'attacker' => $a->index, 'attack' => $attack]);
            $this->endCover($t, $guard);
            $this->strike($t, $a, $guard, $attack, $weapon['damage']);
            return;
        }
        if (abs($ax - $dx) > $weapon['reach'] || abs($ay - $dy) > $this->c['arena']['lane_tolerance']) {
            $this->emit($t, 'missed', ['f' => $a->index, 'target' => $d->index, 'attack' => $attack]);
            return;
        }

        $this->strike($t, $a, $d, $attack, $weapon['damage']);

        if (!in_array($attack, self::WEAPON_ATTACKS, true) || $d->defeated
            || $a->isImmobilized($t) || $t < $a->offBalanceUntil || $a->resting) {
            return;
        }
        $second = $this->c['second_strike'];
        if (!empty($a->kit['second_strike']) && $a->energy >= $second['energy']) {
            $this->startAttack($t, $a, $d, 'second_strike', $weapon, $second['delay'], $this->c['attacks']['normal']['recovery'], $second['energy']);
            return;
        }
        $bash = $this->c['shield_bash'];
        if (!empty($a->kit['shield_bash']) && $a->energy >= $bash['energy'] && $this->roll($bash['chance'])) {
            $shield = ['name' => 'shield', 'reach' => $weapon['reach'], 'damage' => $bash['damage']];
            $this->startAttack($t, $a, $d, 'shield_bash', $shield, $bash['delay'], $this->c['attacks']['normal']['recovery'], $bash['energy']);
        }
    }

    private function launch(int $t, int $id, Fighter $a, Fighter $d, string $kind, int $fromY): void
    {
        if ($kind === 'spear') {
            $a->spears--;
        } else {
            $a->hasNet = false;
        }
        [$ax] = $a->positionAt($t);
        [$dx] = $d->positionAt($t);
        $ticks = max(1, intdiv(abs($dx - $ax) + $this->c[$kind]['speed'] - 1, $this->c[$kind]['speed']));
        $this->schedule[$t + $ticks][] = [
            'type' => 'arrive', 'id' => $id, 'f' => $a->index, 'target' => $d->index, 'attack' => $kind, 'fromX' => $ax, 'fromY' => $fromY,
        ];
        if (isset($this->threats[$id])) {
            $this->threats[$id]['launched'] = true;
            $this->threats[$id]['sourceX'] = $ax;
        }
        $this->emit($t, 'projectile', ['f' => $a->index, 'target' => $d->index, 'kind' => $kind, 'from' => $ax, 'to' => $dx, 'ticks' => $ticks]);
    }

    private function arrive(int $t, Fighter $a, Fighter $d, string $kind, int $fromX, int $fromY): void
    {
        $guard = $this->interceptor($t, $d, $fromX, $fromY);
        if ($guard !== null) {
            // The spear or net flies into the shield bearer covering the ally (D-51); he defends as usual.
            $this->emit($t, 'intercepted', ['f' => $guard->index, 'ally' => $d->index, 'attacker' => $a->index, 'attack' => $kind]);
            $this->endCover($t, $guard);
            $this->strike($t, $a, $guard, $kind, $kind === 'spear' ? $this->c['spear']['damage'] : 0);
            return;
        }
        [, $dy] = $d->positionAt($t);
        if (abs($dy - $fromY) > $this->c['arena']['lane_tolerance']) {
            $this->emit($t, 'missed', ['f' => $a->index, 'target' => $d->index, 'attack' => $kind]);
            return;
        }
        $this->strike($t, $a, $d, $kind, $kind === 'spear' ? $this->c['spear']['damage'] : 0);
    }

    // ---------------------------------------------------------------- resolution (docs/06 §4)

    private function strike(int $t, Fighter $a, Fighter $d, string $attack, int $weaponDamage): void
    {
        if ($d->isImmobilized($t)) {
            $this->hit($t, $a, $d, $attack, $weaponDamage);
            return;
        }

        if ($d->inStance) {
            if ($attack === 'kick') {
                $this->endStance($t, $d);
                $this->hit($t, $a, $d, $attack, $weaponDamage);
                return;
            }
            if ($attack !== 'net') {
                $this->emit($t, 'blocked', ['f' => $a->index, 'target' => $d->index, 'attack' => $attack, 'by' => 'stance']);
                if ($attack === 'heavy' || $attack === 'shield_bash') {
                    $this->knockback($t, $d, $a, $this->c['stance']['push'], 'stance');
                    $d->spend($this->c['stance']['push_energy']);
                }
                return;
            }
            // The net still entangles a Murmillo in stance (D-35); he cannot dodge it.
            $this->rollToHit($t, $a, $d, $attack, $weaponDamage);
            return;
        }

        if ($this->canDefend($t, $d) && $this->roll($this->defendChance($d))) {
            [$method, $chance, $cost] = $this->chooseDefence($a, $d, $attack);
            $d->spend($cost);
            if (!$this->roll($chance)) {
                $this->hit($t, $a, $d, $attack, $weaponDamage);
                return;
            }
            $def = $this->c['defence'];
            if ($method === 'dodge') {
                $this->emit($t, 'dodged', ['f' => $a->index, 'target' => $d->index, 'attack' => $attack]);
                if ($attack === 'heavy') {
                    $a->spend($def['heavy_dodge_attacker_energy']);
                }
            } else {
                $this->emit($t, 'blocked', ['f' => $a->index, 'target' => $d->index, 'attack' => $attack, 'by' => $method]);
                if ($attack === 'heavy') {
                    $this->knockback($t, $d, $a, $def['heavy_block_knockback'], 'heavy_block');
                    $d->spend($def['heavy_block_energy']);
                } elseif ($attack !== 'spear') {
                    $this->knockback($t, $d, $a, $this->c['light_knockback']['block'], 'block');
                }
            }
            $this->maybeCounter($t, $d, $a, $attack);
            return;
        }

        $this->rollToHit($t, $a, $d, $attack, $weaponDamage);
    }

    private function rollToHit(int $t, Fighter $a, Fighter $d, string $attack, int $weaponDamage): void
    {
        if ($this->roll($this->rules->hitChance($a->setup->traits->accuracy, $d->setup->traits->agility))) {
            $this->hit($t, $a, $d, $attack, $weaponDamage);
            return;
        }
        $this->emit($t, 'missed', ['f' => $a->index, 'target' => $d->index, 'attack' => $attack]);
    }

    private function hit(int $t, Fighter $a, Fighter $d, string $attack, int $weaponDamage): void
    {
        $damage = match ($attack) {
            'net' => 0,
            'kick' => (int) $this->c['attacks']['kick']['damage'],
            'shield_bash' => (int) $this->c['shield_bash']['damage'],
            default => $this->rules->damage(
                $weaponDamage,
                $a->setup->traits->strength,
                $this->multiplier($attack),
                (int) $d->kit['armour'],
                $a->setup->bonus(EquipmentAttribute::StrikeDamage),
                $d->setup->bonus(EquipmentAttribute::BodyProtection),
            ),
        };
        $d->health = max(0, $d->health - $damage);
        // A critical (strong) hit is a heavy attack that lands and deals damage (D-61). Only these may injure.
        $critical = $attack === 'heavy' && $damage > 0;
        $this->emit($t, 'hit', ['f' => $a->index, 'target' => $d->index, 'attack' => $attack, 'damage' => $damage, 'health' => $d->health]
            + ($critical ? ['critical' => true] : []));
        if ($critical) {
            $this->injure($t, $a, $d, $damage);
        }

        if ($d->health === 0) {
            $d->defeated = true;
            $this->emit($t, 'defeated', ['f' => $d->index]);
            return;
        }
        if ($attack === 'net') {
            $this->immobilize($t, $d);
        } elseif ($attack === 'kick' || $attack === 'shield_bash') {
            $p = $attack === 'kick' ? $this->c['attacks']['kick'] : $this->c['shield_bash'];
            $this->knockback($t, $d, $a, $p['knockback'], $attack);
            $this->offBalance($t, $d, $p['off_balance_ticks']);
        } elseif (in_array($attack, self::ORDINARY_ATTACKS, true)) {
            $this->knockback($t, $d, $a, $this->c['light_knockback']['hit'], 'hit');
        }
    }

    /**
     * Rolls whether a critical hit injures the defender (D-62): body part first, then the chance for that part.
     * The injury is only recorded here; it lowers maximum health when the battle result is saved (D-63).
     */
    private function injure(int $t, Fighter $a, Fighter $d, int $damage): void
    {
        if ($this->injuryRng === null) {
            return;
        }
        $part = $this->rules->bodyPartFor($this->injuryRng->getInt(1, $this->rules->bodyPartWeightTotal()));
        $protectionBonus = match ($part) {
            'head' => $d->setup->bonus(EquipmentAttribute::HeadProtection),
            'leg' => $d->setup->bonus(EquipmentAttribute::LegProtection),
            default => 0,
        };
        $chance = $this->rules->injuryChance($damage, $d->setup->class, $part, $protectionBonus, $d->setup->bonus(EquipmentAttribute::InjuryResistance));
        if ($this->injuryRng->getInt(1, 1000) > $chance) {
            return;
        }
        $type = (string) $this->c['injuries']['body_parts'][$part]['injury'];
        $injury = $this->c['injuries']['types'][$type];
        $this->emit($t, 'injury', [
            'f' => $d->index,
            'by' => $a->index,
            'part' => $part,
            'injury' => $type,
            'name' => (string) $injury['name'],
            'penalty' => (int) $injury['penalty'],
        ]);
    }

    private function multiplier(string $attack): int
    {
        return match ($attack) {
            'heavy' => (int) $this->c['attacks']['heavy']['multiplier'],
            'second_strike' => (int) $this->c['second_strike']['multiplier'],
            'counter' => (int) $this->c['attacks']['counter']['multiplier'],
            default => (int) $this->c['attacks']['normal']['multiplier'],
        };
    }

    private function canDefend(int $t, Fighter $d): bool
    {
        return !$d->isAttacking() && !$d->enteringStance && $t >= $d->offBalanceUntil
            && $d->energy >= $this->c['energy']['min_to_defend'];
    }

    private function defendChance(Fighter $d): int
    {
        $chance = $d->strategy['defend'];
        return $d->resting ? intdiv($chance * $this->c['defence']['resting_percent'], 100) : $chance;
    }

    /**
     * @return array{string, int, int} method (shield, parry, dodge), success chance, energy cost
     */
    private function chooseDefence(Fighter $a, Fighter $d, string $attack): array
    {
        $def = $this->c['defence'];
        $dodge = ['dodge', $this->rules->dodgeChance($d->setup->traits->agility, $a->setup->traits->accuracy, $attack === 'heavy'), $def['dodge_energy']];
        if ($attack === 'kick' || $attack === 'net') {
            return $dodge;
        }
        $shield = $d->kit['shield'];
        if ($shield !== null) {
            $block = $this->rules->blockChance(
                (int) $shield, $d->setup->traits->strength, $a->setup->traits->strength, $d->setup->bonus(EquipmentAttribute::BlockChance),
            );
            return ['shield', $block, $def['block_energy']];
        }
        if ($attack === 'spear') {
            return $dodge;
        }
        $parry = $this->rules->parryChance($d->setup->traits->strength, $a->setup->traits->strength);
        return $parry >= $dodge[1] ? ['parry', $parry, $def['parry_energy']] : $dodge;
    }

    private function maybeCounter(int $t, Fighter $d, Fighter $a, string $attack): void
    {
        $counter = $this->c['attacks']['counter'];
        if ($attack === 'spear' || $attack === 'net' || $d->resting || $d->defeated || $t < $d->attackBusyUntil
            || $d->energy < $counter['energy'] || !$this->roll($d->strategy['counter'])) {
            return;
        }
        [$dx] = $d->positionAt($t);
        [$ax] = $a->positionAt($t);
        $weapon = $this->meleeWeapon($d, abs($dx - $ax));
        $this->startAttack($t, $d, $a, 'counter', $weapon, $counter['windup'], $counter['recovery'], $counter['energy']);
    }

    // ---------------------------------------------------------------- effects

    /**
     * Pushes $d straight away from $a on X, clamped to the arena walls. The push is instant in the simulation
     * (the client animates the slide); any movement in progress stops, and the pushed fighter does not act for
     * settle_ticks, so it cannot walk the push back in the same step. Pushing away only increases the gap,
     * so fighters never overlap. A fighter already against the wall is not moved and nothing is logged.
     *
     * @param string $cause hit, block, heavy_block, stance, kick, shield_bash
     */
    private function knockback(int $t, Fighter $d, Fighter $a, int $distance, string $cause): void
    {
        $arena = $this->c['arena'];
        [$dx, $dy] = $d->positionAt($t);
        [$ax] = $a->positionAt($t);
        $dir = $dx === $ax ? ($d->team() === 0 ? -1 : 1) : ($dx > $ax ? 1 : -1);
        $to = CombatRules::clamp($dx + $dir * $distance, $arena['wall_margin'], $arena['width'] - $arena['wall_margin']);
        // Pushed into someone standing behind: stops against their body (D-50).
        [$to] = $this->clipStep($t, $d, $dx, $dy, $to, $dy, $a);
        // … and not into the path of someone still walking: the spot must stay free while others finish their step.
        $watch = (int) $this->c['movement']['step_ticks'];
        while ($to !== $dx && !$this->pathClear($t, $d, $to, $dy, $to, $dy, $watch, $a)) {
            $to -= $dir;
        }
        if ($to === $dx) {
            return;
        }
        $d->placeAt($t, $to, $dy);
        $d->busyUntil = max($d->busyUntil, $t + (int) $this->c['light_knockback']['settle_ticks']);
        $this->emit($t, 'knockback', ['f' => $d->index, 'from' => $dx, 'to' => $to, 'cause' => $cause]);

        // Pushed lightly while winding up a melee strike: step back in during the rest of the windup, so trading
        // blows does not make strikes miss more often than before light knockback existed.
        if (($cause === 'hit' || $cause === 'block') && $d->pendingAttack !== 0 && $d->pendingResolveAt > $t) {
            $this->pressForward($t, $d, $a, $d->pendingReach, $d->pendingResolveAt - $t);
        }
    }

    private function offBalance(int $t, Fighter $d, int $ticks): void
    {
        $this->interrupt($t, $d);
        $d->offBalanceUntil = $t + $ticks;
        $this->emit($t, 'off_balance', ['f' => $d->index, 'until' => $d->offBalanceUntil]);
    }

    private function immobilize(int $t, Fighter $d): void
    {
        $this->interrupt($t, $d);
        if ($d->inStance) {
            $this->endStance($t, $d);
        }
        $d->immobilizedUntil = $t + (int) ($d->kit['net_ticks'] ?? $this->c['net']['immobilize_ticks']);
        $this->emit($t, 'immobilized', ['f' => $d->index, 'until' => $d->immobilizedUntil]);
    }

    private function interrupt(int $t, Fighter $d): void
    {
        if ($d->isAttacking() || $d->enteringStance) {
            $this->emit($t, 'interrupted', ['f' => $d->index]);
        }
        $d->pendingAttack = 0;
        $d->enteringStance = false;
        $d->busyUntil = $t;
        $d->stopAt($t);
    }

    private function endStance(int $t, Fighter $f): void
    {
        $f->inStance = false;
        $f->stanceCooldownUntil = $t + $this->c['stance']['cooldown_ticks'];
        $this->emit($t, 'stance_end', ['f' => $f->index]);
    }

    private function expireStatuses(int $t): void
    {
        foreach ($this->fighters as $f) {
            if ($f->immobilizedUntil === $t && $t > 0 && !$f->defeated) {
                $this->emit($t, 'freed', ['f' => $f->index]);
            }
        }
    }

    private function tickEnergy(int $t): void
    {
        foreach ($this->fighters as $f) {
            if ($f->inStance) {
                $f->spend($this->c['stance']['drain_per_tick']);
            } elseif (!$f->isAttacking() && !$f->enteringStance && $t >= $f->attackBusyUntil) {
                $f->energy = min($f->maxEnergy, $f->energy + $this->rules->regen($f->setup->traits->endurance, $f->resting));
            }
        }
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return array{name: string, reach: int, damage: int}
     */
    private function meleeWeapon(Fighter $f, int $dist): array
    {
        $w = isset($f->kit['close_weapon']) && $dist < $f->kit['close_below'] ? $f->kit['close_weapon'] : $f->kit['weapon'];
        return ['name' => $w[0], 'reach' => $w[1], 'damage' => $w[2]];
    }

    /** How close an opponent must be before a Murmillo considers its stance. */
    private function threat(Fighter $o): int
    {
        $range = (int) $o->kit['weapon'][1];
        if ($o->spears > 0) {
            $range = max($range, (int) $this->c['spear']['max']);
        }
        if ($o->hasNet) {
            $range = max($range, (int) $this->c['net']['max']);
        }
        return $range + (int) $this->c['threat_margin'];
    }

    private function roll(int $percent): bool
    {
        return $this->rng->getInt(1, 100) <= $percent;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function emit(int $t, string $type, array $fields = []): void
    {
        $this->events[] = ['t' => $t, 'type' => $type] + $fields;
    }

    private function emitEnergy(int $t): void
    {
        $this->emit($t, 'energy', ['values' => array_map(static fn (Fighter $f): int => intdiv($f->energy * 100, $f->maxEnergy), $this->fighters)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function header(): array
    {
        $fighters = [];
        foreach ($this->fighters as $f) {
            $fighters[] = [
                'index' => $f->index,
                'side' => $f->setup->side,
                'slot' => $f->slot,
                'gladiatorId' => $f->setup->gladiatorId,
                'name' => $f->setup->name,
                'class' => $f->setup->class->value,
                'strategy' => $f->setup->strategy->value,
                'health' => $f->health,
                'maxHealth' => $f->setup->maxHealth,
                'energy' => 100,
                'x' => $f->toX,
                'y' => $f->toY,
                'weapon' => $f->kit['weapon'][0],
                'closeWeapon' => $f->kit['close_weapon'][0] ?? null,
                'shield' => $f->kit['shield'] !== null,
                'spears' => $f->spears,
                'net' => $f->hasNet,
            ] + ($f->setup->equipment === null ? [] : ['equipment' => ['quality' => $f->setup->equipment['quality'], 'bonuses' => $f->setup->equipment['bonuses']]]);
        }
        return [
            'schemaVersion' => self::SCHEMA_VERSION,
            'tickMs' => self::TICK_MS,
            'timeLimitTicks' => (int) $this->c['time_limit_ticks'],
            'arena' => [
                'width' => (int) $this->c['arena']['width'],
                'depth' => 100,
                'laneTolerance' => (int) $this->c['arena']['lane_tolerance'],
            ],
            'fighters' => $fighters,
        ];
    }

    /**
     * @param array<string, mixed> $header
     */
    private function result(string $outcome, ?int $winnerSide, int $ticks, array $header): BattleResult
    {
        $log = $header + ['events' => $this->events];
        return new BattleResult(
            $outcome,
            $winnerSide,
            $ticks,
            array_map(static fn (Fighter $f): int => $f->health, $this->fighters),
            $log,
            $this->trace,
        );
    }
}
