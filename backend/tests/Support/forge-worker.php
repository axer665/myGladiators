<?php

declare(strict_types=1);

/*
 * One forge action in its own PHP process, for ForgeApiTest's concurrency tests (real parallel requests on separate
 * database connections). Inherits the test database from the parent's environment.
 *
 *   php tests/Support/forge-worker.php <userId> buy <setId> <clock time> <start at>
 *   php tests/Support/forge-worker.php <userId> equip <gladiatorId>:<setId> <clock time> <start at>
 *
 * Prints "ok", a rule code, or "not_found".
 */

use App\Core\Clock;
use App\Core\Exceptions\BusinessRuleException;
use App\Core\Exceptions\NotFoundException;
use App\Services\Forge\EquipmentService;
use App\Services\Forge\ForgeService;
use Tests\Support\FixedClock;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $userId, $action, $target, $time, $startAt] = $argv;
$container = (require dirname(__DIR__, 2) . '/bootstrap/services.php')(require dirname(__DIR__, 2) . '/config/app.php');
$container->instance(Clock::class, new FixedClock($time));
$forge = $container->get(ForgeService::class);
$equipment = $container->get(EquipmentService::class);

while (microtime(true) < (float) $startAt) {
    usleep(100);
}
try {
    if ($action === 'buy') {
        $forge->purchase((int) $userId, (int) $target);
    } else {
        [$gladiatorId, $setId] = array_map(intval(...), explode(':', $target));
        $equipment->equip((int) $userId, $gladiatorId, $setId);
    }
    echo 'ok';
} catch (BusinessRuleException $e) {
    echo $e->errorCode();
} catch (NotFoundException) {
    echo 'not_found';
}
