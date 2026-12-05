<?php

// Local entry points only. Never load the copied server .env or its caches.
$root = dirname(__DIR__);
$local = $root.'/.local';
foreach (['cache', 'storage/app/private', 'storage/app/public', 'storage/framework/cache/data',
    'storage/framework/sessions', 'storage/framework/views', 'storage/logs'] as $directory) {
    if (!is_dir($local.'/'.$directory)) {
        mkdir($local.'/'.$directory, 0700, true);
    }
}
if (!is_file($local.'/app-key')) {
    file_put_contents($local.'/app-key', 'base64:'.base64_encode(random_bytes(32)), LOCK_EX);
}
if (!is_file($local.'/database.sqlite')) {
    touch($local.'/database.sqlite');
}
$settings = [
    'APP_ENV' => 'local', 'APP_NAME' => 'Payment Analytics LOCAL',
    'APP_DEBUG' => 'true', 'APP_URL' => 'http://127.0.0.1:8000',
    'APP_KEY' => trim(file_get_contents($local.'/app-key')),
    'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $local.'/database.sqlite',
    'DB_URL' => '', 'FILESYSTEM_DISK' => 'local',
    'LARAVEL_STORAGE_PATH' => $local.'/storage',
    'CACHE_STORE' => 'file', 'SESSION_DRIVER' => 'file',
    'SESSION_DOMAIN' => 'null', 'SESSION_SECURE_COOKIE' => 'false',
    'SESSION_COOKIE' => 'payment_local_session',
    'QUEUE_CONNECTION' => 'database', 'DB_QUEUE_RETRY_AFTER' => '3660',
    'MAIL_MAILER' => 'log', 'BROADCAST_CONNECTION' => 'log',
    'LOG_CHANNEL' => 'stack', 'LOG_STACK' => 'single',
    'BANK_INBOX_PATH' => 'app/bank_files/inbox',
    'BANK_PROCESSED_PATH' => 'app/bank_files/processed',
    'BANK_REJECTED_PATH' => 'app/bank_files/rejected',
    'ICICI_AUTO_INBOX_PATH' => 'app/bank_files/auto/icici/inbox',
    'SBI_AUTO_INBOX_PATH' => 'app/bank_files/auto/sbi/inbox',
    'BANK_AUTO_PROCESSED_PATH' => 'app/bank_files/auto/processed',
    'BANK_AUTO_REJECTED_PATH' => 'app/bank_files/auto/rejected',
    'EXPORT_OUTBOX_PATH' => 'app/exports/outbox',
    'DB_BUSY_TIMEOUT' => '30000',
    'DB_JOURNAL_MODE' => 'WAL',
];
foreach (['CONFIG', 'SERVICES', 'PACKAGES', 'ROUTES', 'EVENTS'] as $cache) {
    $settings['APP_'.$cache.'_CACHE'] = '.local/cache/'.strtolower($cache).'.php';
}
foreach ($settings as $name => $value) {
    putenv($name.'='.$value);
    $_ENV[$name] = $_SERVER[$name] = $value;
}
