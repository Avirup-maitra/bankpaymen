<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\JobCashFlow\Services\IncrementalSyncService;
use App\Support\AutomationOwner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

class SyncIncrementalCashFlowCommand extends Command
{
    protected $signature = 'cash-flow:sync-incremental {--user= : Owner user email (defaults to CASH_FLOW_OWNER_EMAIL or active ADMIN)} {--skip-inbox : Skip processing inbox before priority refresh}';

    protected $description = 'Automated incremental cash-flow sync: pulls configured Oracle REST deltas, runs watched inbox, and refreshes job sync priorities';

    public function handle(IncrementalSyncService $sync): int
    {
        $owner = $this->resolveOwner();
        if (! $owner) {
            $this->error('No active user with cash-flow.import access found. Configure CASH_FLOW_OWNER_EMAIL or pass --user.');

            return self::FAILURE;
        }

        if (! $this->option('skip-inbox')) {
            Artisan::call('cash-flow:process-inbox', ['--user' => $owner->email], $this->output);
        }

        try {
            $rest = $sync->pullFromConfiguredEndpoint($owner);
            if ($rest['configured']) {
                $this->info("Oracle REST sync: {$rest['jobs_updated']} job(s) updated, {$rest['rows_inserted']} new row(s), {$rest['rows_skipped_duplicate']} duplicate(s) skipped.");
            } else {
                $this->line('Oracle REST endpoint not configured (ORACLE_CASH_FLOW_ENDPOINT unset); using inbox/file incremental sync.');
            }
        } catch (\Throwable $e) {
            $this->error('Oracle REST pull failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $tiers = $sync->recomputePriorities($owner);
        $this->info("Priority refresh tiers across {$tiers['total']} job(s): {$tiers['high']} High (Daily), {$tiers['normal']} Normal (Weekly), {$tiers['dormant']} Dormant.");

        return self::SUCCESS;
    }

    private function resolveOwner(): ?\App\Models\User
    {
        return AutomationOwner::resolve($this->option('user'), ['cash-flow.import']);
    }
}
