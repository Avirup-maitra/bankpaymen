<?php

namespace App\Console\Commands;

use App\Models\DirectBrsSession;
use App\Services\BrsAgeingAndBounceService;
use Illuminate\Console\Command;

class AuditBrsAgeing extends Command
{
    protected $signature = 'brs:audit-ageing {--session= : Specific DirectBrsSession ID (defaults to latest)} {--raise-bounces : Automatically raise open exception_cases for payment_bounce lines}';

    protected $description = 'Report open-item BRS ageing buckets (0-30, 31-60, 61-90, 90+ days) and optionally raise payment bounce exception cases.';

    public function handle(BrsAgeingAndBounceService $service): int
    {
        $sessionId = $this->option('session');
        $session = $sessionId
            ? DirectBrsSession::find($sessionId)
            : DirectBrsSession::orderByDesc('id')->first();

        if (! $session) {
            $this->info('No DirectBrsSession found yet.');

            return self::SUCCESS;
        }

        $ageing = $service->ageingForSession($session);
        $this->info("BRS Session #{$session->id} open-item ageing (as of {$ageing['as_of']}):");
        $this->table(
            ['Bucket', 'Items', 'DR (INR)', 'CR (INR)', 'Total (INR)'],
            collect($ageing['buckets'])->map(fn ($b, $label) => [
                $label,
                $b['count'],
                $b['dr_amount'],
                $b['cr_amount'],
                $b['total_amount'],
            ])->values()->all()
        );
        $this->line("Total open: {$ageing['total_count']} item(s), INR {$ageing['total_amount']} | 90+ day stale: {$ageing['stale_90_plus_count']}");

        if ($this->option('raise-bounces')) {
            $raised = $service->raiseBounceExceptionCases($session);
            $this->info("Payment bounce exception_cases raised: {$raised}");
        }

        return self::SUCCESS;
    }
}
