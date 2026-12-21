<?php

namespace App\Services;

use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\ExpectedPayment;
use App\Models\User;
use Carbon\Carbon;

/**
 * Finance Manager & Treasury Bank Reconciliation (BRS) Workbench analytics service.
 * Performs exact-paise aggregation, multi-month statement continuity verification,
 * Corporate Banking GL / GST ITC / BG-LC schedule extraction, and 3-way
 * ERP Cash Book <-> Bank Response <-> Bank Statement cross-verification.
 */
class BrSWorkbenchService
{
    public const OPEN_ERP_STATUSES = ['unmatched', 'pending', 'review', 'missing_mapping', 'account_mismatch', 'amount_mismatch', 'ambiguous'];

    // Legacy ICICI imports used physical file order. Correct reporting only when
    // every printed sequence and paise movement verifies. Never alter signed evidence.
    private function verifiedSequenceOpening(BankStatement $statement, $lines): ?string
    {
        $controls = $statement->controls ?? [];
        if ($statement->bank_type !== 'ICICI' || isset($controls['order_basis'])
            || empty($controls['unexplained_balance_break_rows']) || !empty($controls['in_file_duplicate_rows'])
            || $lines->count() !== (int) $statement->row_count || $lines->isEmpty()) {
            return null;
        }
        $ordered = BankStatementOrder::orderLines($lines);
        if ($ordered['basis'] !== 'source_sequence') {
            return null;
        }
        $previous = $opening = null;
        foreach ($ordered['lines'] as $index => $line) {
            if (!ctype_digit((string) $line->source_sequence) || (int) $line->source_sequence !== $index + 1
                || $line->balance === null || !in_array($line->direction, ['CR', 'DR'], true)) {
                return null;
            }
            $balance = BankStatementParser::paise($line->balance);
            $before = $balance - BankStatementParser::paise($line->amount) * ($line->direction === 'CR' ? 1 : -1);
            if ($previous !== null && $before !== $previous) {
                return null;
            }
            $opening ??= $before;
            $previous = $balance;
        }

        return BankStatementParser::decimal($previous) === ($controls['closing_balance'] ?? null)
            ? BankStatementParser::decimal($opening) : null;
    }

