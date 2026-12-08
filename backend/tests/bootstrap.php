<?php

declare(strict_types=1);

use App\Core\Database;
use App\Core\Env;
use App\Core\Migrator;

require dirname(__DIR__) . '/vendor/autoload.php';

/*
 * Integration and API tests run against a separate database (DB_TEST_DATABASE),
 * never the development database. Unit tests do not need a database.
 */
$testDatabase = Env::get('DB_TEST_DATABASE');

if ($testDatabase !== null) {
    putenv('DB_DATABASE=' . $testDatabase);
    $_ENV['DB_DATABASE'] = $testDatabase;

    $config = require dirname(__DIR__) . '/config/app.php';

    try {
        (new Migrator(new Database($config['database']), $config['paths']['migrations']))->migrate();
        define('TEST_DATABASE_AVAILABLE', true);
    } catch (PDOException $e) {
        fwrite(STDERR, "Test database unavailable, database tests will be skipped: {$e->getMessage()}\n");
        define('TEST_DATABASE_AVAILABLE', false);
    }
} else {
    fwrite(STDERR, "DB_TEST_DATABASE is not set, database tests will be skipped.\n");
    define('TEST_DATABASE_AVAILABLE', false);
}
