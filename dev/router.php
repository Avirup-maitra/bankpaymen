<?php

// Start with: php -S 127.0.0.1:8000 -t public dev/router.php
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}
$public = realpath(dirname(__DIR__).'/public');
$path = realpath($public.'/'.rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)));
if ($path && str_starts_with($path, $public.DIRECTORY_SEPARATOR)
    && is_file($path) && strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'php') {
    return false;
}
require __DIR__.'/environment.php';
define('LARAVEL_START', microtime(true));
require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->useEnvironmentPath(__DIR__);
$app->handleRequest(Illuminate\Http\Request::capture());
