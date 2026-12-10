<?php

declare(strict_types=1);

use App\Controllers\Api\ArenaController;
use App\Controllers\Api\DoctorController;
use App\Controllers\Api\MassageController;
use App\Controllers\Api\ForgeController;
use App\Controllers\Api\GladiatorController;
use App\Controllers\Api\SchoolController;
use App\Controllers\Api\SessionController;
use App\Controllers\Api\TournamentController;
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

            $router->get('/arena', [ArenaController::class, 'index']);
            $router->post('/arena/requests', [ArenaController::class, 'create']);
            $router->get('/arena/requests/{id:\d+}', [ArenaController::class, 'show']);
            $router->post('/arena/requests/{id:\d+}/join', [ArenaController::class, 'join']);
            $router->post('/arena/requests/{id:\d+}/leave', [ArenaController::class, 'leave']);
            $router->post('/arena/requests/{id:\d+}/cancel', [ArenaController::class, 'cancel']);
            $router->post('/arena/requests/{id:\d+}/lineup', [ArenaController::class, 'lineup']);
            $router->post('/arena/requests/{id:\d+}/ready', [ArenaController::class, 'ready']);

            // D-54 – D-60: tournaments of the current cycle.
            $router->get('/tournaments', [TournamentController::class, 'show']);
            $router->post('/tournaments/registration', [TournamentController::class, 'register']);
            $router->post('/tournaments/registration/cancel', [TournamentController::class, 'cancel']);
            $router->post('/tournaments/selection', [TournamentController::class, 'select']);

            $router->get('/battles/{id:\d+}', [ArenaController::class, 'battle']);

            // D-64: the doctor treats injuries, one procedure per injury.
            $router->get('/doctor', [DoctorController::class, 'show']);
            $router->post('/doctor/treatments', [DoctorController::class, 'treat']);

            // D-65: the massage room restores current health with the therapist's energy.
            $router->get('/massage-room', [MassageController::class, 'show']);
            $router->post('/massage-room/treatments', [MassageController::class, 'treat']);

            // D-66: the forge, its storage and each gladiator's equipment.
            $router->get('/forge', [ForgeController::class, 'show']);
            $router->post('/forge/offers/{id:\d+}/purchase', [ForgeController::class, 'purchase']);
            $router->get('/gladiators/{id:\d+}/equipment', [ForgeController::class, 'gladiatorEquipment']);
            $router->post('/gladiators/{id:\d+}/equipment', [ForgeController::class, 'equip']);
            $router->post('/gladiators/{id:\d+}/equipment/remove', [ForgeController::class, 'unequip']);
        });
    });
};