    /**
     * Build Finance Manager & Treasury analytics for one bank statement.
     */
    public function analyzeStatement(BankStatement $statement): array
    {
        $categories = [];
        foreach (StatementTaxonomy::CATEGORIES as $key => $meta) {
            $categories[$key] = [
                'key' => $key,
                'label' => $meta['label'],
                'gl_bucket' => $meta['gl_bucket'],
                'count' => 0,
                'debit_paise' => 0,
                'credit_paise' => 0,
            ];
        }

        $uniqueCount = 0;
        $uniqueDebitPaise = 0;
        $uniqueCreditPaise = 0;
        $dupCount = 0;
        $dupDebitPaise = 0;
        $dupCreditPaise = 0;

        $gstItcPaise = 0;
        $gstItcCount = 0;
        $feeBasePaise = 0;
        $feeBaseCount = 0;
        $feeReversalPaise = 0;
        $feeReversalCount = 0;

        $bgFacilities = [];
        $taxSubtypes = [];
        $bounces = [];
        $poolAccounts = [];

        $lines = $statement->lines()
            ->select(['id', 'source_row', 'source_sequence', 'posted_at_text', 'statement_transaction_id', 'value_date', 'narration', 'direction', 'amount', 'balance', 'references', 'status', 'duplicate_of_id', 'bank_transaction_id'])
            ->orderBy('source_row')
            ->get();

        // Build lookup for bouncing UTRs inside the same statement to link NEFT-RETURN back to original debit row.
        $debitByUtr = [];
        foreach ($lines as $line) {
            if ($line->duplicate_of_id !== null || $line->direction !== 'DR') {
                continue;
            }
            foreach ($line->references ?? [] as $ref) {
                if (($ref['type'] ?? '') === 'UTR' && ! empty($ref['value'])) {
                    $debitByUtr[$ref['value']] = $line;
                }
            }
        }

        foreach ($lines as $line) {
            $paise = BankStatementParser::paise($line->amount);
            $isDup = $line->duplicate_of_id !== null;

            if ($isDup) {
                $dupCount++;
                if ($line->direction === 'DR') {
                    $dupDebitPaise += $paise;
                } else {
                    $dupCreditPaise += $paise;
                }

                continue;
            }

            $uniqueCount++;
            if ($line->direction === 'DR') {
                $uniqueDebitPaise += $paise;
            } else {
                $uniqueCreditPaise += $paise;
            }

            $tax = StatementTaxonomy::classify($line->narration, $line->direction);
            $k = $tax['key'];
            $categories[$k]['count']++;
            if ($line->direction === 'DR') {
                $categories[$k]['debit_paise'] += $paise;
            } else {
                $categories[$k]['credit_paise'] += $paise;
            }

            if ($tax['is_gst_itc']) {
                $gstItcCount++;
                $gstItcPaise += $paise;
            } elseif (in_array($k, ['bg_lc_charges', 'bank_fee_gst_itc'], true)) {
                if ($line->direction === 'DR') {
                    $feeBaseCount++;
                    $feeBasePaise += $paise;
                } else {
                    $feeReversalCount++;
                    $feeReversalPaise += $paise;
                }
            }

            if ($tax['facility_ref']) {
                $fRef = $tax['facility_ref'];
                $bgFacilities[$fRef] ??= [
                    'facility_ref' => $fRef,
                    'count' => 0,
                    'debit_paise' => 0,
                    'reversal_paise' => 0,
                    'latest_subtype' => $tax['subtype'],
                    'latest_period' => $tax['period'],
                ];
                $bgFacilities[$fRef]['count']++;
                if ($line->direction === 'DR') {
                    $bgFacilities[$fRef]['debit_paise'] += $paise;
                } else {
                    $bgFacilities[$fRef]['reversal_paise'] += $paise;
                }
                if ($tax['period']) {
                    $bgFacilities[$fRef]['latest_period'] = $tax['period'];
                }
            }

            if ($k === 'tax_statutory' && $tax['subtype']) {
                $sub = $tax['subtype'];
                $taxSubtypes[$sub] ??= ['subtype' => $sub, 'count' => 0, 'paise' => 0];
                $taxSubtypes[$sub]['count']++;
                $taxSubtypes[$sub]['paise'] += $paise;
            }

            if ($k === 'payment_bounce') {
                $original = $tax['utr'] && isset($debitByUtr[$tax['utr']]) ? $debitByUtr[$tax['utr']] : null;
                $bounces[] = [
                    'line_id' => $line->id,
                    'source_row' => $line->source_row,
                    'value_date' => $line->value_date->format('d M Y'),
                    'direction' => $line->direction,
                    'amount' => $line->amount,
                    'narration' => $line->narration,
                    'utr' => $tax['utr'],
                    'reason_code' => $tax['reason_code'],
                    'original_source_row' => $original?->source_row,
                    'original_date' => $original?->value_date->format('d M Y'),
                ];
            }

            if ($k === 'pool_transfer' && $tax['counter_account']) {
                $acct = $tax['counter_account'];
                $poolAccounts[$acct] ??= ['account' => $acct, 'count' => 0, 'paise' => 0];
                $poolAccounts[$acct]['count']++;
                $poolAccounts[$acct]['paise'] += $paise;
            }
        }

        // Fallback for in-file duplicates identified in parser controls before import deduplication or cross-file dups.
        $controls = $statement->controls ?? [];
        $activeCategories = array_values(array_filter($categories, fn (array $c) => $c['count'] > 0));
        usort($activeCategories, fn (array $a, array $b) => ($b['debit_paise'] + $b['credit_paise']) <=> ($a['debit_paise'] + $a['credit_paise']));

        uasort($bgFacilities, fn (array $a, array $b) => ($b['debit_paise'] + $b['reversal_paise']) <=> ($a['debit_paise'] + $a['reversal_paise']));
        uasort($taxSubtypes, fn (array $a, array $b) => $b['paise'] <=> $a['paise']);
        uasort($poolAccounts, fn (array $a, array $b) => $b['paise'] <=> $a['paise']);

        // Account continuity peers for this statement
        $peers = BankStatement::where('user_id', $statement->user_id)
            ->where('bank_type', $statement->bank_type)
            ->whereIn('account_number', DirectBrsPaymentBridge::accountNumbersForBank($statement->bank_type, $statement->account_number))
            ->where('status', '<>', 'superseded')
            ->orderBy('date_from')
            ->orderBy('id')
            ->get(['id', 'original_filename', 'date_from', 'date_to', 'row_count', 'debit_total', 'credit_total', 'controls', 'status']);

        $prevPeer = null;
        $nextPeer = null;
        foreach ($peers as $idx => $peer) {
            if ($peer->id === $statement->id) {
                $prevPeer = $idx > 0 ? $peers[$idx - 1] : null;
                $nextPeer = $idx + 1 < $peers->count() ? $peers[$idx + 1] : null;
                break;
            }
        }

        $sequenceOpening = $this->verifiedSequenceOpening($statement, $lines);

        return [
            'sequence_opening' => $sequenceOpening,
            'unique_count' => $uniqueCount,
            'duplicate_count' => $dupCount,
            'unique_debit' => BankStatementParser::decimal($uniqueDebitPaise),
            'unique_credit' => BankStatementParser::decimal($uniqueCreditPaise),
            'duplicate_debit' => BankStatementParser::decimal($dupDebitPaise),
            'duplicate_credit' => BankStatementParser::decimal($dupCreditPaise),
            'categories' => array_map(fn (array $c) => $c + [
                'debit' => BankStatementParser::decimal($c['debit_paise']),
                'credit' => BankStatementParser::decimal($c['credit_paise']),
            ], $activeCategories),
            'gst_itc' => [
                'itc_count' => $gstItcCount,
                'itc_amount' => BankStatementParser::decimal($gstItcPaise),
                'fee_count' => $feeBaseCount,
                'fee_amount' => BankStatementParser::decimal($feeBasePaise),
                'reversal_count' => $feeReversalCount,
                'reversal_amount' => BankStatementParser::decimal($feeReversalPaise),
                'net_expense' => BankStatementParser::decimal($feeBasePaise + $gstItcPaise - $feeReversalPaise),
            ],
            'bg_facilities' => array_values(array_slice(array_map(fn (array $f) => $f + [
                'debit' => BankStatementParser::decimal($f['debit_paise']),
                'reversal' => BankStatementParser::decimal($f['reversal_paise']),
            ], $bgFacilities), 0, 20)),
            'tax_subtypes' => array_values(array_map(fn (array $t) => $t + [
                'amount' => BankStatementParser::decimal($t['paise']),
            ], $taxSubtypes)),
            'bounces' => $bounces,
            'pool_accounts' => array_values(array_slice(array_map(fn (array $p) => $p + [
                'amount' => BankStatementParser::decimal($p['paise']),
            ], $poolAccounts), 0, 12)),
            'continuity' => [
                'prev' => $prevPeer ? $this->chainLink($prevPeer, $statement) : null,
                'next' => $nextPeer ? $this->chainLink($statement, $nextPeer) : null,
            ],
            'in_file_duplicate_rows' => $controls['in_file_duplicate_rows'] ?? [],
            'unexplained_balance_break_rows' => $sequenceOpening !== null ? [] : $controls['unexplained_balance_break_rows'] ?? ($controls['balance_break_rows'] ?? []),
            'spillover_dates' => $controls['spillover_dates'] ?? [],
        ];
    }

