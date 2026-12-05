<?php

require __DIR__.'/environment.php';
define('LARAVEL_START', microtime(true));
require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->useEnvironmentPath(__DIR__); // No production .env fallback.
exit($app->handleCommand(new Symfony\Component\Console\Input\ArgvInput));
