<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcileTransactions extends Command
{
    protected $signature = 'transactions:reconcile';

    protected $description = 'Mark successfully imported transactions as reconciled';

    public function handle(): int
    {
        $affected = DB::table('bank_transactions')
            ->where('import_status', 'OK')
            ->whereNull('reconciled_at')
            ->update(['reconciled_at' => now()]);

        $this->info("Reconciled {$affected} transactions.");

        return self::SUCCESS;
    }
}
