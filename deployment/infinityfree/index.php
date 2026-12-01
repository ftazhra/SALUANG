<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Temporary deployment fingerprint; remove after InfinityFree verification.
header('X-SALUANG-ENTRY-BUILD: saluang-entry-20261124-b');

if (file_exists($maintenance = __DIR__ . '/saluang_app/storage/framework/maintenance.php')) {
    require $maintenance;
}

require __DIR__ . '/saluang_app/vendor/autoload.php';

/** @var Application $app */
$app = require_once __DIR__ . '/saluang_app/bootstrap/app.php';

$app->handleRequest(Request::capture());
