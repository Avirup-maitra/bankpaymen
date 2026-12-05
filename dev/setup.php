<?php

require __DIR__.'/environment.php';
require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->useEnvironmentPath(__DIR__);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]) !== 0) {
    fwrite(STDERR, 'Local migration failed.'.PHP_EOL);
    exit(1);
}
$email = App\Models\User::BULK_UPLOAD_SUPERADMIN_EMAIL;
if (!App\Models\User::where('email', $email)->exists()) {
    $password = bin2hex(random_bytes(16));
    App\Models\User::create([
        'name' => 'Local Development Admin', 'email' => $email,
        'password' => $password, 'role' => 'ADMIN', 'is_active' => true,
        'email_verified_at' => now(),
    ]);
    file_put_contents(dirname(__DIR__).'/.local/credentials.txt', "LOCAL DATABASE ONLY\nURL: http://127.0.0.1:8000\nEmail: {$email}\nPassword: {$password}\n");
}
$demo = dirname(__DIR__).'/.local/demo-files';
if (!is_dir($demo)) mkdir($demo, 0700, true);
$date = now()->subDay()->format('Y-m-d');
file_put_contents($demo.'/demo-icici.xls', "Transaction type\tAmount\tDebit Account no\tBeneficiary Account No\tBeneficiary Name\tPayment Ref No\tTransaction_Date\tStatus\nNEFT\t100.25\t000001\t000002\tSynthetic Vendor\tDEMO-I\t{$date}\tPaid\nNEFT\t50\t000001\t000003\tSynthetic Reject\tDEMO-R\t{$date}\tRejected\n");
file_put_contents($demo.'/demo-sbi.txt', "1~DEMO~Synthetic Company~NEFT~200.50~000001~DEMO0000001~000002~Synthetic Vendor~Demo~Demo~DEMO-S~{$date}~INV~ADV~~~{$date}~SUCCESS~DEMO-UTR~\n");
echo "Local database ready. Login details: .local/credentials.txt\n";
echo "Synthetic upload examples: .local/demo-files (upload each bank separately)\n";
echo "Start web: php -S 127.0.0.1:8000 -t public dev/router.php\n";
echo "Start worker (separate terminal): php dev/artisan.php queue:work --tries=1 --timeout=3600\n";
