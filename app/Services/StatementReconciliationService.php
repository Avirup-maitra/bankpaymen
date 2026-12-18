<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\BankTransaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StatementReconciliationService
{
    public function run(BankStatement $statement, User $actor, int $tolerance = 3): array
    {
        $this->authorize($statement, $actor, 'reconciliation.run');

        $result = $this->execute($statement, $actor, $tolerance);
        app(JobModuleLinkService::class)->syncOwner((int) $statement->user_id);

        return $result;
    }

    /** Approval is a fresh evaluation, never an override of a failed financial control. */
    public function approve(BankStatement $statement, User $actor, array $selections, string $note): array
    {
        $this->authorize($statement, $actor, 'reconciliation.approve');
        if (! $selections || count($selections) > 50 || trim($note) === '' || mb_strlen($note) > 4000) {
            throw ValidationException::withMessages(['approval' => 'Select 1 to 50 review candidates and enter a reason (maximum 4,000 characters).']);
        }
        foreach ($selections as $id => $signature) {
            if (! ctype_digit((string) $id) || ! is_string($signature) || ! preg_match('/^[a-f0-9]{64}$/D', $signature)) {
                throw ValidationException::withMessages(['approval' => 'Invalid review selection. Refresh the statement and try again.']);
            }
        }

        $result = $this->execute($statement, $actor, null, $selections, trim($note));
        app(JobModuleLinkService::class)->syncOwner((int) $statement->user_id);

        return $result;
    }

    private function authorize(BankStatement $statement, User $actor, string $right): void
    {
        abort_unless($actor->hasAccess($right) && ($actor->canViewAllData() || $actor->id === $statement->user_id), 403);
    }

    private function execute(BankStatement $statement, User $actor, ?int $tolerance, array $approvals = [], string $note = ''): array
    {
        if ($tolerance !== null && ($tolerance < 0 || $tolerance > 7)) {
            throw new \InvalidArgumentException('Date tolerance must be 0 to 7 days.');
        }
        $lock = Cache::lock('statement-reconciliation-'.$statement->user_id, 3660);
        if (! $lock->get()) {
            throw new \RuntimeException('Statement work is already running for this owner. Please wait.');
        }
        try {
            return DB::transaction(function () use ($statement, $actor, $tolerance, $approvals, $note) {
                $statement = BankStatement::whereKey($statement->id)->lockForUpdate()->firstOrFail();
                if ($approvals && $statement->status !== 'completed') {
                    throw ValidationException::withMessages(['approval' => 'Complete a matching run before approving candidates. Queued, running or superseded statements cannot be approved.']);
                }
                if ($statement->status === 'superseded') {
                    return [];
                }
                $tolerance ??= $statement->date_tolerance;
                $statement->update(['status' => 'running', 'failure_message' => null]);
                $lines = $statement->lines()->orderBy('source_row')->get();
                foreach ($approvals as $id => $signature) {
                    $line = $lines->firstWhere('id', $id);
                    if (! $line || $line->status !== 'review' || ! hash_equals($line->match_evidence['approval_signature'] ?? '', $signature)) {
                        throw ValidationException::withMessages(['approval' => 'A selected candidate is no longer reviewable. Refresh the statement; no approvals were saved.']);
                    }
                }
                // Reruns upgrade old imports from retained source narration without changing the source hash.
                $wanted = [];
                $affected = $statement->controls['balance_review_rows'] ?? [];
                $breaks = array_fill_keys($statement->controls['balance_break_rows'] ?? [], true);
                foreach ($lines as $line) {
                    $line->references = StatementReferences::extract($line->narration);
                    foreach ($line->references as $ref) {
                        foreach (StatementReferences::lookupKeys($ref) as $key => $rule) {
                            $wanted[$key] = true;
                        }
                    }
                }
                // File order can differ from posting order. Preserve the parser's exact
                // neighbours, reconstructing them only for older statement controls.
                if ($breaks && !$affected) {
                    $duplicates = array_fill_keys(array_column($statement->controls['in_file_duplicate_rows'] ?? [], 'row'), true);
                    $previous = null;
                    foreach (BankStatementOrder::orderLines($lines, $duplicates)['lines'] as $ordered) {
                        if (isset($breaks[$ordered->source_row])) {
                            $affected[] = $ordered->source_row;
                            if ($previous !== null) {
                                $affected[] = $previous;
                            }
                        }
                        $previous = $ordered->source_row;
                    }
                }
                $statement->controls = array_replace($statement->controls, ['balance_review_rows' => array_values(array_unique($affected)), 'matching_rule_version' => StatementReferences::VERSION]);
                $index = [];
                $candidates = [];
                $candidateLookups = [];
                $start = $statement->date_from->copy()->subDays($tolerance)->startOfDay();
                $end = $statement->date_to->copy()->addDays($tolerance + 1)->startOfDay();
                $stmtOwner = \App\Models\User::find($statement->user_id);
                $shareH2hFiles = (bool) $stmtOwner?->canViewAllData();
                // Bank and exact debit account constrain SQL before references are considered; data.all users share org H2H files.
                $accounts = DirectBrsPaymentBridge::accountNumbersForBank($statement->bank_type, $statement->account_number);
                $history = BankTransaction::whereIn('debit_account_no', $accounts)
                    ->whereHas('file', fn ($q) => $q->when(! $shareH2hFiles, fn ($fq) => $fq->where('created_by', $statement->user_id))->where('bank_type', $statement->bank_type)
                        ->where(fn ($q) => $q->whereNull('source_type')->orWhere('source_type', '<>', 'DEMO')))
                    ->select('bank_transactions.*')->selectRaw(PaymentReport::outcomeSql().' as outcome');
                (clone $history)
                    ->whereRaw('COALESCE(liquidation_date, transaction_date) >= ?', [$start->toDateString()])
                    ->whereRaw('COALESCE(liquidation_date, transaction_date) < ?', [$end->toDateString()])
                    ->chunkById(1000, function ($rows) use (&$index, &$candidates, &$candidateLookups, $wanted, $statement) {
                        foreach ($rows as $payment) {
                            // Freeze v1 allocation identity so existing claims remain effective after this upgrade.
                            $legacyRefs = StatementReferences::payment($payment);
                            $key = hash('sha256', json_encode([$statement->user_id, $statement->bank_type, $statement->account_number,
                                $payment->payment_identity ?: 'row:'.$payment->id, $payment->invoice_id, $payment->payment_ref_no, $payment->instrument_no, $legacyRefs]));
                            $hits = array_intersect_key(StatementReferences::paymentLookups($payment), $wanted);
                            // Keep the newest history outcome even when it is not a successful payment.
                            foreach ($candidateLookups[$key] ?? [] as $oldLookup) {
                                unset($index[$oldLookup][$key]);
                            }
                            unset($candidates[$key]);
                            $candidateLookups[$key] = array_keys($hits);
                            if (! $hits) {
                                continue;
                            }
                            foreach ($hits as $ref => $metadata) {
                                $index[$ref][$key] = $metadata;
                            }
                            $candidates[$key] = $payment;
                        }
                    });
                // The most recent response can change its date or lose the exact
                // reference. Never let that resurrect an earlier paid outcome.
                $identities = [];
                foreach ($candidates as $candidate) {
                    if ($candidate->payment_identity) {
                        $identities[$candidate->payment_identity] = true;
                    }
                }
                $latest = [];
                foreach (array_chunk(array_keys($identities), 400) as $chunk) {
                    (clone $history)->whereIn('payment_identity', $chunk)
                        ->chunkById(500, function ($rows) use (&$latest) {
                            foreach ($rows as $row) {
                                $latest[$row->payment_identity] = $row;
                            }
                        });
                }
                foreach ($candidates as $key => $candidate) {
                    $newest = $latest[$candidate->payment_identity] ?? null;
                    if (!$newest || $newest->id <= $candidate->id) {
                        continue;
                    }
                    if ($newest->outcome !== 'paid') {
                        $candidate->outcome = $newest->outcome;
                        $candidate->superseding_id = $newest->id;
                    } elseif ($candidate->invoice_id === $newest->invoice_id) {
                        foreach ($candidateLookups[$key] as $lookup) {
                            unset($index[$lookup][$key]);
                        }
                        unset($candidates[$key]);
                    }
                }
                $returns = [];
                BankStatementLine::whereHas('statement', fn ($q) => $q->where('user_id', $statement->user_id)->where('bank_type', $statement->bank_type)->whereIn('account_number', $accounts)->where('status', '<>', 'superseded'))
                    ->whereBetween('value_date', [$start->toDateString(), $end->copy()->subDay()->toDateString()])
                    ->where(fn ($q) => $q->where('direction', 'CR')->orWhere('status', 'return_review'))
                    ->chunkById(1000, function ($rows) use (&$returns) {
                        foreach ($rows as $row) {
                            $refs = StatementReferences::extract($row->narration);
                            if ($row->direction !== 'CR' && StatementReferences::category($row->narration, $row->direction, $refs) !== 'return_review') {
                                continue;
                            }
                            foreach ($refs as $ref) {
                                foreach (StatementReferences::lookupKeys($ref) as $key => $rule) {
                                    $returns[$key][] = $row->value_date->toDateString();
                                }
                            }
                        }
                    });
                $plans = [];
                $proposed = [];
                foreach ($lines as $line) {
                    $plan = $this->plan($line, $statement, $index, $candidates, $returns, $tolerance);
                    if (isset($approvals[$line->id])) {
                        if ($plan['status'] !== 'review' || ! hash_equals($plan['match_evidence']['approval_signature'] ?? '', $approvals[$line->id])) {
                            throw ValidationException::withMessages(['approval' => 'Financial evidence changed for source row '.$line->source_row.'. Refresh and review again; no approvals were saved.']);
                        }
                        $plan = $this->accept($plan, $candidates[$plan['candidate_key']]);
                    }
                    $plans[$line->id] = $plan;
                    if (isset($plan['candidate_key'])) {
                        $proposed[$plan['candidate_key']][] = $line->id;
                    }
                }
                DB::table('statement_payment_claims')->whereIn('bank_statement_line_id', $lines->pluck('id'))->delete();
                $claimed = [];
                foreach (array_chunk(array_keys($proposed), 500) as $keys) {
                    $claimed += DB::table('statement_payment_claims')->whereIn('payment_key', $keys)->pluck('bank_statement_line_id', 'payment_key')->all();
                }
                // A changed invoice/reference must not let the same physical response row evade an old claim.
                $claimedIds = [];
                foreach (array_chunk(array_map(fn ($key) => $candidates[$key]->id, array_keys($proposed)), 500) as $ids) {
                    $claimedIds += DB::table('statement_payment_claims as claims')
                        ->join('bank_statement_lines as claimed_lines', 'claimed_lines.id', '=', 'claims.bank_statement_line_id')
                        ->whereIn('claimed_lines.bank_transaction_id', $ids)->pluck('claimed_lines.id', 'claimed_lines.bank_transaction_id')->all();
                }
                foreach (array_keys($proposed) as $key) {
                    if (isset($claimedIds[$candidates[$key]->id])) {
                        $claimed[$key] = $claimedIds[$candidates[$key]->id];
                    }
                }
                $counts = [];
                foreach ($lines as $line) {
                    $plan = $plans[$line->id];
                    if (isset($plan['candidate_key'])) {
                        $key = $plan['candidate_key'];
                        if (count($proposed[$key]) > 1 || isset($claimed[$key])) {
                            $plan = $this->result('ambiguous', 'The same payment is claimed or proposed by another statement entry. No allocation.', ['conflicting_line_ids' => $claimed[$key] ?? $proposed[$key]]);
                        } elseif (isset($plan['payment_key'])) {
                            DB::table('statement_payment_claims')->insert(['bank_statement_line_id' => $line->id, 'payment_key' => $key]);
                        }
                    }
                    if (isset($approvals[$line->id]) && ! isset($plan['payment_key'])) {
                        throw ValidationException::withMessages(['approval' => 'Another entry claims the payment for source row '.$line->source_row.'. No approvals were saved.']);
                    }
                    $approval = [];
                    if (isset($approvals[$line->id])) {
                        $approval = ['approved_by' => $actor->id, 'approved_signature' => $approvals[$line->id], 'approval_note' => $note, 'approved_at' => now()];
                        AuditLog::create(['user_id' => $actor->id, 'action' => 'statement_candidate_approved', 'entity_type' => 'bank_statement_line', 'entity_id' => $line->id,
                            'metadata' => ['statement_id' => $statement->id, 'signature' => $approvals[$line->id], 'note' => $note, 'evidence' => $plan['match_evidence']]]);
                    } elseif ($line->approved_signature && (! isset($plan['payment_key']) || ! hash_equals($line->approved_signature, $plan['match_evidence']['approval_signature'] ?? ''))) {
                        $approval = ['approved_by' => null, 'approved_signature' => null, 'approval_note' => null, 'approved_at' => null];
                        AuditLog::create(['user_id' => $actor->id, 'action' => 'statement_approval_invalidated', 'entity_type' => 'bank_statement_line', 'entity_id' => $line->id,
                            'metadata' => ['previous_signature' => $line->approved_signature, 'previous_note' => $line->approval_note, 'reason' => $plan['match_explanation']]]);
                    }
                    unset($plan['payment_key'], $plan['candidate_key']);
                    $before = $line->only(['status', 'bank_transaction_id', 'match_evidence']);
                    $after = array_replace($before, array_intersect_key($plan, $before));
                    if ($before !== $after) {
                        AuditLog::create(['user_id' => $actor->id, 'action' => 'statement_line_checked', 'entity_type' => 'bank_statement_line', 'entity_id' => $line->id,
                            'metadata' => ['statement_id' => $statement->id, 'before' => $before, 'after' => $after]]);
                    }
                    $line->fill($plan + $approval + ['checked_at' => now()])->save();
                    $counts[$plan['status']] = ($counts[$plan['status']] ?? 0) + 1;
                }
                $statement->update(['status' => 'completed', 'matched_at' => now(), 'date_tolerance' => $tolerance, 'failure_message' => null]);
                AuditLog::create(['user_id' => $actor->id, 'action' => 'statement_reconciled', 'entity_type' => 'bank_statement', 'entity_id' => $statement->id,
                    'metadata' => ['rule_version' => StatementReferences::VERSION, 'date_tolerance' => $tolerance, 'counts' => $counts, 'owner_id' => $statement->user_id]]);

                return $counts;
            });
        } catch (\Throwable $e) {
            if (! $approvals) {
                $statement->update(['status' => 'failed', 'failure_message' => 'Matching stopped. Prior results, if any, were preserved. Review the worker log and rerun.']);
            }
            throw $e;
        } finally {
            $lock->release();
        }
    }

    private function result(string $status, string $reason, array $evidence = [], ?BankTransaction $payment = null): array
    {
        return ['status' => $status, 'match_explanation' => $reason, 'match_evidence' => $evidence, 'bank_transaction_id' => $payment?->id];
    }

    private function accept(array $plan, BankTransaction $payment): array
    {
        $plan['status'] = trim((string) $payment->invoice_id) !== '' ? 'matched' : 'invoice_missing';
        $plan['bank_transaction_id'] = $payment->id;
        $plan['payment_key'] = $plan['candidate_key'];
        $plan['match_explanation'] = 'Finance approved the reviewed reference / balance evidence. Exact account, amount, successful status and date checks passed.';
        $plan['match_evidence']['decision'] = 'review_approved';

        return $plan;
    }

    private function plan(BankStatementLine $line, BankStatement $statement, array $index, array $candidates, array $returns, int $tolerance): array
    {
        if ($line->duplicate_of_id) {
            return $this->result('duplicate', 'Identical entry already imported as line '.$line->duplicate_of_id.'. Excluded from allocation.');
        }
        $category = StatementReferences::category($line->narration, $line->direction, $line->references);
        if ($category !== 'ready') {
            return $this->result($category, match ($category) {
                'credit' => 'Bank credit retained separately; it cannot settle an outgoing payment.',
                'charges' => 'Bank charge or tax retained separately from invoice payments.',
                'bank_service' => 'NTS / SFMS bank service entry. Inspect the underlying transaction; it cannot automatically allocate an invoice.',
                'return_review' => 'Return or reversal wording requires review before treating this as a payment.',
                default => 'No supported payment reference found. No amount-only allocation is attempted.',
            });
        }
        $matches = [];
        $sets = [];
        $sources = [];
        foreach ($line->references as $ref) {
            $keys = StatementReferences::lookupKeys($ref);
            foreach ($keys as $lookup => $rule) {
                foreach ($returns[$lookup] ?? [] as $date) {
                    if (abs($line->value_date->diffInDays(Carbon::parse($date))) <= $tolerance) {
                        return $this->result('return_review', 'A credit / return shares this reference within the date tolerance. Review both entries.');
                    }
                }
            }
            $hits = [];
            // Exact typed references take precedence. Weak alternatives never hide an exact-reference conflict.
            if (! empty($index[StatementReferences::key($ref)])) {
                $keys = [StatementReferences::key($ref) => 'exact'];
            }
            foreach ($keys as $lookup => $rule) {
                foreach ($index[$lookup] ?? [] as $key => $metadata) {
                    $hits[$key] = true;
                    $sources[$key][] = ['statement_type' => $ref['type'], 'statement_value' => $ref['value'], 'rule' => $rule] + $metadata;
                }
            }
            if ($hits) {
                $sets[] = array_keys($hits);
                $matches += $hits;
            }
        }
        if (! $matches) {
            return $this->result('unmatched', 'No reference found in this owner’s processed payment data for the exact bank account and date window. Import the corresponding payment response files and rerun.');
        }
        if (count($matches) > 200) {
            return $this->result('ambiguous', 'More than 200 payments share this reference. Review the batch manually.');
        }
        $common = $sets[0];
        foreach ($sets as $set) {
            $common = array_intersect($common, $set);
        }
        if (! $common) {
            return $this->result('ambiguous', 'The extracted references point to different payments. No allocation.');
        }
        $dated = [];
        $exact = [];
        foreach ($common as $key) {
            $payment = $candidates[$key];
            $date = ($payment->liquidation_date ?: $payment->transaction_date)->copy()->startOfDay();
            if (abs($line->value_date->diffInDays($date)) > $tolerance) {
                continue;
            }
            $dated[$key] = $payment;
            if ($payment->amount === $line->amount) {
                $exact[$key] = $payment;
            }
        }
        $evidence = ['candidate_ids' => array_map(fn ($p) => $p->id, array_values($dated)), 'rule_version' => StatementReferences::VERSION];
        if (! $dated) {
            return $this->result('unmatched', 'Reference found elsewhere in the imported period, but outside this entry’s date tolerance.', $evidence);
        }
        if (! $exact) {
            return $this->result('amount_mismatch', 'Reference found but no individual payment has the exact amount. Batch totals, split payments and fees require review.', $evidence);
        }
        if (count($exact) !== 1) {
            return $this->result('ambiguous', 'Multiple payments have the same reference, amount, account and date window. Review the invoice allocation.', $evidence);
        }
        $key = array_key_first($exact);
        $payment = $exact[$key];
        if ($payment->superseding_id) {
            $evidence['latest_response_id'] = $payment->superseding_id;
        }
        if ($payment->outcome !== 'paid') {
            return $this->result('payment_status', 'Reference and amount agree, but the payment response is not successful. Current outcome: '.$payment->outcome.'.', $evidence);
        }
        $referenceEvidence = $sources[$key];
        $strong = in_array('exact', array_column($referenceEvidence, 'rule'), true);
        $localBreak = in_array($line->source_row, $statement->controls['balance_review_rows'] ?? [], true);
        $reasons = [];
        if (! $strong) {
            $reasons[] = 'Reference agrees only after CMS padding comparison or without a response channel label.';
        }
        if ($localBreak) {
            $reasons[] = 'This entry borders a running-balance difference.';
        }
        $fields = [];
        foreach ($referenceEvidence as $source) {
            $fields[$source['statement_type'].':'.$source['statement_value']] = $source['field'];
        }
        $evidence += ['matched_fields' => $fields, 'reference_evidence' => $referenceEvidence,
            'invoice_id' => $payment->invoice_id, 'invoice_id_and_date' => $payment->invoice_id_and_date, 'beneficiary_name' => $payment->beneficiary_name,
            'payment_date' => ($payment->liquidation_date ?: $payment->transaction_date)->toDateString(), 'date_tolerance' => $tolerance,
            'balance_review' => $localBreak, 'review_reasons' => $reasons];
        // Bind approval to current financial data and the actual balance differences, not just an ID.
        $signature = hash('sha256', json_encode([StatementReferences::VERSION, $statement->user_id, $statement->bank_type, $statement->account_number,
            $line->id, $line->identity_hash, $line->narration, $line->direction, $line->amount, $line->balance, $line->value_date->toDateString(),
            $line->references, $payment->id, $key, $payment->outcome, $payment->amount, $payment->debit_account_no, $evidence,
            $localBreak ? ($statement->controls['balance_differences'] ?? []) : []]));
        $evidence['approval_signature'] = $signature;
        if ($reasons) {
            $plan = $this->result('review', implode(' ', $reasons).' Finance must inspect the evidence before approval.',
                $evidence + ['suggested_payment_id' => $payment->id]) + ['candidate_key' => $key];
            if ($line->approved_signature && hash_equals($line->approved_signature, $signature)) {
                return $this->accept($plan, $payment);
            }

            return $plan;
        }
        $hasInvoice = trim((string) $payment->invoice_id) !== '';

        return $this->result($hasInvoice ? 'matched' : 'invoice_missing', 'Exact account, typed reference and amount; successful payment within ±'.$tolerance.' days.'.($hasInvoice ? '' : ' The payment row has no invoice ID.'),
            $evidence + ['decision' => 'automatic'], $payment) + ['payment_key' => $key, 'candidate_key' => $key];
    }
}
