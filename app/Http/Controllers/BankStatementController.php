<?php

namespace App\Http\Controllers;

use App\Jobs\ReconcileBankStatement;
use App\Models\AuditLog;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\DirectBrsSession;
use App\Services\BankStatementImport;
use App\Services\BankStatementParser;
use App\Services\BrSWorkbenchService;
use App\Services\StatementReconciliationService;
use App\Services\StatementTaxonomy;
use App\Support\SafeCsv;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BankStatementController extends Controller
{
    public function index(Request $request, BrSWorkbenchService $brs)
    {
        $request->validate(['replace' => 'nullable|integer|min:1']);
        $replacement = $request->filled('replace') ? BankStatement::visible($request->user())->findOrFail($request->integer('replace')) : null;

        $statements = BankStatement::visible($request->user())->latest('id')->paginate(20);
        $pageIds = $statements->getCollection()->pluck('id')->all();
        $brsSessionCounts = $pageIds
            ? DirectBrsSession::query()
                ->selectRaw('bank_statement_id, COUNT(*) as cnt')
                ->whereIn('bank_statement_id', $pageIds)
                ->groupBy('bank_statement_id')
                ->pluck('cnt', 'bank_statement_id')
                ->map(fn ($cnt) => (int) $cnt)
                ->all()
            : [];

        $activePeers = BankStatement::visible($request->user())
            ->where('status', '!=', 'superseded')
            ->whereNotNull('date_from')
            ->whereNotNull('date_to')
            ->orderBy('id')
            ->get(['id', 'user_id', 'bank_type', 'account_number', 'date_from', 'date_to']);
        $sharePeriods = $request->user()->canViewAllData();
        $periodGroups = [];
        foreach ($activePeers as $peer) {
            $ownerKey = $sharePeriods ? 'ORG' : (string) $peer->user_id;
            $key = $ownerKey.'|'.$peer->bank_type.'|'.$peer->account_number.'|'.$peer->date_from->toDateString().'|'.$peer->date_to->toDateString();
            $periodGroups[$key][] = (int) $peer->id;
        }
        $duplicatePeriods = [];
        foreach ($statements->getCollection() as $stmt) {
            if ($stmt->status === 'superseded' || ! $stmt->date_from || ! $stmt->date_to) {
                continue;
            }
            $ownerKey = $sharePeriods ? 'ORG' : (string) $stmt->user_id;
            $key = $ownerKey.'|'.$stmt->bank_type.'|'.$stmt->account_number.'|'.$stmt->date_from->toDateString().'|'.$stmt->date_to->toDateString();
            $others = array_values(array_filter($periodGroups[$key] ?? [], fn (int $id) => $id !== (int) $stmt->id));
            if ($others) {
                $duplicatePeriods[$stmt->id] = $others;
            }
        }

        return view('operations.statements', [
            'replacement' => $replacement,
            'statements' => $statements,
            'chains' => $brs->accountContinuityChains($request->user()),
            'brsSessionCounts' => $brsSessionCounts,
            'duplicatePeriods' => $duplicatePeriods,
        ]);
    }

    public function store(Request $request, BankStatementImport $importer)
    {
        $data = $request->validate(['files' => 'required|array|min:1|max:5', 'files.*' => 'required|file|max:10240|mimes:csv,txt,xlsx,xls',
            'replace_statement_id' => 'nullable|integer|min:1', 'bank_type' => 'required|in:ICICI,SBI', 'account_number' => ['nullable', 'string', 'regex:/^[\'_\s]*[0-9]{5,50}$/D']]);
        foreach ($request->file('files') as $file) {
            if (! in_array(strtolower($file->getClientOriginalExtension()), ['csv', 'xls', 'xlsx'], true)) {
                return back()->withErrors(['files' => 'Use CSV, XLS or XLSX files.']);
            }
        }
        try {
            $enteredAccount = ! empty($data['account_number']) ? \App\Services\ErpWorkbook::account($data['account_number']) : null;
            $statements = $importer->import($request->user(), $request->file('files'), $data['bank_type'], $enteredAccount, $data['replace_statement_id'] ?? null);
        } catch (\RuntimeException $e) {
            return back()->withInput()->withErrors(['files' => $e->getMessage()]);
        }
        $queued = 0;
        foreach ($statements as $statement) {
            if ($request->user()->hasAccess('reconciliation.run') && $statement->status === 'imported') {
                if ($this->queue($statement, $request, 3)) {
                    $queued++;
                }
            }
        }

        return redirect()->route(count($statements) === 1 ? 'statements.show' : 'statements.index', count($statements) === 1 ? $statements[0] : [])
            ->with('success', count($statements).' statement(s) available. Identical files are reused. '.$queued.' matching run(s) submitted.');
    }

    private function authorizeStatement(Request $request, BankStatement $statement): void
    {
        abort_unless($request->user()->canViewAllData() || $statement->user_id === $request->user()->id, 403);
    }

    private function filtered(Request $request, BankStatement $statement)
    {
        $request->validate([
            'status' => 'nullable|in:'.implode(',', array_keys(BankStatementLine::STATUSES)),
            'tax_category' => 'nullable|in:'.implode(',', array_keys(StatementTaxonomy::CATEGORIES)),
            'q' => 'nullable|string|max:100',
            'sort' => 'nullable|in:row,date,amount',
            'direction' => 'nullable|in:asc,desc',
        ]);
        $query = $statement->lines()->with('transaction');
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('tax_category')) {
            $cat = $request->input('tax_category');
            $ids = [];
            foreach ($statement->lines()->whereNull('duplicate_of_id')->select(['id', 'narration', 'direction'])->cursor() as $candidate) {
                if (StatementTaxonomy::classify($candidate->narration, $candidate->direction)['key'] === $cat) {
                    $ids[] = $candidate->id;
                }
            }
            $query->whereIn('id', $ids ?: [0]);
        }
        if ($request->filled('q')) {
            $search = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $request->q).'%';
            $query->where(fn ($q) => $q->whereRaw("narration LIKE ? ESCAPE '!'", [$search])
                ->orWhereRaw("statement_transaction_id LIKE ? ESCAPE '!'", [$search])
                ->orWhereHas('transaction', fn ($t) => $t->whereRaw("invoice_id LIKE ? ESCAPE '!'", [$search])));
        }
        $sortKey = $request->input('sort', 'date');
        $direction = strtolower($request->input('direction', 'asc')) === 'desc' ? 'desc' : 'asc';
        if ($sortKey === 'date') {
            return \App\Services\BankStatementOrder::applyLineChronologicalOrder($query, $direction);
        }
        $sort = ['row' => 'source_row', 'amount' => 'amount'][$sortKey] ?? 'source_row';

        return $query->orderBy($sort, $direction)->orderBy('id');
    }

    public function show(Request $request, BankStatement $statement, BrSWorkbenchService $brs)
    {
        $this->authorizeStatement($request, $statement);

        $grouped = [];
        foreach ($statement->lines()->select(['status', 'amount'])->cursor() as $line) {
            $grouped[$line->status] ??= ['count' => 0, 'paise' => 0];
            $grouped[$line->status]['count']++;
            $grouped[$line->status]['paise'] += BankStatementParser::paise($line->amount);
        }
        $summary = collect($grouped)->map(fn ($item, $status) => (object) [
            'status' => $status,
            'count' => $item['count'],
            'amount' => BankStatementParser::decimal($item['paise']),
        ])->values();

        return view('operations.statement-detail', [
            'statement' => $statement,
            'lines' => $this->filtered($request, $statement)->paginate(50)->withQueryString(),
            'summary' => $summary,
            'statuses' => BankStatementLine::STATUSES,
            'analytics' => $brs->analyzeStatement($statement),
            'proof' => $brs->buildFormalBrsProof($statement, $statement->date_tolerance ?? 3),
            'taxCategories' => StatementTaxonomy::CATEGORIES,
        ]);
    }

    public function run(Request $request, BankStatement $statement)
    {
        $this->authorizeStatement($request, $statement);
        $data = $request->validate(['date_tolerance' => 'required|integer|min:0|max:7']);
        if (! $this->queue($statement, $request, (int) $data['date_tolerance'])) {
            return back()->withErrors(['run' => 'Matching was not submitted. Check the processing status: an existing run may be active, or the queue connection may have failed.']);
        }

        return back()->with('success', 'Matching submitted. Refresh this page after the queue worker finishes.');
    }

    private function queue(BankStatement $statement, Request $request, int $tolerance): bool
    {
        $changed = BankStatement::whereKey($statement->id)->whereNotIn('status', ['queued', 'running', 'superseded'])->update(['status' => 'queued', 'failure_message' => null, 'date_tolerance' => $tolerance]);
        if (! $changed) {
            return false;
        }
        try {
            ReconcileBankStatement::dispatch($statement->id, $request->user()->id, $tolerance);
        } catch (\Throwable $e) {
            $statement->update(['status' => 'failed', 'failure_message' => 'Could not submit matching. Check the queue connection and rerun.']);
            report($e);

            return false;
        }

        return true;
    }

    public function approve(Request $request, BankStatement $statement, StatementReconciliationService $service)
    {
        $this->authorizeStatement($request, $statement);
        $data = $request->validate(['candidates' => 'required|array|min:1|max:50', 'candidates.*' => 'required|string|regex:/^[a-f0-9]{64}$/D', 'approval_note' => 'required|string|max:4000']);
        try {
            $service->approve($statement, $request->user(), $data['candidates'], $data['approval_note']);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['approval' => $e->getMessage()]);
        }

        return back()->with('success', count($data['candidates']).' reviewed candidate(s) approved. Financial controls were checked again and the decision was audited.');
    }

    public function review(Request $request, BankStatementLine $line)
    {
        $this->authorizeStatement($request, $line->statement);
        $data = $request->validate(['review_note' => 'required|string|max:4000']);
        DB::transaction(function () use ($request, $line, $data) {
            AuditLog::create(['user_id' => $request->user()->id, 'action' => 'statement_review_note', 'entity_type' => 'bank_statement_line', 'entity_id' => $line->id,
                'metadata' => ['before' => $line->review_note, 'after' => $data['review_note']]]);
            $line->update($data);
        });

        return back()->with('success', 'Review note saved.');
    }

    public function export(Request $request, BankStatement $statement)
    {
        $this->authorizeStatement($request, $statement);
        $query = $this->filtered($request, $statement);
        AuditLog::create(['user_id' => $request->user()->id, 'action' => 'statement_exported', 'entity_type' => 'bank_statement', 'entity_id' => $statement->id, 'metadata' => $request->only('status', 'q', 'sort', 'direction')]);

        return response()->streamDownload(function () use ($query, $statement) {
            $handle = fopen('php://output', 'wb');
            fwrite($handle, "\xEF\xBB\xBF");
            SafeCsv::write($handle, ['Source file', 'Statement state', 'Source row', 'Bank', 'Account', 'Value date', 'Statement ID', 'Description', 'Dr/Cr', 'Amount', 'Balance', 'Extracted references', 'Treasury GL category', 'GL sub-classification', 'Facility / Counter A/c', 'Result', 'Explanation', 'Payment row ID', 'Invoice ID', 'Invoice ID and date', 'Beneficiary', 'Review note', 'Matched at', 'Source sequence', 'Decision', 'Approved by user ID', 'Approval reason', 'Approved at', 'Reference evidence', 'Statement balance warning']);
            foreach ($query->lazy(500) as $line) {
                $evidence = $line->match_evidence ?? [];
                $tax = StatementTaxonomy::classify($line->narration, $line->direction);
                SafeCsv::write($handle, [$statement->original_filename, $statement->status, $line->source_row, $statement->bank_type, $statement->account_number, $line->value_date->toDateString(),
                    $line->statement_transaction_id, $line->narration, $line->direction, $line->amount, $line->balance,
                    implode('; ', array_map(fn ($r) => $r['type'].':'.$r['value'], $line->references)),
                    $tax['label'], $tax['subtype'] ?? '', $tax['facility_ref'] ?? ($tax['counter_account'] ?? ''),
                    BankStatementLine::STATUSES[$line->status], $line->match_explanation,
                    $line->bank_transaction_id, $evidence['invoice_id'] ?? '', $evidence['invoice_id_and_date'] ?? '', $evidence['beneficiary_name'] ?? '', $line->review_note, $line->checked_at,
                    $line->source_sequence, $evidence['decision'] ?? '', $line->approved_by, $line->approval_note, $line->approved_at,
                    json_encode($evidence['reference_evidence'] ?? []), empty($statement->controls['balance_break_rows']) ? '' : 'Running-balance differences remain unresolved']);
            }
            fclose($handle);
        }, 'statement-'.$statement->id.'-reconciliation.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Export deduplicated lines ready for Oracle EBS CE_STATEMENT_HEADERS_INT / CE_STATEMENT_LINES_INT SQL*Loader. */
    public function exportOracleCe(Request $request, BankStatement $statement)
    {
        $this->authorizeStatement($request, $statement);
        AuditLog::create(['user_id' => $request->user()->id, 'action' => 'statement_oracle_ce_exported', 'entity_type' => 'bank_statement', 'entity_id' => $statement->id]);
        $stmtNum = $statement->bank_type.'-'.$statement->account_number.'-'.$statement->date_to->format('Ymd').'-'.$statement->id;

        return response()->streamDownload(function () use ($statement, $stmtNum) {
            $handle = fopen('php://output', 'wb');
            fwrite($handle, "\xEF\xBB\xBF");
            SafeCsv::write($handle, [
                'STATEMENT_NUMBER', 'BANK_ACCOUNT_NUM', 'STATEMENT_DATE', 'CURRENCY_CODE',
                'CONTROL_BEGIN_BALANCE', 'CONTROL_END_BALANCE', 'LINE_NUMBER', 'TRX_DATE', 'EFFECTIVE_DATE',
                'TRX_TYPE', 'AMOUNT', 'BANK_TRX_NUMBER', 'TRX_TEXT', 'INVOICE_TEXT', 'CUSTOMER_TEXT',
                'GL_BUCKET', 'SUBTYPE', 'FACILITY_OR_COUNTER_AC', 'RECON_STATUS', 'SOURCE_ROW',
            ]);
            $lineNo = 0;
            foreach ($statement->lines()->whereNull('duplicate_of_id')->with('transaction')->orderBy('source_row')->lazy(500) as $line) {
                $tax = StatementTaxonomy::classify($line->narration, $line->direction);
                $evidence = $line->match_evidence ?? [];
                $lineNo++;
                $trxType = $tax['oracle_trx_type'] === 'SWEEP' ? 'DEBIT' : $tax['oracle_trx_type'];
                SafeCsv::write($handle, [
                    $stmtNum,
                    $statement->account_number,
                    $statement->date_to->toDateString(),
                    'INR',
                    $statement->controls['derived_opening_balance'] ?? '',
                    $statement->controls['closing_balance'] ?? '',
                    $lineNo,
                    $line->value_date->toDateString(),
                    $line->value_date->toDateString(),
                    $trxType,
                    $line->amount,
                    $line->statement_transaction_id ?: ('ROW-'.$line->source_row),
                    $line->narration,
                    $evidence['invoice_id'] ?? ($tax['utr'] ?? ''),
                    $evidence['beneficiary_name'] ?? '',
                    $tax['gl_bucket'],
                    $tax['subtype'] ?? '',
                    $tax['facility_ref'] ?? ($tax['counter_account'] ?? ''),
                    strtoupper($line->status),
                    $line->source_row,
                ]);
            }
            fclose($handle);
        }, 'oracle-ce-interface-statement-'.$statement->id.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Export Bank Charges, BG/LC Commissions & Recoverable Input GST ITC Journal Pack (GL_INTERFACE ready). */
    public function exportGlPack(Request $request, BankStatement $statement)
    {
        $this->authorizeStatement($request, $statement);
        AuditLog::create(['user_id' => $request->user()->id, 'action' => 'statement_gl_pack_exported', 'entity_type' => 'bank_statement', 'entity_id' => $statement->id]);

        return response()->streamDownload(function () use ($statement) {
            $handle = fopen('php://output', 'wb');
            fwrite($handle, "\xEF\xBB\xBF");
            SafeCsv::write($handle, [
                'JE_SOURCE', 'JE_CATEGORY', 'ACCOUNTING_DATE', 'CURRENCY_CODE', 'ACCOUNT_NUMBER',
                'NATURE', 'SUBTYPE', 'BG_LC_FACILITY_REF', 'BILLING_PERIOD', 'BANK_TXN_ID',
                'ENTERED_DR', 'ENTERED_CR', 'SUGGESTED_GL_ACCOUNT', 'LINE_DESCRIPTION', 'SOURCE_ROW',
            ]);
            $netDebitPaise = 0;
            $netCreditPaise = 0;
            foreach ($statement->lines()->whereNull('duplicate_of_id')->orderBy('source_row')->lazy(500) as $line) {
                $tax = StatementTaxonomy::classify($line->narration, $line->direction);
                if (! in_array($tax['key'], ['bg_lc_charges', 'bank_fee_gst_itc'], true)) {
                    continue;
                }
                $paise = BankStatementParser::paise($line->amount);
                $dr = $line->direction === 'DR' ? $line->amount : '0.00';
                $cr = $line->direction === 'CR' ? $line->amount : '0.00';
                if ($line->direction === 'DR') {
                    $netDebitPaise += $paise;
                } else {
                    $netCreditPaise += $paise;
                }
                $suggestedGl = $tax['is_gst_itc']
                    ? 'Input GST Tax Credit (CGST/SGST Recoverable)'
                    : ($tax['key'] === 'bg_lc_charges' ? 'Bank Guarantee / LC Commission & SFMS Expense' : 'Bank Charges & Processing Fees');
                SafeCsv::write($handle, [
                    'Cash Management',
                    'Bank Charges & GST ITC',
                    $line->value_date->toDateString(),
                    'INR',
                    $statement->account_number,
                    $tax['label'],
                    $tax['subtype'] ?? '',
                    $tax['facility_ref'] ?? '',
                    $tax['period'] ?? '',
                    $line->statement_transaction_id ?? '',
                    $dr,
                    $cr,
                    $suggestedGl,
                    $line->narration,
                    $line->source_row,
                ]);
            }
            // Balancing Main Bank Control offset row (net debit/credit to Bank A/c)
            $netPaise = $netDebitPaise - $netCreditPaise;
            SafeCsv::write($handle, [
                'Cash Management',
                'Bank Charges & GST ITC',
                $statement->date_to->toDateString(),
                'INR',
                $statement->account_number,
                'Bank Control Offset',
                'Net Bank Movement',
                '',
                '',
                'NET-OFFSET-'.$statement->id,
                $netPaise < 0 ? BankStatementParser::decimal(abs($netPaise)) : '0.00',
                $netPaise >= 0 ? BankStatementParser::decimal($netPaise) : '0.00',
                'Main Bank A/c '.$statement->account_number,
                'Balancing offset for charges & Input GST ITC in '.$statement->original_filename,
                '',
            ]);
            fclose($handle);
        }, 'oracle-gl-charges-itc-statement-'.$statement->id.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Export System-Calculated Formal Bank Reconciliation Statement (BRS) Proof & Audit Gate. */
    public function exportBrsProof(Request $request, BankStatement $statement, BrSWorkbenchService $brs)
    {
        $this->authorizeStatement($request, $statement);
        AuditLog::create(['user_id' => $request->user()->id, 'action' => 'statement_brs_proof_exported', 'entity_type' => 'bank_statement', 'entity_id' => $statement->id]);
        $proof = $brs->buildFormalBrsProof($statement, $statement->date_tolerance ?? 3);

        return response()->streamDownload(function () use ($statement, $proof) {
            $handle = fopen('php://output', 'wb');
            fwrite($handle, "\xEF\xBB\xBF");
            SafeCsv::write($handle, ['Section', 'Particulars', 'Amount (INR)', 'Account', 'Period', 'Auto-BRS Gate']);
            foreach ($proof['schedule'] as $row) {
                SafeCsv::write($handle, [
                    $row['section'],
                    $row['particulars'],
                    $row['amount'],
                    $statement->account_number,
                    $statement->date_from->toDateString().' to '.$statement->date_to->toDateString(),
                    $proof['gate'],
                ]);
            }
            foreach ($proof['findings'] as $idx => $finding) {
                SafeCsv::write($handle, [
                    'E. Audit Control Finding',
                    'Finding #'.($idx + 1).': '.$finding,
                    '',
                    $statement->account_number,
                    $statement->date_from->toDateString().' to '.$statement->date_to->toDateString(),
                    $proof['gate'],
                ]);
            }
            fclose($handle);
        }, 'formal-brs-proof-statement-'.$statement->id.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function supersede(Request $request, BankStatement $statement)
    {
        $this->authorizeStatement($request, $statement);
        $data = $request->validate(['reason' => 'nullable|string|max:500']);

        try {
            $refCount = DB::transaction(function () use ($request, $statement, $data): int {
                $locked = BankStatement::query()->lockForUpdate()->findOrFail($statement->id);
                if (in_array($locked->status, ['queued', 'running', 'superseded'], true)) {
                    throw new \RuntimeException(
                        $locked->status === 'superseded'
                            ? 'This statement is already marked superseded.'
                            : 'Wait for the active matching run to finish before marking this statement superseded.'
                    );
                }

                $closedSessionId = DirectBrsSession::where('bank_statement_id', $locked->id)
                    ->whereIn('close_status', ['APPROVED', 'EXPORTED_TO_ORACLE', 'POSTED'])
                    ->value('id');
                if ($closedSessionId) {
                    throw new \RuntimeException("Cannot supersede this statement because BRS run #{$closedSessionId} is already approved or posted.");
                }

                $sessionCount = DirectBrsSession::where('bank_statement_id', $locked->id)->count();
                $locked->update(['status' => 'superseded']);
                DB::table('statement_payment_claims')
                    ->whereIn('bank_statement_line_id', $locked->lines()->select('id'))
                    ->delete();

                AuditLog::create([
                    'user_id' => $request->user()->id,
                    'action' => 'statement_superseded',
                    'entity_type' => 'bank_statement',
                    'entity_id' => $locked->id,
                    'metadata' => [
                        'filename' => $locked->original_filename,
                        'bank_type' => $locked->bank_type,
                        'account_number' => $locked->account_number,
                        'date_from' => $locked->date_from?->toDateString(),
                        'date_to' => $locked->date_to?->toDateString(),
                        'reason' => $data['reason'] ?? 'Marked superseded from statements page',
                        'brs_sessions_referencing' => $sessionCount,
                    ],
                    'ip_address' => $request->ip(),
                ]);

                return $sessionCount;
            });
        } catch (\RuntimeException $e) {
            return back()->withErrors(['statement' => $e->getMessage()]);
        }

        $note = $refCount > 0
            ? ' It remains viewable for '.$refCount.' historical BRS session(s), and no longer affects continuity checks or payment allocation.'
            : ' It is now excluded from continuity checks and payment allocation, while remaining in history for audit.';

        return back()->with('success', 'Statement #'.$statement->id.' marked superseded.'.$note);
    }

    public function sample()
    {
        return response()->streamDownload(function () {
            $handle = fopen('php://output', 'wb');
            SafeCsv::write($handle, ['Transaction ID', 'Value Date', 'Txn Posted Date', 'Description', 'Cr/Dr', 'Transaction Amount(INR)', 'Available Balance(INR)']);
            SafeCsv::write($handle, ['SAMPLE001', '2026-05-02', '2026-05-02 10:00:00', 'CMS/001234567890/EXAMPLE SUPPLIER', 'DR', '1250.00', '8750.00']);
            fclose($handle);
        }, 'bank_statement_sample.csv', ['Content-Type' => 'text/csv']);
    }
}
