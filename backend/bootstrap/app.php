<?php

declare(strict_types=1);

/*
 * Builds the application container for the current environment.
 * Returns the Container; the front controller asks it for the Kernel.
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';

$config = require dirname(__DIR__) . '/config/app.php';
$buildContainer = require __DIR__ . '/services.php';

return $buildContainer($config);
