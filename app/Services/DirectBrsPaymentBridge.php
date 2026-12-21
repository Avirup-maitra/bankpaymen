<?php

namespace App\Services;

use App\Models\BankStatement;
use App\Models\BankTransaction;
use Illuminate\Support\Collection;

/**
 * Links ERP Cash Book entries (by Invoice ID, Check/Batch transaction_id, Date, Amount,
 * and Supplier Name) to H2H ICICI/SBI Bank Response records (BankTransaction), exposing
 * the Bank UTR/CMS references needed for automatic 3-way BRS matching against the statement.
 */
class DirectBrsPaymentBridge
{
    public function build(BankStatement $statement, Collection $entries, int $tolerance, ?Collection $stmtLines = null): array
    {
        $wanted = [];
        foreach ($entries as $entry) {
            foreach ([$entry->invoice_num, $entry->reference] as $value) {
                $clean = trim((string) $value);
                if ($clean !== '') {
                    $wanted[$clean] = true;
                }
            }
        }
        $settlementRefs = [];
        if ($stmtLines) {
            foreach ($stmtLines as $sl) {
                // Settlement lines can contradict a rejected response too; indexing
                // only return narrations misses that negative proof.
                if ($sl->references) {
                    foreach ($sl->references ?? [] as $ref) {
                        $type = strtoupper(trim((string) ($ref['type'] ?? '')));
                        $val = trim((string) ($ref['value'] ?? ''));
                        if ($val !== '' && in_array($type, ['UTR', 'CMS', 'INFT', 'GIB', 'BIL', 'INB', 'CHECK'], true)) {
                            $settlementRefs[$type.':'.$val] = true;
                        }
                    }
                }
            }
        }
        $accountNumbers = $this->accountNumbersForQuery($statement);
        if (! $accountNumbers) {
            return ['entries' => [], 'failed_by_ref' => [], 'corroborations' => [], 'response_records' => 0, 'linked_erp_rows' => 0];
        }
        foreach ($accountNumbers as $acctNo) {
            app(BrsResponseReferenceIndex::class)->pending($acctNo);
        }
        $owner = \App\Models\User::find($statement->user_id);
        $shareH2hFiles = (bool) $owner?->canViewAllData();
        $fileScope = static function ($q) use ($statement, $shareH2hFiles): void {
            if (! $shareH2hFiles) {
                $q->where('created_by', $statement->user_id);
            }
            $q->where('bank_type', $statement->bank_type)
                ->where(fn ($sq) => $sq->whereNull('source_type')->orWhere('source_type', '<>', 'DEMO'));
        };

        $history = [];
        $linkedRows = [];
        // Run per-column indexed queries (debit_account_no, col) so production MySQL uses B-tree range scans across large H2H archives.
        foreach (['invoice_id', 'transaction_id', 'instrument_no', 'payment_ref_no', 'customer_ref_no'] as $col) {
            foreach (array_chunk(array_keys($wanted), 250) as $keys) {
                BankTransaction::whereIn('debit_account_no', $accountNumbers)
                    ->whereHas('file', $fileScope)
                    ->whereIn($col, $keys)
                    ->select('bank_transactions.*')->selectRaw(PaymentReport::outcomeSql().' as outcome')
                    ->chunkById(500, function ($rows) use (&$history, &$linkedRows, $statement) {
                        foreach ($rows as $payment) {
                            $identity = $payment->payment_identity ?: PaymentHistory::identity($payment, $statement->bank_type) ?: 'row:'.$payment->id;
                            if ($payment->payment_identity) {
                                $linkedRows[$payment->id] = $payment;
                            }
                            if (! isset($history[$identity]) || $history[$identity]->id < $payment->id) {
                                $history[$identity] = $payment;
                            }
                        }
                    });
            }
        }
        if ($settlementRefs) {
            foreach (array_chunk(array_keys($settlementRefs), 200) as $bKeys) {
                BankTransaction::whereIn('debit_account_no', $accountNumbers)
                    ->whereHas('file', $fileScope)
                    ->whereIn('id', \Illuminate\Support\Facades\DB::table('bank_transaction_references')
                        ->select('bank_transaction_id')->whereIn('account_number', $accountNumbers)
                        ->whereIn('reference_key', $bKeys))
                    ->select('bank_transactions.*')->selectRaw(PaymentReport::outcomeSql().' as outcome')
                    ->chunkById(200, function ($rows) use (&$history, &$linkedRows, $statement) {
                        foreach ($rows as $payment) {
                            $identity = $payment->payment_identity ?: PaymentHistory::identity($payment, $statement->bank_type) ?: 'row:'.$payment->id;
                            if ($payment->payment_identity) {
                                $linkedRows[$payment->id] = $payment;
                            }
                            if (! isset($history[$identity]) || $history[$identity]->id < $payment->id) {
                                $history[$identity] = $payment;
                            }
                        }
                    });
            }
        }
        // A later correction/rejection may change invoice/check fields. Fetch it by payment identity
        // before filtering by date or success, so an older successful response cannot survive it.
        $settlements = [];
        $identities = array_values(array_filter(array_map(fn ($p) => $p->payment_identity, $history)));
        foreach (array_chunk(array_unique($identities), 500) as $keys) {
            BankTransaction::whereIn('debit_account_no', $accountNumbers)->whereIn('payment_identity', $keys)
                ->whereHas('file', $fileScope)
                ->select('bank_transactions.*')->selectRaw(PaymentReport::outcomeSql().' as outcome')
                ->chunkById(500, function ($rows) use (&$history, &$settlements) {
                    foreach ($rows as $payment) {
                        if ($payment->distinct_settlement) {
                            $settlements[$payment->id] = $payment;
                        }
                        if ($payment->id > $history[$payment->payment_identity]->id) {
                            $history[$payment->payment_identity] = $payment;
                        }
                    }
                });
        }

        // A failed correction may replace every searchable field as well as its
        // clearing date. Keep the earlier keys as negative evidence only. The
        // decision and audit ID always belong to the latest response.
        $superseded = [];
        foreach ($linkedRows as $id => $original) {
            $latest = $history[$original->payment_identity] ?? null;
            if ($latest && $latest->id > $id && $latest->outcome !== 'paid') {
                $superseded[$id] = $latest;
            } else {
                unset($linkedRows[$id]);
            }
        }
        // Only expand the newest file. A later unpaid correction suppresses all siblings.
        foreach ($settlements as $payment) {
            $latest = $history[$payment->payment_identity];
            if ($latest->outcome === 'paid' && PaymentHistory::siblings($payment, $latest)) {
                $history['row:'.$payment->id] = $payment;
            }
        }
        $byInvoice = $byCheck = $failedByRef = [];
        foreach (array_merge(array_values($history), array_values($linkedRows)) as $payment) {
            $decision = $superseded[$payment->id] ?? $payment;
            if ($payment->invoice_id) {
                $byInvoice[$this->key($payment->invoice_id)][$payment->id] = $payment;
            }
            foreach (['transaction_id', 'instrument_no', 'payment_ref_no', 'customer_ref_no'] as $field) {
                if ($payment->$field) {
                    $byCheck[$this->key($payment->$field)][$payment->id] = $payment;
                }
            }
            if ($decision->outcome !== 'paid') {
                foreach (StatementReferences::paymentLookups($payment) as $refKey => $meta) {
                    if (str_starts_with($refKey, 'REF:') || str_starts_with($refKey, 'CMS_PAD:')) {
                        continue;
                    }
                    $failedByRef[$refKey][$payment->id] = [
                        'payment_id' => $decision->id,
                        'reference_source_id' => $payment->id,
                        'invoice_id' => $payment->invoice_id,
                        'beneficiary_name' => $payment->beneficiary_name,
                        'outcome' => $decision->outcome,
                        'amount' => $payment->amount,
                        'date' => ($payment->liquidation_date ?? $payment->transaction_date)?->toDateString(),
                    ];
                }
            }
        }

        $result = $unpaidEntries = [];
        foreach ($entries as $entry) {
            if ($entry->bank_direction !== 'DR') {
                continue;
            }
            $invoiceKey = $this->key($entry->invoice_num);
            $checkKey = $this->key($entry->reference);
            $invBucket = $invoiceKey !== '' ? ($byInvoice[$invoiceKey] ?? []) : [];
            $chkBucket = $checkKey !== '' ? ($byCheck[$checkKey] ?? []) : [];
            // Allow realistic multi-employee/vendor batches up to 500 rows; never let large batch size block an exact invoice match.
            $usableInv = ($invoiceKey !== '' && count($invBucket) <= 50) ? $invBucket : [];
            $usableChk = ($checkKey !== '' && count($chkBucket) <= 500) ? $chkBucket : [];
            $candidates = $usableInv + $usableChk;
            if (! $candidates) {
                continue;
            }

            $eligibleExactInv = [];
            $eligibleCheckBen = [];
            $unpaidConflict = false;

            foreach ($candidates as $payment) {
                $date = $payment->liquidation_date ?? $payment->transaction_date;
                $amountDifference = abs(BankStatementParser::paise($payment->amount) - BankStatementParser::paise($entry->amount));
                if ($amountDifference > BrsAmountTolerance::limit() || ! $date || abs($date->copy()->startOfDay()->diffInDays($entry->entry_date)) > max($tolerance, 15)) {
                    continue;
                }
                $invMatches = $invoiceKey !== '' && $payment->invoice_id && $this->key($payment->invoice_id) === $invoiceKey;
                $benVerified = $this->beneficiaryMatches((string) $entry->vendor_name, (string) $payment->beneficiary_name, (string) $entry->invoice_num, false);

                $decision = $superseded[$payment->id] ?? $payment;
                if ($decision->outcome !== 'paid') {
                    if ($invMatches || ($checkKey !== '' && $benVerified)) {
                        $unpaidConflict = true;
                        $unpaidEntries[$entry->id][] = ['payment_id' => $decision->id, 'reference_source_id' => $payment->id, 'invoice_id' => $payment->invoice_id,
                            'outcome' => $decision->outcome, 'amount' => $payment->amount, 'date' => $date->toDateString(),
                            'link' => $invMatches ? 'invoice_id' : 'check_and_beneficiary'];
                    }
                    continue;
                }
                // Rounding can broaden the rejection guard, never invent paid settlement proof.
                if ($amountDifference !== 0 || abs($date->copy()->startOfDay()->diffInDays($entry->entry_date)) > $tolerance) continue;

                $typed = [];
                foreach (StatementReferences::paymentLookups($payment) as $key => $metadata) {
                    if (! str_starts_with($key, 'REF:') && ! str_starts_with($key, 'CMS_PAD:') && $metadata['type'] !== 'untyped') {
                        $typed['TYPED:'.$key] = $metadata;
                    } elseif (str_starts_with($key, 'REF:')) {
                        $typed['RAW:'.substr($key, 4)] = $metadata;
                    } elseif (str_starts_with($key, 'CMS_PAD:')) {
                        $typed['PAD:'.substr($key, 8)] = $metadata;
                    }
                }
                if (! $typed) {
                    continue;
                }

                $payload = [
                    'payment_id' => $payment->id,
                    'bank_file_id' => $payment->bank_file_id,
                    'source_row' => $payment->row_number,
                    'erp_reference' => $entry->reference,
                    'transaction_id' => $payment->transaction_id,
                    'instrument_no' => $payment->instrument_no,
                    'amount' => $payment->amount,
                    'outcome' => $payment->outcome,
                    'invoice_id' => $payment->invoice_id,
                    'beneficiary_name' => $payment->beneficiary_name,
                    'date' => $date->toDateString(),
                    'keys' => $typed,
                    'invoice_verified' => $invMatches,
                    'beneficiary_verified' => $benVerified,
                    'link' => $invMatches ? 'invoice_id' : ($benVerified ? 'check_and_beneficiary' : 'check_reference'),
                ];

                if ($invMatches) {
                    $eligibleExactInv[$payment->id] = $payload;
                } elseif ($checkKey !== '' && ($payment->invoice_id === null || $payment->invoice_id === '' || $benVerified)) {
                    // Only bridge across differing voucher vs invoice IDs when supplier name also agrees (or response lacks invoice_id)
                    if ($benVerified) {
                        $eligibleCheckBen[$payment->id] = $payload;
                    }
                }
            }

            if ($unpaidConflict) {
                continue;
            }
            if (count($eligibleExactInv) === 1) {
                $result[$entry->id] = reset($eligibleExactInv);
            } elseif (count($eligibleExactInv) === 0 && count($eligibleCheckBen) === 1) {
                $result[$entry->id] = reset($eligibleCheckBen);
            }
        }

        // Secondary H2H corroboration for voucher/GL references (e.g. 60878...) that omit H2H tx_id/invoice_id:
        // stays strictly in 'corroborations' (review-only), never used for automatic matching.
        $corroborations = [];
        $unlinkedDr = $entries->filter(fn ($e) => $e->bank_direction === 'DR' && ! isset($result[$e->id]));
        $neededAmounts = $unlinkedDr->pluck('amount')->unique()->values()->all();
        if ($neededAmounts) {
            $corrWindow = max($tolerance, 15);
            $byAmt = [];
            $limit = BrsAmountTolerance::limit();
            foreach (array_chunk($neededAmounts, 50) as $amtChunk) {
                BankTransaction::whereIn('debit_account_no', $accountNumbers)
                    ->where(function ($q) use ($amtChunk, $limit) {
                        foreach ($amtChunk as $amount) {
                            $p = BankStatementParser::paise($amount);
                            $q->orWhereBetween('amount', [BankStatementParser::decimal(max(0, $p - $limit)), BankStatementParser::decimal($p + $limit)]);
                        }
                    })
                    ->whereHas('file', $fileScope)
                    ->select('bank_transactions.*')->selectRaw(PaymentReport::outcomeSql().' as outcome')
                    ->chunkById(500, function ($rows) use (&$byAmt) {
                        foreach ($rows as $payment) {
                            $idKey = $payment->payment_identity ?: 'row:'.$payment->id;
                            $byAmt[$payment->amount][$idKey] = $payment;
                        }
                    });
            }
            $corrIdentities = [];
            foreach ($byAmt as $rows) {
                foreach ($rows as $payment) {
                    if ($payment->payment_identity) {
                        $corrIdentities[$payment->payment_identity] = $payment;
                    }
                }
            }
            $settlements = [];
            foreach (array_chunk(array_keys($corrIdentities), 500) as $idKeys) {
                BankTransaction::whereIn('debit_account_no', $accountNumbers)
                    ->whereIn('payment_identity', $idKeys)
                    ->whereHas('file', $fileScope)
                    ->select('bank_transactions.*')->selectRaw(PaymentReport::outcomeSql().' as outcome')
                    ->chunkById(500, function ($rows) use (&$byAmt, &$corrIdentities, &$settlements) {
                        foreach ($rows as $latest) {
                            if ($latest->distinct_settlement) {
                                $settlements[$latest->id] = $latest;
                            }
                            $prev = $corrIdentities[$latest->payment_identity] ?? null;
                            if ($prev && $latest->id > $prev->id) {
                                unset($byAmt[$prev->amount][$latest->payment_identity]);
                                $corrIdentities[$latest->payment_identity] = $latest;
                                $byAmt[$latest->amount][$latest->payment_identity] = $latest;
                            }
                        }
                    });
            }
            foreach ($settlements as $payment) {
                $latest = $corrIdentities[$payment->payment_identity];
                if ($latest->outcome === 'paid' && PaymentHistory::siblings($payment, $latest)) {
                    $byAmt[$payment->amount]['row:'.$payment->id] = $payment;
                }
            }
            $amountBuckets = [];
            foreach ($byAmt as $amount => $rows) foreach ($rows as $payment) {
                $amountBuckets[intdiv(BankStatementParser::paise((string) $amount), 100)][$payment->id] = $payment;
            }
            foreach ($unlinkedDr as $entry) {
                $paise = BankStatementParser::paise($entry->amount);
                $bucket = intdiv($paise, 100);
                $pool = ($amountBuckets[$bucket - 1] ?? []) + ($amountBuckets[$bucket] ?? []) + ($amountBuckets[$bucket + 1] ?? []);
                $pool = array_values(array_filter($pool, fn ($p) => abs(BankStatementParser::paise($p->amount) - $paise) <= $limit));
                if (! $pool || count($pool) > 500) {
                    continue;
                }
                $matches = [];
                $unpaidCorroboration = false;
                foreach ($pool as $payment) {
                    $date = $payment->liquidation_date ?? $payment->transaction_date;
                    if (! $date || abs($date->copy()->startOfDay()->diffInDays($entry->entry_date)) > $corrWindow) {
                        continue;
                    }
                    if ($this->beneficiaryMatches((string) $entry->vendor_name, (string) $payment->beneficiary_name, (string) $entry->invoice_num, true)) {
                        if ($payment->outcome !== 'paid') {
                            $unpaidCorroboration = true;
                            if (IciciReconciliationRules::party((string) $entry->vendor_name) === IciciReconciliationRules::party((string) $payment->beneficiary_name)) {
                                $unpaidEntries[$entry->id][] = ['payment_id' => $payment->id, 'invoice_id' => $payment->invoice_id,
                                    'outcome' => $payment->outcome, 'amount' => $payment->amount, 'date' => $date->toDateString(),
                                    'link' => 'amount_date_exact_beneficiary'];
                            }
                            continue;
                        }
                        if (BankStatementParser::paise((string) $payment->amount) !== BankStatementParser::paise((string) $entry->amount)
                            || abs($date->copy()->startOfDay()->diffInDays($entry->entry_date)) > max(7, $tolerance)) {
                            continue;
                        }
                        $matches[$payment->id] = [
                            'payment_id' => $payment->id,
                            'invoice_id' => $payment->invoice_id,
                            'beneficiary_name' => $payment->beneficiary_name,
                            'date' => $date->toDateString(),
                            'keys' => [],
                            'invoice_verified' => false,
                            'beneficiary_verified' => true,
                            'link' => 'amount_date_beneficiary',
                        ];
                    }
                }
                if (! $unpaidCorroboration && count($matches) === 1) {
                    $corroborations[$entry->id] = reset($matches);
                }
            }
        }

        return [
            'entries' => $result,
            'corroborations' => $corroborations,
            'failed_by_ref' => $failedByRef,
            'unpaid_entries' => $unpaidEntries,
            'response_records' => count($history),
            'linked_erp_rows' => count($result),
            'corroborated_erp_rows' => count($corroborations),
        ];
    }

