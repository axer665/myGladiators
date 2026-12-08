<?php

declare(strict_types=1);

/*
 * Applies pending SQL migrations.
 *
 *   php database/migrate.php          main database (DB_DATABASE)
 *   php database/migrate.php --test   test database (DB_TEST_DATABASE)
 */

use App\Core\Database;
use App\Core\Env;
use App\Core\Migrator;

require dirname(__DIR__) . '/vendor/autoload.php';

$config = require dirname(__DIR__) . '/config/app.php';

if (in_array('--test', $argv, true)) {
    $testDatabase = Env::get('DB_TEST_DATABASE');
    if ($testDatabase === null) {
        fwrite(STDERR, "DB_TEST_DATABASE is not set.\n");
        exit(1);
    }
    $config['database']['database'] = $testDatabase;
}

$migrator = new Migrator(new Database($config['database']), $config['paths']['migrations']);
$applied = $migrator->migrate();

$target = $config['database']['database'];
if ($applied === []) {
    echo "[{$target}] Nothing to migrate.\n";
} else {
    foreach ($applied as $name) {
        echo "[{$target}] Applied {$name}\n";
    }
}
