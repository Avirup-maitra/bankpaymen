<?php

namespace App\Console\Commands;

use App\Services\PaymentSettlementIndex;
use Illuminate\Console\Command;

class VerifyPaymentSettlements extends Command
{
    protected $signature = 'bank:verify-settlements {--apply : Update the derived settlement flags}';

    protected $description = 'Audit same-file payment history collisions without changing correction identities';

    public function handle(PaymentSettlementIndex $index): int
    {
        $this->line(json_encode($index->scan(null, (bool) $this->option('apply')), JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
