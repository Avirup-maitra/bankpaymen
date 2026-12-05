<?php

namespace App\Console\Commands;

use App\Modules\JobCashFlow\Models\CashFlowReport;
use App\Modules\JobCashFlow\Services\CashFlowTimelineMerger;
use Illuminate\Console\Command;

class ConsolidateCashFlowTimelines extends Command
{
    protected $signature = 'cash-flow:consolidate {--job= : Restrict merge to a specific job code}';

    protected $description = 'Merge multi-period Cash Flow snapshots per job without duplicating overlapping rows';

    public function handle(CashFlowTimelineMerger $merger): int
    {
        $jobFilter = trim((string) $this->option('job'));

        $pairs = CashFlowReport::where('is_consolidated', false)
            ->when($jobFilter !== '', fn ($q) => $q->where('job_code', $jobFilter))
            ->select(['user_id', 'job_code'])
            ->distinct()
            ->orderBy('user_id')
            ->orderBy('job_code')
            ->get();

        $merged = 0;
        foreach ($pairs as $pair) {
            $res = $merger->syncJob((int) $pair->user_id, (string) $pair->job_code, true);
            if ($res) {
                $merged++;
                $this->info("Consolidated job {$pair->job_code} (owner #{$pair->user_id}): {$res->period_from->toDateString()}..{$res->period_to->toDateString()}, {$res->line_count} unique rows, closing ₹{$res->reported_closing}");
            }
        }

        $this->info("Done: checked {$pairs->count()} job(s), consolidated {$merged} multi-period timeline(s).");

        return self::SUCCESS;
    }
}