    private function beneficiaryMatches(string $erpVendor, string $h2hBeneficiary, string $erpInvoice = '', bool $allowFuzzy = false): bool
    {
        $cleanName = static function (string $value): string {
            $s = strtoupper(trim($value));
            $s = preg_replace('/\([^)]*PAN\s+NO[^)]*(?:\)|$)/i', '', $s);
            $s = preg_replace('/^\d{4,8}\s*-\s*/', '', trim((string) $s));
            $s = preg_replace('/^M\s*\/\s*S\.?\s+/', '', trim((string) $s));

            return trim((string) $s);
        };
        $cleanA = $cleanName($erpVendor);
        $cleanB = $cleanName($h2hBeneficiary);
        if (str_starts_with(strtoupper(trim($erpInvoice)), 'BALMER/') && str_contains($cleanB, 'BALMER LAWRIE')) {
            return true;
        }
        $a = preg_replace('/\bP\s*\.\s*(?=LTD\b|LIMITED\b)/', 'PVT ', preg_replace('/[^A-Z0-9.\s]/', ' ', $cleanA));
        $b = preg_replace('/\bP\s*\.\s*(?=LTD\b|LIMITED\b)/', 'PVT ', preg_replace('/[^A-Z0-9.\s]/', ' ', $cleanB));
        $a = preg_replace('/[^A-Z0-9\s]/', ' ', (string) $a);
        $b = preg_replace('/[^A-Z0-9\s]/', ' ', (string) $b);
        if (trim($a) === '' || trim($b) === '') {
            return false;
        }
        $normA = str_replace(' ', '', $a);
        $normB = str_replace(' ', '', $b);
        if (preg_match('/^\d{4,8}[-\s]+(.+)$/', strtoupper($a), $empMatch)) {
            $empRest = strtoupper(trim($empMatch[1]));
            $empTokens = preg_split('/[^A-Z]+/', $empRest, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (count($empTokens) >= 2) {
                $first = $empTokens[0];
                $last = end($empTokens);
                $middle = count($empTokens) > 2 ? implode('', array_slice($empTokens, 1, -1)) : '';
                $empNorms = array_unique(array_filter([
                    $first.$middle.$last,
                    $first.$last,
                    $first.str_replace(['KUMAR', 'CHANDRA'], ['KR', 'CH'], $middle).$last,
                    $first.str_replace(['KR', 'CH'], ['KUMAR', 'CHANDRA'], $middle).$last,
                ]));
                $bClean = strtoupper(preg_replace('/[^A-Z]/', '', $b));
                if (strlen($bClean) >= 6 && in_array($bClean, $empNorms, true)) {
                    return true;
                }
            }
        }
        if (strlen($normA) >= 8 && str_contains($normB, $normA)) {
            return true;
        }
        if ($normA === $normB || (strlen($normA) >= 6 && str_contains($normB, $normA)) || (strlen($normB) >= 6 && str_contains($normA, $normB))) {
            return true;
        }
        $ignore = ['LIMITED', 'PRIVATE', 'INDIA', 'COMPANY', 'CORP', 'PVT', 'LTD', 'THE', 'CMD', 'SRI', 'SHRI', 'MRS'];
        $tokensA = array_values(array_filter(preg_split('/\s+/', trim($a)) ?: [], fn ($t) => strlen($t) >= 3 && ! in_array($t, $ignore, true) && ! ctype_digit($t)));
        $tokensB = array_values(array_filter(preg_split('/\s+/', trim($b)) ?: [], fn ($t) => strlen($t) >= 3 && ! in_array($t, $ignore, true) && ! ctype_digit($t)));
        if (count($tokensA) >= 2 && strlen($tokensA[0]) >= 4 && str_contains($normB, $tokensA[0])) {
            $lastA = $tokensA[count($tokensA) - 1];
            $prefixA = strlen($lastA) >= 5 ? substr($lastA, 0, 4) : $lastA;
            if (strlen($prefixA) >= 3 && str_contains($normB, $prefixA)) {
                return true;
            }
        }
        if ($allowFuzzy) {
            if (count($tokensA) >= 2 && DirectBrsReconciliationService::phoneticTokensMatch($tokensA, $normB)) {
                return true;
            }
            foreach ($tokensA as $token) {
                if (strlen($token) >= 4 && in_array($token, $tokensB, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function accountNumbersForQuery(BankStatement $statement): array
    {
        return self::accountNumbersForBank((string) $statement->bank_type, (string) $statement->account_number);
    }

    /**
     * Preserve strict leading-zero account behavior for ICICI while normalizing cross-width CBS zero padding
     * (11 <-> 17 digits) strictly for SBI corporate accounts (>= 10 unpadded digits).
     *
     * @return array<int, string>
     */
    public static function accountNumbersForBank(string $bankType, string $account): array
    {
        $acct = trim($account);
        if ($acct === '' || ! preg_match('/^[0-9]{5,30}$/D', $acct)) {
            return [];
        }
        $candidates = [$acct];
        if (strtoupper(trim($bankType)) === 'SBI') {
            $unpadded = ltrim($acct, '0');
            if ($unpadded !== '' && strlen($unpadded) >= 10 && strlen($unpadded) <= 11) {
                $padded17 = str_pad($unpadded, 17, '0', STR_PAD_LEFT);
                if (in_array(strlen($acct), [11, 17], true) && ($acct === str_pad($unpadded, 11, '0', STR_PAD_LEFT) || $acct === $padded17)) {
                    $candidates[] = str_pad($unpadded, 11, '0', STR_PAD_LEFT);
                    $candidates[] = $padded17;
                }
            }
        }

        return array_values(array_unique($candidates));
    }

    public static function accountNumbersMatch(string $bankType, string $a, string $b): bool
    {
        $a = trim($a);
        $b = trim($b);
        if ($a === '' || $b === '') {
            return false;
        }
        if ($a === $b) {
            return true;
        }
        if (strtoupper(trim($bankType)) !== 'SBI') {
            return false;
        }

        return in_array($b, self::accountNumbersForBank($bankType, $a), true);
    }

    private function key(?string $value): string
    {
        return strtoupper(trim((string) $value));
    }
}
