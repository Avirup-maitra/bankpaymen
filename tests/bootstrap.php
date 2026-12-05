<?php

require dirname(__DIR__).'/dev/environment.php';
// Force isolation even when launched from a shell with production variables.
foreach (['ALLOW_REGISTRATION' => 'true', 'APP_ENV' => 'testing', 'DB_DATABASE' => ':memory:',
    'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array',
    'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'sync',
    'APP_CONFIG_CACHE' => '.local/cache/testing-config-unused.php',
    'APP_ROUTES_CACHE' => '.local/cache/testing-routes-unused.php'] as $name => $value) {
    putenv($name.'='.$value);
    $_ENV[$name] = $_SERVER[$name] = $value;
}
// Explicit disposable MySQL testing opt-in. Never accept an arbitrary application database.
if (getenv('PAYMENTS_TEST_MYSQL') === '1') {
    $db=getenv('PAYMENTS_TEST_DATABASE') ?: 'payments_test';
    if (!preg_match('/^payments_test[a-z0-9_]*$/D',$db)) throw new RuntimeException('Tests require a payments_test-prefixed database.');
    foreach (['DB_CONNECTION'=>'mysql','DB_HOST'=>'127.0.0.1','DB_PORT'=>getenv('PAYMENTS_TEST_PORT') ?: '3306','DB_DATABASE'=>$db,'DB_USERNAME'=>getenv('PAYMENTS_TEST_USER') ?: 'root','DB_PASSWORD'=>getenv('PAYMENTS_TEST_PASSWORD') ?: ''] as $name=>$value) {putenv($name.'='.$value);$_ENV[$name]=$_SERVER[$name]=$value;}
}
require dirname(__DIR__).'/vendor/autoload.php';
