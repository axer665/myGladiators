<?php

declare(strict_types=1);

/*
 * Explicit wiring of every service. Returns a function that builds a
 * Container for the given configuration.
 */

use App\Controllers\Api\ArenaController;
use App\Controllers\Api\GladiatorController;
use App\Controllers\Api\SchoolController;
use App\Controllers\Api\SessionController;
use App\Controllers\Api\TraderController;
use App\Controllers\HealthController;
use App\Controllers\Web\AuthController;
use App\Controllers\Web\LandingController;
use App\Controllers\Web\ShellController;
use App\Core\Clock;
use App\Core\Container;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\ErrorHandler;
use App\Core\Kernel;
use App\Core\Routing\Router;
use App\Core\Session\NativeSession;
use App\Core\Session\Session;
use App\Core\SystemClock;
use App\Core\View;
use App\Domain\Arena\ArenaRewards;
use App\Domain\Combat\BattleSimulator;
use App\Domain\Combat\CombatRules;
use App\Domain\Combat\Strategy;
use App\Domain\Gladiators\GladiatorGenerator;
use App\Domain\Gladiators\HealthRecovery;
use App\Domain\Gladiators\TraitScale;
use App\Domain\Trader\TraderRules;
use App\Domain\Trader\TraderSchedule;
use App\Middleware\Authenticate;
use App\Middleware\RedirectIfAuthenticated;
use App\Middleware\StartSession;
use App\Middleware\VerifyCsrf;
use App\Presenters\ArenaPresenter;
use App\Presenters\GladiatorPresenter;
use App\Repositories\ArenaRequestRepository;
use App\Repositories\BattleRepository;
use App\Repositories\BuildingRepository;
use App\Repositories\GladiatorRepository;
use App\Repositories\LedgerRepository;
use App\Repositories\SchoolRepository;
use App\Repositories\TraderOfferRepository;
use App\Repositories\UserRepository;
use App\Services\Arena\ArenaService;
use App\Services\Tournaments\TournamentService;
use App\Repositories\TournamentRepository;
use App\Domain\Tournaments\TournamentSchedule;
use App\Domain\Tournaments\GroupFormation;
use App\Validators\TournamentValidator;
use App\Presenters\TournamentPresenter;
use App\Domain\Gladiators\InjuryCatalog;
use App\Repositories\InjuryRepository;
use App\Services\Gladiators\BattleAftermath;
use App\Controllers\Api\DoctorController;
use App\Domain\School\DoctorProcedures;
use App\Presenters\DoctorPresenter;
use App\Presenters\InjuryPresenter;
use App\Services\School\DoctorService;
use App\Validators\DoctorValidator;
use App\Controllers\Api\MassageController;
use App\Domain\School\MassageRoom;
use App\Presenters\MassagePresenter;
use App\Services\School\MassageService;
use App\Validators\MassageValidator;
use App\Controllers\Api\ForgeController;
use App\Domain\Forge\EquipmentGenerator;
use App\Domain\Forge\ForgeRules;
use App\Presenters\EquipmentPresenter;
use App\Presenters\ForgePresenter;
use App\Repositories\EquipmentRepository;
use App\Services\Forge\EquipmentService;
use App\Services\Forge\ForgeService;
use App\Validators\EquipmentValidator;
use App\Controllers\Api\TournamentController;
use App\Services\Auth\AuthService;
use App\Services\Auth\RegistrationService;
use App\Services\Gladiators\GladiatorService;
use App\Services\School\SchoolService;
use App\Services\Trader\TraderService;
use App\Validators\ArenaValidator;
use App\Validators\RegistrationValidator;
use Random\Randomizer;

