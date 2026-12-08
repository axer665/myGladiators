<?php

declare(strict_types=1);

use App\Core\Kernel;
use App\Core\Request;

/** @var \App\Core\Container $container */
$container = require dirname(__DIR__) . '/bootstrap/app.php';

$request = Request::fromGlobals();
$response = $container->get(Kernel::class)->handle($request);
$response->send($request->method() !== 'HEAD');
