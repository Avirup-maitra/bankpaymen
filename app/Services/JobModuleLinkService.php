<?php

namespace App\Services;

use App\Models\BankStatementLine;
use App\Models\BankTransaction;
use App\Models\DirectBrsLineState;
use App\Models\DirectBrsSession;
use App\Models\ErpCashBookEntry;
use App\Models\ExpectedPayment;
use App\Models\User;
use App\Modules\JobCashFlow\Models\CashFlowLine;
use App\Modules\JobCashFlow\Models\CashFlowReport;
use App\Services\BankStatementParser as Currency;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class JobModuleLinkService
{
    /**
     * Synchronize cross-module links for one owner across:
     * Job Cash Flow lines <-> Expected Payments (ERP) <-> Bank Transactions (ICICI/SBI) <-> Bank Statement lines (Auto-BRS).
     *
     * Strictly owner-scoped and excludes synthetic DEMO bank files.
     */
    public function syncOwner(int $userId, ?CashFlowReport $specificReport = null): array
    {
        $lock = Cache::lock('job-module-links-'.$userId, 120);
        if (! $lock->get()) {
            return ['lines_checked' => 0, 'bank_linked' => 0, 'brs_cleared' => 0, 'erp_linked' => 0, 'jobs_tagged' => 0];
        }

        try {
            return DB::transaction(function () use ($userId, $specificReport) {
                $owner = User::find($userId);
                $seeAll = $owner && $owner->canViewAllData();

                $knownJobCodes = CashFlowReport::when(! $seeAll, fn ($q) => $q->where('user_id', $userId))
                    ->distinct()
                    ->pluck('job_code')
                    ->filter(fn ($code) => is_string($code) && $code !== '')
                    ->values()
                    ->all();

                $reportIds = CashFlowReport::where('user_id', $userId)
                    ->where('id', function ($latest) use ($userId) {
                        $latest->select('candidate.id')
                            ->from('job_cash_flow_reports as candidate')
                            ->whereColumn('candidate.job_code', 'job_cash_flow_reports.job_code')
                            ->where('candidate.user_id', $userId)
                            ->orderByDesc('candidate.period_to')
                            ->orderByDesc('candidate.period_from')
                            ->orderByDesc('candidate.id')
                            ->limit(1);
                    })
                    ->pluck('id')
                    ->all();

                if ($specificReport && ($seeAll || $specificReport->user_id === $userId) && ! in_array($specificReport->id, $reportIds, true)) {
                    $reportIds[] = $specificReport->id;
                }

                $reportJobs = CashFlowReport::whereIn('id', $reportIds)
                    ->pluck('job_code', 'id')
                    ->all();

                $stats = ['lines_checked' => 0, 'bank_linked' => 0, 'brs_cleared' => 0, 'erp_linked' => 0, 'jobs_tagged' => 0];
                $taggableCodes = array_values(array_filter($knownJobCodes, fn ($c) => strlen($c) >= 4));

                if ($taggableCodes === [] && $reportIds === []) {
                    return $stats;
                }

                $lines = $reportIds === []
                    ? collect()
                    : CashFlowLine::query()
                        ->whereIn('report_id', $reportIds)
                        ->whereIn('kind', ['expense', 'transfer'])
                        ->orderBy('id')
                        ->get();

                $hasExpenseLines = $lines->isNotEmpty();

                $expectedPayments = ($taggableCodes !== [] || $hasExpenseLines)
                    ? ExpectedPayment::when(! $seeAll, fn ($q) => $q->where('user_id', $userId))->get()
                    : collect();
                $epExactIndex = [];
                $epNumIndex = [];
                $epById = [];
                $neededTxnIds = [];
                foreach ($expectedPayments as $ep) {
                    $epById[$ep->id] = $ep;
                    if ($ep->bank_transaction_id) {
                        $neededTxnIds[(int) $ep->bank_transaction_id] = true;
                    }
                    if (! $hasExpenseLines) {
                        continue;
                    }
                    foreach ($this->referenceKeys($ep->reference) as $bucket => $key) {
                        if ($bucket === 'exact') {
                            $epExactIndex[$key][] = $ep;
                        } else {
                            $epNumIndex[$key][] = $ep;
                        }
                    }
                }

                if ($taggableCodes !== []) {
                    BankTransaction::query()
                        ->whereNull('job_code')
                        ->whereHas('file', fn ($q) => $q
                            ->when(! $seeAll, fn ($u) => $u->where('created_by', $userId))
                            ->where(fn ($s) => $s->whereNull('source_type')->orWhere('source_type', '<>', 'DEMO')))
                        ->select(['id', 'job_code', 'invoice_id', 'customer_ref_no', 'remarks_for_client', 'remarks_for_beneficiary', 'utr_bank_remarks'])
                        ->chunkById(1000, function ($chunk) use ($taggableCodes, &$stats) {
                            foreach ($chunk as $txn) {
                                $text = implode(' ', array_filter([
                                    $txn->invoice_id,
                                    $txn->customer_ref_no,
                                    $txn->remarks_for_client,
                                    $txn->remarks_for_beneficiary,
                                    $txn->utr_bank_remarks,
                                ]));
                                $detected = $this->detectUniqueJobCode($text, $taggableCodes);
                                if ($detected !== null) {
                                    $txn->job_code = $detected;
                                    $txn->save();
                                    $stats['jobs_tagged']++;
                                }
                            }
                        });

                    foreach ($expectedPayments as $ep) {
                        if ($ep->job_code) {
                            continue;
                        }
                        $text = implode(' ', array_filter([$ep->reference, $ep->source_filename, $ep->review_note]));
                        $detected = $this->detectUniqueJobCode($text, $taggableCodes);
                        if ($detected !== null) {
                            $ep->job_code = $detected;
                            $ep->save();
                        }
                    }
                }

                if (! $hasExpenseLines) {
                    return $stats;
                }

                $neededRefsExact = [];
                $neededRefsNum = [];
                foreach ($lines as $line) {
                    if (Currency::paise($line->amount) <= 0) {
                        continue;
                    }
                    foreach ($this->lineCandidateRefs($line) as $rawRef) {
                        $keys = $this->referenceKeys($rawRef);
                        if (isset($keys['exact'])) {
                            $neededRefsExact[$keys['exact']] = true;
                        }
                        if (isset($keys['num'])) {
                            $neededRefsNum[$keys['num']] = true;
                        }
                    }
                }

                // Bridge Two-Book Auto-BRS v5 (DirectBrsSession / DirectBrsLineState / ErpCashBookEntry) into Cash Flow
                $latestDirectSessionIds = DirectBrsSession::query()
                    ->when(! $seeAll, fn ($q) => $q->where('user_id', $userId))
                    ->selectRaw('MAX(id) as max_id')
                    ->groupBy('erp_cash_book_id', 'bank_statement_id')
                    ->pluck('max_id')
                    ->filter()
                    ->all();

                $directStmtStatusByLineId = [];
                $directErpExactIndex = [];
                $directErpNumIndex = [];
                $directLineByPaymentId = [];
                $matchedLineTxns = [];

                if ($latestDirectSessionIds !== []) {
                    $matchedLineStates = DirectBrsLineState::query()
                        ->whereIn('direct_brs_session_id', $latestDirectSessionIds)
                        ->whereIn('brs_status', ['matched', 'batch_matched', 'review'])
                        ->with('statementLine:id,bank_statement_id,bank_transaction_id,source_row,value_date,amount')
                        ->get();
                    foreach ($matchedLineStates as $dls) {
                        $sl = $dls->statementLine;
                        if (! $sl) {
                            continue;
                        }
                        $lid = (int) $sl->id;
                        $rank = in_array($dls->brs_status, ['matched', 'batch_matched'], true) ? 2 : 1;
                        if (! isset($directStmtStatusByLineId[$lid]) || $rank > $directStmtStatusByLineId[$lid]['rank']) {
                            $directStmtStatusByLineId[$lid] = ['rank' => $rank, 'brs_status' => $dls->brs_status, 'line' => $sl];
                        }
                        if ($rank === 2 && $sl->bank_transaction_id) {
                            $neededTxnIds[(int) $sl->bank_transaction_id] = true;
                            $matchedLineTxns[] = [(int) $sl->bank_transaction_id, $sl];
                        }
                    }

                    $directErpRows = DB::table('direct_brs_erp_states as s')
                        ->join('erp_cash_book_entries as e', 'e.id', '=', 's.erp_cash_book_entry_id')
                        ->whereIn('s.direct_brs_session_id', $latestDirectSessionIds)
                        ->whereIn('s.brs_status', ['matched', 'batch_matched', 'review'])
                        ->whereNotNull('s.matched_statement_line_id')
                        ->select([
                            'e.id', 'e.reference', 'e.invoice_num', 'e.amount', 'e.entry_date',
                            's.brs_status', 's.matched_statement_line_id', 's.match_evidence',
                        ])
                        ->cursor();

                    foreach ($directErpRows as $der) {
                        $ev = $der->match_evidence ? json_decode($der->match_evidence, true) : null;
                        $pid = is_array($ev) ? ($ev['payment_bridge']['payment_id'] ?? null) : null;
                        $slObj = $directStmtStatusByLineId[(int) $der->matched_statement_line_id]['line'] ?? null;
                        if ($pid) {
                            $neededTxnIds[(int) $pid] = true;
                            if ($slObj && in_array($der->brs_status, ['matched', 'batch_matched'], true)) {
                                $directLineByPaymentId[(int) $pid] = $slObj;
                            }
                        }
                        foreach ([$der->reference, $der->invoice_num] as $rawRef) {
                            foreach ($this->referenceKeys((string) $rawRef) as $bucket => $key) {
                                $entry = [
                                    'id' => (int) $der->id,
                                    'amount' => (string) $der->amount,
                                    'entry_date' => (string) $der->entry_date,
                                    'brs_status' => (string) $der->brs_status,
                                    'stmt_line_id' => (int) $der->matched_statement_line_id,
                                    'payment_id' => $pid ? (int) $pid : null,
                                ];
                                if ($bucket === 'exact') {
                                    $directErpExactIndex[$key][] = $entry;
                                } else {
                                    $directErpNumIndex[$key][] = $entry;
                                }
                            }
                        }
                    }
                }

                $txnExactIndex = [];
                $txnNumIndex = [];
                $txnById = [];
                if ($neededTxnIds !== [] || $neededRefsExact !== [] || $neededRefsNum !== []) {
                    BankTransaction::query()
                        ->whereHas('file', fn ($q) => $q
                            ->when(! $seeAll, fn ($u) => $u->where('created_by', $userId))
                            ->where(fn ($s) => $s->whereNull('source_type')->orWhere('source_type', '<>', 'DEMO')))
                        ->select([
                            'id', 'job_code', 'amount', 'bank_status', 'import_status',
                            'liquidation_date', 'transaction_date', 'payment_identity',
                            'debit_account_no', 'beneficiary_account_no', 'instrument_no', 'invoice_id', 'customer_ref_no', 'payment_ref_no',
                            'transaction_id', 'utr_bank_remarks',
                        ])
                        ->chunkById(2000, function ($chunk) use (&$txnById, &$txnExactIndex, &$txnNumIndex, $neededTxnIds, $neededRefsExact, $neededRefsNum) {
                            foreach ($chunk as $txn) {
                                $tid = (int) $txn->id;
                                $keep = isset($neededTxnIds[$tid]);
                                $keysList = [];
                                foreach ($this->transactionRefFields($txn) as $rawRef) {
                                    $keys = $this->referenceKeys($rawRef);
                                    $keysList[] = $keys;
                                    if (! $keep && ((isset($keys['exact']) && isset($neededRefsExact[$keys['exact']])) || (isset($keys['num']) && isset($neededRefsNum[$keys['num']])))) {
                                        $keep = true;
                                    }
                                }
                                if (! $keep) {
                                    continue;
                                }
                                $txnById[$tid] = $txn;
                                foreach ($keysList as $keys) {
                                    if (isset($keys['exact']) && isset($neededRefsExact[$keys['exact']])) {
                                        $txnExactIndex[$keys['exact']][] = $txn;
                                    }
                                    if (isset($keys['num']) && isset($neededRefsNum[$keys['num']])) {
                                        $txnNumIndex[$keys['num']][] = $txn;
                                    }
                                }
                            }
                        });
                }

                foreach ($matchedLineTxns as [$tid, $sl]) {
                    if (isset($txnById[$tid])) {
                        $directLineByPaymentId[$tid] = $sl;
                    }
                }

                $statementByTxnId = [];
                if ($txnById !== []) {
                    foreach (array_chunk(array_keys($txnById), 5000) as $txnIdChunk) {
                        $stmtLines = BankStatementLine::query()
                            ->whereIn('bank_transaction_id', $txnIdChunk)
                            ->whereHas('statement', fn ($q) => $q->when(! $seeAll, fn ($u) => $u->where('user_id', $userId))->where('status', '<>', 'superseded'))
                            ->orderBy('id')
                            ->get();
                        foreach ($stmtLines as $stmtLine) {
                            $tid = (int) $stmtLine->bank_transaction_id;
                            if (! isset($statementByTxnId[$tid]) || $stmtLine->status === 'matched') {
                                $statementByTxnId[$tid] = $stmtLine;
                            }
                        }
                    }
                }

                $now = now();

                foreach ($lines as $line) {
                    $linePaise = Currency::paise($line->amount);
                    if ($linePaise <= 0) {
                        if ($line->link_status !== 'unlinked' || $line->bank_transaction_id || $line->expected_payment_id || $line->bank_statement_line_id) {
                            $line->update([
                                'bank_transaction_id' => null,
                                'expected_payment_id' => null,
                                'bank_statement_line_id' => null,
                                'link_status' => 'unlinked',
                                'link_rule' => null,
                                'linked_at' => null,
                            ]);
                        }

                        continue;
                    }

                    $stats['lines_checked']++;
                    $jobCode = $reportJobs[$line->report_id] ?? null;

                    $ep = $this->matchExpectedPayment($line, $linePaise, $jobCode, $epExactIndex, $epNumIndex);
                    [$txn, $rule] = $this->matchBankTransaction($line, $linePaise, $jobCode, $ep, $txnById, $txnExactIndex, $txnNumIndex);

                    if (! $ep && $txn) {
                        foreach ($expectedPayments as $candidateEp) {
                            if ((int) $candidateEp->bank_transaction_id === (int) $txn->id && Currency::paise($candidateEp->amount) === $linePaise) {
                                $ep = $candidateEp;
                                break;
                            }
                        }
                    }

                    $stmtLine = $txn ? ($statementByTxnId[$txn->id] ?? $directLineByPaymentId[$txn->id] ?? null) : null;
                    $directMatch = null;
                    if (! $stmtLine) {
                        $directMatch = $this->matchDirectBrsErp($line, $linePaise, $directErpExactIndex, $directErpNumIndex);
                        if ($directMatch) {
                            $stmtLine = $directStmtStatusByLineId[$directMatch['stmt_line_id']]['line'] ?? null;
                            if (! $txn && $directMatch['payment_id'] && isset($txnById[$directMatch['payment_id']])) {
                                $txn = $txnById[$directMatch['payment_id']];
                            }
                            if (! $rule) {
                                $rule = 'direct_brs_erp_match';
                            }
                        }
                    }

                    $directBrsStatus = $stmtLine
                        ? ($directStmtStatusByLineId[$stmtLine->id]['brs_status'] ?? ($directMatch['brs_status'] ?? null))
                        : null;

                    $linkStatus = $this->resolveStatus($ep, $txn, $stmtLine, $directBrsStatus);

                    if ($ep) {
                        $stats['erp_linked']++;
                        if ($jobCode && ! $ep->job_code) {
                            $ep->job_code = $jobCode;
                            $ep->save();
                        }
                    }

                    if ($txn) {
                        $stats['bank_linked']++;
                        if ($jobCode && ! $txn->job_code) {
                            $txn->job_code = $jobCode;
                            $txn->save();
                            $stats['jobs_tagged']++;
                        }
                    }

                    if ($linkStatus === 'brs_cleared') {
                        $stats['brs_cleared']++;
                    }

                    $newEpId = $ep?->id;
                    $newTxnId = $txn?->id;
                    $newStmtId = $stmtLine?->id;

                    if (
                        $line->expected_payment_id !== $newEpId
                        || $line->bank_transaction_id !== $newTxnId
                        || $line->bank_statement_line_id !== $newStmtId
                        || $line->link_status !== $linkStatus
                        || $line->link_rule !== $rule
                    ) {
                        $line->update([
                            'expected_payment_id' => $newEpId,
                            'bank_transaction_id' => $newTxnId,
                            'bank_statement_line_id' => $newStmtId,
                            'link_status' => $linkStatus,
                            'link_rule' => $rule,
                            'linked_at' => ($newEpId || $newTxnId || $newStmtId) ? $now : null,
                        ]);
                    }
                }

                return $stats;
            });
        } finally {
            $lock->release();
        }
    }

    private function detectUniqueJobCode(string $text, array $codes): ?string
    {
        if (trim($text) === '') {
            return null;
        }
        $matched = [];
        foreach ($codes as $code) {
            if (preg_match('/(?<![A-Za-z0-9])'.preg_quote($code, '/').'(?![A-Za-z0-9])/i', $text)) {
                $matched[] = $code;
            }
        }

        return count($matched) === 1 ? $matched[0] : null;
    }

    private function matchExpectedPayment(CashFlowLine $line, int $linePaise, ?string $jobCode, array $exactIndex, array $numIndex): ?ExpectedPayment
    {
        $refs = $this->lineCandidateRefs($line);
        foreach ($refs as $rawRef) {
            $keys = $this->referenceKeys($rawRef);
            foreach (['exact', 'num'] as $bucket) {
                $key = $keys[$bucket] ?? null;
                if (! $key) {
                    continue;
                }
                $pool = ($bucket === 'exact' ? ($exactIndex[$key] ?? []) : ($numIndex[$key] ?? []));
                $matches = [];
                foreach ($pool as $ep) {
                    if (Currency::paise($ep->amount) !== $linePaise) {
                        continue;
                    }
                    if ($ep->job_code && $jobCode && $ep->job_code !== $jobCode) {
                        continue;
                    }
                    if ($ep->expected_date && abs($line->flow_date->diffInDays($ep->expected_date, false)) > 30) {
                        continue;
                    }
                    $matches[$ep->id] = $ep;
                }
                if (count($matches) === 1) {
                    return reset($matches);
                }
            }
        }

        return null;
    }

    /**
     * @return array{0: ?BankTransaction, 1: ?string}
     */
    private function matchBankTransaction(
        CashFlowLine $line,
        int $linePaise,
        ?string $jobCode,
        ?ExpectedPayment $ep,
        array $txnById,
        array $exactIndex,
        array $numIndex
    ): array {
        if ($ep && $ep->bank_transaction_id && isset($txnById[$ep->bank_transaction_id])) {
            $epTxn = $txnById[$ep->bank_transaction_id];
            if (Currency::paise($epTxn->amount) === $linePaise && (! $epTxn->job_code || ! $jobCode || $epTxn->job_code === $jobCode)) {
                return [$epTxn, 'expected_register_bank_match'];
            }
        }

        $refs = $this->lineCandidateRefs($line);
        foreach ($refs as $source => $rawRef) {
            $keys = $this->referenceKeys($rawRef);
            foreach (['exact', 'num'] as $bucket) {
                $key = $keys[$bucket] ?? null;
                if (! $key) {
                    continue;
                }
                $pool = ($bucket === 'exact' ? ($exactIndex[$key] ?? []) : ($numIndex[$key] ?? []));
                $byIdentity = [];
                foreach ($pool as $txn) {
                    if (Currency::paise($txn->amount) !== $linePaise) {
                        continue;
                    }
                    if ($txn->job_code && $jobCode && $txn->job_code !== $jobCode) {
                        continue;
                    }
                    $effDate = $txn->liquidation_date ?? $txn->transaction_date;
                    if ($effDate && abs($line->flow_date->diffInDays(Carbon::parse($effDate)->startOfDay(), false)) > 30) {
                        continue;
                    }
                    $identity = $txn->payment_identity ?: ('txn:'.$txn->id);
                    if (! isset($byIdentity[$identity]) || $txn->id > $byIdentity[$identity]->id) {
                        $byIdentity[$identity] = $txn;
                    }
                }
                if (count($byIdentity) === 1) {
                    return [reset($byIdentity), $source.'_'.$bucket.'_amount_date'];
                }
                if (count($byIdentity) > 1) {
                    return [null, 'ambiguous_bank_match'];
                }
            }
        }

        return [null, $ep ? 'expected_register_only' : null];
    }

    private function resolveStatus(?ExpectedPayment $ep, ?BankTransaction $txn, ?BankStatementLine $stmtLine, ?string $directBrsStatus = null): string
    {
        if ($directBrsStatus !== null) {
            return in_array($directBrsStatus, ['matched', 'batch_matched'], true) ? 'brs_cleared' : 'brs_review';
        }
        if ($stmtLine) {
            return ($stmtLine->status === 'matched' || $stmtLine->approved_at !== null) ? 'brs_cleared' : 'brs_review';
        }
        if ($txn) {
            $status = strtoupper(trim((string) ($txn->bank_status ?? '')));
            if (PaymentReport::hasScientificNotation($txn->debit_account_no, $txn->beneficiary_account_no)) {
                return 'brs_review';
            }
            if (in_array($status, ['PAID', 'SUCCESS'], true) && $txn->import_status === 'OK') {
                return 'bank_paid';
            }
            if (in_array($status, \App\Services\PaymentReport::REJECTED, true) || $txn->import_status === 'REJECTED') {
                return 'bank_rejected';
            }

            return 'bank_pending';
        }

        return $ep ? 'erp_only' : 'unlinked';
    }

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $exactIndex
     * @param  array<string, array<int, array<string, mixed>>>  $numIndex
     * @return array<string, mixed>|null
     */
    private function matchDirectBrsErp(CashFlowLine $line, int $linePaise, array $exactIndex, array $numIndex): ?array
    {
        foreach ($this->lineCandidateRefs($line) as $rawRef) {
            $keys = $this->referenceKeys($rawRef);
            foreach (['exact', 'num'] as $bucket) {
                $key = $keys[$bucket] ?? null;
                if (! $key) {
                    continue;
                }
                $pool = $bucket === 'exact' ? ($exactIndex[$key] ?? []) : ($numIndex[$key] ?? []);
                $candidates = [];
                foreach ($pool as $entry) {
                    if (Currency::paise($entry['amount']) !== $linePaise) {
                        continue;
                    }
                    if ($entry['entry_date'] !== '' && abs($line->flow_date->diffInDays(Carbon::parse($entry['entry_date'])->startOfDay(), false)) > 30) {
                        continue;
                    }
                    $candidates[$entry['id']] = $entry;
                }
                if (count($candidates) === 1) {
                    return reset($candidates);
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function lineCandidateRefs(CashFlowLine $line): array
    {
        $refs = [];
        if ($line->cheque_number !== null) {
            $cheque = $this->cleanRef($line->cheque_number);
            if ($cheque !== null) {
                $refs['cheque'] = $cheque;
            }
        }
        if ($line->invoice_number !== '') {
            $inv = $this->cleanRef($line->invoice_number);
            if ($inv !== null && ! isset($refs['cheque'])) {
                $refs['invoice'] = $inv;
            } elseif ($inv !== null && $inv !== ($refs['cheque'] ?? null)) {
                $refs['invoice'] = $inv;
            }
        }

        return $refs;
    }

    /**
     * @return array<int, string>
     */
    private function transactionRefFields(BankTransaction $txn): array
    {
        $list = [];
        foreach ([$txn->instrument_no, $txn->invoice_id, $txn->customer_ref_no, $txn->payment_ref_no, $txn->transaction_id] as $val) {
            $cleaned = $this->cleanRef((string) $val);
            if ($cleaned !== null) {
                $list[] = $cleaned;
            }
        }
        if ($txn->utr_bank_remarks && preg_match('/^([A-Za-z0-9]+)-Credited on /i', trim($txn->utr_bank_remarks), $m)) {
            $cleaned = $this->cleanRef($m[1]);
            if ($cleaned !== null) {
                $list[] = $cleaned;
            }
        }

        return array_values(array_unique($list));
    }

    private function cleanRef(string $raw): ?string
    {
        $ref = strtoupper(trim(ltrim(trim($raw), '`')));
        if ($ref === '' || in_array($ref, ['-', '—', 'N/A', 'NA', 'NONE', 'NULL'], true) || preg_match('/^0+$/', $ref)) {
            return null;
        }

        return $ref;
    }

    /**
     * @return array<string, string>
     */
    private function referenceKeys(?string $raw): array
    {
        if ($raw === null) {
            return [];
        }
        $clean = $this->cleanRef($raw);
        if ($clean === null) {
            return [];
        }
        $keys = ['exact' => $clean];
        if (preg_match('/^0+([1-9][0-9]*)$/', $clean, $m)) {
            $keys['num'] = $m[1];
        }

        return $keys;
    }
}
