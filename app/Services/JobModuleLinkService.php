<?php

namespace App\Services;

use App\Models\BankStatementLine;
use App\Models\BankTransaction;
use App\Models\ExpectedPayment;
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
                $knownJobCodes = CashFlowReport::where('user_id', $userId)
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

                if ($specificReport && $specificReport->user_id === $userId && ! in_array($specificReport->id, $reportIds, true)) {
                    $reportIds[] = $specificReport->id;
                }

                $reportJobs = CashFlowReport::whereIn('id', $reportIds)
                    ->pluck('job_code', 'id')
                    ->all();

                $expectedPayments = ExpectedPayment::where('user_id', $userId)->get();
                $epExactIndex = [];
                $epNumIndex = [];
                $epById = [];
                foreach ($expectedPayments as $ep) {
                    $epById[$ep->id] = $ep;
                    foreach ($this->referenceKeys($ep->reference) as $bucket => $key) {
                        if ($bucket === 'exact') {
                            $epExactIndex[$key][] = $ep;
                        } else {
                            $epNumIndex[$key][] = $ep;
                        }
                    }
                }

                $transactions = BankTransaction::query()
                    ->whereHas('file', fn ($q) => $q->where('created_by', $userId)
                        ->where(fn ($s) => $s->whereNull('source_type')->orWhere('source_type', '<>', 'DEMO')))
                    ->orderBy('id')
                    ->get();

                $txnExactIndex = [];
                $txnNumIndex = [];
                $txnById = [];
                foreach ($transactions as $txn) {
                    $txnById[$txn->id] = $txn;
                    foreach ($this->transactionRefFields($txn) as $rawRef) {
                        foreach ($this->referenceKeys($rawRef) as $bucket => $key) {
                            if ($bucket === 'exact') {
                                $txnExactIndex[$key][] = $txn;
                            } else {
                                $txnNumIndex[$key][] = $txn;
                            }
                        }
                    }
                }

                $statementByTxnId = [];
                if ($txnById !== []) {
                    $stmtLines = BankStatementLine::query()
                        ->whereIn('bank_transaction_id', array_keys($txnById))
                        ->whereHas('statement', fn ($q) => $q->where('user_id', $userId)->where('status', '<>', 'superseded'))
                        ->orderBy('id')
                        ->get();
                    foreach ($stmtLines as $stmtLine) {
                        $tid = (int) $stmtLine->bank_transaction_id;
                        if (! isset($statementByTxnId[$tid]) || $stmtLine->status === 'matched') {
                            $statementByTxnId[$tid] = $stmtLine;
                        }
                    }
                }

                $stats = ['lines_checked' => 0, 'bank_linked' => 0, 'brs_cleared' => 0, 'erp_linked' => 0, 'jobs_tagged' => 0];

                $taggableCodes = array_values(array_filter($knownJobCodes, fn ($c) => strlen($c) >= 4));
                if ($taggableCodes !== []) {
                    foreach ($transactions as $txn) {
                        if ($txn->job_code) {
                            continue;
                        }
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

                if ($reportIds === []) {
                    return $stats;
                }

                $lines = CashFlowLine::query()
                    ->whereIn('report_id', $reportIds)
                    ->whereIn('kind', ['expense', 'transfer'])
                    ->orderBy('id')
                    ->get();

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

                    $stmtLine = $txn ? ($statementByTxnId[$txn->id] ?? null) : null;
                    $linkStatus = $this->resolveStatus($ep, $txn, $stmtLine);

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

    private function resolveStatus(?ExpectedPayment $ep, ?BankTransaction $txn, ?BankStatementLine $stmtLine): string
    {
        if ($stmtLine) {
            return ($stmtLine->status === 'matched' || $stmtLine->approved_at !== null) ? 'brs_cleared' : 'brs_review';
        }
        if ($txn) {
            $status = strtoupper(trim((string) ($txn->bank_status ?? '')));
            if (in_array($status, ['PAID', 'SUCCESS'], true) && $txn->import_status === 'OK') {
                return 'bank_paid';
            }
            if (in_array($status, ['REJECTED', 'REJECT', 'FAILED', 'FAILURE', 'RETURNED', 'RETURN'], true) || $txn->import_status === 'REJECTED') {
                return 'bank_rejected';
            }

            return 'bank_pending';
        }

        return $ep ? 'erp_only' : 'unlinked';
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