return static function (array $config): Container {
    $c = new Container();
    $balance = $config['balance'];

    // Core
    $c->set(Database::class, static fn () => new Database($config['database']));
    $c->set(View::class, static fn () => new View($config['paths']['views']));
    $c->set(Session::class, static fn () => new NativeSession($config['session']));
    $c->set(Csrf::class, static fn (Container $c) => new Csrf($c->get(Session::class)));
    $c->set(Clock::class, static fn () => new SystemClock());
    // Default engine (CSPRNG). Battles draw their seed from it; the simulator uses its own seeded engine.
    $c->set(Randomizer::class, static fn () => new Randomizer());
    $c->set(ErrorHandler::class, static fn (Container $c) => new ErrorHandler($c->get(View::class), $config['debug']));
    $c->set(Router::class, static function () {
        $router = new Router();
        (require dirname(__DIR__) . '/routes/web.php')($router);
        (require dirname(__DIR__) . '/routes/api.php')($router);

        return $router;
    });
    $c->set(Kernel::class, static fn (Container $c) => new Kernel(
        $c->get(Router::class),
        $c,
        $c->get(ErrorHandler::class),
        [StartSession::class, VerifyCsrf::class],
    ));

    // Middleware
    $c->set(StartSession::class, static fn (Container $c) => new StartSession($c->get(Session::class)));
    $c->set(VerifyCsrf::class, static fn (Container $c) => new VerifyCsrf($c->get(Csrf::class)));
    $c->set(Authenticate::class, static fn (Container $c) => new Authenticate($c->get(AuthService::class)));
    $c->set(RedirectIfAuthenticated::class, static fn (Container $c) => new RedirectIfAuthenticated($c->get(AuthService::class)));

    // Domain rules (values from config/balance.php)
    $c->set(TraitScale::class, static fn () => new TraitScale($balance['gladiators']['trait_descriptors']));
    $c->set(GladiatorGenerator::class, static fn (Container $c) => new GladiatorGenerator(
        $c->get(Randomizer::class),
        $balance['slave_trader']['classes'],
        $balance['gladiators']['trait_rolls'],
        $balance['gladiators']['base_max_health'],
    ));
    $c->set(TraderRules::class, static fn () => new TraderRules(
        $balance['slave_trader']['offers_by_level'],
        $balance['slave_trader']['price_base'],
        $balance['slave_trader']['price_per_trait_point'],
    ));
    $c->set(TraderSchedule::class, static fn () => new TraderSchedule($balance['slave_trader']['batch_hours']));
    $c->set(HealthRecovery::class, static fn () => new HealthRecovery($balance['arena']['recovery_per_hour']));
    $c->set(ArenaRewards::class, static fn () => new ArenaRewards(
        $balance['arena']['rewards']['win'],
        $balance['arena']['rewards']['draw'],
        $balance['arena']['rewards']['loss'],
    ));
    $c->set(BattleSimulator::class, static fn () => new BattleSimulator(new CombatRules($balance['combat'])));
    $c->set(TournamentSchedule::class, static fn () => new TournamentSchedule(
        $balance['tournaments']['cycle_hours'],
        $balance['tournaments']['registration_minutes'],
        $balance['tournaments']['rounds'],
    ));
    $c->set(GroupFormation::class, static fn () => new GroupFormation($balance['tournaments']['group_size']));

    // Repositories
    foreach ([
        UserRepository::class,
        SchoolRepository::class,
        BuildingRepository::class,
        LedgerRepository::class,
        GladiatorRepository::class,
        TraderOfferRepository::class,
        EquipmentRepository::class,
        ArenaRequestRepository::class,
        BattleRepository::class,
        TournamentRepository::class,
        InjuryRepository::class,
    ] as $repository) {
        $c->set($repository, static fn (Container $c) => new $repository($c->get(Database::class)));
    }

    // Services
    $c->set(RegistrationValidator::class, static fn () => new RegistrationValidator());
    $c->set(AuthService::class, static fn (Container $c) => new AuthService(
        $c->get(UserRepository::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
    ));
    $c->set(SchoolService::class, static fn (Container $c) => new SchoolService(
        $c->get(Database::class),
        $c->get(SchoolRepository::class),
        $c->get(BuildingRepository::class),
        $c->get(LedgerRepository::class),
        $c->get(GladiatorRepository::class),
        $balance['economy']['starting_balance'],
    ));
    $c->set(RegistrationService::class, static fn (Container $c) => new RegistrationService(
        $c->get(Database::class),
        $c->get(UserRepository::class),
        $c->get(SchoolService::class),
        $c->get(RegistrationValidator::class),
    ));
    $c->set(GladiatorService::class, static fn (Container $c) => new GladiatorService(
        $c->get(Database::class),
        $c->get(SchoolRepository::class),
        $c->get(GladiatorRepository::class),
        $c->get(ArenaRequestRepository::class),
        $c->get(HealthRecovery::class),
        $c->get(Clock::class),
        $c->get(TournamentRepository::class),
        $c->get(EquipmentService::class),
    ));
    $c->set(TraderService::class, static fn (Container $c) => new TraderService(
        $c->get(Database::class),
        $c->get(SchoolRepository::class),
        $c->get(BuildingRepository::class),
        $c->get(GladiatorRepository::class),
        $c->get(TraderOfferRepository::class),
        $c->get(LedgerRepository::class),
        $c->get(GladiatorGenerator::class),
        $c->get(TraderRules::class),
        $c->get(TraderSchedule::class),
        $c->get(Clock::class),
    ));

    $c->set(InjuryCatalog::class, static fn () => new InjuryCatalog($balance['combat']['injuries']));
    $c->set(BattleAftermath::class, static fn (Container $c) => new BattleAftermath(
        $c->get(GladiatorRepository::class),
        $c->get(InjuryRepository::class),
        $c->get(InjuryCatalog::class),
    ));
    $c->set(ArenaValidator::class, static fn () => new ArenaValidator($balance['arena']['formats']));
    $c->set(ArenaService::class, static fn (Container $c) => new ArenaService(
        $c->get(Database::class),
        $c->get(SchoolRepository::class),
        $c->get(GladiatorRepository::class),
        $c->get(ArenaRequestRepository::class),
        $c->get(BattleRepository::class),
        $c->get(LedgerRepository::class),
        $c->get(BattleSimulator::class),
        $c->get(HealthRecovery::class),
        $c->get(ArenaRewards::class),
        $c->get(Randomizer::class),
        $c->get(Clock::class),
        $c->get(TournamentRepository::class),
        $c->get(BattleAftermath::class),
        $c->get(EquipmentRepository::class),
        $balance['arena']['team_sizes'],
    ));
    $c->set(TournamentValidator::class, static fn () => new TournamentValidator($balance['tournaments']['roster_size']));
    $c->set(TournamentService::class, static fn (Container $c) => new TournamentService(
        $c->get(Database::class),
        $c->get(SchoolRepository::class),
        $c->get(GladiatorRepository::class),
        $c->get(ArenaRequestRepository::class),
        $c->get(TournamentRepository::class),
        $c->get(BattleRepository::class),
        $c->get(LedgerRepository::class),
        $c->get(BattleSimulator::class),
        $c->get(HealthRecovery::class),
        $c->get(Randomizer::class),
        $c->get(Clock::class),
        $c->get(TournamentSchedule::class),
        $c->get(GroupFormation::class),
        $balance['tournaments']['roster_size'],
        $balance['tournaments']['rewards'],
        Strategy::from($balance['tournaments']['automatic_strategy']),
        $c->get(BattleAftermath::class),
        $c->get(InjuryRepository::class),
        $c->get(EquipmentRepository::class),
    ));

    $c->set(DoctorProcedures::class, static fn () => new DoctorProcedures(
        $balance['doctor']['procedures_by_level'],
        $balance['doctor']['regeneration_minutes'],
    ));
    $c->set(DoctorValidator::class, static fn () => new DoctorValidator());
    $c->set(DoctorService::class, static fn (Container $c) => new DoctorService(
        $c->get(Database::class),
        $c->get(SchoolRepository::class),
        $c->get(BuildingRepository::class),
        $c->get(GladiatorRepository::class),
        $c->get(InjuryRepository::class),
        $c->get(DoctorProcedures::class),
        $c->get(HealthRecovery::class),
        $c->get(Clock::class),
    ));

    $c->set(MassageRoom::class, static fn () => new MassageRoom(
        $balance['massage_room']['max_energy_by_level'],
        $balance['massage_room']['health_per_energy_by_level'],
        $balance['massage_room']['energy_per_hour_by_level'],
    ));
    $c->set(MassageValidator::class, static fn () => new MassageValidator());
    $c->set(MassageService::class, static fn (Container $c) => new MassageService(
        $c->get(Database::class),
        $c->get(SchoolRepository::class),
        $c->get(BuildingRepository::class),
        $c->get(GladiatorRepository::class),
        $c->get(InjuryRepository::class),
        $c->get(MassageRoom::class),
        $c->get(HealthRecovery::class),
        $c->get(Clock::class),
    ));

    $c->set(ForgeRules::class, static fn () => new ForgeRules($balance['forge'], $balance['combat']));
    $c->set(EquipmentGenerator::class, static fn (Container $c) => new EquipmentGenerator($c->get(Randomizer::class), $c->get(ForgeRules::class)));
    $c->set(EquipmentValidator::class, static fn () => new EquipmentValidator());
    $c->set(EquipmentService::class, static fn (Container $c) => new EquipmentService(
        $c->get(Database::class),
        $c->get(SchoolRepository::class),
        $c->get(BuildingRepository::class),
        $c->get(GladiatorRepository::class),
        $c->get(EquipmentRepository::class),
    ));
    $c->set(ForgeService::class, static fn (Container $c) => new ForgeService(
        $c->get(Database::class),
        $c->get(SchoolRepository::class),
        $c->get(BuildingRepository::class),
        $c->get(GladiatorRepository::class),
        $c->get(EquipmentRepository::class),
        $c->get(LedgerRepository::class),
        $c->get(EquipmentGenerator::class),
        $c->get(ForgeRules::class),
        // Same fixed 3-hour UTC slots as the slave trader (owner), from the forge's own setting.
        new TraderSchedule($balance['forge']['batch_hours']),
        $c->get(Clock::class),
    ));

    // Presenters
    $c->set(EquipmentPresenter::class, static fn (Container $c) => new EquipmentPresenter($c->get(ForgeRules::class)));
    $c->set(ForgePresenter::class, static fn (Container $c) => new ForgePresenter($c->get(EquipmentPresenter::class)));
    $c->set(MassagePresenter::class, static fn (Container $c) => new MassagePresenter($c->get(InjuryPresenter::class)));
    $c->set(DoctorPresenter::class, static fn (Container $c) => new DoctorPresenter($c->get(InjuryPresenter::class)));
    $c->set(InjuryPresenter::class, static fn (Container $c) => new InjuryPresenter($c->get(InjuryCatalog::class)));
    $c->set(GladiatorPresenter::class, static fn (Container $c) => new GladiatorPresenter($c->get(TraitScale::class)));
    $c->set(ArenaPresenter::class, static fn (Container $c) => new ArenaPresenter($c->get(GladiatorPresenter::class)));
    $c->set(TournamentPresenter::class, static fn (Container $c) => new TournamentPresenter(
        $c->get(GladiatorPresenter::class),
        $balance['tournaments']['roster_size'],
        $c->get(InjuryPresenter::class),
    ));

    // Controllers
    $c->set(HealthController::class, static fn (Container $c) => new HealthController($c->get(Database::class)));
    $c->set(LandingController::class, static fn (Container $c) => new LandingController(
        $c->get(View::class),
        $c->get(AuthService::class),
        $c->get(Csrf::class),
    ));
    $c->set(AuthController::class, static fn (Container $c) => new AuthController(
        $c->get(View::class),
        $c->get(AuthService::class),
        $c->get(RegistrationService::class),
        $c->get(Csrf::class),
    ));
    $c->set(ShellController::class, static fn (Container $c) => new ShellController(
        $c->get(View::class),
        $c->get(Csrf::class),
    ));
    $c->set(SessionController::class, static fn (Container $c) => new SessionController(
        $c->get(AuthService::class),
        $c->get(Csrf::class),
    ));
    $c->set(SchoolController::class, static fn (Container $c) => new SchoolController(
        $c->get(SchoolService::class),
        $balance['economy']['currency'],
    ));
    $c->set(GladiatorController::class, static fn (Container $c) => new GladiatorController(
        $c->get(GladiatorService::class),
        $c->get(GladiatorPresenter::class),
    ));
    $c->set(TraderController::class, static fn (Container $c) => new TraderController(
        $c->get(TraderService::class),
        $c->get(GladiatorPresenter::class),
    ));
    $c->set(ArenaController::class, static fn (Container $c) => new ArenaController(
        $c->get(ArenaService::class),
        $c->get(ArenaValidator::class),
        $c->get(ArenaPresenter::class),
        $balance['arena']['formats'],
        $balance['slave_trader']['classes'],
        $balance['arena']['rewards'],
    ));
    $c->set(TournamentController::class, static fn (Container $c) => new TournamentController(
        $c->get(TournamentService::class),
        $c->get(TournamentValidator::class),
        $c->get(TournamentPresenter::class),
    ));

    $c->set(DoctorController::class, static fn (Container $c) => new DoctorController(
        $c->get(DoctorService::class),
        $c->get(DoctorValidator::class),
        $c->get(DoctorPresenter::class),
    ));

    $c->set(MassageController::class, static fn (Container $c) => new MassageController(
        $c->get(MassageService::class),
        $c->get(MassageValidator::class),
        $c->get(MassagePresenter::class),
    ));

    $c->set(ForgeController::class, static fn (Container $c) => new ForgeController(
        $c->get(ForgeService::class),
        $c->get(EquipmentService::class),
        $c->get(EquipmentValidator::class),
        $c->get(ForgePresenter::class),
    ));

    return $c;
};
