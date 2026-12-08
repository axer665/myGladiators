<?php

declare(strict_types=1);

namespace App\Domain\Combat;

use InvalidArgumentException;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * Deterministic 1x1 battle simulator (docs/06). The only place where fight outcomes are decided.
 *
 * Same setups + same seed = byte-identical event log: all math is integer, randomness comes from one
 * seeded engine, and fighters always act in index order. No clock, database, or HTTP access.
 */
final class BattleSimulator
{
    public const int SCHEMA_VERSION = 1;
    public const int TICK_MS = 100;

    private const array WEAPON_ATTACKS = ['normal', 'heavy', 'counter'];

    /** @var array<string, mixed> */
    private readonly array $c;
    private Randomizer $rng;
    /** @var list<Fighter> */
    private array $fighters = [];
    /** @var list<array<string, mixed>> */
    private array $events = [];
    /** @var array<int, list<array<string, mixed>>> */
    private array $schedule = [];
    private int $nextAttackId = 0;

    public function __construct(private readonly CombatRules $rules)
    {
        $this->c = $rules->config;
    }

    /**
     * @param list<FighterSetup> $setups one fighter per side
     */
    public function run(array $setups, int $seed): BattleResult
    {
        if (count($setups) !== 2) {
            throw new InvalidArgumentException('Only 1x1 battles are supported.');
        }
        usort($setups, static fn (FighterSetup $a, FighterSetup $b): int => $a->side <=> $b->side);
        if ($setups[0]->side !== 0 || $setups[1]->side !== 1) {
            throw new InvalidArgumentException('A 1x1 battle needs one fighter on each side.');
        }

        $this->rng = new Randomizer(new Xoshiro256StarStar($seed));
        $this->events = [];
        $this->schedule = [];
        $this->nextAttackId = 0;
        $this->fighters = [];
        $arena = $this->c['arena'];
        foreach ($setups as $index => $setup) {
            $this->fighters[] = new Fighter(
                $index,
                $setup,
                $this->rules->kit($setup->class),
                $this->rules->strategy($setup->strategy),
                $this->rules->maxEnergy($setup->traits->endurance),
                $arena['start_x'][$index],
                $this->rng->getInt($arena['start_y_min'], $arena['start_y_max']),
            );
        }
        $header = $this->header();

        $limit = (int) $this->c['time_limit_ticks'];
        $snapshotEvery = (int) $this->c['energy']['snapshot_every_ticks'];
        $this->emit(0, 'start');

        for ($t = 0; $t < $limit; $t++) {
            $this->processSchedule($t);
            foreach ($this->fighters as $fighter) {
                if ($fighter->defeated) {
                    $winner = $this->fighters[1 - $fighter->index]->setup->side;
                    $this->emit($t, 'end', ['outcome' => BattleResult::WIN, 'winnerSide' => $winner, 'reason' => 'defeat']);
                    return $this->result(BattleResult::WIN, $winner, $t, $header);
                }
            }
            $this->expireStatuses($t);
            $this->tickEnergy($t);
            foreach ($this->fighters as $fighter) {
                $this->decide($t, $fighter, $this->fighters[1 - $fighter->index]);
            }
            if ($t > 0 && $t % $snapshotEvery === 0) {
                $this->emitEnergy($t);
            }
        }

        $this->emit($limit, 'end', ['outcome' => BattleResult::DRAW, 'winnerSide' => null, 'reason' => 'time_limit']);
        return $this->result(BattleResult::DRAW, null, $limit, $header);
    }

    // ---------------------------------------------------------------- decisions

