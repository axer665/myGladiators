<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Rebuilds every fighter's position on every tick from a battle event log alone, with the same integer
 * interpolation the simulator uses. If this matches the simulator's trace, the log carries all movement.
 *
 * Movement is changed by `move` (interpolated over its ticks), `knockback` (instant placement on X), and
 * stopped where it is by windup, rest_start, interrupted, off_balance and immobilized.
 */
final class LogPositions
{
    private const array STOPS = ['windup', 'rest_start', 'interrupted', 'off_balance', 'immobilized'];

    /**
     * @param array<string, mixed> $log
     * @return list<list<array{int, int}>> positions per tick (0 … last tick before the end event)
     */
    public static function rebuild(array $log, int $ticks): array
    {
        $moves = [];
        foreach ($log['fighters'] as $f) {
            $moves[] = ['from' => [$f['x'], $f['y']], 'to' => [$f['x'], $f['y']], 'start' => 0, 'end' => 0];
        }
        $events = $log['events'];
        $cursor = 0;
        $positions = [];
        for ($t = 0; $t < $ticks; $t++) {
            while ($cursor < count($events) && $events[$cursor]['t'] <= $t) {
                $e = $events[$cursor++];
                if ($e['type'] === 'move') {
                    $moves[$e['f']] = ['from' => $e['from'], 'to' => $e['to'], 'start' => $e['t'], 'end' => $e['t'] + $e['ticks']];
                } elseif ($e['type'] === 'knockback') {
                    $y = self::at($moves[$e['f']], $t)[1];
                    $moves[$e['f']] = ['from' => [$e['to'], $y], 'to' => [$e['to'], $y], 'start' => $t, 'end' => $t];
                } elseif (in_array($e['type'], self::STOPS, true)) {
                    $p = self::at($moves[$e['f']], $t);
                    $moves[$e['f']] = ['from' => $p, 'to' => $p, 'start' => $t, 'end' => $t];
                }
            }
            $positions[] = array_map(static fn (array $m): array => self::at($m, $t), $moves);
        }

        return $positions;
    }

    /**
     * @param array{from: array{int, int}, to: array{int, int}, start: int, end: int} $m
     * @return array{int, int}
     */
    private static function at(array $m, int $t): array
    {
        if ($t >= $m['end'] || $m['end'] === $m['start']) {
            return $m['to'];
        }
        if ($t <= $m['start']) {
            return $m['from'];
        }
        $done = $t - $m['start'];
        $total = $m['end'] - $m['start'];

        return [
            $m['from'][0] + intdiv(($m['to'][0] - $m['from'][0]) * $done, $total),
            $m['from'][1] + intdiv(($m['to'][1] - $m['from'][1]) * $done, $total),
        ];
    }
}