    /**
     * Verify multi-month statement continuity chains per (owner, bank, account).
     */
    public function accountContinuityChains(User $user): array
    {
        $statements = BankStatement::visible($user)
            ->where('status', '<>', 'superseded')
            ->orderBy('date_from')
            ->orderBy('id')
            ->get();

        $chains = [];
        foreach ($statements->groupBy(fn (BankStatement $s) => $this->accountKey($s->user_id, $s->bank_type, $s->account_number)) as $items) {
            $nodes = [];
            $prev = null;
            foreach ($items as $curr) {
                $link = $prev ? $this->chainLink($prev, $curr) : null;
                $nodes[] = [
                    'statement' => $curr,
                    'opening' => $curr->controls['derived_opening_balance'] ?? null,
                    'closing' => $curr->controls['closing_balance'] ?? null,
                    'in_file_dups' => count($curr->controls['in_file_duplicate_rows'] ?? []),
                    'unexplained_breaks' => count($curr->controls['unexplained_balance_break_rows'] ?? ($curr->controls['balance_break_rows'] ?? [])),
                    'prev_link' => $link,
                ];
                $prev = $curr;
            }
            $first = $items->first();
            $last = $items->last();
            $chains[] = [
                'bank_type' => $first->bank_type,
                'account_number' => $first->account_number,
                'user_id' => $first->user_id,
                'statement_count' => $items->count(),
                'latest_closing' => $last->controls['closing_balance'] ?? null,
                'latest_date' => $last->date_to->format('d M Y'),
                'nodes' => $nodes,
            ];
        }

        return $chains;
    }

    private function accountKey(int $owner, string $bank, string $account): string
    {
        $numbers = DirectBrsPaymentBridge::accountNumbersForBank($bank, $account);
        sort($numbers, SORT_STRING);

        return $owner.'|'.$bank.'|'.($numbers[0] ?? $account);
    }

    /** Only mutually unique clearances may reduce outstanding amounts in either report. */
    private function statementClearances(iterable $payments, iterable $lines, int $tolerance, ?BankStatement $statement = null): array
    {
        $index = $unique = $contested = [];
        foreach ($payments as $p) {
            if (!$p->debit_account_no || !$p->bank_type || !$p->expected_date || !$p->reference) {
                continue;
            }
            $key = $this->accountKey($p->user_id, $p->bank_type, $p->debit_account_no).'|'.$p->amount.'|';
            $reference = strtoupper(trim($p->reference));
            if (preg_match('/^(CMS|UTR|INFT|GIB|BIL)[ \/:#-]*([A-Z0-9]{5,35})$/D', $reference, $parts)) {
                $reference = $parts[1].':'.$parts[2];
            }
            $index[$key.$reference][$p->id] = $p;
        }
        if (!$index) {
            return [];
        }
        foreach ($lines as $line) {
            $stmt = $statement ?? $line->statement;
            if (!$stmt || !$line->value_date || in_array($line->status, ['duplicate', 'return_review', 'payment_status', 'ambiguous', 'review'], true)
                || in_array($line->source_row, $stmt->controls['balance_review_rows'] ?? [], true)) {
                continue;
            }
            $key = $this->accountKey($stmt->user_id, $stmt->bank_type, $stmt->account_number).'|'.$line->amount.'|';
            $eligible = [];
            foreach ($line->references ?? [] as $ref) {
                $value = strtoupper(trim((string) ($ref['value'] ?? '')));
                $type = $ref['type'] ?? '';
                if ($value === '' || $type === 'BANK_SERVICE') {
                    continue;
                }
                $keys = [$type.':'.$value, $value];
                if ($type === 'CMS' && strlen(ltrim($value, '0')) >= 5) {
                    $keys[] = ltrim($value, '0');
                }
                foreach ($keys as $refKey) {
                    foreach ($index[$key.$refKey] ?? [] as $p) {
                        if (abs($line->value_date->diffInDays($p->expected_date)) <= $tolerance) {
                            $eligible[$p->id] = $p;
                        }
                    }
                }
            }
            foreach ($eligible as $id => $p) {
                if (count($eligible) !== 1 || isset($unique[$id]) || !in_array($p->status, ['pending', 'unmatched'], true)) {
                    $contested[$id] = true;
                    continue;
                }
                $unique[$id] = $line;
            }
        }

        return array_diff_key($unique, $contested);
    }

