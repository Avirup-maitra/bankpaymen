<?php

namespace App\Services;

use App\Models\BankAccountMapping;
use App\Models\BankTransaction;
use App\Models\ExpectedPayment;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Expected Payments <-> H2H Bank Transaction matching engine.
 *
 * Uses materialized bank_transaction_references (BrsResponseReferenceIndex)
 * instead of unindexed TEXT LIKE scans, scopes account normalization strictly
 * by bank (strict leading zeros for ICICI; cross-width padding for SBI), and
 * enforces propose-then-verify global uniqueness across payment identities.
 */
class ReconciliationService
{
    public function run(User $user, int $tolerance = 3): int
    {
        if ($tolerance < 0 || $tolerance > 7) {
            throw new \InvalidArgumentException('Date tolerance must be between 0 and 7 days.');
        }
        $lock = Cache::lock('payment-reconciliation', 3660);
        if (! $lock->get()) {
            throw new \RuntimeException('A reconciliation is already running. Please wait before starting another.');
        }

        $touchedOwners = [];
        try {
            $payments = ExpectedPayment::query()
                ->when(! $user->canViewAllData(), fn ($q) => $q->where('user_id', $user->id))
                ->orderBy('id')
                ->get();

            if ($payments->isEmpty()) {
                return 0;
            }

            $ownerIds = $payments->pluck('user_id')->unique();
            $ownersById = \App\Models\User::whereIn('id', $ownerIds)->get()->keyBy('id');
            $mappings = collect();
            foreach ($ownersById as $ownerId => $ownerUser) {
                $maps = BankAccountMapping::lookupMapsForUser($ownerUser);
                foreach ($maps['exact'] as $name => $map) {
                    $nKey = BankAccountMapping::normalizeLedgerKey($name);
                    if (empty($maps['conflicts'][$nKey])) {
                        $mappings->put($ownerId.'|'.$name, $map);
                        $mappings->put($ownerId.'|NORM:'.$nKey, $map);
                    }
                }
            }

            // Phase 1: Collect candidate proposals without mutating claim state greedily.
            $proposals = [];
            $claimOwners = [];
            $indexedAccounts = [];

            foreach ($payments as $payment) {
                $touchedOwners[$payment->user_id] = true;
                $proposal = $this->propose($payment, $mappings, $tolerance, $indexedAccounts);
                $proposals[$payment->id] = $proposal;

                if (! empty($proposal['claim_key'])) {
                    $claimOwners[$proposal['claim_key']][] = $payment->id;
                }
            }

            // Name-only suggestions are not valid allocation proposals. A unique
            // exact reference always reserves its evidence ahead of a suggestion.
            foreach ($claimOwners as $key => $ids) {
                $exact = array_filter($ids, fn ($id) => $proposals[$id]['rule'] !== 'amount_date_beneficiary_review');
                if ($exact) $claimOwners[$key] = array_values($exact);
            }

            // Phase 2: Verify global uniqueness across the entire run (and any untouched rows) before persisting.
            // Each run loads all instructions for its visible owners. Only later
            // inserts can be outside the run. Do not bind every ID for every row.
            $lastRunId = $payments->last()->id;
            foreach ($payments as $payment) {
                $proposal = $proposals[$payment->id];
                $claimKey = $proposal['claim_key'] ?? null;

                if ($claimKey !== null && (count($claimOwners[$claimKey] ?? []) > 1 || ! in_array($payment->id, $claimOwners[$claimKey] ?? [], true))) {
                    $displacedByExact = ($proposal['rule'] ?? null) === 'amount_date_beneficiary_review'
                        && count($claimOwners[$claimKey] ?? []) === 1
                        && ! in_array($payment->id, $claimOwners[$claimKey] ?? [], true);
                    $this->result(
                        $payment,
                        'ambiguous',
                        $displacedByExact
                            ? 'Another ERP instruction matched this bank response by exact reference; suggestion withheld.'
                            : 'Multiple ERP instructions compete for the same bank response identity; no automatic allocation.'
                    );
                    continue;
                }

                if ($claimKey !== null && ! empty($proposal['transaction'])) {
                    $candidate = $proposal['transaction'];
                    $externallyClaimed = ExpectedPayment::where('id', '>', $lastRunId)
                        ->where('user_id', $payment->user_id)
                        ->where('bank_type', $payment->bank_type)
                        ->whereIn('status', ['matched', 'pending', 'rejected', 'review'])
                        ->whereHas('transaction', function ($q) use ($candidate) {
                            if ($candidate->payment_identity) {
                                $q->where('payment_identity', $candidate->payment_identity);
                                if ($candidate->distinct_settlement) {
                                    $q->where(fn ($q) => $q->whereKey($candidate->id)
                                        ->orWhere('bank_file_id', '<>', $candidate->bank_file_id)
                                        ->orWhere('distinct_settlement', false));
                                }
                            } else {
                                $q->whereKey($candidate->id);
                            }
                        })->exists();

                    if ($externallyClaimed) {
                        $this->result(
                            $payment,
                            'ambiguous',
                            'This bank response is already allocated to another ERP instruction.'
                        );
                        continue;
                    }
                }

                $this->result(
                    $payment,
                    $proposal['status'],
                    $proposal['reason'],
                    $proposal['transaction'] ?? null,
                    $proposal['rule'] ?? null
                );
            }

            return $payments->count();
        } finally {
            $lock->release();
            foreach (array_keys($touchedOwners) as $ownerId) {
                app(JobModuleLinkService::class)->syncOwner((int) $ownerId);
            }
        }
    }

