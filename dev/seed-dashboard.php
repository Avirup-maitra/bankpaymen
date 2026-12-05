<?php
require __DIR__.'/environment.php';
require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->useEnvironmentPath(__DIR__);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$user = App\Models\User::where('email', App\Models\User::BULK_UPLOAD_SUPERADMIN_EMAIL)->firstOrFail();
Illuminate\Support\Facades\DB::transaction(function () use ($user) {
    foreach (['ICICI', 'SBI'] as $bank) {
        $file = App\Models\BankFile::firstOrCreate(['file_hash' => hash('sha256', 'dashboard-demo-v1-'.$bank)], [
            'original_filename' => 'SYNTHETIC-DASHBOARD-DEMO-'.$bank, 'stored_path' => 'demo/no-source-file',
            'bank_type' => $bank, 'source_type' => 'DEMO', 'created_by' => $user->id,
            'received_at' => now(), 'status' => 'PROCESSED',
        ]);
        if (!$file->wasRecentlyCreated) continue;
        for ($i = 0; $i < 90; $i++) {
            $date = now()->subDays(1 + ($i % 60))->startOfDay();
            $status = $i % 13 === 0 ? 'REJECTED' : ($i % 17 === 0 ? 'PENDING' : ($bank === 'SBI' ? 'SUCCESS' : 'Paid'));
            App\Models\BankTransaction::create([
                'bank_file_id' => $file->id, 'row_number' => $i + 1, 'import_status' => 'OK',
                'bank_status' => $status, 'transaction_date' => $date, 'liquidation_date' => $status === 'PENDING' ? null : $date,
                'amount' => 12500 + (($i * 19173 + ($bank === 'SBI' ? 2741 : 0)) % 650000),
                'beneficiary_name' => ['Demo Engineering', 'Demo Logistics', 'Demo Fabricators', 'Demo Materials', 'Demo Services', 'Demo Supply'][$i % 6],
                'debit_account_no' => $bank === 'SBI' ? '000000000022' : '000000000011',
                'payment_ref_no' => 'SYNTHETIC-'.$bank.'-'.$i,
                'reject_reason' => $status === 'REJECTED' ? ($i % 2 ? 'Demo: account validation failed' : 'Demo: beneficiary details mismatch') : null,
                'created_at' => $date,
            ]);
        }
        $file->update(['total_rows'=>90,'success_rows'=>90,'total_amount'=>$file->transactions()->sum('amount')]);
    }
});
echo "Synthetic dashboard preview records ready in .local only.\n";