    /**
     * Build Formal BRS Ageing + Advisory Statement Clearance Analytics for the ERP Cash Book screen.
     */
    public function erpCashBookAnalytics(User $user, int $tolerance = 3): array
    {
        $payments = ExpectedPayment::when(! $user->canViewAllData(), fn ($q) => $q->where('user_id', $user->id))
            ->select(['id', 'user_id', 'bank_type', 'debit_account_no', 'reference', 'amount', 'expected_date', 'status', 'beneficiary_name', 'erp_bank_name', 'job_code', 'bank_transaction_id'])
            ->get();

        $today = Carbon::today();
        $buckets = [
            '0_7' => ['label' => '0–7 days (Current)', 'count' => 0, 'paise' => 0],
            '8_30' => ['label' => '8–30 days', 'count' => 0, 'paise' => 0],
            '31_90' => ['label' => '31–90 days', 'count' => 0, 'paise' => 0],
            '90_plus' => ['label' => '90+ days (Stale / Escalate)', 'count' => 0, 'paise' => 0],
        ];
        $openPaise = 0;
        $openCount = 0;
        $matchedPaise = 0;
        $matchedCount = 0;

        $neededAccounts = [];
        foreach ($payments as $p) {
            $paise = BankStatementParser::paise($p->amount);
            if ($p->status === 'matched') {
                $matchedCount++;
                $matchedPaise += $paise;

                continue;
            }
            if (in_array($p->status, self::OPEN_ERP_STATUSES, true)) {
                $openCount++;
                $openPaise += $paise;
                $ageDays = max(0, (int) $p->expected_date->diffInDays($today, false));
                $bucketKey = match (true) {
                    $ageDays <= 7 => '0_7',
                    $ageDays <= 30 => '8_30',
                    $ageDays <= 90 => '31_90',
                    default => '90_plus',
                };
                $buckets[$bucketKey]['count']++;
                $buckets[$bucketKey]['paise'] += $paise;

                if ($p->debit_account_no) {
                    foreach (DirectBrsPaymentBridge::accountNumbersForBank((string) $p->bank_type, $p->debit_account_no) as $account) {
                        $neededAccounts[$account] = true;
                    }
                }
            }
        }

        $statementHints = [];
        $clearedInStmtOnlyPaise = 0;
        if ($neededAccounts) {
            $stmtLines = BankStatementLine::whereNull('duplicate_of_id')
                ->where('direction', 'DR')
                ->whereHas('statement', fn ($q) => $q
                    ->when(! $user->canViewAllData(), fn ($s) => $s->where('user_id', $user->id))
                    ->where('status', '<>', 'superseded')
                    ->whereIn('account_number', array_map('strval', array_keys($neededAccounts))))
                ->with('statement:id,user_id,bank_type,account_number,original_filename,controls')
                ->select(['id', 'bank_statement_id', 'source_row', 'value_date', 'amount', 'references', 'status'])
                ->lazyById(500);
            foreach ($this->statementClearances($payments, $stmtLines, $tolerance) as $id => $line) {
                $statementHints[$id] = [
                    'statement_id' => $line->bank_statement_id,
                    'line_id' => $line->id,
                    'source_row' => $line->source_row,
                    'value_date' => $line->value_date->format('d M Y'),
                    'statement_file' => $line->statement->original_filename,
                ];
                $clearedInStmtOnlyPaise += BankStatementParser::paise($line->amount);
            }
        }
        $clearedInStmtOnlyCount = count($statementHints);

        $chains = $this->accountContinuityChains($user);

        return [
            'ageing' => array_map(fn (array $b) => $b + ['amount' => BankStatementParser::decimal($b['paise'])], $buckets),
            'matched_count' => $matchedCount,
            'matched_amount' => BankStatementParser::decimal($matchedPaise),
            'open_count' => $openCount,
            'open_amount' => BankStatementParser::decimal($openPaise),
            'cleared_stmt_only_count' => $clearedInStmtOnlyCount,
            'cleared_stmt_only_amount' => BankStatementParser::decimal($clearedInStmtOnlyPaise),
            'truly_unpresented_count' => max(0, $openCount - $clearedInStmtOnlyCount),
            'truly_unpresented_amount' => BankStatementParser::decimal(max(0, $openPaise - $clearedInStmtOnlyPaise)),
            'statement_hints' => $statementHints,
            'chains' => $chains,
        ];
    }

