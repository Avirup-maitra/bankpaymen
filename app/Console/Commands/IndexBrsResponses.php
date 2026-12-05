<?php

namespace App\Console\Commands;

use App\Services\BrsResponseReferenceIndex;
use Illuminate\Console\Command;

class IndexBrsResponses extends Command
{
    protected $signature = 'brs:index-responses {--account= : Exact full account number}';
    protected $description = 'Backfill exact BRS response reference indexes in bounded batches';

    public function handle(BrsResponseReferenceIndex $index): int
    {
        $account = $this->option('account');
        if ($account !== null && ! preg_match('/^[0-9]{5,30}$/D', $account)) {
            $this->error('Use the full account number as text, including leading zeros.');
            return self::FAILURE;
        }
        $this->info('Indexed '.$index->pending($account).' response rows.');
        return self::SUCCESS;
    }
}
