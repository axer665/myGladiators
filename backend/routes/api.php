<?php

declare(strict_types=1);

use App\Controllers\Api\GladiatorController;
use App\Controllers\Api\SchoolController;
use App\Controllers\Api\SessionController;
use App\Controllers\Api\TraderController;
use App\Core\Routing\Router;
use App\Middleware\Authenticate;

return static function (Router $router): void {
    $router->group('/api', [], static function (Router $router): void {
        $router->get('/session', [SessionController::class, 'show']);

        $router->group('', [Authenticate::class], static function (Router $router): void {
            $router->get('/school', [SchoolController::class, 'show']);

            $router->get('/gladiators', [GladiatorController::class, 'index']);
            $router->get('/gladiators/{id:\d+}', [GladiatorController::class, 'show']);
            $router->post('/gladiators/{id:\d+}/release', [GladiatorController::class, 'release']);

            $router->get('/trader/offers', [TraderController::class, 'offers']);
            $router->post('/trader/offers/{id:\d+}/purchase', [TraderController::class, 'purchase']);
        });
    });
};
