<?php

namespace App\Services;

use App\Models\BankAccountMapping;
use App\Models\BankTransaction;
use App\Models\ExpectedPayment;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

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
            $count = 0;
            ExpectedPayment::when(! $user->canViewAllData(), fn ($q) => $q->where('user_id', $user->id))
                ->chunkById(200, function ($rows) use (&$count, &$touchedOwners, $tolerance) {
                    $mappings = BankAccountMapping::whereIn('user_id', $rows->pluck('user_id')->unique())->get()->keyBy(fn ($m) => $m->user_id.'|'.$m->erp_bank_name);
                    foreach ($rows as $payment) {
                        $this->match($payment, $mappings, $tolerance);
                        $touchedOwners[$payment->user_id] = true;
                        $count++;
                    }
                });

            return $count;
        } finally {
            $lock->release();
            foreach (array_keys($touchedOwners) as $ownerId) {
                app(JobModuleLinkService::class)->syncOwner((int) $ownerId);
            }
        }
    }

    private function result(ExpectedPayment $p, string $status, string $reason, ?BankTransaction $transaction = null, ?string $rule = null): void
    {
        $p->update(['status' => $status, 'match_explanation' => $reason, 'match_rule' => $rule, 'bank_transaction_id' => $transaction?->id, 'checked_at' => now()]);
    }

    private function match(ExpectedPayment $p, $mappings, int $tolerance): void
    {
        if ($p->erp_bank_name) {
            $mapping = $mappings[$p->user_id.'|'.$p->erp_bank_name] ?? null;
            if (! $mapping) {
                $this->result($p, 'missing_mapping', 'No master mapping exists for this ERP bank name and owner.');

                return;
            }
            if ($p->debit_account_no && $p->debit_account_no !== $mapping->account_number) {
                $this->result($p, 'account_mismatch', 'Stored ERP account differs from the master mapping. Review the source instruction.');

                return;
            }
            $p->update(['debit_account_no' => $mapping->account_number, 'bank_type' => $mapping->bank_type]);
        }
        if (! $p->debit_account_no) {
            $this->result($p, 'missing_mapping', 'An exact debit-account number is required.');

            return;
        }
        $base = BankTransaction::whereHas('file', fn ($q) => $q->where('created_by', $p->user_id)->where('bank_type', $p->bank_type)->where(fn ($s) => $s->whereNull('source_type')->orWhere('source_type', '<>', 'DEMO')));
        $start = $p->expected_date->copy()->subDays($tolerance)->startOfDay();
        $end = $p->expected_date->copy()->addDays($tolerance + 1)->startOfDay();
        $dated = (clone $base)->whereRaw('COALESCE(liquidation_date, transaction_date) >= ?', [$start->toDateString()])->whereRaw('COALESCE(liquidation_date, transaction_date) < ?', [$end->toDateString()]);
        // Exact account equality is mandatory BEFORE evaluating any reconciliation rule.
        $account = (clone $dated)->where('debit_account_no', $p->debit_account_no);
        $reference = function ($q) use ($p) {
            foreach (['transaction_id', 'payment_ref_no', 'customer_ref_no', 'instrument_no', 'utr_bank_remarks'] as $i => $field) {
                if ($i === 0) {
                    $q->where($field, $p->reference);
                } else {
                    $q->orWhere($field, $p->reference);
                }
            }
            // ICICI stores a UTR followed by a structured credit confirmation in this field.
            // Restrict the prefix to alphanumerics so LIKE wildcards can never broaden a reference.
            if (preg_match('/^[A-Za-z0-9]+$/D', $p->reference)) {
                $q->orWhere('utr_bank_remarks', 'like', $p->reference.'-Credited on %');
            }
        };
        $query = (clone $account)->where($reference);
        $candidates = $query->select('bank_transactions.*')->selectRaw(PaymentReport::outcomeSql().' as outcome')->orderByDesc('id')->limit(201)->get();
        $rule = 'exact_reference_amount_date';
        if ($candidates->isEmpty()) {
            if ((clone $dated)->where('debit_account_no', '<>', $p->debit_account_no)->where($reference)->exists()) {
                $this->result($p, 'account_mismatch', 'Reference found on a different bank-response debit account. Matching was blocked.');

                return;
            }
            $candidates = (clone $account)->where('amount', $p->amount)->when($p->beneficiary_account_no, fn ($q) => $q->where('beneficiary_account_no', $p->beneficiary_account_no))
                ->select('bank_transactions.*')->selectRaw(PaymentReport::outcomeSql().' as outcome')->orderByDesc('id')->limit(201)->get();
            $rule = 'amount_date_beneficiary_review';
            if ($candidates->count() > 200) {
                $this->result($p, 'ambiguous', 'More than 200 candidates in this account/date window. Narrow the date tolerance.');

                return;
            }
            $name = $this->normalizeName($p->beneficiary_name);
            $candidates = $candidates->filter(function ($candidate) use ($name, $p) {
                if ($p->beneficiary_account_no) {
                    return true;
                }
                if ($name === '') {
                    return false;
                }
                similar_text($name, $this->normalizeName($candidate->beneficiary_name), $score);

                return $score >= 90;
            })->values();
        }
        if ($candidates->isEmpty()) {
            $this->result($p, 'unmatched', 'No candidate met account, date and reference/beneficiary criteria.');

            return;
        }
        if ($candidates->count() > 200) {
            $this->result($p, 'ambiguous', 'Candidate limit exceeded. Narrow the date tolerance.');

            return;
        }
        // Collapse only positively indexed histories; unindexed duplicate rows stay ambiguous.
        $candidates = $candidates->unique(fn ($t) => $t->payment_identity ?: 'row-'.$t->id)->values();
        if ($candidates->count() !== 1) {
            $this->result($p, 'ambiguous', 'Multiple payment identities meet the criteria; no automatic allocation.');

            return;
        }
        $candidate = $candidates->first();
        if ($p->beneficiary_account_no && $candidate->beneficiary_account_no !== $p->beneficiary_account_no) {
            $this->result($p, 'review', 'Beneficiary account differs despite the reference match.');

            return;
        }
        if ($candidate->amount !== $p->amount) {
            $this->result($p, 'amount_mismatch', 'Exact reference found, but amounts differ.', $candidate, $rule);

            return;
        }
        $claimed = ExpectedPayment::where('id', '<>', $p->id)->whereIn('status', ['matched', 'pending', 'rejected', 'review'])
            ->whereHas('transaction', function ($q) use ($candidate) {
                if ($candidate->payment_identity) {
                    $q->where('payment_identity', $candidate->payment_identity);
                } else {
                    $q->whereKey($candidate->id);
                }
            })->exists();
        if ($claimed) {
            $this->result($p, 'ambiguous', 'This bank response is already allocated to another ERP instruction.');

            return;
        }
        if ($rule === 'amount_date_beneficiary_review') {
            $this->result($p, 'review', 'Account and amount match within the date window; beneficiary similarity is a suggestion only. Reference differs.', $candidate, $rule);

            return;
        }
        $status = match ($candidate->outcome) {
            'paid' => 'matched','pending' => 'pending','rejected' => 'rejected',default => 'review'
        };
        $this->result($p,$status,'Exact debit account, reference and amount; transaction date within +/- '.$tolerance.' days.',$candidate,$rule);
    }

    private function normalizeName(?string $name): string
    {
        return preg_replace('/[^A-Z0-9]/','',strtoupper($name ?? ''));
    }
}
