<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\BankStatement;
use App\Models\DirectBrsSession;
use App\Services\BrsApprovalEvidence;
use App\Services\BrsExceptionReport;
use App\Services\BrsOverlapDetector;
use App\Services\DirectBrsPaymentBridge;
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

            return self::FAILURE;
        }

        try {
            $owner = AutomationOwner::resolve($this->option('user'), ['reconciliation.run', 'reconciliation.mapping', 'reconciliation.import', 'reconciliation.statements']);
            if (! $owner || ! $owner->canManageBankMappings()) {
                $this->error('Automation requires an authorized mapping owner with import, statement and reconciliation rights.');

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

            if ($erpExit !== self::SUCCESS) {
                $this->error('Import failed. No certification files were created.');
                return self::FAILURE;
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

            if ($stmtExit !== self::SUCCESS) {
                $this->error('Import failed. No certification files were created.');
                return self::FAILURE;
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
            $statements = BankStatement::where('user_id', $owner->id)
                ->where('status', 'completed')
                ->orderByDesc('date_to')
                ->orderByDesc('id')
                ->lazy(100);

            $outDir = $this->resolvePath(config('bankfiles.erp_brs.outbox', 'app/exports/outbox/brs'));
            $summary = [];
            $hasCritical = false;

            $closedByBank = [];
            DirectBrsSession::where('user_id', $owner->id)
                ->whereIn('close_status', ['APPROVED', 'EXPORTED_TO_ORACLE', 'POSTED'])
                ->with('statement:id,bank_type,account_number')
                ->select(['id', 'bank_statement_id', 'summary'])
                ->get()
                ->each(function (DirectBrsSession $prior) use (&$closedByBank) {
                    if (! $prior->statement) {
                        return;
                    }
                    $closedByBank[$prior->statement->bank_type][] = [
                        'id' => $prior->id,
                        'account_number' => $prior->statement->account_number,
                        'from' => $prior->summary['period_from'] ?? null,
                        'to' => $prior->summary['period_to'] ?? null,
                    ];
                });

            foreach ($statements as $stmt) {
                $stmtAccounts = DirectBrsPaymentBridge::accountNumbersForBank($stmt->bank_type, $stmt->account_number);
                $matchingCashBook = ErpCashBook::where('user_id', $owner->id)
                    ->whereIn('account_number', $stmtAccounts)
                    ->where('bank_type', $stmt->bank_type)
                    ->whereDate('date_from', '<=', $stmt->date_to)
                    ->whereDate('date_to', '>=', $stmt->date_from)
                    ->orderByDesc('date_to')
                    ->orderByDesc('id')
                    ->first();
                $directSession = null;
                $blockedReason = null;
                if ($matchingCashBook) {
                    $from = $stmt->date_from->toDateString();
                    $to = $stmt->date_to->toDateString();
                    foreach ($closedByBank[$stmt->bank_type] ?? [] as $prior) {
                        if (in_array($prior['account_number'], $stmtAccounts, true)
                            && BrsOverlapDetector::rangesOverlap($from, $to, $prior['from'], $prior['to'])) {
                            $this->line("Statement #{$stmt->id} skipped because run #{$prior['id']} is closed.");
                            continue 2;
                        }
                    }

                    // Reuse an unchanged full-period allocation. A scheduled job must never
                    // silently replace a review or Finance's manual dispositions with a new run.
                    $previous = DirectBrsSession::where('user_id', $owner->id)
                        ->where('bank_statement_id', $stmt->id)->latest('id')->first();
                    $evidence = app(BrsApprovalEvidence::class);
                    if ($previous && (int) $previous->erp_cash_book_id === (int) $matchingCashBook->id
                        && (int) $previous->date_tolerance === $tolerance
                        && ($previous->summary['period_from'] ?? '') === $from
                        && ($previous->summary['period_to'] ?? '') === $to
                        && hash_equals($previous->summary['approval_state_hash'] ?? '', $evidence->states($previous))
                        && hash_equals($previous->summary['approval_source_hash'] ?? '', $evidence->sources($matchingCashBook, $stmt))) {
                        $directSession = $previous;
                    } elseif ($previous && $this->hasFinanceWork($previous)) {
                        $blockedReason = 'Changed input or period with existing Finance decisions. Review the prior run.';
                    } else {
                        $directSession = $directBrs->reconcile($matchingCashBook, $stmt, $owner, $tolerance, $from, $to);
                    }
                }
                $proof = $brs->buildFormalBrsProof($stmt, $tolerance);
                $exportedPath = null;
                $exceptionPath = null;
                if (!$directSession || $proof['gate'] === 'CRITICAL_BREAK') {
                    $hasCritical = true;
                    $blockedReason ??= !$directSession ? 'No matching two-book session.' : 'Critical statement checks failed.';
                    $this->error("Statement #{$stmt->id} requires reconciliation. Certification withheld.");
                    if ($this->option('export')) {
                        $findings = array_merge([$blockedReason], array_filter($proof['findings'],
                            fn ($finding) => !str_starts_with($finding, 'Zero balance breaks')));
                        $exceptionPath = app(BrsExceptionReport::class)->write($stmt, $outDir, $findings);
                    }
                } else {
                    if ($directSession->status === 'CRITICAL_VARIANCE') {
                        $hasCritical = true;
                        $this->warn("Statement #{$stmt->id} has a critical variance. Only an exception report may be exported.");
                    }
                    if ($this->option('export')) {
                        $pack = $brs->writeOutboxBrsPack($stmt, $outDir, $tolerance);
                        $exportedPath = $pack['path'];
                    }
                }
                $summary[] = [
                    'statement_id' => $stmt->id,
                    'account_number' => $stmt->account_number,
                    'gate' => $blockedReason ? 'CRITICAL_BREAK' : $proof['gate'],
                    'withheld_reason' => $blockedReason,
                    'exception_file' => $exceptionPath ? basename($exceptionPath) : null,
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
                    $blockedReason ? 'CRITICAL_BREAK' : $proof['gate'],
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

    private function hasFinanceWork(DirectBrsSession $session): bool
    {
        if ($session->close_status === 'REVIEW') {
            return true;
        }
        foreach (['direct_brs_erp_states', 'direct_brs_line_states'] as $table) {
            if (\Illuminate\Support\Facades\DB::table($table)->where('direct_brs_session_id', $session->id)
                ->where(fn ($q) => $q->where('match_rule', 'manual_side_by_side')
                    ->orWhereIn('resolution_status', ['timing_difference', 'pending_erp_jv', 'escalated_bank', 'rejected'])
                    ->orWhere(fn ($note) => $note->whereNotNull('review_note')->whereRaw("TRIM(review_note) <> ''"))
                    ->orWhere(fn ($row) => $row->where('resolution_status', 'approved')
                        ->whereNotIn('brs_status', ['matched', 'batch_matched'])))->exists()) {
                return true;
            }
        }

        return false;
    }

    private function resolvePath(string $configuredPath): string
    {
        if (str_starts_with($configuredPath, '/') || preg_match('/^[A-Za-z]:[\\\\\\/]/', $configuredPath) === 1) {
            return rtrim($configuredPath, '\\/');
        }

        return storage_path(trim($configuredPath, '\\/'));
    }
}
