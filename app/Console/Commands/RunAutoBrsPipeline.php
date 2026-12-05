<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\BankStatement;
use App\Models\ErpCashBook;
use App\Services\BrSWorkbenchService;
use App\Services\DirectBrsReconciliationService;
use App\Services\ReconciliationService;
use App\Services\StatementReconciliationService;
use App\Support\AutomationOwner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;

class RunAutoBrsPipeline extends Command
{
    protected $signature = 'brs:auto-run
        {--user= : Owner user email (defaults to CASH_FLOW_OWNER_EMAIL or active ADMIN)}
        {--tolerance= : Value/Liquidation date matching tolerance in days (0-7)}
        {--export : Write system-calculated Formal BRS Proof CSV packs to exports/outbox/brs}';

    protected $description = 'End-to-end Auto-BRS pipeline: ingest ERP & statement inboxes, run 3-way matching, compute BRS proof & audit gates';

    public function handle(
        ReconciliationService $erpReconciler,
        StatementReconciliationService $stmtReconciler,
        BrSWorkbenchService $brs,
        DirectBrsReconciliationService $directBrs
    ): int {
        $lock = Cache::lock('brs-auto-pipeline', 1800);
        if (! $lock->get()) {
            $this->warn('Another Auto-BRS pipeline run is currently active.');

            return self::SUCCESS;
        }

        try {
            $owner = AutomationOwner::resolve($this->option('user'), ['reconciliation.run']);
            if (! $owner) {
                $this->error('No active automation owner with reconciliation.run permission found.');

                return self::FAILURE;
            }

            $tolOption = $this->option('tolerance');
            $tolerance = $tolOption !== null
                ? max(0, min(7, (int) $tolOption))
                : max(0, min(7, (int) config('bankfiles.statements.date_tolerance', 3)));

            $this->info('[1/4] Checking ERP master & cash-book inbox...');
            $erpExit = Artisan::call('reconciliation:process-erp-inbox', [
                '--user' => $owner->email,
            ]);
            if (trim(Artisan::output()) !== '') {
                $this->line(trim(Artisan::output()));
            }

            $this->info('[2/4] Checking Bank Statement inbox & running Auto-BRS statement matching...');
            $stmtExit = Artisan::call('statements:process-inbox', [
                '--user' => $owner->email,
                '--tolerance' => $tolerance,
                '--sync' => true,
            ]);
            if (trim(Artisan::output()) !== '') {
                $this->line(trim(Artisan::output()));
            }

            $this->info('[3/4] Running ERP Cash-Book <-> Bank Response reconciliation...');
            $erpChecked = $erpReconciler->run($owner, $tolerance);
            $this->line("ERP expected payments checked: {$erpChecked}");

            // Ensure any imported/unrun statements for this owner are matched synchronously
            $pendingStatements = BankStatement::where('user_id', $owner->id)
                ->whereIn('status', ['imported', 'failed'])
                ->orderBy('date_from')
                ->get();
            foreach ($pendingStatements as $stmt) {
                $stmtReconciler->run($stmt, $owner, $tolerance);
            }

            $this->info('[4/4] Computing System BRS Proofs & Direct Two-Book Sessions...');
            $latestPerAccount = BankStatement::where('user_id', $owner->id)
                ->where('status', 'completed')
                ->orderByDesc('date_to')
                ->orderByDesc('id')
                ->get()
                ->unique(fn ($statement) => $statement->bank_type.'|'.$statement->account_number);

            $outDir = $this->resolvePath(config('bankfiles.erp_brs.outbox', 'app/exports/outbox/brs'));
            $summary = [];
            $hasCritical = ($erpExit !== self::SUCCESS || $stmtExit !== self::SUCCESS);

            foreach ($latestPerAccount as $stmt) {
                $matchingCashBook = ErpCashBook::where('user_id', $owner->id)
                    ->where('account_number', $stmt->account_number)
                    ->where('bank_type', $stmt->bank_type)
                    ->whereDate('date_from', '<=', $stmt->date_to)
                    ->whereDate('date_to', '>=', $stmt->date_from)
                    ->orderByDesc('date_to')
                    ->orderByDesc('id')
                    ->first();
                $directSession = null;
                if ($matchingCashBook) {
                    $directSession = $directBrs->reconcile($matchingCashBook, $stmt, $owner, $tolerance);
                }
                $proof = $brs->buildFormalBrsProof($stmt, $tolerance);
                $exportedPath = null;
                if ($this->option('export')) {
                    $pack = $brs->writeOutboxBrsPack($stmt, $outDir, $tolerance);
                    $exportedPath = $pack['path'];
                }
                if ($proof['gate'] === 'CRITICAL_BREAK' || ($directSession?->status === 'CRITICAL_VARIANCE' && $directSession?->proof_difference !== null)) {
                    $hasCritical = true;
                }
                $summary[] = [
                    'statement_id' => $stmt->id,
                    'account_number' => $stmt->account_number,
                    'gate' => $proof['gate'],
                    'direct_brs_session_id' => $directSession?->id,
                    'direct_brs_status' => $directSession?->status ?? 'NOT_AVAILABLE',
                    'direct_brs_proof_difference' => $directSession?->proof_difference,
                    'bank_closing' => $proof['bank_closing'],
                    'implied_erp_book_balance' => $proof['implied_erp_book_balance'],
                    'unmatched_vendor_dr_count' => $proof['unmatched_vendor_dr_count'],
                    'bounce_count' => $proof['bounce_count'],
                    'outbox_file' => $exportedPath ? basename($exportedPath) : null,
                ];
                $this->line(sprintf(
                    '  Account %s | Gate=%s | Bank Close=%s | Implied Book=%s | Bounces=%d | Open Vendor Dr=%d%s',
                    $stmt->account_number,
                    $proof['gate'],
                    $proof['bank_closing'] ?? 'N/A',
                    $proof['implied_erp_book_balance'] ?? 'N/A',
                    $proof['bounce_count'],
                    $proof['unmatched_vendor_dr_count'],
                    $exportedPath ? ' -> '.basename($exportedPath) : ''
                ));
            }

            AuditLog::create([
                'user_id' => $owner->id,
                'action' => 'brs_auto_pipeline_run',
                'metadata' => [
                    'tolerance' => $tolerance,
                    'erp_checked' => $erpChecked,
                    'accounts_evaluated' => count($summary),
                    'summary' => $summary,
                ],
            ]);

            $this->info('Auto-BRS pipeline completed for '.count($summary).' account(s).');

            return $hasCritical ? self::FAILURE : self::SUCCESS;
        } finally {
            $lock->release();
        }
    }

    private function resolvePath(string $configuredPath): string
    {
        if (str_starts_with($configuredPath, '/') || preg_match('/^[A-Za-z]:[\\\\\\/]/', $configuredPath) === 1) {
            return rtrim($configuredPath, '\\/');
        }

        return storage_path(trim($configuredPath, '\\/'));
    }
}