    /**
     * System-calculated Formal Bank Reconciliation Statement (BRS) Proof & Audit Gate
     * connecting Bank Statement balances, GL/Treasury classifications, Bank Responses, and ERP Cash Book.
     */
    public function buildFormalBrsProof(BankStatement $statement, int $tolerance = 3): array
    {
        $analysis = $this->analyzeStatement($statement);
        $controls = $statement->controls ?? [];

        $openingStr = $analysis['sequence_opening'] ?? $controls['derived_opening_balance'] ?? null;
        $closingStr = $controls['closing_balance'] ?? null;
        $openingPaise = $openingStr !== null ? BankStatementParser::paise((string) $openingStr) : null;
        $closingPaise = $closingStr !== null ? BankStatementParser::paise((string) $closingStr) : null;
        $uniqueDrPaise = BankStatementParser::paise($analysis['unique_debit']);
        $uniqueCrPaise = BankStatementParser::paise($analysis['unique_credit']);
        $dupDrPaise = BankStatementParser::paise($analysis['duplicate_debit']);

        $arithmeticGapPaise = null;
        if ($openingPaise !== null && $closingPaise !== null) {
            $arithmeticGapPaise = $closingPaise - ($openingPaise + $uniqueCrPaise - $uniqueDrPaise);
        }

        // Line status aggregation (excluding duplicate postings)
        $lineStats = [
            'matched_vendor_dr_paise' => 0,
            'matched_vendor_dr_count' => 0,
            'unmatched_vendor_dr_paise' => 0,
            'unmatched_vendor_dr_count' => 0,
            'review_vendor_dr_paise' => 0,
            'review_vendor_dr_count' => 0,
        ];
        foreach ($statement->lines()->whereNull('duplicate_of_id')->where('direction', 'DR')->select(['status', 'amount', 'narration'])->cursor() as $l) {
            $p = BankStatementParser::paise($l->amount);
            $tax = StatementTaxonomy::classify($l->narration, 'DR');
            if (! in_array($tax['key'], ['vendor_cms', 'vendor_neft_rtgs', 'prepaid_imprest'], true)) {
                continue;
            }
            if (in_array($l->status, ['matched', 'invoice_missing'], true)) {
                $lineStats['matched_vendor_dr_count']++;
                $lineStats['matched_vendor_dr_paise'] += $p;
            } elseif (in_array($l->status, ['review', 'ambiguous', 'amount_mismatch', 'payment_status'], true)) {
                $lineStats['review_vendor_dr_count']++;
                $lineStats['review_vendor_dr_paise'] += $p;
            } else {
                $lineStats['unmatched_vendor_dr_count']++;
                $lineStats['unmatched_vendor_dr_paise'] += $p;
            }
        }

        $catByKey = collect($analysis['categories'])->keyBy('key');
        $sweepsPaise = (int) ($catByKey['treasury_sweep']['debit_paise'] ?? 0);
        $poolCrPaise = (int) ($catByKey['pool_transfer']['credit_paise'] ?? 0);
        $taxStatutoryPaise = (int) ($catByKey['tax_statutory']['debit_paise'] ?? 0);
        $chargesNetPaise = BankStatementParser::paise($analysis['gst_itc']['fee_amount'])
            + BankStatementParser::paise($analysis['gst_itc']['itc_amount'])
            - BankStatementParser::paise($analysis['gst_itc']['reversal_amount']);
        $bounceCrPaise = (int) ($catByKey['payment_bounce']['credit_paise'] ?? 0);
        $bounceDrPaise = (int) ($catByKey['payment_bounce']['debit_paise'] ?? 0);
        $collectionsCrPaise = (int) ($catByKey['collection_receipt']['credit_paise'] ?? 0)
            + (int) ($catByKey['fd_loan_facility']['credit_paise'] ?? 0);

        // Open ERP instructions for this owner & exact debit_account_no within statement period
        $erpMatchedPaise = 0;
        $erpUnpresentedPaise = 0;
        $erpUnpresentedCount = 0;
        $erpClearedStmtOnlyPaise = 0;
        $erpClearedStmtOnlyCount = 0;

        $erpRows = ExpectedPayment::where('user_id', $statement->user_id)
            ->where('bank_type', $statement->bank_type)
            ->whereIn('debit_account_no', DirectBrsPaymentBridge::accountNumbersForBank($statement->bank_type, $statement->account_number))
            ->whereDate('expected_date', '<=', $statement->date_to->toDateString())
            ->select(['id', 'user_id', 'bank_type', 'debit_account_no', 'reference', 'amount', 'expected_date', 'status'])
            ->get();

        $lines = $statement->lines()->whereNull('duplicate_of_id')->where('direction', 'DR')
            ->select(['id', 'source_row', 'status', 'value_date', 'amount', 'references'])->cursor();
        $clearances = $this->statementClearances($erpRows, $lines, $tolerance, $statement);

        foreach ($erpRows as $erp) {
            $p = BankStatementParser::paise($erp->amount);
            if ($erp->status === 'matched') {
                $erpMatchedPaise += $p;
                continue;
            }
            if (isset($clearances[$erp->id])) {
                $erpClearedStmtOnlyCount++;
                $erpClearedStmtOnlyPaise += $p;
            } else {
                $erpUnpresentedCount++;
                $erpUnpresentedPaise += $p;
            }
        }

        // Net Accounting Implied ERP Adjustment Bridge starting from Bank Closing Balance:
        // Implied Reconciled Book Balance = Bank Closing - Unpresented ERP Cheques + Bank Debits Awaiting ERP Booking - Direct Bank Credits Awaiting ERP Receipt
        $unbookedBankDebitsPaise = $chargesNetPaise + $taxStatutoryPaise + $sweepsPaise + $bounceDrPaise;
        $unbookedBankCreditsPaise = $poolCrPaise + $collectionsCrPaise + $bounceCrPaise;
        $impliedErpBookBalancePaise = $closingPaise !== null
            ? $closingPaise - $erpUnpresentedPaise + $unbookedBankDebitsPaise - $unbookedBankCreditsPaise
            : null;

        // Determine Automated System BRS Gate & Findings
        $findings = [];
        $gate = 'CERTIFIED_READY';
        $latestDirect = \App\Models\DirectBrsSession::where('user_id', $statement->user_id)
            ->where('bank_statement_id', $statement->id)->latest('id')->first();
        if (!$latestDirect || $latestDirect->status !== 'TALLIED'
            || ($latestDirect->summary['period_from'] ?? '') !== $statement->date_from->toDateString()
            || ($latestDirect->summary['period_to'] ?? '') !== $statement->date_to->toDateString()
            || !hash_equals($latestDirect->summary['approval_state_hash'] ?? '', app(BrsApprovalEvidence::class)->states($latestDirect))
            || !hash_equals($latestDirect->summary['approval_source_hash'] ?? '', app(BrsApprovalEvidence::class)->sources($latestDirect->cashBook, $statement))) {
            $gate = 'EXCEPTION_REVIEW';
            $findings[] = 'Certification withheld. A current, fully balanced two-book run covering this statement is required.';
        }
        if ($analysis['sequence_opening'] !== null) {
            $gate = 'EXCEPTION_REVIEW';
            $findings[] = 'Bank sequence verifies all running balances. Legacy file order differs. Review the recalculated opening before certification.';
        }
        if (!$erpRows->contains(fn ($r) => $r->expected_date->toDateString() >= $statement->date_from->toDateString())) {
            $gate = 'CRITICAL_BREAK';
            $findings[] = 'No ERP payment register for this bank, account and period. Certification withheld.';
        }

        if (! empty($analysis['continuity']['prev']) && $analysis['continuity']['prev']['status'] === 'gap') {
            $gate = 'CRITICAL_BREAK';
            $findings[] = 'Continuity gap vs previous available statement: diff ₹'.\App\Support\Money::format($analysis['continuity']['prev']['difference'] ?? '0.00');
        }
        if (count($analysis['unexplained_balance_break_rows']) > 0) {
            $gate = 'CRITICAL_BREAK';
            $findings[] = count($analysis['unexplained_balance_break_rows']).' unexplained running-balance break(s) at rows '.implode(', ', array_slice($analysis['unexplained_balance_break_rows'], 0, 10));
        }
        if ($closingPaise === null) {
            $gate = 'CRITICAL_BREAK';
            $findings[] = 'Closing available balance is missing from statement.';
        }
        if (count($analysis['in_file_duplicate_rows']) > 0) {
            $findings[] = count($analysis['in_file_duplicate_rows']).' bank-portal duplicate row(s) neutralized (₹'.\App\Support\Money::format($analysis['duplicate_debit']).' DR backed out).';
            if ($gate === 'CERTIFIED_READY') {
                $gate = 'EXCEPTION_REVIEW';
            }
        }
        if (count($analysis['bounces']) > 0) {
            $findings[] = count($analysis['bounces']).' genuine payment bounce/reversal item(s) requiring ERP credit note / re-issue.';
            if ($gate === 'CERTIFIED_READY') {
                $gate = 'EXCEPTION_REVIEW';
            }
        }
        if ($lineStats['review_vendor_dr_count'] > 0 || $lineStats['unmatched_vendor_dr_count'] > 0) {
            $findings[] = ($lineStats['unmatched_vendor_dr_count'] + $lineStats['review_vendor_dr_count']).' outgoing vendor/imprest debit(s) still awaiting response match or Finance review (₹'.\App\Support\Money::format(BankStatementParser::decimal($lineStats['unmatched_vendor_dr_paise'] + $lineStats['review_vendor_dr_paise'])).').';
            if ($gate === 'CERTIFIED_READY') {
                $gate = 'EXCEPTION_REVIEW';
            }
        }
        if ($erpUnpresentedCount > 0) {
            if ($gate === 'CERTIFIED_READY') $gate = 'EXCEPTION_REVIEW';
            $findings[] = $erpUnpresentedCount.' open ERP cheque/payment instruction(s) unpresented in bank (₹'.\App\Support\Money::format(BankStatementParser::decimal($erpUnpresentedPaise)).').';
        }
        if (! $findings) {
            $findings[] = 'Zero balance breaks, exact continuity chain, 0 bounces, and 100% vendor debits reconciled.';
        }

        $schedule = [
            ['section' => 'A. Bank Statement Anchor', 'particulars' => 'Derived Opening Balance (First entry adjusted)', 'amount' => $openingStr ?? '0.00'],
            ['section' => 'A. Bank Statement Anchor', 'particulars' => 'Add: Unique Credits in Statement', 'amount' => $analysis['unique_credit']],
            ['section' => 'A. Bank Statement Anchor', 'particulars' => 'Less: Unique Debits in Statement (net of '.count($analysis['in_file_duplicate_rows']).' portal duplicate(s))', 'amount' => '-'.$analysis['unique_debit']],
            ['section' => 'A. Bank Statement Anchor', 'particulars' => 'Raw Bank Portal Duplicate Debits Neutralized (Excluded from BRS)', 'amount' => BankStatementParser::decimal($dupDrPaise)],
            ['section' => 'A. Bank Statement Anchor', 'particulars' => 'Closing Balance as per Bank Statement', 'amount' => $closingStr ?? '0.00'],
            ['section' => 'A. Bank Statement Anchor', 'particulars' => 'Statement Internal Arithmetic Gap (Omitted rows between balance breaks)', 'amount' => $arithmeticGapPaise !== null ? BankStatementParser::decimal($arithmeticGapPaise) : '0.00'],
            ['section' => 'B. Vendor / ERP Reconciliation', 'particulars' => 'Bank Vendor / Imprest Debits Matched (Response + Statement Verified)', 'amount' => BankStatementParser::decimal($lineStats['matched_vendor_dr_paise'])],
            ['section' => 'B. Vendor / ERP Reconciliation', 'particulars' => 'Bank Vendor / Imprest Debits Requiring Review or Bank Response Match', 'amount' => BankStatementParser::decimal($lineStats['review_vendor_dr_paise'] + $lineStats['unmatched_vendor_dr_paise'])],
            ['section' => 'B. Vendor / ERP Reconciliation', 'particulars' => 'Less: Open ERP Cash-Book Cheques/UTRs Unpresented in Bank', 'amount' => '-'.BankStatementParser::decimal($erpUnpresentedPaise)],
            ['section' => 'B. Vendor / ERP Reconciliation', 'particulars' => 'Memo: ERP Open Instructions Already Cleared in Statement (Awaiting H2H Response)', 'amount' => BankStatementParser::decimal($erpClearedStmtOnlyPaise)],
            ['section' => 'C. Unbooked Bank & Treasury Entries', 'particulars' => 'Add back: Net Bank Charges, BG/LC Commissions & Recoverable Input GST ITC', 'amount' => BankStatementParser::decimal($chargesNetPaise)],
            ['section' => 'C. Unbooked Bank & Treasury Entries', 'particulars' => 'Add back: Statutory Challans Paid in Bank (DTAX/GST/EPFO/GRIPS)', 'amount' => BankStatementParser::decimal($taxStatutoryPaise)],
            ['section' => 'C. Unbooked Bank & Treasury Entries', 'particulars' => 'Add back: EOD Cash Pool Sweeps (REVERSAL OF SI)', 'amount' => BankStatementParser::decimal($sweepsPaise)],
            ['section' => 'C. Unbooked Bank & Treasury Entries', 'particulars' => 'Less: Zonal Pool Credits, UPI/Collections & Bounced Return Credits', 'amount' => '-'.BankStatementParser::decimal($unbookedBankCreditsPaise)],
            ['section' => 'D. System BRS Calculated Proof', 'particulars' => 'Implied Reconciled ERP Book Balance (Bank Closing + Unbooked Debits - Unbooked Credits - Unpresented)', 'amount' => $impliedErpBookBalancePaise !== null ? BankStatementParser::decimal($impliedErpBookBalancePaise) : '0.00'],
        ];

        return [
            'gate' => $gate,
            'findings' => $findings,
            'schedule' => $schedule,
            'bank_closing' => $closingStr,
            'implied_erp_book_balance' => $impliedErpBookBalancePaise !== null ? BankStatementParser::decimal($impliedErpBookBalancePaise) : null,
            'arithmetic_gap' => $arithmeticGapPaise !== null ? BankStatementParser::decimal($arithmeticGapPaise) : null,
            'erp_unpresented_count' => $erpUnpresentedCount,
            'erp_unpresented_amount' => BankStatementParser::decimal($erpUnpresentedPaise),
            'erp_cleared_stmt_only_count' => $erpClearedStmtOnlyCount,
            'erp_cleared_stmt_only_amount' => BankStatementParser::decimal($erpClearedStmtOnlyPaise),
            'unmatched_vendor_dr_count' => $lineStats['unmatched_vendor_dr_count'] + $lineStats['review_vendor_dr_count'],
            'unmatched_vendor_dr_amount' => BankStatementParser::decimal($lineStats['unmatched_vendor_dr_paise'] + $lineStats['review_vendor_dr_paise']),
            'charges_net_amount' => BankStatementParser::decimal($chargesNetPaise),
            'gst_itc_amount' => $analysis['gst_itc']['itc_amount'],
            'bounce_count' => count($analysis['bounces']),
            'duplicate_debit' => $analysis['duplicate_debit'],
        ];
    }