    private function decide(int $t, Fighter $f, Fighter $o): void
    {
        if ($f->defeated || $t < $f->busyUntil || $f->isAttacking() || $f->enteringStance
            || $f->isImmobilized($t) || $t < $f->offBalanceUntil) {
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
            if ($f->energy >= $stance['exit_below'] && $dist <= $this->threat($o) && $this->roll($s['stance'])) {
                $f->busyUntil = $t + $stance['review_ticks'];
                return;
            }
            $this->endStance($t, $f);
        }

        if ($f->energy * 100 < $s['rest_below'] * $f->maxEnergy) {
            $this->startRest($t, $f);
            return;
        }

        if (!empty($f->kit['stance']) && $t >= $f->stanceCooldownUntil && $dist <= $this->threat($o)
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

        $step = (int) $this->c['movement']['step_ticks'];
        if ($s['wait'] > 0 && $this->roll($s['wait'])) {
            $f->busyUntil = $t + $step;
            return;
        }
        $this->move($t, $f, $o, $fx, $fy, $ox, $oy, $dist);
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

    private function move(int $t, Fighter $f, Fighter $o, int $fx, int $fy, int $ox, int $oy, int $dist): void
    {
        $m = $this->c['movement'];
        $arena = $this->c['arena'];
        $steps = (int) $m['step_ticks'];

        $desired = $this->rules->kit($f->setup->class)['weapon'][1] - 5;
        $spear = $this->c['spear'];
        $net = $this->c['net'];
        if ($f->spears > 0 && $dist >= $spear['min']) {
            $desired = min($dist, $spear['max'] - 10);
        } elseif ($f->hasNet && $dist >= $net['min']) {
            $desired = min($dist, $net['max'] - 10);
        }

        $newX = $fx;
        $need = $dist - $desired;
        if ($need > 0) {
            $dir = $ox > $fx ? 1 : -1;
            $newX = $fx + $dir * min($need, $this->rules->speed($f->setup->traits->agility) * $steps);
            $newX = $dir > 0
                ? max($fx, min($newX, min($ox, $o->toX) - $arena['min_separation']))
                : min($fx, max($newX, max($ox, $o->toX) + $arena['min_separation']));
            $newX = CombatRules::clamp($newX, $arena['wall_margin'], $arena['width'] - $arena['wall_margin']);
        }

        $newY = $fy;
        if (abs($oy - $fy) > $arena['lane_tolerance']) {
            $max = $m['lane_speed'] * $steps;
            $newY = $fy + CombatRules::clamp($oy - $fy, -$max, $max);
        }

        if ($newX === $fx && $newY === $fy) {
            $f->busyUntil = $t + 1;
            return;
        }
        $f->fromX = $fx;
        $f->fromY = $fy;
        $f->toX = $newX;
        $f->toY = $newY;
        $f->moveStart = $t;
        $f->moveEnd = $t + $steps;
        $f->busyUntil = $t + $steps;
        $this->emit($t, 'move', ['f' => $f->index, 'from' => [$fx, $fy], 'to' => [$newX, $newY], 'ticks' => $steps]);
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
        $this->schedule[$t + $windup][] = [
            'type' => 'attack', 'id' => $f->pendingAttack, 'f' => $f->index, 'target' => $o->index,
            'attack' => $attack, 'weapon' => $weapon,
        ];
        $this->emit($t, 'windup', [
            'f' => $f->index, 'target' => $o->index, 'attack' => $attack, 'weapon' => $weapon['name'], 'ticks' => $windup,
        ]);
    }

    private function startThrow(int $t, Fighter $f, Fighter $o, string $kind, int $fromY): void
    {
        $p = $this->c[$kind];
        $f->stopAt($t);
        $f->spend($p['energy']);
        $f->pendingAttack = ++$this->nextAttackId;
        $f->busyUntil = $f->attackBusyUntil = $t + $p['windup'] + $p['recovery'];
        $this->schedule[$t + $p['windup']][] = [
            'type' => 'throw', 'id' => $f->pendingAttack, 'f' => $f->index, 'target' => $o->index, 'attack' => $kind,
            'fromY' => $fromY,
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
            if ($f->defeated || $target->defeated) {
                continue;
            }
            if ($item['type'] === 'arrive') {
                $this->arrive($t, $f, $target, $item['attack'], $item['fromY']);
                continue;
            }
            if ($f->pendingAttack !== $item['id']) {
                continue; // interrupted
            }
            $f->pendingAttack = 0;
            if ($item['type'] === 'throw') {
                $this->launch($t, $f, $target, $item['attack'], $item['fromY']);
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

    private function launch(int $t, Fighter $a, Fighter $d, string $kind, int $fromY): void
    {
        if ($kind === 'spear') {
            $a->spears--;
        } else {
            $a->hasNet = false;
        }
        [$ax] = $a->positionAt($t);
        [$dx] = $d->positionAt($t);
        $ticks = max(1, intdiv(abs($dx - $ax) + $this->c[$kind]['speed'] - 1, $this->c[$kind]['speed']));
        $this->schedule[$t + $ticks][] = ['type' => 'arrive', 'f' => $a->index, 'target' => $d->index, 'attack' => $kind, 'fromY' => $fromY];
        $this->emit($t, 'projectile', ['f' => $a->index, 'target' => $d->index, 'kind' => $kind, 'from' => $ax, 'to' => $dx, 'ticks' => $ticks]);
    }

    private function arrive(int $t, Fighter $a, Fighter $d, string $kind, int $fromY): void
    {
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
                    $this->knockback($t, $d, $a, $this->c['stance']['push']);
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
                    $this->knockback($t, $d, $a, $def['heavy_block_knockback']);
                    $d->spend($def['heavy_block_energy']);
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
            ),
        };
        $d->health = max(0, $d->health - $damage);
        $this->emit($t, 'hit', ['f' => $a->index, 'target' => $d->index, 'attack' => $attack, 'damage' => $damage, 'health' => $d->health]);

        if ($d->health === 0) {
            $d->defeated = true;
            $this->emit($t, 'defeated', ['f' => $d->index]);
            return;
        }
        if ($attack === 'net') {
            $this->immobilize($t, $d);
        } elseif ($attack === 'kick' || $attack === 'shield_bash') {
            $p = $attack === 'kick' ? $this->c['attacks']['kick'] : $this->c['shield_bash'];
            $this->knockback($t, $d, $a, $p['knockback']);
            $this->offBalance($t, $d, $p['off_balance_ticks']);
        }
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
            $block = $this->rules->blockChance((int) $shield, $d->setup->traits->strength, $a->setup->traits->strength);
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

    private function knockback(int $t, Fighter $d, Fighter $a, int $distance): void
    {
        $arena = $this->c['arena'];
        [$dx, $dy] = $d->positionAt($t);
        [$ax] = $a->positionAt($t);
        $dir = $dx === $ax ? ($d->index === 0 ? -1 : 1) : ($dx > $ax ? 1 : -1);
        $to = CombatRules::clamp($dx + $dir * $distance, $arena['wall_margin'], $arena['width'] - $arena['wall_margin']);
        $d->placeAt($t, $to, $dy);
        $this->emit($t, 'knockback', ['f' => $d->index, 'from' => $dx, 'to' => $to]);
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
            if ($f->immobilizedUntil === $t && $t > 0) {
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
            ];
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
        );
    }
}
