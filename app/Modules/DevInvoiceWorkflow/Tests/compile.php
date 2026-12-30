<?php

// Compile an enabled route collection in memory, outside the portal cache.
use Illuminate\Contracts\Console\Kernel;

$root = dirname(__DIR__, 4);
require $root.'/vendor/autoload.php';
if (getenv('DB_CONNECTION') !== 'sqlite' || getenv('DB_DATABASE') !== ':memory:' || getenv('APP_ENV') !== 'testing') {
    exit(1);
}
$_ENV['DEV_INVOICE_MODULE_ENABLED'] = 'true';
$app = require $root.'/bootstrap/app.php';
$app->useEnvironmentPath(__DIR__);
$app->make(Kernel::class)->bootstrap();
$routes = $app['router']->getRoutes();
$compiled = $routes->compile();
if (! isset($compiled['attributes']['devinv.action'])) {
    exit(2);
}
echo "Enabled routes compiled in memory.\n";
