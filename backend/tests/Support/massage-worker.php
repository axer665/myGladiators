<?php

declare(strict_types=1);

/*
 * One massage in its own PHP process, for MassageApiTest's concurrency tests (real parallel requests on separate
 * database connections). Inherits the test database from the parent's environment.
 *
 *   php tests/Support/massage-worker.php <userId> <gladiatorId> <health> <clock time> <start at, unix seconds as float>
 *
 * Prints "ok", a rule code, or "not_found".
 */

use App\Core\Clock;
use App\Core\Exceptions\BusinessRuleException;
use App\Core\Exceptions\NotFoundException;
use App\Services\School\MassageService;
use Tests\Support\FixedClock;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $userId, $gladiatorId, $health, $time, $startAt] = $argv;
$container = (require dirname(__DIR__, 2) . '/bootstrap/services.php')(require dirname(__DIR__, 2) . '/config/app.php');
$container->instance(Clock::class, new FixedClock($time));
$service = $container->get(MassageService::class);

// Every worker connects first, then all start at the same moment.
while (microtime(true) < (float) $startAt) {
    usleep(100);
}
try {
    $service->heal((int) $userId, (int) $gladiatorId, (int) $health);
    echo 'ok';
} catch (BusinessRuleException $e) {
    echo $e->errorCode();
} catch (NotFoundException) {
    echo 'not_found';
}
