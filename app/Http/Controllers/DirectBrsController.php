<?php

namespace App\Http\Controllers;

use App\Models\BankStatement;
use App\Models\DirectBrsLineState;
use App\Models\DirectBrsSession;
use App\Models\ErpCashBook;
use App\Models\ErpCashBookEntry;
use App\Models\User;
use App\Services\BankStatementImport;
use App\Services\BankStatementParser;
use App\Services\BrsAgeingAndBounceService;
use App\Services\BrsCloseWorkflow;
use App\Services\DirectBrsReconciliationService;
use App\Services\ErpCashBookImportService;
use App\Services\ErpWorkbook;
use App\Services\StatementTaxonomy;
use App\Support\SafeCsv;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DirectBrsController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        return view('operations.direct-brs', [
            'cashBooks' => ErpCashBook::visible($user)->orderByDesc('date_to')->latest('id')->take(25)->get(),
            'statements' => BankStatement::visible($user)->where('status', '<>', 'superseded')->latest('id')->take(25)->get(),
            'sessions' => DirectBrsSession::visible($user)->with(['cashBook:id,erp_bank_name,original_filename,account_number,date_from,date_to,closing_balance', 'statement:id,original_filename,bank_type,account_number,date_from,date_to'])
                ->latest('id')->paginate(15),
        ]);
    }

    public function uploadAndRun(
        Request $request,
        ErpWorkbook $reader,
        ErpCashBookImportService $erpImporter,
        BankStatementImport $stmtImporter,
        DirectBrsReconciliationService $brsService
    ) {
        abort_unless(
            $request->user()->hasAccess('reconciliation.import')
            && $request->user()->hasAccess('reconciliation.statements')
            && $request->user()->hasAccess('reconciliation.run'),
            403
        );

        $data = $request->validate([
            'bank_type' => 'required|in:ICICI,SBI',
            'account_number' => ['nullable', 'string', 'regex:/^[\'_\s]*[0-9]{5,50}$/D'],
            'payment_side' => 'required|in:debit,credit',
            'date_tolerance' => 'required|integer|min:0|max:15',
            'period_from' => 'nullable|date_format:Y-m-d',
            'period_to' => 'nullable|date_format:Y-m-d',
            'erp_file' => 'required|file|extensions:csv,xlsx,xls,doc,rtf|mimes:csv,txt,xlsx,xls,html,doc,rtf|max:10240',
            'statement_file' => 'required|file|extensions:csv,xlsx,xls|mimes:csv,txt,tsv,xlsx,xls,html|max:10240',
        ]);

        $owner = $request->user();
        $stmtExt = strtolower($request->file('statement_file')->getClientOriginalExtension());
        if (! in_array($stmtExt, ['csv', 'xls', 'xlsx'], true)) {
            return back()->withInput()->withErrors(['statement_file' => 'Use CSV, XLS or XLSX files for bank statement.']);
        }

        try {
            $enteredAccount = ! empty($data['account_number']) ? ErpWorkbook::account($data['account_number']) : null;
            $erpFile = $request->file('erp_file');
            $erpHash = hash_file('sha256', $erpFile->getRealPath());
            $rows = $reader->rows($erpFile);

            // Fail cleanly BEFORE importing statement/cashbook if header BANK NAME is unmapped or mismatched
            foreach (array_slice($rows, 0, 50) as $peekRow) {
                foreach ($peekRow as $j => $cell) {
                    if (preg_match('/BANK\s+NAME\s*:\s*(.*)/i', trim((string) $cell), $bm)) {
                        $peekBank = ErpWorkbook::name(trim($bm[1]) ?: trim((string) ($peekRow[$j + 1] ?? '')));
                        if ($peekBank !== '') {
                            $peekMap = \App\Models\BankAccountMapping::where('user_id', $owner->id)->where('erp_bank_name', $peekBank)->first();
                            if (! $peekMap) {
                                throw new \RuntimeException('Upload an ERP bank account master mapping for '.$peekBank.' before reconciliation.');
                            }
                            if ($peekMap->bank_type !== $data['bank_type']) {
                                throw new \RuntimeException('Account master maps '.$peekBank.' to '.$peekMap->bank_type.', not '.$data['bank_type'].'. Change Bank to '.$peekMap->bank_type.' and retry.');
                            }
                        }
                        break 2;
                    }
                }
            }

            $statements = $stmtImporter->import(
                $owner,
                [$request->file('statement_file')],
                $data['bank_type'],
                $enteredAccount
            );
            $statement = $statements[0];

            $batch = (string) Str::uuid();
            $cashBook = DB::transaction(function () use ($erpImporter, $owner, $rows, $batch, $erpFile, $data, $erpHash, $enteredAccount) {
                $res = $erpImporter->importCashBookDetailed(
                    $owner,
                    $rows,
                    $batch,
                    $erpFile->getClientOriginalName(),
                    $data['payment_side'],
                    true,
                    $erpHash,
                    'MANUAL',
                    false,
                    $enteredAccount
                );
                $cb = $res['cash_book'];

                return $cb;
            });

            $session = $brsService->reconcile($cashBook, $statement, $owner, (int) $data['date_tolerance'], $data['period_from'] ?? null, $data['period_to'] ?? null);
        } catch (\Throwable $e) {
            return back()->withInput()->withErrors(['erp_file' => $e->getMessage()]);
        }

        return redirect()->route('brs.show', $session)
            ->with('success', 'BRS completed: '.$session->matched_count.' entries matched. Status: '.str_replace('_', ' ', $session->status).'. Review source checks and outstanding items below.');
    }

    public function runPair(Request $request, DirectBrsReconciliationService $brsService)
    {
        $data = $request->validate([
            'erp_cash_book_id' => 'required|integer|exists:erp_cash_books,id',
            'bank_statement_id' => 'required|integer|exists:bank_statements,id',
            'date_tolerance' => 'required|integer|min:0|max:15',
            'period_from' => 'nullable|date_format:Y-m-d',
            'period_to' => 'nullable|date_format:Y-m-d',
        ]);

        $cashBook = ErpCashBook::findOrFail($data['erp_cash_book_id']);
        $statement = BankStatement::findOrFail($data['bank_statement_id']);

        $session = $brsService->reconcile($cashBook, $statement, $request->user(), (int) $data['date_tolerance'], $data['period_from'] ?? null, $data['period_to'] ?? null);

        return redirect()->route('brs.show', $session)
            ->with('success', 'Direct BRS run completed: '.$session->matched_count.' entry/entries matched.');
    }

    public function show(Request $request, DirectBrsSession $session)
    {
        $this->authorizeSession($request, $session);
        $params = $this->validateSectionRequest($request, $session);
        ['tab' => $tab, 'rule' => $rule, 'q' => $q, 'erp_q' => $erpQ, 'bank_q' => $bankQ, 'dir' => $dir] = $params;
        [$erpQuery, $stmtQuery] = $this->buildSectionQueries($session, $tab, $rule, $q, $erpQ, $bankQ, $dir, $params);

        $erpCounts = DB::table('direct_brs_erp_states')->where('direct_brs_session_id', $session->id)
            ->selectRaw('brs_status, COUNT(*) as cnt')
            ->groupBy('brs_status')
            ->pluck('cnt', 'brs_status')
            ->all();

        $stmtCounts = DirectBrsLineState::where('direct_brs_session_id', $session->id)
            ->selectRaw('brs_status, COUNT(*) as cnt')
            ->groupBy('brs_status')
            ->pluck('cnt', 'brs_status')
            ->all();

        $manualMatchedCount = (int) DB::table('direct_brs_erp_states')
            ->where('direct_brs_session_id', $session->id)
            ->whereIn('brs_status', ['matched', 'batch_matched'])
            ->where('match_rule', 'manual_side_by_side')
            ->count();
        $manualMatchedBankCount = (int) DirectBrsLineState::where('direct_brs_session_id', $session->id)
            ->whereIn('brs_status', ['matched', 'batch_matched'])
            ->where('match_rule', 'manual_side_by_side')
            ->count();

        $sisoSummary = $this->sisoSummary($session);
        $automatic = $this->isAutomaticSession($session);
        $erpLabels = ErpCashBookEntry::BRS_STATUSES;
        $bankLabels = DirectBrsLineState::BRS_STATUSES;
        if ($automatic) {
            foreach (['matched', 'batch_matched'] as $status) {
                $erpLabels[$status] = $bankLabels[$status] = 'Auto-Reconciled';
            }
            foreach (array_keys($bankLabels) as $status) {
                if (! in_array($status, ['matched', 'batch_matched', 'duplicate', 'out_of_period', 'unbooked_sweep'], true)) {
                    $bankLabels[$status] = 'Non-Reconciled (Manual Action Required)';
                }
            }
        }
        $manualGroups = $tab === 'manual_matched' ? $this->buildManualAuditGroups($session, $q, true) : null;
        $manualStats = $tab === 'manual_matched' ? $this->manualAuditStats($manualGroups['all']) : null;
        $perPage = $tab === 'manual_match' ? 50 : 40;
        $erpPage = $erpQuery->paginate($perPage, ['*'], 'erp_page')->withQueryString();
        $groupBankIds = $erpPage->getCollection()->flatMap(fn ($e) => $e->match_evidence['group_statement_line_ids'] ?? [])->unique()->values();
        $groupErpIds = $erpPage->getCollection()->flatMap(fn ($e) => $e->match_evidence['erp_entry_ids'] ?? [])->unique()->values();
        $groupBankRows = \App\Models\BankStatementLine::where('bank_statement_id', $session->bank_statement_id)
            ->whereIn('id', $groupBankIds)->pluck('source_row', 'id');
        $groupErpRows = ErpCashBookEntry::where('erp_cash_book_id', $session->erp_cash_book_id)
            ->whereIn('id', $groupErpIds)->pluck('source_row', 'id');
        $newerSession = DirectBrsSession::visible($request->user())
            ->where('erp_cash_book_id', $session->erp_cash_book_id)->where('bank_statement_id', $session->bank_statement_id)
            ->where('id', '>', $session->id)->latest('id')->first();

        $suggestions = $tab === 'manual_match' ? $this->buildSuggestedCounterparts($session) : ['by_erp' => [], 'batch' => []];
        $ageing = app(BrsAgeingAndBounceService::class)->ageingForSession($session);
        $currentCloseStatus = strtoupper((string) ($session->close_status ?: 'OPEN'));
        $nextCloseStatuses = BrsCloseWorkflow::TRANSITIONS[$currentCloseStatus] ?? [];

        return view('operations.direct-brs-detail', [
            'session' => $session->load(['cashBook', 'statement']),
            'tab' => $tab,
            'rule' => $rule,
            'q' => $q,
            'erpQ' => $erpQ,
            'bankQ' => $bankQ,
            'dir' => $dir,
            'sectionTitle' => $this->sectionTitle($tab, $automatic),
            'erpRows' => $erpPage,
            'groupBankRows' => $groupBankRows,
            'groupErpRows' => $groupErpRows,
            'stmtRows' => $stmtQuery->paginate($perPage, ['*'], 'stmt_page')->withQueryString(),
            'erpCounts' => $erpCounts,
            'stmtCounts' => $stmtCounts,
            'manualMatchedCount' => $manualMatchedCount,
            'manualMatchedBankCount' => $manualMatchedBankCount,
            'manualGroups' => $manualGroups['paginator'] ?? null,
            'manualStats' => $manualStats,
            'erpSuggestions' => $suggestions['by_erp'],
            'batchSuggestions' => $suggestions['batch'],
            'sisoSummary' => $sisoSummary,
            'ageing' => $ageing,
            'nextCloseStatuses' => $nextCloseStatuses,
            'isAutomatic' => $automatic,
            'newerSession' => $newerSession,
            'erpStatuses' => $erpLabels,
            'stmtStatuses' => $bankLabels,
            'resolutions' => ErpCashBookEntry::RESOLUTIONS,
        ]);
    }

    public function transitionCloseStatus(Request $request, DirectBrsSession $session, BrsCloseWorkflow $workflow)
    {
        $this->authorizeSession($request, $session);
        $data = $request->validate([
            'close_status' => 'required|in:'.implode(',', BrsCloseWorkflow::STATUSES),
            'oracle_batch_ref' => 'nullable|string|max:120',
            'note' => 'nullable|string|max:1000',
        ]);

        try {
            $updated = $workflow->transition($session, $data['close_status'], $request->user(), $data['oracle_batch_ref'] ?? null, $data['note'] ?? null);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "BRS close status updated to {$updated->close_status}.");
    }

    public function raiseBounces(Request $request, DirectBrsSession $session, BrsAgeingAndBounceService $service)
    {
        $this->authorizeSession($request, $session);
        $raised = $service->raiseBounceExceptionCases($session, $request->user());

        return back()->with('success', $raised > 0
            ? "Raised {$raised} new payment bounce exception case(s)."
            : 'No new payment bounce exception cases needed (all already tracked or 0 bounces).');
    }

    public function resolve(Request $request, DirectBrsSession $session, DirectBrsReconciliationService $brsService)
    {
        $this->authorizeSession($request, $session);
        $data = $request->validate([
            'side' => 'required|in:erp,statement',
            'target_id' => 'required|integer|min:1',
            'resolution_status' => 'required|in:'.implode(',', array_keys(ErpCashBookEntry::RESOLUTIONS)),
            'review_note' => 'required|string|max:2000',
        ]);

        if ($data['side'] === 'erp') {
            $entry = ErpCashBookEntry::findOrFail($data['target_id']);
            $brsService->resolveErpDiscrepancy($session, $entry, $data['resolution_status'], $data['review_note'], $request->user());
        } else {
            $state = DirectBrsLineState::findOrFail($data['target_id']);
            $brsService->resolveBankDiscrepancy($session, $state, $data['resolution_status'], $data['review_note'], $request->user());
        }

        return back()->with('success', 'Discrepancy resolution note recorded and audited.');
    }

    public function approveReview(Request $request, DirectBrsSession $session, DirectBrsReconciliationService $brsService)
    {
        $this->authorizeSession($request, $session);
        $data = $request->validate([
            'erp_entry_ids' => 'required|array|min:1|max:50',
            'erp_entry_ids.*' => 'required|integer|min:1',
            'approval_note' => 'required|string|max:2000',
            'review_token' => 'required|string|size:64',
        ]);

        try {
            $approved = $brsService->approveReviewedMatches($session, $data['erp_entry_ids'], $data['approval_note'], $request->user(), $data['review_token']);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', $approved.' reviewed ERP ↔ Bank pair(s) confirmed as Matched and audited.');
    }

    private function enforceApprovalStepUp(Request $request)
    {
        if (! config('bankfiles.brs_require_step_up', false)) {
            return null;
        }
        $confirmedAt = (int) $request->session()->get('auth.password_confirmed_at', 0);
        if ((time() - $confirmedAt) <= (int) config('auth.password_timeout', 900)) {
            return null;
        }
        if ($request->expectsJson()) {
            return response()->json(['message' => 'Password confirmation required.'], 423);
        }

        return redirect()->route('password.confirm');
    }

    public function approveAllReady(Request $request, DirectBrsSession $session, DirectBrsReconciliationService $brsService)
    {
        $this->authorizeSession($request, $session);
        if ($redirect = $this->enforceApprovalStepUp($request)) {
            return $redirect;
        }
        $data = $request->validate([
            'rule' => 'nullable|in:all,payment_response_review,amount_date_vendor_review,vendor_batch_sum_review,delayed_clearing_review,split_bank_tranche_review,equal_amount_party_review',
            'approval_note' => 'required|string|max:2000',
            'review_token' => 'required|string|size:64',
            'q' => 'prohibited',
        ]);

        try {
            $approved = $brsService->approveAllReviewedMatches($session, ($data['rule'] ?? 'all') === 'all' ? null : $data['rule'], $data['approval_note'], $request->user(), $data['review_token']);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return redirect()->route('brs.show', [$session, 'tab' => 'matched'])
            ->with('success', $approved.' verified ERP ↔ Bank pair(s) bulk-confirmed as Matched and audited.');
    }

    public function manualMatch(Request $request, DirectBrsSession $session, DirectBrsReconciliationService $brsService)
    {
        $this->authorizeSession($request, $session);
        $data = $request->validate([
            'erp_entry_ids' => 'required|array|min:1|max:100',
            'erp_entry_ids.*' => 'required|integer|min:1',
            'bank_line_ids' => 'required|array|min:1|max:100',
            'bank_line_ids.*' => 'required|integer|min:1',
            'manual_note' => 'required|string|max:2000',
            'allow_variance' => 'nullable|boolean',
            'erp_q' => 'nullable|string|max:100',
            'bank_q' => 'nullable|string|max:100',
            'dir' => 'nullable|in:ALL,DR,CR',
        ]);

        try {
            $res = $brsService->manualMatchPairs($session, $data['erp_entry_ids'], $data['bank_line_ids'], $data['manual_note'], $request->user(), (bool) ($data['allow_variance'] ?? false));
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        }

        return redirect()->route('brs.show', array_filter([
            $session,
            'tab' => 'manual_match',
            'erp_q' => $data['erp_q'] ?? null,
            'bank_q' => $data['bank_q'] ?? null,
            'dir' => ($data['dir'] ?? 'ALL') !== 'ALL' ? $data['dir'] : null,
        ]))->with('success', sprintf(
            'Side-by-side match saved: %d ERP entry/entries ↔ %d Bank line(s) (₹%s) marked %s.',
            $res['matched_count'],
            $res['bank_count'],
            \App\Support\Money::format($res['amount']),
            $res['status'] === 'batch_matched' ? 'Batch Matched' : 'Matched'
        ));
    }

    public function manualMatchBatch(Request $request, DirectBrsSession $session, DirectBrsReconciliationService $brsService)
    {
        $this->authorizeSession($request, $session);
        $data = $request->validate([
            'pairs' => 'nullable|array|min:1|max:200',
            'pairs.*.erp_entry_ids' => 'required_with:pairs|array|min:1|max:20',
            'pairs.*.erp_entry_ids.*' => 'required|integer|min:1',
            'pairs.*.bank_line_ids' => 'required_with:pairs|array|min:1|max:20',
            'pairs.*.bank_line_ids.*' => 'required|integer|min:1',
            'selected_pairs' => 'nullable|array|min:1|max:200',
            'selected_pairs.*' => ['required', 'string', 'regex:/^\d+\|\d+(?:,\d+)*$/'],
            'manual_note' => 'required|string|max:2000',
            'allow_variance' => 'nullable|boolean',
            'erp_q' => 'nullable|string|max:100',
            'bank_q' => 'nullable|string|max:100',
            'dir' => 'nullable|in:ALL,DR,CR',
        ]);

        $pairs = $data['pairs'] ?? [];
        foreach ($data['selected_pairs'] ?? [] as $encoded) {
            [$erpStr, $bankCsv] = explode('|', $encoded, 2);
            $pairs[] = [
                'erp_entry_ids' => [(int) $erpStr],
                'bank_line_ids' => array_map('intval', explode(',', $bankCsv)),
            ];
        }
        if (! $pairs) {
            return back()->withInput()->withErrors(['manual_match' => 'Select at least 1 suggested counterpart pair to confirm.']);
        }

        try {
            $res = $brsService->manualMatchBatch($session, $pairs, $data['manual_note'], $request->user(), (bool) ($data['allow_variance'] ?? false));
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        }

        return redirect()->route('brs.show', array_filter([
            $session,
            'tab' => 'manual_match',
            'erp_q' => $data['erp_q'] ?? null,
            'bank_q' => $data['bank_q'] ?? null,
            'dir' => ($data['dir'] ?? 'ALL') !== 'ALL' ? $data['dir'] : null,
        ]))->with('success', sprintf(
            'Batch confirmation saved: %d suggested group(s) (%d ERP ↔ %d Bank, ₹%s) manually reconciled.',
            $res['pair_count'],
            $res['matched_count'],
            $res['bank_count'],
            \App\Support\Money::format($res['amount'])
        ));
    }

    public function unmatchManual(Request $request, DirectBrsSession $session, DirectBrsReconciliationService $brsService)
    {
        $this->authorizeSession($request, $session);
        if ($redirect = $this->enforceApprovalStepUp($request)) {
            return $redirect;
        }
        $data = $request->validate([
            'match_group_id' => 'required|uuid',
            'unmatch_note' => 'nullable|string|max:2000',
        ]);

        try {
            $count = $brsService->unmatchManualGroup($session, $data['match_group_id'], $data['unmatch_note'] ?? '', $request->user());
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', $count.' manually paired ERP entry/entries restored to remaining exceptions.');
    }

    public function export(Request $request, DirectBrsSession $session)
    {
        $this->authorizeSession($request, $session);
        $session->load(['cashBook', 'statement']);

        $hasTab = $request->filled('tab');
        $params = $hasTab ? $this->validateSectionRequest($request, $session) : null;
        $sectionTab = $params['tab'] ?? 'all';
        $sectionLabel = $hasTab ? $this->sectionTitle($sectionTab, $this->isAutomaticSession($session)) : 'Full Discrepancy Pack';

        $filename = $hasTab
            ? 'two-book-brs-'.$session->id.'-'.str_replace('_', '-', $sectionTab).'.csv'
            : 'two-book-brs-discrepancy-pack-'.$session->id.'.csv';

        return response()->streamDownload(function () use ($session, $hasTab, $params, $sectionTab, $sectionLabel) {
            $automatic = $this->isAutomaticSession($session);
            $outcome = static fn ($status, ?string $rule = null) => in_array($status, ['matched', 'batch_matched'], true)
                ? ($rule === 'manual_side_by_side' ? 'Manually Reconciled' : ($automatic ? 'Auto-Reconciled' : 'Reconciled'))
                : (in_array($status, ['duplicate', 'out_of_period', 'unbooked_sweep'], true)
                    ? 'Excluded from operational matching' : 'Non-Reconciled (Manual Action Required)');
            $out = fopen('php://output', 'wb');
            fwrite($out, "\xEF\xBB\xBF");
            SafeCsv::write($out, ['TWO-BOOK BRS REPORT — '.$sectionLabel, $session->cashBook->erp_bank_name, $session->statement->account_number, ($session->summary['period_from'] ?? $session->statement->date_from->toDateString()).' to '.($session->summary['period_to'] ?? $session->statement->date_to->toDateString()), $session->status]);
            if (empty($session->summary['erp_snapshots'])) {
                SafeCsv::write($out, ['LEGACY RUN', 'ERP session snapshots unavailable; re-run the pair.']);
            }
            foreach ($session->summary['source_checks'] ?? [] as $check) {
                SafeCsv::write($out, ['SOURCE CHECK', $check]);
            }
            SafeCsv::write($out, ['Opening Balance Difference', $session->summary['opening_difference'] ?? 'N/A', 'Prior-period outstanding items are not inferred.']);
            $totals = $session->summary['unresolved_totals'] ?? ['erp_dr' => $session->unpresented_erp_dr_amount,
                'erp_cr' => $session->uncredited_erp_cr_amount, 'bank_dr' => $session->unbooked_bank_dr_amount, 'bank_cr' => $session->unbooked_bank_cr_amount];
            $siso = $this->sisoSummary($session);
            SafeCsv::write($out, ['Metric', 'Amount (INR)', 'Notes', '', '', '', '', '']);
            SafeCsv::write($out, ['Closing Balance as per Bank Statement', $session->bank_closing_balance ?? 'N/A', $session->statement->original_filename]);
            SafeCsv::write($out, ['Less: All unresolved ERP debits', '-'.$totals['erp_dr'], 'Includes review and discrepancies']);
            SafeCsv::write($out, ['Add: All unresolved ERP credits', $totals['erp_cr'], 'Includes review and discrepancies']);
            SafeCsv::write($out, ['Add: Unresolved operational bank debits (SISO excluded)', $siso['ops_unresolved_dr'], 'Includes review and discrepancies']);
            SafeCsv::write($out, ['Less: Unresolved operational bank credits (SISO excluded)', '-'.$siso['ops_unresolved_cr'], 'Includes review and discrepancies']);
            SafeCsv::write($out, ['Memo: Sweep Out (REVERSAL OF SI — Excluded)', $siso['dr'], $siso['count'].' SISO row(s) separated from BRS']);
            SafeCsv::write($out, ['Memo: Sweep In (TRANSFER FROM — Excluded)', '-'.$siso['cr'], 'SISO facility net CR-DR: '.$siso['net']]);
            SafeCsv::write($out, ['Reconciled Closing Balance Computed from Bank', $session->summary['reconciled_from_bank'] ?? 'N/A', '']);
            SafeCsv::write($out, ['ERP balance calculated at selected cutoff', $session->erp_closing_balance ?? 'N/A', $session->cashBook->original_filename]);
            SafeCsv::write($out, ['Raw Closing Proof Difference', $session->proof_difference ?? 'N/A', 'Includes opening difference and source-file breaks']);
            SafeCsv::write($out, ['Proof before authorized adjustments', $session->summary['unadjusted_proof_difference'] ?? $session->proof_difference, 'Original ledger amounts unchanged']);
            SafeCsv::write($out, ['Automatic rounding adjustment (signed)', $session->summary['rounding_adjustments']['net'] ?? '0.00', 'Bank minus ERP, debits positive; counted once per allocation']);
            SafeCsv::write($out, ['Automatic tolerance limit per allocation', $session->summary['rounding_adjustments']['limit'] ?? '0.00', 'INR; groups do not receive a per-row allowance']);
            SafeCsv::write($out, ['Manually authorized adjustment (signed)', $session->summary['manual_variance_net'] ?? '0.00', 'Recorded manual approval']);
            SafeCsv::write($out, ['Statement Running-Balance Breaks', $session->summary['statement_breaks_total'] ?? 'N/A', 'Source discrepancies; not operational adjustments']);
            SafeCsv::write($out, ['Adjusted Allocation Proof Difference', $session->summary['adjusted_proof_difference'] ?? 'N/A', 'Raw proof minus opening difference minus statement breaks. Zero does not mean reconciliation is complete.']);
            SafeCsv::write($out, []);

            if ($hasTab) {
                [$erpQuery, $stmtQuery] = $this->buildSectionQueries($session, $sectionTab, $params['rule'], $params['q'], $params['erp_q'], $params['bank_q'], $params['dir'], $params);
            } else {
                $erpQuery = ErpCashBookEntry::forBrsSession($session)->orderBy('source_row');
                $stmtQuery = DirectBrsLineState::where('direct_brs_session_id', $session->id)->with('statementLine')->orderBy('bank_statement_line_id');
            }

            SafeCsv::write($out, ['Section', 'Outcome', 'BRS Bucket', 'Source Row', 'Date', 'Direction', 'Amount (INR)', 'Reference / Statement ID', 'Party / Description', 'Discrepancy Note', 'Resolution', 'Audit Note', 'Match Rule', 'Automatic Adjustment (Signed INR, ERP Allocation Leader Only)']);

            foreach ($erpQuery->lazy(500) as $e) {
                $refCol = trim(($e->invoice_num ? $e->invoice_num.' · ' : '').($e->reference ?? ''));
                SafeCsv::write($out, [
                    'ERP Cash Book',
                    $outcome($e->brs_status, $e->match_rule),
                    ErpCashBookEntry::BRS_STATUSES[$e->brs_status] ?? $e->brs_status,
                    $e->source_row,
                    $e->entry_date->toDateString(),
                    $e->bank_direction,
                    $e->amount,
                    $refCol !== '' ? $refCol : '—',
                    trim(($e->vendor_name ?? '').' '.$e->description),
                    $e->match_evidence['explanation'] ?? $e->discrepancy_type,
                    ($e->match_rule === 'manual_side_by_side')
                        ? 'Manually Paired'.($e->match_group_id ? ' (Group '.$e->match_group_id.')' : '')
                        : (($automatic && in_array($e->brs_status, ['matched', 'batch_matched'], true))
                            ? 'Finalized automatically'
                            : (ErpCashBookEntry::RESOLUTIONS[$e->resolution_status] ?? $e->resolution_status)),
                    $e->review_note,
                    $e->match_rule,
                    !empty($e->match_evidence['rounding_group_leader']) ? \App\Services\BankStatementParser::decimal($e->match_evidence['rounding_adjustment_paise'] ?? 0) : '0.00',
                ]);
            }

            foreach ($stmtQuery->lazy(500) as $s) {
                $sl = $s->statementLine;
                if (! $sl) {
                    continue;
                }
                $tax = StatementTaxonomy::classify($sl->narration, $sl->direction);
                SafeCsv::write($out, [
                    'Bank Statement',
                    $outcome($s->brs_status, $s->match_rule),
                    DirectBrsLineState::BRS_STATUSES[$s->brs_status] ?? $s->brs_status,
                    $sl->source_row,
                    $sl->value_date->toDateString(),
                    $sl->direction,
                    $sl->amount,
                    $sl->statement_transaction_id,
                    $sl->narration,
                    $s->discrepancy_note.($s->variance_amount != 0 ? ' [Variance ₹'.$s->variance_amount.']' : '').' ['.$tax['label'].']',
                    ($s->match_rule === 'manual_side_by_side')
                        ? 'Manually Paired'
                        : (($automatic && in_array($s->brs_status, ['matched', 'batch_matched'], true))
                            ? 'Finalized automatically'
                            : (ErpCashBookEntry::RESOLUTIONS[$s->resolution_status] ?? $s->resolution_status)),
                    $s->review_note,
                    $s->match_rule,
                    '',
                ]);
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function printSection(Request $request, DirectBrsSession $session)
    {
        $this->authorizeSession($request, $session);
        $params = $this->validateSectionRequest($request, $session);
        ['tab' => $tab, 'rule' => $rule, 'q' => $q, 'erp_q' => $erpQ, 'bank_q' => $bankQ, 'dir' => $dir] = $params;
        [$erpQuery, $stmtQuery] = $this->buildSectionQueries($session, $tab, $rule, $q, $erpQ, $bankQ, $dir, $params);

        $erpRows = (clone $erpQuery)->limit(5000)->get();
        $stmtRows = (clone $stmtQuery)->limit(5000)->get();
        $erpTotal = (clone $erpQuery)->count();
        $stmtTotal = (clone $stmtQuery)->count();

        $erpDrPaise = $erpCrPaise = $bankDrPaise = $bankCrPaise = 0;
        foreach ($erpRows as $e) {
            $p = \App\Services\BankStatementParser::paise((string) $e->amount);
            if ($e->bank_direction === 'DR') {
                $erpDrPaise += $p;
            } else {
                $erpCrPaise += $p;
            }
        }
        foreach ($stmtRows as $s) {
            $sl = $s->statementLine;
            if (! $sl) {
                continue;
            }
            $p = \App\Services\BankStatementParser::paise((string) $sl->amount);
            if ($sl->direction === 'DR') {
                $bankDrPaise += $p;
            } else {
                $bankCrPaise += $p;
            }
        }

        $automatic = $this->isAutomaticSession($session);
        $manualBundle = $tab === 'manual_matched' ? $this->buildManualAuditGroups($session, $q, false) : null;
        $manualGroups = $manualBundle['all'] ?? collect();

        return view('operations.direct-brs-print', [
            'session' => $session->load(['cashBook', 'statement']),
            'tab' => $tab,
            'rule' => $rule,
            'q' => $q,
            'sectionTitle' => $this->sectionTitle($tab, $automatic),
            'isAutomatic' => $automatic,
            'sisoSummary' => $this->sisoSummary($session),
            'manualGroups' => $manualGroups,
            'manualStats' => $tab === 'manual_matched' ? $this->manualAuditStats($manualGroups) : null,
            'erpRows' => $erpRows,
            'stmtRows' => $stmtRows,
            'erpTotal' => $erpTotal,
            'stmtTotal' => $stmtTotal,
            'erpDrTotal' => \App\Services\BankStatementParser::decimal($erpDrPaise),
            'erpCrTotal' => \App\Services\BankStatementParser::decimal($erpCrPaise),
            'bankDrTotal' => \App\Services\BankStatementParser::decimal($bankDrPaise),
            'bankCrTotal' => \App\Services\BankStatementParser::decimal($bankCrPaise),
            'erpStatuses' => ErpCashBookEntry::BRS_STATUSES,
            'stmtStatuses' => DirectBrsLineState::BRS_STATUSES,
            'resolutions' => ErpCashBookEntry::RESOLUTIONS,
            'printedBy' => $request->user()->name,
        ]);
    }

    private function validateSectionRequest(Request $request, DirectBrsSession $session): array
    {
        $extra = \App\Services\DirectBrsFilters::validate($request);
        $request->validate([
            'tab' => 'nullable|in:exceptions,manual_match,manual_matched,unpresented,unbooked,sweeps,ready,variances,matched,bounces,all',
            'rule' => 'nullable|in:all,payment_response_review,amount_date_vendor_review,vendor_batch_sum_review,delayed_clearing_review,split_bank_tranche_review,equal_amount_party_review,mismatch',
            'q' => 'nullable|string|max:100',
            'erp_q' => 'nullable|string|max:100',
            'bank_q' => 'nullable|string|max:100',
            'dir' => 'nullable|in:ALL,DR,CR',
        ]);

        $automatic = $this->isAutomaticSession($session);
        $tab = $request->input('tab', $automatic ? 'exceptions' : 'unpresented');
        if ($automatic && ! in_array($tab, ['exceptions', 'manual_match', 'manual_matched', 'matched', 'sweeps', 'all'], true)) {
            $tab = 'exceptions';
        }

        return [
            'tab' => $tab,
            'rule' => (string) $request->input('rule', 'all'),
            'q' => trim((string) $request->input('q', '')),
            'erp_q' => trim((string) $request->input('erp_q', '')),
            'bank_q' => trim((string) $request->input('bank_q', '')),
            'dir' => (string) $request->input('dir', 'ALL'),
        ] + $extra;
    }

    private function buildSectionQueries(
        DirectBrsSession $session,
        string $tab,
        string $rule,
        string $q,
        string $erpQ,
        string $bankQ,
        string $dir,
        array $filters = []
    ): array {
        $escape = static fn (string $term) => '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
        $erpQuery = ErpCashBookEntry::forBrsSession($session)->with('statementLine')->orderBy('source_row');
        $stmtQuery = DirectBrsLineState::where('direct_brs_session_id', $session->id)->with(['statementLine', 'erpEntry'])->orderBy('bank_statement_line_id');

        if (in_array($tab, ['exceptions', 'manual_match'], true)) {
            $erpQuery->whereNotIn('result.brs_status', ['matched', 'batch_matched', 'out_of_period']);
            $stmtQuery->whereNotIn('brs_status', ['matched', 'batch_matched', 'out_of_period', 'duplicate', 'unbooked_sweep']);
        } elseif ($tab === 'manual_matched') {
            $erpQuery->whereIn('result.brs_status', ['matched', 'batch_matched'])
                ->where('result.match_rule', 'manual_side_by_side');
            $stmtQuery->whereIn('brs_status', ['matched', 'batch_matched'])
                ->where('match_rule', 'manual_side_by_side');
        } elseif ($tab === 'matched') {
            $erpQuery->whereIn('result.brs_status', ['matched', 'batch_matched']);
            $stmtQuery->whereIn('brs_status', ['matched', 'batch_matched']);
            if ($this->isAutomaticSession($session)) {
                $erpQuery->where(fn ($sub) => $sub->whereNull('result.match_rule')->orWhere('result.match_rule', '!=', 'manual_side_by_side'));
                $stmtQuery->where(fn ($sub) => $sub->whereNull('match_rule')->orWhere('match_rule', '!=', 'manual_side_by_side'));
            }
        } elseif ($tab === 'unpresented') {
            $erpQuery->where('result.brs_status', 'unpresented');
            $stmtQuery->whereKey(0);
        } elseif ($tab === 'unbooked') {
            $erpQuery->whereKey(0);
            $stmtQuery->whereIn('brs_status', ['unbooked_bounce', 'unbooked_charge_gst', 'unbooked_tax', 'unbooked_debit', 'unbooked_credit']);
        } elseif ($tab === 'sweeps') {
            $erpQuery->whereKey(0);
            $stmtQuery->where('brs_status', 'unbooked_sweep');
        } elseif ($tab === 'bounces') {
            $erpQuery->whereKey(0);
            $stmtQuery->where('brs_status', 'unbooked_bounce');
        } elseif ($tab === 'ready') {
            $erpQuery->where('result.brs_status', 'review');
            $stmtQuery->where('brs_status', 'review');
            if ($rule !== 'all' && $rule !== 'mismatch') {
                $erpQuery->where('result.match_rule', $rule);
                $stmtQuery->where('match_rule', $rule);
            }
        } elseif ($tab === 'variances') {
            $statuses = ['ambiguous', 'amount_mismatch', 'direction_mismatch', 'date_mismatch'];
            $erpQuery->whereIn('result.brs_status', $statuses);
            $stmtQuery->whereIn('brs_status', $statuses);
        }

        if ($tab === 'manual_match') {
            if ($dir === 'DR' || $dir === 'CR') {
                $erpQuery->where('bank_direction', $dir);
                $stmtQuery->whereHas('statementLine', fn ($sub) => $sub->where('direction', $dir));
            }
            if ($erpQ !== '') {
                $s = $escape($erpQ);
                $erpQuery->where(fn ($sub) => $sub
                    ->whereRaw("reference LIKE ? ESCAPE '!'", [$s])
                    ->orWhereRaw("invoice_num LIKE ? ESCAPE '!'", [$s])
                    ->orWhereRaw("vendor_name LIKE ? ESCAPE '!'", [$s])
                    ->orWhereRaw("description LIKE ? ESCAPE '!'", [$s])
                    ->orWhereRaw("CAST(amount AS CHAR) LIKE ? ESCAPE '!'", [$s]));
            }
            if ($bankQ !== '') {
                $s = $escape($bankQ);
                $stmtQuery->whereHas('statementLine', fn ($sub) => $sub
                    ->whereRaw("narration LIKE ? ESCAPE '!'", [$s])
                    ->orWhereRaw("statement_transaction_id LIKE ? ESCAPE '!'", [$s])
                    ->orWhereRaw("CAST(amount AS CHAR) LIKE ? ESCAPE '!'", [$s]));
            }
        } elseif ($q !== '') {
            $search = $escape($q);
            $erpQuery->where(fn ($sub) => $sub
                ->whereRaw("reference LIKE ? ESCAPE '!'", [$search])
                ->orWhereRaw("invoice_num LIKE ? ESCAPE '!'", [$search])
                ->orWhereRaw("vendor_name LIKE ? ESCAPE '!'", [$search])
                ->orWhereRaw("description LIKE ? ESCAPE '!'", [$search]));
            $stmtQuery->whereHas('statementLine', fn ($sub) => $sub
                ->whereRaw("narration LIKE ? ESCAPE '!'", [$search])
                ->orWhereRaw("statement_transaction_id LIKE ? ESCAPE '!'", [$search]));
        }

        if ($tab === 'matched') \App\Services\DirectBrsFilters::apply($erpQuery, $stmtQuery, $filters, $session);
        return [$erpQuery, $stmtQuery];
    }

    private function sectionTitle(string $tab, bool $automatic): string
    {
        return match ($tab) {
            'matched' => $automatic ? 'Auto-Reconciled Transactions' : 'Matched Transactions',
            'exceptions' => $automatic ? 'Non-Reconciled — Remaining Exceptions (Manual Action Required)' : 'Exceptions',
            'manual_match' => 'Side-by-Side Manual Match — Remaining Open Transactions',
            'manual_matched' => 'Manually Reconciled Transactions — Management Audit & Criteria Register',
            'unpresented' => 'Unpresented ERP Entries',
            'unbooked' => 'Unbooked in ERP (Bank Operational Items)',
            'sweeps' => 'Sweep In / Out (SISO Facility)',
            'bounces' => 'Bounces & Returns',
            'ready' => 'Ready to Confirm (Verified Review Pairs)',
            'variances' => 'Variances & Conflicts',
            default => 'All Source Rows (Complete Audit)',
        };
    }

    private function sisoSummary(DirectBrsSession $session): array
    {
        $summary = $session->summary ?? [];
        $totals = $summary['unresolved_totals'] ?? [
            'erp_dr' => $session->unpresented_erp_dr_amount,
            'erp_cr' => $session->uncredited_erp_cr_amount,
            'bank_dr' => $session->unbooked_bank_dr_amount,
            'bank_cr' => $session->unbooked_bank_cr_amount,
        ];
        $paise = fn ($v) => \App\Services\BankStatementParser::paise((string) $v);
        $dec = fn (int $p) => \App\Services\BankStatementParser::decimal($p);

        if (($summary['engine_version'] ?? 1) >= 3 && isset($summary['siso_sweeps'])) {
            $siso = $summary['siso_sweeps'];

            return [
                'count' => (int) ($siso['count'] ?? 0),
                'dr' => (string) ($siso['dr'] ?? '0.00'),
                'cr' => (string) ($siso['cr'] ?? '0.00'),
                'net' => (string) ($siso['net'] ?? '0.00'),
                'ops_unbooked_dr' => (string) $session->unbooked_bank_dr_amount,
                'ops_unbooked_cr' => (string) $session->unbooked_bank_cr_amount,
                'ops_unresolved_dr' => (string) $totals['bank_dr'],
                'ops_unresolved_cr' => (string) $totals['bank_cr'],
            ];
        }

        // Dynamic fallback for historical v2 sessions (e.g. Session #5) without altering stored rows
        $drPaise = 0;
        $crPaise = 0;
        $cnt = 0;
        foreach (DirectBrsLineState::where('direct_brs_session_id', $session->id)->where('brs_status', 'unbooked_sweep')->with('statementLine:id,direction,amount')->cursor() as $st) {
            $sl = $st->statementLine;
            if (! $sl) {
                continue;
            }
            $cnt++;
            $p = $paise($sl->amount);
            if ($sl->direction === 'DR') {
                $drPaise += $p;
            } else {
                $crPaise += $p;
            }
        }

        return [
            'count' => $cnt,
            'dr' => $dec($drPaise),
            'cr' => $dec($crPaise),
            'net' => $dec($crPaise - $drPaise),
            'ops_unbooked_dr' => $dec(max(0, $paise($session->unbooked_bank_dr_amount) - $drPaise)),
            'ops_unbooked_cr' => $dec(max(0, $paise($session->unbooked_bank_cr_amount) - $crPaise)),
            'ops_unresolved_dr' => $dec(max(0, $paise($totals['bank_dr']) - $drPaise)),
            'ops_unresolved_cr' => $dec(max(0, $paise($totals['bank_cr']) - $crPaise)),
        ];
    }

    /**
     * Build grouped side-by-side manual reconciliation audit records with criteria, variance, and approver metadata.
     *
     * @return array{all: Collection, paginator: LengthAwarePaginator|null}
     */
    private function buildManualAuditGroups(DirectBrsSession $session, string $q, bool $paginate): array
    {
        $erpRows = ErpCashBookEntry::forBrsSession($session)
            ->whereIn('result.brs_status', ['matched', 'batch_matched'])
            ->where('result.match_rule', 'manual_side_by_side')
            ->orderBy('source_row')
            ->get();

        $bankStatesByLine = DirectBrsLineState::where('direct_brs_session_id', $session->id)
            ->whereIn('brs_status', ['matched', 'batch_matched'])
            ->where('match_rule', 'manual_side_by_side')
            ->with('statementLine')
            ->get()
            ->keyBy('bank_statement_line_id');

        $actorIds = $erpRows->map(fn ($e) => $e->match_evidence['manual_matched_by'] ?? null)
            ->filter()
            ->unique()
            ->values();
        $userNames = $actorIds->isEmpty() ? collect() : User::whereIn('id', $actorIds)->pluck('name', 'id');

        $groups = $erpRows->groupBy(fn ($e) => $e->match_group_id ?: ('erp-'.$e->id))
            ->map(function (Collection $erps, string $groupId) use ($bankStatesByLine, $userNames) {
                $leader = $erps->first();
                $ev = is_array($leader->match_evidence) ? $leader->match_evidence : [];
                $bankIds = collect($ev['group_statement_line_ids'] ?? [$leader->matched_statement_line_id])
                    ->filter()
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values();
                $banks = $bankIds->map(fn ($bid) => $bankStatesByLine->get($bid))->filter()->values();

                $erpNetPaise = 0;
                $erpAbsPaise = 0;
                foreach ($erps as $erp) {
                    $p = BankStatementParser::paise((string) $erp->amount);
                    $erpAbsPaise += $p;
                    $erpNetPaise += $p * ($erp->bank_direction === 'DR' ? 1 : -1);
                }
                $bankNetPaise = 0;
                $bankAbsPaise = 0;
                foreach ($banks as $bs) {
                    $sl = $bs->statementLine;
                    if (! $sl) {
                        continue;
                    }
                    $p = BankStatementParser::paise((string) $sl->amount);
                    $bankAbsPaise += $p;
                    $bankNetPaise += $p * ($sl->direction === 'DR' ? 1 : -1);
                }

                $variancePaise = $bankNetPaise - $erpNetPaise;
                $absVariance = abs($variancePaise);
                $matchedAtRaw = $ev['manual_matched_at'] ?? null;
                $matchedAt = $matchedAtRaw ? Carbon::parse($matchedAtRaw)->timezone(config('app.timezone'))->format('d M Y, H:i') : '—';
                $actorId = $ev['manual_matched_by'] ?? null;
                $actorName = $actorId ? ($userNames->get($actorId) ?? 'User #'.$actorId) : 'Authorized User';
                $note = (string) ($ev['manual_note'] ?? $leader->review_note ?? '');

                return [
                    'group_id' => $groupId,
                    'status' => $leader->brs_status,
                    'cardinality' => $erps->count().':'.$banks->count(),
                    'matched_at_sort' => $matchedAtRaw ?? '',
                    'matched_at' => $matchedAt,
                    'matched_by' => $actorName,
                    'note' => $note,
                    'explanation' => (string) ($ev['explanation'] ?? ''),
                    'erp_rows' => $erps,
                    'bank_states' => $banks,
                    'erp_net_paise' => $erpNetPaise,
                    'erp_abs_paise' => $erpAbsPaise,
                    'bank_net_paise' => $bankNetPaise,
                    'bank_abs_paise' => $bankAbsPaise,
                    'variance_paise' => $variancePaise,
                    'abs_variance_paise' => $absVariance,
                    'variance_authorized' => $variancePaise !== 0,
                    'criteria_label' => $variancePaise === 0
                        ? 'Exact Signed Paise Match (₹0.00 Variance)'
                        : 'Authorized Variance Match (₹'.BankStatementParser::decimal($absVariance).')',
                ];
            })
            ->sortByDesc(fn (array $g) => $g['matched_at_sort'].'|'.str_pad((string) ($g['erp_rows']->first()->source_row ?? 0), 8, '0', STR_PAD_LEFT))
            ->values();

        if ($q !== '') {
            $needle = Str::lower($q);
            $groups = $groups->filter(function (array $g) use ($needle) {
                $parts = [
                    $g['group_id'],
                    $g['matched_by'],
                    $g['note'],
                    $g['explanation'],
                    $g['criteria_label'],
                ];
                foreach ($g['erp_rows'] as $erp) {
                    $parts[] = (string) $erp->source_row;
                    $parts[] = (string) $erp->vendor_name;
                    $parts[] = (string) $erp->invoice_num;
                    $parts[] = (string) $erp->reference;
                    $parts[] = (string) $erp->description;
                    $parts[] = (string) $erp->amount;
                }
                foreach ($g['bank_states'] as $bs) {
                    $sl = $bs->statementLine;
                    if ($sl) {
                        $parts[] = (string) $sl->source_row;
                        $parts[] = (string) $sl->statement_transaction_id;
                        $parts[] = (string) $sl->narration;
                        $parts[] = (string) $sl->amount;
                    }
                }

                return Str::contains(Str::lower(implode(' ', $parts)), $needle);
            })->values();
        }

        if (! $paginate) {
            return ['all' => $groups, 'paginator' => null];
        }

        $perPage = 25;
        $page = LengthAwarePaginator::resolveCurrentPage();
        $slice = $groups->forPage($page, $perPage)->values();
        $paginator = (new LengthAwarePaginator($slice, $groups->count(), $perPage, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
        ]))->withQueryString();

        return ['all' => $groups, 'paginator' => $paginator];
    }

    /**
     * @return array{group_count:int, erp_count:int, bank_count:int, erp_amount:string, bank_amount:string, variance_total:string, exact_groups:int, variance_groups:int}
     */
    private function isAutomaticSession(DirectBrsSession $session): bool
    {
        return in_array($session->summary['matching_mode'] ?? '', ['icici_automatic', 'sbi_automatic'], true);
    }

    /** @return array{by_erp: array<int, array<string, mixed>>, batch: array<int, array<string, mixed>>} */
    private function buildSuggestedCounterparts(DirectBrsSession $session): array
    {
        $openErp = DB::table('direct_brs_erp_states as s')
            ->join('erp_cash_book_entries as e', 'e.id', '=', 's.erp_cash_book_entry_id')
            ->where('s.direct_brs_session_id', $session->id)
            ->whereNotIn('s.brs_status', ['matched', 'batch_matched', 'out_of_period'])
            ->select('e.id', 'e.source_row', 'e.entry_date', 'e.vendor_name', 'e.invoice_num', 'e.reference', 'e.bank_direction', 'e.amount', 's.match_rule', 's.discrepancy_type', 's.match_evidence')
            ->orderBy('e.source_row')
            ->get();

        $allBankIds = [];
        $parsed = [];
        $bankRefCount = [];
        foreach ($openErp as $row) {
            $ev = $row->match_evidence ? json_decode($row->match_evidence, true) : [];
            $candIds = $ev['candidate_bank_line_ids'] ?? (! empty($ev['candidate_bank_line_id']) ? [$ev['candidate_bank_line_id']] : []);
            $candIds = array_values(array_unique(array_filter(array_map('intval', $candIds))));
            if (! $candIds) {
                continue;
            }
            $parsed[$row->id] = ['row' => $row, 'ev' => $ev, 'cand_ids' => $candIds];
            foreach ($candIds as $bid) {
                $allBankIds[$bid] = true;
                $bankRefCount[$bid] = ($bankRefCount[$bid] ?? 0) + 1;
            }
        }
        if (! $allBankIds) {
            return ['by_erp' => [], 'batch' => []];
        }

        $openBanks = DirectBrsLineState::where('direct_brs_session_id', $session->id)
            ->whereIn('bank_statement_line_id', array_keys($allBankIds))
            ->whereNotIn('brs_status', ['matched', 'batch_matched', 'duplicate', 'out_of_period', 'unbooked_sweep'])
            ->with('statementLine')
            ->get()
            ->keyBy('bank_statement_line_id');

        $byErp = [];
        $batch = [];
        foreach ($parsed as $eid => $item) {
            $row = $item['row'];
            $candLines = [];
            $allOpen = true;
            $uniqueClaim = true;
            $bankNet = 0;
            foreach ($item['cand_ids'] as $bid) {
                $st = $openBanks->get($bid);
                if (! $st || ! $st->statementLine) {
                    $allOpen = false;
                    break;
                }
                if (($bankRefCount[$bid] ?? 0) > 1) {
                    $uniqueClaim = false;
                }
                $sl = $st->statementLine;
                $signedP = \App\Services\BankStatementParser::paise((string) $sl->amount) * ($sl->direction === 'DR' ? 1 : -1);
                $bankNet += $signedP;
                $candLines[] = [
                    'id' => $sl->id,
                    'source_row' => $sl->source_row,
                    'date' => $sl->value_date->format('d M Y'),
                    'direction' => $sl->direction,
                    'amount' => $sl->amount,
                    'paise' => $signedP,
                    'narration' => $sl->narration,
                    'tx_id' => $sl->statement_transaction_id,
                    'label' => 'Row '.$sl->source_row.' ('.\App\Support\Money::format($sl->amount).')',
                ];
            }
            if (! $allOpen || ! $candLines) {
                continue;
            }

            $erpSigned = \App\Services\BankStatementParser::paise((string) $row->amount) * ($row->bank_direction === 'DR' ? 1 : -1);
            $exactBalance = $erpSigned !== 0 && $erpSigned === $bankNet;
            $safeBatch = $uniqueClaim && $exactBalance && ! in_array($row->discrepancy_type, ['source_balance_break', 'h2h_rejection_conflict'], true);

            $entry = [
                'erp_id' => (int) $row->id,
                'erp_row' => (int) $row->source_row,
                'erp_date' => \Carbon\Carbon::parse($row->entry_date)->format('d M Y'),
                'erp_vendor' => (string) ($row->vendor_name ?: '—'),
                'erp_invoice' => (string) ($row->invoice_num ?: '—'),
                'erp_ref' => (string) ($row->reference ?: ''),
                'erp_dir' => (string) $row->bank_direction,
                'erp_amount' => (string) $row->amount,
                'erp_paise' => $erpSigned,
                'erp_label' => 'Row '.$row->source_row.' ('.\App\Support\Money::format($row->amount).')',
                'bank_ids' => array_column($candLines, 'id'),
                'bank_lines' => $candLines,
                'reason' => (string) ($item['ev']['explanation'] ?? $row->match_rule ?? 'Suggested counterpart'),
                'rule' => (string) ($row->match_rule ?? ''),
                'exact_balance' => $exactBalance,
                'unique_claim' => $uniqueClaim,
            ];
            $byErp[$eid] = $entry;
            if ($safeBatch) {
                $batch[] = $entry;
            }
        }

        return ['by_erp' => $byErp, 'batch' => $batch];
    }

    private function manualAuditStats(Collection $groups): array
    {
        $erpCount = $bankCount = $erpAbs = $bankAbs = $varianceAbs = $exactGroups = $varianceGroups = 0;
        foreach ($groups as $g) {
            $erpCount += $g['erp_rows']->count();
            $bankCount += $g['bank_states']->count();
            $erpAbs += $g['erp_abs_paise'];
            $bankAbs += $g['bank_abs_paise'];
            $varianceAbs += $g['abs_variance_paise'];
            if ($g['variance_authorized']) {
                $varianceGroups++;
            } else {
                $exactGroups++;
            }
        }

        return [
            'group_count' => $groups->count(),
            'erp_count' => $erpCount,
            'bank_count' => $bankCount,
            'erp_amount' => BankStatementParser::decimal($erpAbs),
            'bank_amount' => BankStatementParser::decimal($bankAbs),
            'variance_total' => BankStatementParser::decimal($varianceAbs),
            'exact_groups' => $exactGroups,
            'variance_groups' => $varianceGroups,
        ];
    }

    private function authorizeSession(Request $request, DirectBrsSession $session): void
    {
        abort_unless($request->user()->hasAccess('reconciliation.view') && ($request->user()->canViewAllData() || $request->user()->id === $session->user_id), 403);
    }
}