    /** Write Formal BRS Proof CSV to an outbox directory for scheduled / unattended drops. */
    public function writeOutboxBrsPack(BankStatement $statement, string $outDir, int $tolerance = 3): array
    {
        if (! is_dir($outDir)) {
            @mkdir($outDir, 0755, true);
        }
        $proof = $this->buildFormalBrsProof($statement, $tolerance);
        $tag = preg_replace('/[^A-Za-z0-9_-]/', '', $statement->bank_type.'-'.$statement->account_number.'-'.$statement->date_to->format('Ymd').'-id'.$statement->id);

        $proofPath = rtrim($outDir, '\\/').DIRECTORY_SEPARATOR.'brs-proof-'.$tag.'.csv';
        $handle = fopen($proofPath, 'wb');
        if ($handle === false) {
            throw new \RuntimeException('Unable to write BRS outbox file: '.$proofPath);
        }
        try {
            fwrite($handle, "\xEF\xBB\xBF");
            \App\Support\SafeCsv::write($handle, ['Section', 'Particulars', 'Amount (INR)', 'Account', 'Period', 'Auto-BRS Gate']);
            foreach ($proof['schedule'] as $row) {
                \App\Support\SafeCsv::write($handle, [
                    $row['section'],
                    $row['particulars'],
                    $row['amount'],
                    $statement->account_number,
                    $statement->date_from->toDateString().' to '.$statement->date_to->toDateString(),
                    $proof['gate'],
                ]);
            }
            foreach ($proof['findings'] as $idx => $finding) {
                \App\Support\SafeCsv::write($handle, [
                    'E. Audit Control Finding',
                    'Finding #'.($idx + 1).': '.$finding,
                    '',
                    $statement->account_number,
                    $statement->date_from->toDateString().' to '.$statement->date_to->toDateString(),
                    $proof['gate'],
                ]);
            }
        } finally {
            fclose($handle);
        }

        return ['path' => $proofPath, 'proof' => $proof];
    }