    /**
     * Build a non-mutating match proposal for a single ExpectedPayment.
     *
     * @param  Collection<string, BankAccountMapping>  $mappings
     * @return array{status: string, reason: string, transaction: ?BankTransaction, rule: ?string, claim_key: ?string}
     */
    private function propose(ExpectedPayment $p, Collection $mappings, int $tolerance, array &$indexedAccounts): array
    {
        if ($p->erp_bank_name) {
            $mapping = $mappings[$p->user_id.'|'.$p->erp_bank_name]
                ?? $mappings[$p->user_id.'|NORM:'.BankAccountMapping::normalizeLedgerKey($p->erp_bank_name)]
                ?? null;
            if (! $mapping) {
                return $this->proposal('missing_mapping', 'No master mapping exists for this ERP bank name and owner.');
            }
            if ($p->debit_account_no && ! $this->accountsEquivalent($mapping->bank_type, $p->debit_account_no, $mapping->account_number)) {
                return $this->proposal('account_mismatch', 'Stored ERP account differs from the master mapping. Review the source instruction.');
            }
            $p->update(['debit_account_no' => $mapping->account_number, 'bank_type' => $mapping->bank_type]);
        }

        if (! $p->debit_account_no) {
            return $this->proposal('missing_mapping', 'An exact debit-account number is required.');
        }

        $bankType = (string) ($p->bank_type ?? '');
        $accountNumbers = DirectBrsPaymentBridge::accountNumbersForBank($bankType, (string) $p->debit_account_no);

        $base = BankTransaction::whereHas('file', fn ($q) => $q
            ->where('created_by', $p->user_id)
            ->where('bank_type', $p->bank_type)
            ->where(fn ($s) => $s->whereNull('source_type')->orWhere('source_type', '<>', 'DEMO')));

        $start = $p->expected_date->copy()->subDays($tolerance)->startOfDay();
        $end = $p->expected_date->copy()->addDays($tolerance + 1)->startOfDay();
        $dated = (clone $base)
            ->whereRaw('COALESCE(liquidation_date, transaction_date) >= ?', [$start->toDateString()])
            ->whereRaw('COALESCE(liquidation_date, transaction_date) < ?', [$end->toDateString()]);

        $account = (clone $dated)->whereIn('debit_account_no', $accountNumbers);

        // Indexed reference lookup via materialized bank_transaction_references first (no TEXT LIKE scans).
        foreach ($accountNumbers as $acctNo) {
            if (!isset($indexedAccounts[$acctNo])) {
                app(BrsResponseReferenceIndex::class)->pending($acctNo);
                $indexedAccounts[$acctNo] = true;
            }
        }
        $refKeys = self::referenceLookupKeys((string) $p->reference);
        $indexedIds = $refKeys
            ? DB::table('bank_transaction_references')
                ->whereIn('account_number', $accountNumbers)
                ->whereIn('reference_key', $refKeys)
                ->select('bank_transaction_id')
            : null;

        $candidates = $indexedIds
            ? (clone $account)
                ->whereIn('bank_transactions.id', $indexedIds)
                ->select('bank_transactions.*')
                ->selectRaw(PaymentReport::outcomeSql().' as outcome')
                ->orderByDesc('id')
                ->limit(201)
                ->get()
            : collect();

        // Exact indexed column fallback for raw ERP references not classified into typed prefixes.
        if ($candidates->isEmpty() && trim((string) $p->reference) !== '') {
            $rawRef = trim((string) $p->reference);
            $candidates = (clone $account)
                ->where(function ($q) use ($rawRef) {
                    $q->where('transaction_id', $rawRef)
                        ->orWhere('payment_ref_no', $rawRef)
                        ->orWhere('customer_ref_no', $rawRef)
                        ->orWhere('instrument_no', $rawRef);
                })
                ->select('bank_transactions.*')
                ->selectRaw(PaymentReport::outcomeSql().' as outcome')
                ->orderByDesc('id')
                ->limit(201)
                ->get();
        }

        $rule = 'exact_reference_amount_date';

        if ($candidates->isEmpty()) {
            $raw = trim((string) $p->reference);
            if (strlen($raw) >= 6 && (clone $dated)->whereNotIn('debit_account_no', $accountNumbers)
                ->where(fn ($q) => $q->where('payment_ref_no', $raw)->orWhere('transaction_id', $raw)
                    ->orWhere('customer_ref_no', $raw)->orWhere('instrument_no', $raw))->exists()) {
                return $this->proposal('account_mismatch', 'Reference belongs to a different debit account.');
            }
            // Check cross-account conflict via indexed reference table before falling back to amount+party review.
            if ($refKeys) {
                $otherAcctIds = DB::table('bank_transaction_references')
                    ->whereNotIn('account_number', $accountNumbers)
                    ->whereIn('reference_key', $refKeys)
                    ->select('bank_transaction_id');

                if ($otherAcctIds && (clone $dated)->whereIn('bank_transactions.id', $otherAcctIds)->exists()) {
                    return $this->proposal('account_mismatch', 'Reference found on a different bank-response debit account. Matching was blocked.');
                }
            }

            $candidates = (clone $account)
                ->where('amount', $p->amount)
                ->when($p->beneficiary_account_no, fn ($q) => $q->where('beneficiary_account_no', $p->beneficiary_account_no))
                ->select('bank_transactions.*')
                ->selectRaw(PaymentReport::outcomeSql().' as outcome')
                ->orderByDesc('id')
                ->limit(201)
                ->get();

            $rule = 'amount_date_beneficiary_review';
            if ($candidates->count() > 200) {
                return $this->proposal('ambiguous', 'More than 200 candidates in this account/date window. Narrow the date tolerance.');
            }

            $name = $this->normalizeName($p->beneficiary_name);
            $candidates = $candidates->filter(function ($candidate) use ($name, $p) {
                if ($p->beneficiary_account_no) {
                    return true;
                }
                if ($name === '') {
                    return false;
                }
                // Review-only suggestion filter (never auto-finalizes).
                similar_text($name, $this->normalizeName($candidate->beneficiary_name), $score);

                return $score >= 90;
            })->values();
        }

        if ($candidates->isEmpty()) {
            return $this->proposal('unmatched', 'No candidate met account, date and reference/beneficiary criteria.');
        }

        if ($candidates->count() > 200) {
            return $this->proposal('ambiguous', 'Candidate limit exceeded. Narrow the date tolerance.');
        }

        // Collapse only positively indexed histories; unindexed duplicate rows stay ambiguous.
        $newest = [];
        $candidates = $candidates->sortByDesc('id')->filter(function ($row) use (&$newest) {
            if (!$row->payment_identity) {
                return true;
            }
            $latest = $newest[$row->payment_identity] ??= $row;
            return $latest->id === $row->id || PaymentHistory::siblings($row, $latest);
        })->values();
        if ($candidates->count() !== 1) {
            return $this->proposal('ambiguous', 'Multiple payment identities meet the criteria; no automatic allocation.');
        }

        $candidate = $candidates->first();
        // Recheck by proven identity without the original date/reference filters.
        // A correction can change either field and must supersede old paid evidence.
        if ($candidate->payment_identity) {
            $latest = (clone $base)->whereIn('debit_account_no', $accountNumbers)
                ->where('payment_identity', $candidate->payment_identity)
                ->where('id', '>', $candidate->id)
                ->select('bank_transactions.*')->selectRaw(PaymentReport::outcomeSql().' as outcome')
                ->latest('id')->first();
            if ($latest && !PaymentHistory::siblings($candidate, $latest)) {
                $outcome = in_array($latest->outcome, ['rejected', 'pending'], true) ? $latest->outcome : 'review';
                return $this->proposal($outcome, 'A newer response supersedes the original payment reference or clearing date.',
                    $latest, 'superseding_response', $this->claimKey($p, $latest));
            }
        }
        if ($p->beneficiary_account_no && $candidate->beneficiary_account_no !== $p->beneficiary_account_no) {
            return $this->proposal('review', 'Beneficiary account differs despite the reference match.');
        }

        if (BankStatementParser::paise((string) $candidate->amount) !== BankStatementParser::paise((string) $p->amount)) {
            return $this->proposal('amount_mismatch', 'Exact reference found, but amounts differ.', $candidate, $rule);
        }

        $claimKey = $this->claimKey($p, $candidate);

        if ($rule === 'amount_date_beneficiary_review') {
            return $this->proposal(
                'review',
                'Account and amount match within the date window; beneficiary similarity is a suggestion only. Reference differs.',
                $candidate,
                $rule,
                $claimKey
            );
        }

        $status = match ($candidate->outcome) {
            'paid' => 'matched',
            'pending' => 'pending',
            'rejected' => 'rejected',
            default => 'review',
        };

        return $this->proposal(
            $status,
            'Exact debit account, reference and amount; transaction date within +/- '.$tolerance.' days.',
            $candidate,
            $rule,
            $claimKey
        );
    }

