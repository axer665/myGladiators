<?php

declare(strict_types=1);

use App\Core\Env;

return [
    'env' => Env::get('APP_ENV', 'production'),
    'debug' => Env::bool('APP_DEBUG', false),

    'database' => [
        'host' => Env::get('DB_HOST', 'postgres'),
        'port' => Env::int('DB_PORT', 5432),
        'database' => Env::get('DB_DATABASE', 'gladiators'),
        'username' => Env::get('DB_USERNAME', 'gladiators'),
        'password' => Env::get('DB_PASSWORD', ''),
    ],

    'session' => [
        'name' => 'gladiators_session',
        'secure' => Env::bool('SESSION_SECURE_COOKIE', false),
        'samesite' => 'Lax',
    ],

    'balance' => require __DIR__ . '/balance.php',

    'paths' => [
        'views' => dirname(__DIR__) . '/app/Views',
        'migrations' => dirname(__DIR__) . '/database/migrations',
    ],
];
