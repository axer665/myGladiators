<?php

declare(strict_types=1);

/*
 * Server-side scheduler (D-59). Runs the due tournament transitions (group formation, rounds) independently of any
 * player being online.
 *
 *   php bin/scheduler.php          loop forever, one tick every TOURNAMENT_TICK_SECONDS (default 15)
 *   php bin/scheduler.php --once   run one tick and exit (cron-style use, or by hand)
 *
 * Every tick is idempotent (see TournamentService::tick), so a restart, a second scheduler, or a late tick can never
 * form a cycle twice, play a round twice or pay twice. A failed tick is logged and retried on the next one.
 */

use App\Core\Clock;
use App\Services\Tournaments\TournamentService;

require dirname(__DIR__) . '/vendor/autoload.php';

$config = require dirname(__DIR__) . '/config/app.php';
$build = require dirname(__DIR__) . '/bootstrap/services.php';
$once = in_array('--once', $argv, true);
$interval = max(1, (int) (getenv('TOURNAMENT_TICK_SECONDS') ?: 15));

$log = static function (string $stream, string $message): void {
    fwrite($stream === 'err' ? STDERR : STDOUT, '[' . gmdate('Y-m-d H:i:s') . " UTC] {$message}\n");
};

$log('out', $once ? 'Tournament tick.' : "Tournament scheduler started, ticking every {$interval}s.");
do {
    try {
        // A fresh container (and database connection) per tick: nothing goes stale in a long-running process.
        $container = $build($config);
        $result = $container->get(TournamentService::class)->tick();
        if ($result['formed'] > 0 || $result['rounds'] > 0 || $once) {
            $now = $container->get(Clock::class)->now()->format('H:i:s');
            $log('out', "{$now}: formed {$result['formed']} cycle(s), played {$result['rounds']} round(s).");
        }
    } catch (Throwable $e) {
        $log('err', 'Tick failed: ' . $e::class . ': ' . $e->getMessage());
        if ($once) {
            exit(1);
        }
    }
    unset($container);
    if (!$once) {
        sleep($interval);
    }
} while (!$once);