    /**
     * Build materialized bank_transaction_references lookup keys from an ERP payment reference.
     *
     * @return list<string>
     */
    public static function referenceLookupKeys(string $reference): array
    {
        $raw = strtoupper(trim($reference));
        if ($raw === '') {
            return [];
        }

        $keys = [];
        foreach (StatementReferences::extract($raw) as $ref) {
            foreach (array_keys(StatementReferences::lookupKeys($ref)) as $k) {
                if (str_starts_with($k, 'CMS_PAD:')) {
                    continue;
                }
                $keys[$k] = true;
            }
        }
        if (preg_match('/^[A-Z0-9]+$/D', $raw)) {
            $keys['REF:'.$raw] = true;
            $keys['UTR:'.$raw] = true;
        }

        return array_keys($keys);
    }

    private function claimKey(ExpectedPayment $payment, BankTransaction $candidate): string
    {
        $identity = PaymentHistory::allocationKey($candidate);

        return $payment->user_id.'|'.$payment->bank_type.'|'.$identity;
    }

    private function accountsEquivalent(string $bankType, string $a, string $b): bool
    {
        $allowed = DirectBrsPaymentBridge::accountNumbersForBank($bankType, $b);

        return in_array(trim($a), $allowed, true);
    }

    /**
     * @return array{status: string, reason: string, transaction: ?BankTransaction, rule: ?string, claim_key: ?string}
     */
    private function proposal(string $status, string $reason, ?BankTransaction $transaction = null, ?string $rule = null, ?string $claimKey = null): array
    {
        return [
            'status' => $status,
            'reason' => $reason,
            'transaction' => $transaction,
            'rule' => $rule,
            'claim_key' => $claimKey,
        ];
    }

    private function result(ExpectedPayment $p, string $status, string $reason, ?BankTransaction $transaction = null, ?string $rule = null): void
    {
        $p->update([
            'status' => $status,
            'match_explanation' => $reason,
            'match_rule' => $rule,
            'bank_transaction_id' => $transaction?->id,
            'checked_at' => now(),
        ]);
    }

    private function normalizeName(?string $name): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper($name ?? ''));
    }
}
