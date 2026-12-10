<?php

declare(strict_types=1);

use App\Controllers\HealthController;
use App\Controllers\Web\AuthController;
use App\Controllers\Web\LandingController;
use App\Controllers\Web\ShellController;
use App\Core\Routing\Router;
use App\Middleware\Authenticate;
use App\Middleware\RedirectIfAuthenticated;

return static function (Router $router): void {
    $router->get('/', [LandingController::class, 'show']);
    $router->get('/health', [HealthController::class, 'show']);

    // Guest-only pages.
    $router->group('', [RedirectIfAuthenticated::class], static function (Router $router): void {
        $router->get('/register', [AuthController::class, 'showRegister']);
        $router->post('/register', [AuthController::class, 'register']);
        $router->get('/login', [AuthController::class, 'showLogin']);
        $router->post('/login', [AuthController::class, 'login']);
    });

    // Game shell: authenticated users only. Sub-sections are added as features are built.
    $router->group('', [Authenticate::class], static function (Router $router): void {
        $router->post('/logout', [AuthController::class, 'logout']);
        // Keep in sync with frontend/src/app/routes.js.
        $router->get('/school', [ShellController::class, 'show']);
        $router->get('/school/gladiators', [ShellController::class, 'show']);
        $router->get('/school/gladiators/{id:\d+}', [ShellController::class, 'show']);
        $router->get('/school/trader', [ShellController::class, 'show']);
        $router->get('/school/doctor', [ShellController::class, 'show']);
        $router->get('/school/massage-room', [ShellController::class, 'show']);
        $router->get('/school/forge', [ShellController::class, 'show']);
        $router->get('/arena', [ShellController::class, 'show']);
        $router->get('/arena/requests/{id:\d+}', [ShellController::class, 'show']);
        $router->get('/arena/battles/{id:\d+}', [ShellController::class, 'show']);
        $router->get('/arena/tournaments', [ShellController::class, 'show']);
    });
};