    private function chainLink(BankStatement $prev, BankStatement $curr): array
    {
        $prevClose = $prev->controls['closing_balance'] ?? null;
        $currOpen = $curr->controls['derived_opening_balance'] ?? null;
        $diff = null;
        $status = 'unknown';

        $samePeriod = $prev->date_from && $curr->date_from && $prev->date_to && $curr->date_to
            && $prev->date_from->equalTo($curr->date_from)
            && $prev->date_to->equalTo($curr->date_to);

        $overlapDays = 0;
        if ($prev->date_to->gte($curr->date_from)) {
            $overlapDays = (int) $curr->date_from->diffInDays($prev->date_to) + 1;
        }

        if ($samePeriod) {
            $prevOpen = $prev->controls['derived_opening_balance'] ?? null;
            $currClose = $curr->controls['closing_balance'] ?? null;
            $identicalTotals = $prevOpen !== null && $currOpen !== null
                && $prevClose !== null && $currClose !== null
                && BankStatementParser::paise((string) $prevOpen) === BankStatementParser::paise((string) $currOpen)
                && BankStatementParser::paise((string) $prevClose) === BankStatementParser::paise((string) $currClose)
                && BankStatementParser::paise((string) ($prev->debit_total ?? '0.00')) === BankStatementParser::paise((string) ($curr->debit_total ?? '0.00'))
                && BankStatementParser::paise((string) ($prev->credit_total ?? '0.00')) === BankStatementParser::paise((string) ($curr->credit_total ?? '0.00'))
                && (int) $prev->row_count === (int) $curr->row_count;

            return [
                'prev_id' => $prev->id,
                'prev_name' => $prev->original_filename,
                'curr_id' => $curr->id,
                'curr_name' => $curr->original_filename,
                'prev_closing' => $prevClose,
                'curr_opening' => $currOpen,
                'difference' => null,
                'status' => $identicalTotals ? 'duplicate' : 'same_period_conflict',
                'overlap_days' => $overlapDays,
            ];
        }

        if ($prevClose !== null && $currOpen !== null) {
            $diffPaise = BankStatementParser::paise((string) $currOpen) - BankStatementParser::paise((string) $prevClose);
            $diff = BankStatementParser::decimal($diffPaise);
            $status = $diffPaise === 0 ? 'exact' : 'gap';
        }

        return [
            'prev_id' => $prev->id,
            'prev_name' => $prev->original_filename,
            'curr_id' => $curr->id,
            'curr_name' => $curr->original_filename,
            'prev_closing' => $prevClose,
            'curr_opening' => $currOpen,
            'difference' => $diff,
            'status' => $status,
            'overlap_days' => $overlapDays,
        ];
    }
}
