<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\BankAccountMapping;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\DirectBrsLineState;
use App\Models\DirectBrsSession;
use App\Models\ErpCashBook;
use App\Models\ErpCashBookEntry;
use App\Models\User;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Two-Book Bank Reconciliation Statement (BRS) Engine.
 * Directly reconciles an uploaded ERP Cash/Bank Book (DR + CR) against
 * the supplied Bank Account Statement (DR + CR), identifying matched items,
 * Many-to-One batches, unpresented ERP items, unbooked bank items, and exact discrepancies.
 */
class DirectBrsReconciliationService
{
    private array $vendorHintCache = [];
    public function reconcile(ErpCashBook $cashBook, BankStatement $statement, User $actor, int $tolerance = 3, ?string $periodFrom = null, ?string $periodTo = null): DirectBrsSession
    {
        $this->vendorHintCache = [];
        abort_unless($actor->hasAccess('reconciliation.run') && ($actor->canViewAllData() || ($actor->id === $cashBook->user_id && $actor->id === $statement->user_id)), 403);
        if (! $actor->canViewAllData() && $cashBook->user_id !== $statement->user_id) {
            throw ValidationException::withMessages(['statement' => 'ERP Cash Book and Bank Statement must belong to the same owner.']);
        }
        if ($tolerance < 0 || $tolerance > 15) {
            throw new \InvalidArgumentException('Date tolerance must be between 0 and 15 days.');
        }
        $lock = Cache::lock('direct-brs-'.$cashBook->user_id, 600);
        if (! $lock->get()) {
            throw ValidationException::withMessages(['statement' => 'Another BRS run is active for this owner. Please wait.']);
        }
        try {
            return DB::transaction(function () use ($cashBook, $statement, $actor, $tolerance, $periodFrom, $periodTo) {
                $cashBook = ErpCashBook::whereKey($cashBook->id)->lockForUpdate()->firstOrFail();
                $statement = BankStatement::whereKey($statement->id)->lockForUpdate()->firstOrFail();
                if ($statement->status === 'superseded') {
                    throw ValidationException::withMessages(['statement' => 'Select the corrected, active bank statement.']);
                }
                $mapping = BankAccountMapping::findForBook($cashBook);
                if (! $mapping) {
                    throw ValidationException::withMessages(['erp_file' => 'Upload an ERP bank account master mapping for '.$cashBook->erp_bank_name.' before reconciliation.']);
                }
                if (! preg_match('/^[0-9]{5,30}$/D', $statement->account_number)
                    || $mapping->bank_type !== $statement->bank_type
                    || ! DirectBrsPaymentBridge::accountNumbersMatch($statement->bank_type, $mapping->account_number, $statement->account_number)
                    || ($cashBook->account_number !== '' && ! DirectBrsPaymentBridge::accountNumbersMatch($mapping->bank_type, $cashBook->account_number, $mapping->account_number))
                    || (! in_array($cashBook->bank_type, ['', 'UNMAPPED'], true) && $cashBook->bank_type !== $mapping->bank_type)) {
                    throw ValidationException::withMessages(['bank_statement_id' => 'Account or bank mismatch. The ERP ledger mapping must exactly match the statement bank and full account number, including leading zeros.']);
                }
                $cashBook->update(['account_number' => $mapping->account_number, 'bank_type' => $mapping->bank_type]);
                $allBank = $statement->lines()->orderBy('source_row')->get();
                $allErp = $cashBook->entries()->orderBy('source_row')->get();
                $period = app(DirectBrsPeriod::class)->prepare($cashBook, $statement, $allErp, $allBank, $periodFrom, $periodTo);
                $erpEntries = $allErp->filter(fn ($e) => isset($period['erp_ids'][$e->id]))->keyBy('id');
                $activeStmtLines = $allBank->filter(fn ($s) => isset($period['bank_ids'][$s->id]))->keyBy('id');
                $selectedBankCount = $activeStmtLines->count();
                // Facilities stay in the balance universe, but cannot compete with operational payments.
                $activeStmtLines = $activeStmtLines->reject(fn ($s) => in_array(
                    StatementTaxonomy::classify($s->narration, $s->direction)['key'], ['treasury_sweep', 'pool_transfer'], true));
                $bridge = app(DirectBrsPaymentBridge::class)->build($statement, $erpEntries, $tolerance, $activeStmtLines);
                $stmtByRef = [];
                foreach ($activeStmtLines as $sl) {
                    foreach ($this->statementRefKeys($sl) as $key) {
                        $stmtByRef[$key][$sl->id] = true;
                    }
                }
                $hits = $overflows = $blockedKeys = [];
                foreach ($erpEntries as $erp) {
                    $keys = array_merge($this->erpRefKeys($erp), array_keys($bridge['entries'][$erp->id]['keys'] ?? []));
                    foreach ($keys as $key) {
                        foreach (array_keys($stmtByRef[$key] ?? []) as $sid) {
                            $hits[$erp->id][$sid] = true;
                            if (count($hits[$erp->id]) > 50) {
                                $overflows[$erp->id] = true;
                                foreach ($keys as $blockedKey) {
                                    $blockedKeys[$blockedKey] = true;
                                }
                                unset($hits[$erp->id]);
                                break 2;
                            }
                        }
                    }
                }
                $blockedBank = [];
                foreach (array_keys($blockedKeys) as $key) {
                    $blockedBank += $stmtByRef[$key] ?? [];
                }

                // Build ALL proposals before claiming anything: ordering cannot decide who owns a bank row.
                $proposals = [];
                foreach ($erpEntries as $erp) {
                    foreach (array_keys($hits[$erp->id] ?? []) as $sid) {
                        $sl = $activeStmtLines[$sid];
                        if ($sl->direction !== $erp->bank_direction || $sl->amount !== $erp->amount
                            || abs($sl->value_date->diffInDays($erp->entry_date)) > $tolerance) {
                            continue;
                        }
                        $via = $bridge['entries'][$erp->id] ?? null;
                        $viaKeys = $via ? array_intersect(array_keys($via['keys']), $this->statementRefKeys($sl)) : [];
                        $viaMatch = $via && $viaKeys
                            && abs($sl->value_date->diffInDays(Carbon::parse($via['date']))) <= $tolerance;
                        $viaStrong = $viaMatch && ($via['invoice_verified'] ?? false)
                            && array_filter($viaKeys, fn ($k) => str_starts_with($k, 'TYPED:'));
                        $exact = ($this->sharesExactTypedOrRawRef($erp, $sl) || $viaStrong) && ! $this->hasReferenceConflict($erp, $sl);
                        $proposals[] = ['ids' => [$erp->id], 'sid' => $sid, 'exact' => $exact,
                            'rule' => $viaStrong ? 'payment_response_bridge' : ($viaMatch ? 'payment_response_review' : ($exact ? 'exact_ref_amount_date' : 'untyped_ref_review')),
                            'payment' => $viaMatch ? $via : null];
                    }
                }
                $groups = [];
                foreach ($erpEntries as $erp) {
                    if ($erp->reference) {
                        $groups[$erp->bank_direction.'|'.strtoupper(trim($erp->reference))][] = $erp;
                    }
                }
                foreach ($groups as $group) {
                    if (count($group) < 2) {
                        continue;
                    }
                    $sum = array_sum(array_map(fn ($e) => BankStatementParser::paise($e->amount), $group));
                    foreach (array_keys($hits[$group[0]->id] ?? []) as $sid) {
                        $sl = $activeStmtLines[$sid];
                        if ($sl->direction !== $group[0]->bank_direction || BankStatementParser::paise($sl->amount) !== $sum) {
                            continue;
                        }
                        $within = true;
                        $exact = true;
                        foreach ($group as $erp) {
                            $within = $within && isset($hits[$erp->id][$sid]) && abs($sl->value_date->diffInDays($erp->entry_date)) <= $tolerance;
                            $exact = $exact && $this->sharesExactTypedOrRawRef($erp, $sl) && ! $this->hasReferenceConflict($erp, $sl);
                        }
                        if ($within) {
                            $proposals[] = ['ids' => array_map(fn ($e) => $e->id, $group), 'sid' => $sid, 'exact' => $exact,
                                'rule' => $exact ? 'batch_sum_n_to_1' : 'batch_reference_review', 'payment' => null];
                        }
                    }
                }
                $erpUse = $bankUse = $paymentUse = [];
                foreach ($proposals as $i => $proposal) {
                    foreach ($proposal['ids'] as $id) {
                        $erpUse[$id][$i] = true;
                    }
                    $bankUse[$proposal['sid']][$i] = true;
                    if ($proposal['payment']) {
                        $paymentUse[$proposal['payment']['payment_id']][$i] = true;
                    }
                }
                $erpResults = $stmtResults = $claimedErp = $claimedStmt = [];
                foreach (array_keys($overflows) as $id) {
                    $erpResults[$id] = $this->erpPlan('ambiguous', null, 'candidate_limit', null, 'More than 50 reference candidates. Supply a more specific reference; no candidates were automatically allocated.');
                    $claimedErp[$id] = true;
                }
                foreach (array_keys($blockedBank) as $sid) {
                    $stmtResults[$sid] = $this->stmtPlan('ambiguous', null, null, '0.00', 'candidate_limit', 'Reference is shared by too many potential ERP/bank pairs.');
                    $claimedStmt[$sid] = true;
                }
                $erpById = $erpEntries->keyBy('id');
                foreach ($proposals as $proposal) {
                    $sid = $proposal['sid'];
                    $unique = count($bankUse[$sid]) === 1 && ! isset($blockedBank[$sid]);
                    foreach ($proposal['ids'] as $id) {
                        $unique = $unique && count($erpUse[$id]) === 1;
                    }
                    if ($proposal['payment']) {
                        $unique = $unique && count($paymentUse[$proposal['payment']['payment_id']]) === 1;
                    }
                    $batch = count($proposal['ids']) > 1;
                    $h2hConflict = array_intersect($proposal['ids'], array_keys($bridge['unpaid_entries'] ?? []));
                    $safe = $proposal['exact'] && ! isset($period['review_rows'][$activeStmtLines[$sid]->source_row]);
                    $status = (! $unique || $h2hConflict) ? 'ambiguous' : ($safe ? ($batch ? 'batch_matched' : 'matched') : 'review');
                    $safeNote = 'Exact reference, direction, amount and date match.';
                    if (! $batch && count($proposal['ids']) === 1 && isset($erpById[$proposal['ids'][0]], $activeStmtLines[$sid])) {
                        $eDate = $erpById[$proposal['ids'][0]]->entry_date;
                        $bDate = $activeStmtLines[$sid]->value_date;
                        $signedLag = (int) round(($bDate->copy()->startOfDay()->timestamp - $eDate->copy()->startOfDay()->timestamp) / 86400);
                        if ($signedLag !== 0) {
                            $lagWord = $signedLag > 0 ? "+{$signedLag}d Bank later" : "{$signedLag}d Bank earlier";
                            $safeNote = "Exact reference, direction, and amount match within {$tolerance}d clearing window ({$lagWord}).";
                        }
                    }
                    $note = $h2hConflict ? 'Unpaid/rejected H2H evidence conflicts with the bank reference. Verify the response history.'
                        : (! $unique ? 'Competing ERP, bank or response candidates; no automatic allocation.'
                        : ($safe ? ($batch ? 'Every invoice date and the full batch sum match the exact bank reference.' : $safeNote)
                            : 'Reference normalization, untyped reference or adjacent bank balance gap requires review.'));
                    if ($proposal['payment']) {
                        $note .= ' Response #'.$proposal['payment']['payment_id'].' links ERP '.$proposal['payment']['link'].' to the bank reference.';
                    }
                    $groupId = $batch ? (string) Str::uuid() : null;
                    foreach ($proposal['ids'] as $id) {
                        $erpResults[$id] = $this->erpPlan($status, $unique ? $sid : null, $proposal['rule'], null, $note, $groupId);
                        if ($unique && $proposal['payment']) {
                            $erpResults[$id]['match_evidence']['payment_bridge'] = $proposal['payment'];
                        }
                        if (! empty($bridge['unpaid_entries'][$id])) {
                            $erpResults[$id]['match_evidence']['h2h_exceptions'] = $bridge['unpaid_entries'][$id];
                        }
                        $claimedErp[$id] = true;
                    }
                    $stmtResults[$sid] = $this->stmtPlan($status, $unique ? $proposal['ids'][0] : null, $unique ? $proposal['ids'] : null, '0.00', $proposal['rule'], $note);
                    $claimedStmt[$sid] = true;
                }

                // Unique reciprocal reference discrepancies are suggestions, never financial matches.
                $remainingHits = $reverse = [];
                foreach ($erpEntries as $erp) {
                    if (isset($claimedErp[$erp->id])) {
                        continue;
                    }
                    foreach (array_keys($hits[$erp->id] ?? []) as $sid) {
                        if (! isset($claimedStmt[$sid])) {
                            $remainingHits[$erp->id][$sid] = true;
                            $reverse[$sid][$erp->id] = true;
                        }
                    }
                }
                $narrowedHits = $narrowedReverse = [];
                foreach ($remainingHits as $id => $candidates) {
                    $erp = $erpEntries[$id];
                    $narrowed = $candidates;
                    if (count($candidates) > 1 && $this->hasErpBankServiceRef($erp)) {
                        $near = [];
                        foreach (array_keys($candidates) as $sidCandidate) {
                            $slCandidate = $activeStmtLines[$sidCandidate];
                            if ($slCandidate->direction === $erp->bank_direction
                                && abs($slCandidate->value_date->diffInDays($erp->entry_date)) <= $tolerance
                                && abs(BankStatementParser::paise($slCandidate->amount) - BankStatementParser::paise($erp->amount)) <= 100
                                && $this->sharesBankServiceRef($erp, $slCandidate)) {
                                $near[$sidCandidate] = true;
                            }
                        }
                        if (count($near) === 1) {
                            $narrowed = $near;
                        }
                    }
                    $narrowedHits[$id] = $narrowed;
                    foreach (array_keys($narrowed) as $sid) {
                        $narrowedReverse[$sid][$id] = true;
                    }
                }
                foreach ($narrowedHits as $id => $candidates) {
                    if (count($candidates) !== 1) {
                        $erpResults[$id] = $this->erpPlan('ambiguous', null, 'reference_conflict', null, 'Multiple reference candidates; review required.');
                        $claimedErp[$id] = true;

                        continue;
                    }
                    $sid = array_key_first($candidates);
                    if (count($narrowedReverse[$sid] ?? []) !== 1) {
                        $erpResults[$id] = $this->erpPlan('ambiguous', null, 'reference_conflict', null, 'Multiple ERP entries share this bank reference.');
                        $stmtResults[$sid] = $this->stmtPlan('ambiguous', null, null, '0.00', 'reference_conflict', 'Multiple ERP entries share this bank reference.');
                        $claimedErp[$id] = $claimedStmt[$sid] = true;

                        continue;
                    }
                    $erp = $erpEntries[$id];
                    $sl = $activeStmtLines[$sid];
                    $diff = BankStatementParser::paise($sl->amount) - BankStatementParser::paise($erp->amount);
                    $status = $sl->direction !== $erp->bank_direction ? 'direction_mismatch'
                        : ($diff !== 0 ? 'amount_mismatch' : 'date_mismatch');
                    $clearingDays = $erp->entry_date->diffInDays($sl->value_date);
                    $delayed = $status === 'date_mismatch' && $clearingDays > $tolerance && $clearingDays <= 15;
                    if ($delayed) {
                        $status = 'review';
                    }
                    $note = 'Reference candidate: ERP '.$erp->bank_direction.' '.$erp->amount.' on '.$erp->entry_date->toDateString()
                        .'; bank '.$sl->direction.' '.$sl->amount.' on '.$sl->value_date->toDateString().'. No financial match.';
                    $rule = $delayed ? 'delayed_clearing_review' : 'reference_discrepancy';
                    $erpResults[$id] = $this->erpPlan($status, $sid, $rule, $delayed ? null : $status, $note);
                    $stmtResults[$sid] = $this->stmtPlan($status, $id, [$id], BankStatementParser::decimal($diff), $rule, $note);
                    $claimedErp[$id] = $claimedStmt[$sid] = true;
                }

                // An indexed amount/date/party suggestion remains review-only and is reciprocal.
                $byAmount = $suggestions = $reverseSuggestions = [];
                foreach ($activeStmtLines as $sl) {
                    if (! isset($claimedStmt[$sl->id])) {
                        $byAmount[$sl->direction.'|'.$sl->amount][] = $sl;
                    }
                }
                foreach ($erpEntries as $erp) {
                    if (isset($claimedErp[$erp->id])) {
                        continue;
                    }
                    $pool = $byAmount[$erp->bank_direction.'|'.$erp->amount] ?? [];
                    // Repeated round amounts cannot justify scanning every possible pair or imply uniqueness.
                    if (count($pool) > 200) {
                        continue;
                    }
                    foreach ($pool as $sl) {
                        if (abs($sl->value_date->diffInDays($erp->entry_date)) <= $tolerance && $this->hasVendorHint($erp, $sl)) {
                            $suggestions[$erp->id][$sl->id] = true;
                            $reverseSuggestions[$sl->id][$erp->id] = true;
                        }
                    }
                }
                foreach ($suggestions as $id => $candidates) {
                    $sid = array_key_first($candidates);
                    if (count($candidates) === 1 && count($reverseSuggestions[$sid]) === 1) {
                        $sl = $activeStmtLines[$sid];
                        $via = $bridge['entries'][$id] ?? $bridge['corroborations'][$id] ?? null;
                        $h2hCorroborated = $via && abs($sl->value_date->diffInDays(Carbon::parse($via['date']))) <= max($tolerance, 7);
                        if ($h2hCorroborated) {
                            $note = '3-Way H2H Link: Response #'.$via['payment_id'].' (Inv '.($via['invoice_id'] ?: 'N/A').', '.$via['link'].') paid on '.$via['date'].' corroborates this ERP <-> Bank pair (statement ref differs). Confirm to match.';
                            $erpResults[$id] = $this->erpPlan('review', $sid, 'payment_response_review', null, $note);
                            $erpResults[$id]['match_evidence']['payment_bridge'] = $via;
                            $stmtResults[$sid] = $this->stmtPlan('review', $id, [$id], '0.00', 'payment_response_review', $note);
                        } else {
                            $note = 'Amount, direction, date and party suggest a link; reference evidence is missing. Review only.';
                            $erpResults[$id] = $this->erpPlan('review', $sid, 'amount_date_vendor_review', null, $note);
                            $stmtResults[$sid] = $this->stmtPlan('review', $id, [$id], '0.00', 'amount_date_vendor_review', $note);
                        }
                        $claimedErp[$id] = $claimedStmt[$sid] = true;
                    }
                }

                // Secondary passes strictly on unclaimed remainder (never promote to auto-matched; all stay in review):
                // 1) K===K equal-amount duplicate tickets/invoices first (prevent net batches from swallowing identical pairs)
                $this->matchEqualCountPartyDuplicates($erpEntries, $activeStmtLines, $claimedErp, $claimedStmt, $erpResults, $stmtResults, $tolerance);
                // 2) Consolidated same-vendor + same-date N:1 payouts (e.g. Salary + TA/Arrears or net-of-TDS paid in one NEFT/RTGS)
                $this->matchVendorDateBatches($erpEntries, $activeStmtLines, $claimedErp, $claimedStmt, $erpResults, $stmtResults, max($tolerance, 15));
                // 3) Delayed bank clearing 4..15d beyond narrow tolerance (e.g. month-end payroll cleared next month)
                $this->matchDelayedSuggestions($erpEntries, $activeStmtLines, $claimedErp, $claimedStmt, $erpResults, $stmtResults, $bridge, $tolerance, 15);
                // 4) 1:N split bank tranches (e.g. >₹5 Cr RTGS / GST / EPFO / SBI BG splits)
                $this->matchSplitBankTranches($erpEntries, $activeStmtLines, $claimedErp, $claimedStmt, $erpResults, $stmtResults, max($tolerance, 5));

                $registry = app(BrsPolicyRegistry::class);
                $bankType = $statement->bank_type;
                $automatic = $registry->supports($bankType) && config('bankfiles.'.strtolower($bankType).'_automatic_brs', true);
                $matchingMode = $automatic ? strtolower($bankType).'_automatic' : 'review';
                $automaticSummary = $automatic
                    ? $registry->resolve($bankType)->apply($erpEntries, $activeStmtLines, $bridge, $period, $tolerance, $erpResults, $stmtResults)
                    : null;
                $previousSessionId = DirectBrsSession::where('erp_cash_book_id', $cashBook->id)
                    ->where('bank_statement_id', $statement->id)->max('id');

                $session = DirectBrsSession::create(['user_id' => $cashBook->user_id, 'erp_cash_book_id' => $cashBook->id,
                    'bank_statement_id' => $statement->id, 'date_tolerance' => $tolerance,
                    'bank_closing_balance' => $period['bank_closing'], 'erp_closing_balance' => $period['erp_closing'], 'completed_at' => now()]);
                $matchedCount = $matchedPaise = $unpresentedDr = $uncreditedCr = $unbookedDr = $unbookedCr = $variance = $bounces = 0;
                $sisoDr = $sisoCr = $sisoCount = 0;
                $unresolved = ['erp_dr' => 0, 'erp_cr' => 0, 'bank_dr' => 0, 'bank_cr' => 0];
                $erpWrites = $snapshots = $bankWrites = $buckets = [];
                $stamp = now();
                foreach ($allErp as $erp) {
                    if (! isset($period['erp_ids'][$erp->id])) {
                        $result = $this->erpPlan('out_of_period', null, null, null, 'Outside this reconciliation period; retained in the source book.');
                    } else {
                        $result = $erpResults[$erp->id] ?? $this->erpPlan('unpresented', null, null, null, 'ERP entry has no confirmed bank match in this period.');
                        if ($result['brs_status'] === 'unpresented') {
                            $proof = $bridge['entries'][$erp->id] ?? $bridge['corroborations'][$erp->id] ?? null;
                            if ($proof) {
                                $result['match_evidence']['payment_bridge'] = $proof;
                                $result['match_evidence']['explanation'] .= ' H2H response #'.$proof['payment_id'].' is available; a unique statement link is still missing.';
                            }
                            if (! empty($bridge['unpaid_entries'][$erp->id])) {
                                $result['match_evidence']['h2h_exceptions'] = $bridge['unpaid_entries'][$erp->id];
                                $result['match_evidence']['explanation'] .= ' H2H has an unpaid/rejected response; verify the exception before treating this as a presented payment.';
                            }
                        }
                        $p = BankStatementParser::paise($erp->amount);
                        if (in_array($result['brs_status'], ['matched', 'batch_matched'], true)) {
                            $matchedCount++;
                            $matchedPaise += $p;
                        } else {
                            $unresolved['erp_'.strtolower($erp->bank_direction)] += $p;
                            if (in_array($result['brs_status'], ['unpresented', 'manual_action'], true)) {
                                if ($erp->bank_direction === 'DR') {
                                    $unpresentedDr += $p;
                                } else {
                                    $uncreditedCr += $p;
                                }
                            }
                        }
                    }
                    $serialized = $result;
                    $serialized['match_evidence'] = $result['match_evidence'] === null ? null : json_encode($result['match_evidence'], JSON_THROW_ON_ERROR);
                    $snapshots[] = [
                        'direct_brs_session_id' => $session->id,
                        'erp_cash_book_entry_id' => $erp->id,
                        'brs_status' => $serialized['brs_status'],
                        'matched_statement_line_id' => $serialized['matched_statement_line_id'] ?? null,
                        'match_group_id' => $serialized['match_group_id'] ?? null,
                        'match_rule' => $serialized['match_rule'] ?? null,
                        'discrepancy_type' => $serialized['discrepancy_type'] ?? null,
                        'match_evidence' => $serialized['match_evidence'],
                        'resolution_status' => $serialized['resolution_status'] ?? 'open',
                        'review_note' => $serialized['review_note'] ?? null,
                        'created_at' => $stamp,
                        'updated_at' => $stamp,
                    ];
                    $erpPayload = array_intersect_key($serialized, array_flip([
                        'brs_status', 'matched_statement_line_id', 'match_rule', 'discrepancy_type', 'match_evidence', 'match_group_id',
                    ]));
                    $erpWrites[] = array_replace($erp->getAttributes(), $erpPayload, [
                        'checked_at' => $stamp,
                        'updated_at' => $stamp,
                        'resolution_status' => $serialized['resolution_status'] ?? 'open',
                        'review_note' => $serialized['review_note'] ?? null,
                    ]);
                }
                foreach ($allBank as $sl) {
                    if (isset($period['duplicate_rows'][$sl->source_row])) {
                        $plan = $this->stmtPlan('duplicate', null, null, '0.00', null, 'Exact repeat inside this source statement; counted once.');
                    } elseif (! isset($period['bank_ids'][$sl->id])) {
                        $plan = $this->stmtPlan('out_of_period', null, null, '0.00', null, 'Outside the selected reconciliation period.');
                    } else {
                        $tax = StatementTaxonomy::classify($sl->narration, $sl->direction);
                        $status = match ($tax['key']) {
                            'payment_bounce' => 'unbooked_bounce',
                            'bg_lc_charges', 'bank_fee_gst_itc' => 'unbooked_charge_gst',
                            'tax_statutory' => 'unbooked_tax',
                            'treasury_sweep', 'pool_transfer' => 'unbooked_sweep',
                            default => $sl->direction === 'DR' ? 'unbooked_debit' : 'unbooked_credit',
                        };
                        $plan = $stmtResults[$sl->id] ?? $this->stmtPlan($status, null, null, '0.00', null, $tax['label'].': no confirmed ERP match in this period.');
                        if ($plan['brs_status'] === 'unbooked_bounce' && ! empty($bridge['failed_by_ref'])) {
                            $bounceEvidence = [];
                            foreach ($sl->references ?? [] as $sref) {
                                foreach (StatementReferences::lookupKeys($sref) as $rk => $ruleName) {
                                    foreach ($bridge['failed_by_ref'][$rk] ?? [] as $fb) {
                                        $days = $fb['date'] ? Carbon::parse($fb['date'])->diffInDays($sl->value_date) : -1;
                                        if ($sl->direction === 'CR' && $fb['amount'] === $sl->amount && $days >= 0 && $days <= 15) {
                                            $bounceEvidence[$fb['payment_id']] = $fb;
                                        }
                                    }
                                }
                            }
                            if (count($bounceEvidence) === 1) {
                                $fb = reset($bounceEvidence);
                                $plan['discrepancy_note'] .= ' Exact reference/amount/date H2H evidence: Payment #'.$fb['payment_id'].' (Inv '.($fb['invoice_id'] ?: 'N/A').', '.$fb['beneficiary_name'].', status: '.$fb['outcome'].'). ERP reversal still requires verification.';
                            } elseif (count($bounceEvidence) > 1) {
                                $plan['discrepancy_note'] .= ' Conflicting H2H evidence: payments '.implode(', ', array_keys($bounceEvidence)).'; no unique response link.';
                            }
                        }
                        $p = BankStatementParser::paise($sl->amount);
                        if ($plan['brs_status'] === 'unbooked_sweep') {
                            // SISO facility sweeps (TRANSFER FROM / REVERSAL OF SI) are tracked separately and excluded from operational reconciliation.
                            $sisoCount++;
                            if ($sl->direction === 'DR') {
                                $sisoDr += $p;
                            } else {
                                $sisoCr += $p;
                            }
                            $plan['discrepancy_note'] = $tax['label'].': SISO sweep facility entry (excluded from operational reconciliation).';
                        } else {
                            if (! in_array($plan['brs_status'], ['matched', 'batch_matched'], true)) {
                                $unresolved['bank_'.strtolower($sl->direction)] += $p;
                            }
                            if ($plan['brs_status'] === 'amount_mismatch') {
                                $variance += abs(BankStatementParser::paise($plan['variance_amount']));
                            }
                            if (str_starts_with($plan['brs_status'], 'unbooked_')) {
                                $bounces += $plan['brs_status'] === 'unbooked_bounce' ? 1 : 0;
                                $buckets[$tax['label']] ??= ['count' => 0, 'dr_paise' => 0, 'cr_paise' => 0];
                                $buckets[$tax['label']]['count']++;
                                $buckets[$tax['label']][strtolower($sl->direction).'_paise'] += $p;
                                if ($sl->direction === 'DR') {
                                    $unbookedDr += $p;
                                } else {
                                    $unbookedCr += $p;
                                }
                            }
                        }
                    }
                    $plan['erp_entry_ids'] = $plan['erp_entry_ids'] === null ? null : json_encode($plan['erp_entry_ids'], JSON_THROW_ON_ERROR);
                    $bankWrites[] = [
                        'direct_brs_session_id' => $session->id,
                        'bank_statement_line_id' => $sl->id,
                        'brs_status' => $plan['brs_status'],
                        'erp_cash_book_entry_id' => $plan['erp_cash_book_entry_id'] ?? null,
                        'erp_entry_ids' => $plan['erp_entry_ids'],
                        'variance_amount' => $plan['variance_amount'] ?? '0.00',
                        'match_rule' => $plan['match_rule'] ?? null,
                        'discrepancy_note' => $plan['discrepancy_note'] ?? null,
                        'resolution_status' => $plan['resolution_status'] ?? 'open',
                        'review_note' => $plan['review_note'] ?? null,
                        'evidence' => is_array($plan['evidence'] ?? null) ? json_encode($plan['evidence'], JSON_THROW_ON_ERROR) : ($plan['evidence'] ?? null),
                        'created_at' => $stamp,
                        'updated_at' => $stamp,
                    ];
                }
                foreach (array_chunk($erpWrites, 300) as $chunk) {
                    DB::table('erp_cash_book_entries')->upsert($chunk, ['id'], ['brs_status', 'matched_statement_line_id', 'match_rule', 'discrepancy_type',
                        'match_evidence', 'match_group_id', 'resolution_status', 'review_note', 'checked_at', 'updated_at']);
                }
                foreach (array_chunk($snapshots, 500) as $chunk) {
                    DB::table('direct_brs_erp_states')->insert($chunk);
                }
                foreach (array_chunk($bankWrites, 500) as $chunk) {
                    DB::table('direct_brs_line_states')->insert($chunk);
                }
                // Include BOTH sides of every unresolved operational discrepancy plus the separated SISO sweep net offset in the closing-balance proof.
                $reconciled = $period['bank_closing'] === null ? null : BankStatementParser::paise($period['bank_closing'])
                    - $unresolved['erp_dr'] + $unresolved['erp_cr']
                    + $unresolved['bank_dr'] - $unresolved['bank_cr']
                    + $sisoDr - $sisoCr;
                $rounding = $automaticSummary['rounding'] ?? ['limit'=>'0.00','group_count'=>0,'net'=>'0.00','absolute'=>'0.00'];
                $roundingNet = BankStatementParser::paise($rounding['net']);
                $roundingAbs = BankStatementParser::paise($rounding['absolute']);
                $unadjustedProof = $reconciled !== null && $period['erp_closing'] !== null
                    ? BankStatementParser::decimal($reconciled - BankStatementParser::paise($period['erp_closing'])) : null;
                if ($reconciled !== null) $reconciled += $roundingNet;
                $proof = $reconciled !== null && $period['erp_closing'] !== null
                    ? BankStatementParser::decimal($reconciled - BankStatementParser::paise($period['erp_closing'])) : null;
                $breaksSumPaise = array_sum(array_map(fn ($b) => BankStatementParser::paise($b['difference']), $period['balance_breaks']));
                $openDiffPaise = $period['opening_difference'] !== null ? BankStatementParser::paise($period['opening_difference']) : null;
                $adjustedProof = ($proof !== null && $openDiffPaise !== null)
                    ? BankStatementParser::decimal(BankStatementParser::paise($proof) - $openDiffPaise - $breaksSumPaise) : null;
                $status = ($period['checks'] || $proof !== '0.00' || $variance > 0) ? 'CRITICAL_VARIANCE'
                    : (array_sum($unresolved) > 0 ? 'DISCREPANCIES_FOUND' : 'TALLIED');
                $session->update(['status' => $status, 'matched_count' => $matchedCount, 'matched_amount' => BankStatementParser::decimal($matchedPaise),
                    'unpresented_erp_dr_amount' => BankStatementParser::decimal($unpresentedDr), 'uncredited_erp_cr_amount' => BankStatementParser::decimal($uncreditedCr),
                    'unbooked_bank_dr_amount' => BankStatementParser::decimal($unbookedDr), 'unbooked_bank_cr_amount' => BankStatementParser::decimal($unbookedCr),
                    'variance_amount' => BankStatementParser::decimal($variance + $roundingAbs), 'proof_difference' => $proof,
                    'summary' => ['engine_version' => $automatic ? 6 : 4, 'matching_mode' => $matchingMode,
                        'automatic_rules' => $automaticSummary, 'previous_session_id' => $previousSessionId,
                        'rounding_adjustments' => $rounding, 'unadjusted_proof_difference' => $unadjustedProof,
                        'maker_id' => $actor->id, 'erp_snapshots' => true, 'reference_candidate_limit_rows' => count($overflows),
                        'period_from' => $period['from'], 'period_to' => $period['to'],
                        'bank_opening' => $period['bank_opening'], 'erp_opening' => $period['erp_opening'], 'opening_difference' => $period['opening_difference'],
                        'statement_breaks_total' => BankStatementParser::decimal($breaksSumPaise),
                        'adjusted_proof_difference' => $adjustedProof,
                        'erp_source_difference' => $period['erp_source_difference'], 'source_checks' => $period['checks'], 'balance_breaks' => $period['balance_breaks'],
                        'bank_order_basis' => $period['bank_order_basis'] ?? 'source_row',
                        'reconciled_from_bank' => $reconciled === null ? null : BankStatementParser::decimal($reconciled),
                        'unresolved_totals' => array_map(fn ($v) => BankStatementParser::decimal($v), $unresolved),
                        'siso_sweeps' => [
                            'count' => $sisoCount,
                            'dr' => BankStatementParser::decimal($sisoDr),
                            'cr' => BankStatementParser::decimal($sisoCr),
                            'net' => BankStatementParser::decimal($sisoCr - $sisoDr),
                        ],
                        'erp_row_count' => $erpEntries->count(), 'stmt_row_count' => $selectedBankCount,
                        'erp_outside_period' => $allErp->count() - $erpEntries->count(),
                        'bank_outside_period' => $allBank->filter(fn ($s) => ! isset($period['bank_ids'][$s->id]) && ! isset($period['duplicate_rows'][$s->source_row]))->count(),
                        'payment_bridge' => [
                            'response_records' => $bridge['response_records'],
                            'linked_erp_rows' => $bridge['linked_erp_rows'],
                            'corroborated_erp_rows' => $bridge['corroborated_erp_rows'] ?? 0,
                        ],
                        'bounce_count' => $bounces, 'unbooked_buckets' => array_map(fn ($b) => $b + ['dr' => BankStatementParser::decimal($b['dr_paise']), 'cr' => BankStatementParser::decimal($b['cr_paise'])], $buckets)]]);
                $approvalEvidence = app(BrsApprovalEvidence::class);
                $session->update(['summary' => $session->summary + [
                    'approval_source_hash' => $approvalEvidence->sources($cashBook, $statement),
                    'approval_state_hash' => $approvalEvidence->states($session),
                ]]);
                $overlapAudit = app(BrsOverlapDetector::class)->auditSession($session);
                if ($overlapAudit['double_cleared_bank_lines'] || $overlapAudit['double_cleared_erp_entries'] || $overlapAudit['overlapping_statements']) {
                    if (config('bankfiles.brs_block_overlaps', false) && ($overlapAudit['double_cleared_bank_lines'] || $overlapAudit['double_cleared_erp_entries'])) {
                        throw ValidationException::withMessages([
                            'statement' => 'Cross-session double-clearing blocked: one or more bank lines or ERP entries are already matched in another BRS session.',
                        ]);
                    }
                    $session->update(['summary' => $session->summary + ['overlap_warnings' => $overlapAudit]]);
                }
                $cashBook->update(['status' => 'completed', 'matched_at' => now()]);
                AuditLog::create(['user_id' => $actor->id, 'action' => 'direct_brs_reconciled', 'entity_type' => 'direct_brs_session', 'entity_id' => $session->id,
                    'metadata' => ['erp_cash_book_id' => $cashBook->id, 'bank_statement_id' => $statement->id, 'status' => $status,
                        'period_from' => $period['from'], 'period_to' => $period['to'], 'matched_count' => $matchedCount, 'proof_difference' => $proof,
                        'account_mapping_id' => $mapping->id,
                        'overlap_double_bank' => count($overlapAudit['double_cleared_bank_lines']),
                        'overlap_double_erp' => count($overlapAudit['double_cleared_erp_entries'])],
                    'ip_address' => request()?->ip()]);

                return $session->fresh(['cashBook', 'statement']);
            });
        } finally {
            $lock->release();
            $this->syncCashFlowLinks($actor->id, $cashBook->user_id);
        }
    }

    private function assertSessionMutable(DirectBrsSession $session, string $field = 'manual_match'): void
    {
        $close = strtoupper((string) ($session->close_status ?: 'OPEN'));
        if (in_array($close, ['APPROVED', 'EXPORTED_TO_ORACLE', 'POSTED'], true)) {
            throw ValidationException::withMessages([
                $field => "BRS session #{$session->id} is {$close} and locked against edits.",
            ]);
        }
        if ($field === 'manual_match' && !hash_equals(
            $session->summary['approval_state_hash'] ?? '',
            app(BrsApprovalEvidence::class)->states($session)
        )) {
            throw ValidationException::withMessages([
                $field => 'The saved allocation changed or is missing evidence. Reconcile again before editing manual matches.',
            ]);
        }
    }

    public function resolveErpDiscrepancy(DirectBrsSession $session, ErpCashBookEntry $entry, string $resolutionStatus, string $note, User $actor): void
    {
        DB::transaction(function () use ($session, $entry, $resolutionStatus, $note, $actor) {
            $session = DirectBrsSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            abort_unless($actor->hasAccess('reconciliation.review') && ($actor->canViewAllData() || $actor->id === $session->user_id), 403);
            $this->assertSessionMutable($session, 'resolution');
            if ($entry->erp_cash_book_id !== $session->erp_cash_book_id) {
                abort(404);
            }
            $updated = DB::table('direct_brs_erp_states')->where('direct_brs_session_id', $session->id)
                ->where('erp_cash_book_entry_id', $entry->id)
                ->update(['resolution_status' => $resolutionStatus, 'review_note' => $note, 'updated_at' => now()]);
            abort_unless($updated, 404);
            AuditLog::create([
                'user_id' => $actor->id,
                'action' => 'direct_brs_erp_resolved',
                'entity_type' => 'erp_cash_book_entry',
                'entity_id' => $entry->id,
                'metadata' => ['session_id' => $session->id, 'resolution' => $resolutionStatus, 'note' => $note],
                'ip_address' => request()?->ip(),
            ]);
        });
    }

    public function resolveBankDiscrepancy(DirectBrsSession $session, DirectBrsLineState $lineState, string $resolutionStatus, string $note, User $actor): void
    {
        DB::transaction(function () use ($session, $lineState, $resolutionStatus, $note, $actor) {
            $session = DirectBrsSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            abort_unless($actor->hasAccess('reconciliation.review') && ($actor->canViewAllData() || $actor->id === $session->user_id), 403);
            $this->assertSessionMutable($session, 'resolution');
            if ($lineState->direct_brs_session_id !== $session->id) {
                abort(404);
            }
            $lineState->update(['resolution_status' => $resolutionStatus, 'review_note' => $note]);
            AuditLog::create([
                'user_id' => $actor->id,
                'action' => 'direct_brs_stmt_resolved',
                'entity_type' => 'direct_brs_line_state',
                'entity_id' => $lineState->id,
                'metadata' => ['session_id' => $session->id, 'resolution' => $resolutionStatus, 'note' => $note],
                'ip_address' => request()?->ip(),
            ]);
        });
    }

    /**
     * Audited Maker-Checker promotion of reviewed ERP <-> Bank Statement pairs (up to 50 per batch).
     * Verifies exact amount equality, direction equality, review state, and absence of competing claims.
     */
    private function assertMakerCheckerSeparation(DirectBrsSession $session, User $actor): void
    {
        if (! config('bankfiles.brs_require_maker_checker', false)) {
            return;
        }
        $makerId = (int) ($session->summary['maker_id'] ?? $session->user_id);
        if ($makerId > 0 && $makerId === (int) $actor->id) {
            throw ValidationException::withMessages([
                'approval' => 'Maker-checker policy is enabled: a different authorized Finance checker must approve this session.',
            ]);
        }
    }

    public function approveReviewedMatches(DirectBrsSession $session, array $erpEntryIds, string $note, User $actor, ?string $reviewToken = null): int
    {
        abort_unless($actor->hasAccess('reconciliation.approve') && ($actor->canViewAllData() || $actor->id === $session->user_id), 403);
        $this->assertSessionMutable($session, 'approval');
        $this->assertMakerCheckerSeparation($session, $actor);
        $ids = array_values(array_unique(array_map('intval', array_filter($erpEntryIds, fn ($v) => ctype_digit((string) $v) || is_int($v)))));
        $cleanNote = trim($note);
        if (! $ids || count($ids) > 50 || $cleanNote === '' || mb_strlen($cleanNote) > 2000) {
            throw ValidationException::withMessages(['approval' => 'Select 1 to 50 review candidates and enter a reason (up to 2,000 characters).']);
        }

        $lock = Cache::lock('direct-brs-'.$session->user_id, 600);
        if (! $lock->get()) {
            throw ValidationException::withMessages(['approval' => 'Another BRS run is active for this owner. Please wait.']);
        }

        try {
            return DB::transaction(function () use ($session, $ids, $cleanNote, $actor, $reviewToken) {
                $session = DirectBrsSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
                $this->assertSessionMutable($session, 'approval');
                app(BrsApprovalEvidence::class)->assertCurrent($session, $actor, $reviewToken);
                $erpStates = DB::table('direct_brs_erp_states as s')
                    ->join('erp_cash_book_entries as e', 'e.id', '=', 's.erp_cash_book_entry_id')
                    ->where('s.direct_brs_session_id', $session->id)
                    ->whereIn('s.erp_cash_book_entry_id', $ids)
                    ->select([
                        's.id as state_id', 's.erp_cash_book_entry_id', 's.brs_status', 's.matched_statement_line_id',
                        's.match_group_id', 's.match_rule', 's.match_evidence', 'e.amount', 'e.bank_direction',
                    ])->get();

                if ($erpStates->count() !== count($ids)) {
                    throw ValidationException::withMessages(['approval' => 'One or more selected entries do not belong to this BRS session.']);
                }

                // Auto-expand any sibling ERP rows sharing a batch match_group_id so N:1 batches approve atomically.
                $groupIds = $erpStates->pluck('match_group_id')->filter()->unique()->values()->all();
                if ($groupIds) {
                    $allGroupErps = DB::table('direct_brs_erp_states as s')
                        ->join('erp_cash_book_entries as e', 'e.id', '=', 's.erp_cash_book_entry_id')
                        ->where('s.direct_brs_session_id', $session->id)
                        ->whereIn('s.match_group_id', $groupIds)
                        ->select([
                            's.id as state_id', 's.erp_cash_book_entry_id', 's.brs_status', 's.matched_statement_line_id',
                            's.match_group_id', 's.match_rule', 's.match_evidence', 'e.amount', 'e.bank_direction',
                        ])->get();
                    $erpStates = $erpStates->concat($allGroupErps)->unique('erp_cash_book_entry_id')->values();
                    $ids = $erpStates->pluck('erp_cash_book_entry_id')->all();
                }

                return $this->promoteErpGroupBuckets($session, $erpStates, $cleanNote, $actor, 'direct_brs_review_approved');
            });
        } finally {
            $lock->release();
            $this->syncCashFlowLinks($actor->id, $session->user_id);
        }
    }

    /**
     * One-click Finance approval of all remaining reviewed pairs (optionally scoped by match_rule) in an atomic transaction.
     */
    public function approveAllReviewedMatches(DirectBrsSession $session, ?string $ruleFilter, string $note, User $actor, ?string $reviewToken = null): int
    {
        abort_unless($actor->hasAccess('reconciliation.approve') && ($actor->canViewAllData() || $actor->id === $session->user_id), 403);
        $this->assertSessionMutable($session, 'approval');
        $this->assertMakerCheckerSeparation($session, $actor);
        $cleanNote = trim($note);
        if ($cleanNote === '' || mb_strlen($cleanNote) > 2000) {
            throw ValidationException::withMessages(['approval' => 'Enter a Finance approval reason (up to 2,000 characters).']);
        }
        $allowedRules = ['payment_response_review', 'amount_date_vendor_review', 'vendor_batch_sum_review', 'delayed_clearing_review', 'split_bank_tranche_review', 'equal_amount_party_review'];
        if ($ruleFilter !== null && ! in_array($ruleFilter, $allowedRules, true)) {
            throw ValidationException::withMessages(['approval' => 'Unknown review rule; no approvals were saved.']);
        }

        $lock = Cache::lock('direct-brs-'.$session->user_id, 600);
        if (! $lock->get()) {
            throw ValidationException::withMessages(['approval' => 'Another BRS run is active for this owner. Please wait.']);
        }

        try {
            return DB::transaction(function () use ($session, $ruleFilter, $allowedRules, $cleanNote, $actor, $reviewToken) {
                $session = DirectBrsSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
                $this->assertSessionMutable($session, 'approval');
                app(BrsApprovalEvidence::class)->assertCurrent($session, $actor, $reviewToken);
                $q = DB::table('direct_brs_erp_states as s')
                    ->join('erp_cash_book_entries as e', 'e.id', '=', 's.erp_cash_book_entry_id')
                    ->where('s.direct_brs_session_id', $session->id)
                    ->where('s.brs_status', 'review')
                    ->whereNotNull('s.matched_statement_line_id');
                if ($ruleFilter && in_array($ruleFilter, $allowedRules, true)) {
                    $q->where('s.match_rule', $ruleFilter);
                }
                $erpStates = $q->select([
                    's.id as state_id', 's.erp_cash_book_entry_id', 's.brs_status', 's.matched_statement_line_id',
                    's.match_group_id', 's.match_rule', 's.match_evidence', 'e.amount', 'e.bank_direction',
                ])->get();

                if ($erpStates->isEmpty()) {
                    throw ValidationException::withMessages(['approval' => 'No verified review pairs remain to approve.']);
                }

                return $this->promoteErpGroupBuckets($session, $erpStates, $cleanNote, $actor, 'direct_brs_review_bulk_approved');
            });
        } finally {
            $lock->release();
            $this->syncCashFlowLinks($actor->id, $session->user_id);
        }
    }

    private function promoteErpGroupBuckets(DirectBrsSession $session, $erpStates, string $cleanNote, User $actor, string $auditAction): int
    {
        $allStmtIds = [];
        $claimsPerStmt = [];
        $erpGroupBuckets = [];
        $ids = [];
        foreach ($erpStates as $es) {
            if ($es->brs_status !== 'review' || ! $es->matched_statement_line_id) {
                throw ValidationException::withMessages(['approval' => 'An entry is no longer in review status. Refresh the page and try again.']);
            }
            $ids[] = (int) $es->erp_cash_book_entry_id;
            $ev = $es->match_evidence ? json_decode($es->match_evidence, true) : [];
            $bankIds = $ev['group_statement_line_ids'] ?? $ev['split_statement_line_ids'] ?? [];
            $splitIds = is_array($bankIds) ? array_values(array_unique(array_map('intval', $bankIds))) : [];
            $sidsForErp = $splitIds ?: [(int) $es->matched_statement_line_id];
            $bucketKey = $es->match_group_id ?: ('single:'.$es->erp_cash_book_entry_id);
            $erpGroupBuckets[$bucketKey]['erps'][] = $es;
            foreach ($sidsForErp as $sid) {
                $erpGroupBuckets[$bucketKey]['sids'][$sid] = true;
                $allStmtIds[$sid] = true;
                $claimsPerStmt[$sid][$bucketKey] = true;
            }
        }
        foreach ($claimsPerStmt as $sid => $bucketsForStmt) {
            if (count($bucketsForStmt) > 1) {
                throw ValidationException::withMessages(['approval' => 'Selected review items conflict on the same bank statement line.']);
            }
        }

        $stmtStates = DirectBrsLineState::where('direct_brs_session_id', $session->id)
            ->whereIn('bank_statement_line_id', array_keys($allStmtIds))
            ->with('statementLine:id,amount,direction')
            ->get()
            ->keyBy('bank_statement_line_id');

        $summary = $session->summary ?? [];
        $unresolved = $summary['unresolved_totals'] ?? [
            'erp_dr' => $session->unpresented_erp_dr_amount,
            'erp_cr' => $session->uncredited_erp_cr_amount,
            'bank_dr' => $session->unbooked_bank_dr_amount,
            'bank_cr' => $session->unbooked_bank_cr_amount,
        ];
        $erpDrPaise = BankStatementParser::paise($unresolved['erp_dr']);
        $erpCrPaise = BankStatementParser::paise($unresolved['erp_cr']);
        $bankDrPaise = BankStatementParser::paise($unresolved['bank_dr']);
        $bankCrPaise = BankStatementParser::paise($unresolved['bank_cr']);
        $matchedPaise = BankStatementParser::paise($session->matched_amount);
        $matchedCount = (int) $session->matched_count;

        $stamp = now();
        $erpStateUpdates = [];
        $erpEntryUpdates = [];
        foreach ($erpGroupBuckets as $bucket) {
            $erps = $bucket['erps'];
            $sids = array_keys($bucket['sids']);
            $memberIds = array_map(fn ($es) => (int) $es->erp_cash_book_entry_id, $erps);
            sort($memberIds);
            $erpDrGroup = $erpCrGroup = 0;
            foreach ($erps as $es) {
                $esAmt = Money::parse((string) $es->amount) ?? '';
                if ($esAmt === '' || ! in_array($es->bank_direction, ['DR', 'CR'], true)) {
                    throw ValidationException::withMessages(['approval' => 'Amount or direction mismatch inside selected batch. No approvals were saved.']);
                }
                $p = BankStatementParser::paise($esAmt);
                if ($es->bank_direction === 'DR') {
                    $erpDrGroup += $p;
                } else {
                    $erpCrGroup += $p;
                }
            }
            $stmtDrGroup = $stmtCrGroup = 0;
            foreach ($sids as $sid) {
                $ss = $stmtStates[$sid] ?? null;
                $sl = $ss?->statementLine;
                $slAmount = Money::parse((string) ($sl?->amount ?? '')) ?? '';
                if (! $ss || ! $sl || $ss->brs_status !== 'review' || $slAmount === '') {
                    throw ValidationException::withMessages(['approval' => 'Amount, direction, or bank statement evidence changed for a selected row. No approvals were saved.']);
                }
                $reciprocal = array_map('intval', $ss->erp_entry_ids ?? []);
                sort($reciprocal);
                if ($reciprocal !== $memberIds || ! in_array($sl->direction, ['DR', 'CR'], true)) {
                    throw ValidationException::withMessages(['approval' => 'The whole reciprocal allocation group must be confirmed together.']);
                }
                $p = BankStatementParser::paise($slAmount);
                if ($sl->direction === 'DR') {
                    $stmtDrGroup += $p;
                } else {
                    $stmtCrGroup += $p;
                }
            }
            if (($erpDrGroup - $erpCrGroup) !== ($stmtDrGroup - $stmtCrGroup) || ($erpDrGroup + $erpCrGroup) === 0) {
                throw ValidationException::withMessages(['approval' => 'Amount, direction, or bank statement evidence changed for a selected row. No approvals were saved.']);
            }

            foreach ($erps as $es) {
                $ev = $es->match_evidence ? json_decode($es->match_evidence, true) : [];
                $ev = is_array($ev) ? $ev : [];
                $ev['decision'] = 'review_approved';
                $ev['approved_by'] = $actor->id;
                $ev['approved_at'] = $stamp->toIso8601String();
                $ev['approval_note'] = $cleanNote;
                $ev['explanation'] = 'Finance approved reviewed match: '.$cleanNote;
                $evJson = json_encode($ev, JSON_THROW_ON_ERROR);

                $erpStateUpdates[] = $es->state_id;
                $erpEntryUpdates[$es->state_id] = $evJson;
                $matchedCount++;
            }
            $matchedPaise += ($erpDrGroup + $erpCrGroup);
            $erpDrPaise -= $erpDrGroup;
            $erpCrPaise -= $erpCrGroup;
            $bankDrPaise -= $stmtDrGroup;
            $bankCrPaise -= $stmtCrGroup;
            if (min($erpDrPaise, $erpCrPaise, $bankDrPaise, $bankCrPaise) < 0) {
                throw ValidationException::withMessages(['approval' => 'Stored unresolved totals do not cover the selected group. Re-run reconciliation.']);
            }
        }

        foreach (array_chunk($erpStateUpdates, 500) as $stateChunk) {
            DB::table('direct_brs_erp_states')->whereIn('id', $stateChunk)->update([
                'brs_status' => 'matched',
                'match_rule' => 'review_approved',
                'discrepancy_type' => null,
                'resolution_status' => 'approved',
                'review_note' => $cleanNote,
                'updated_at' => $stamp,
            ]);
        }
        foreach (array_chunk($erpEntryUpdates, 200, true) as $updates) {
            $case = 'CASE id ';
            $bindings = [];
            foreach ($updates as $stateId => $json) {
                $case .= 'WHEN ? THEN ? ';
                array_push($bindings, $stateId, $json);
            }
            $case .= 'ELSE match_evidence END';
            $placeholders = implode(',', array_fill(0, count($updates), '?'));
            DB::update('UPDATE direct_brs_erp_states SET match_evidence = '.$case.' WHERE id IN ('.$placeholders.')',
                [...$bindings, ...array_keys($updates)]);
        }
        foreach (array_chunk(array_keys($allStmtIds), 500) as $stmtChunk) {
            DirectBrsLineState::where('direct_brs_session_id', $session->id)
                ->whereIn('bank_statement_line_id', $stmtChunk)
                ->update([
                    'brs_status' => 'matched',
                    'match_rule' => 'review_approved',
                    'resolution_status' => 'approved',
                    'review_note' => $cleanNote,
                    'discrepancy_note' => 'Finance approved reviewed match: '.$cleanNote,
                    'updated_at' => $stamp,
                ]);
        }

        $summary['unresolved_totals'] = [
            'erp_dr' => BankStatementParser::decimal($erpDrPaise),
            'erp_cr' => BankStatementParser::decimal($erpCrPaise),
            'bank_dr' => BankStatementParser::decimal($bankDrPaise),
            'bank_cr' => BankStatementParser::decimal($bankCrPaise),
        ];

        $stillUnresolved = DB::table('direct_brs_erp_states')->where('direct_brs_session_id', $session->id)
            ->whereNotIn('brs_status', ['matched', 'batch_matched', 'out_of_period'])->exists()
            || $session->lineStates()->whereNotIn('brs_status', ['matched', 'batch_matched', 'out_of_period', 'duplicate', 'unbooked_sweep'])->exists();
        $status = ($summary['source_checks'] ?? []) || $session->proof_difference !== '0.00' || BankStatementParser::paise($session->variance_amount) > 0
            ? 'CRITICAL_VARIANCE' : ($stillUnresolved ? 'DISCREPANCIES_FOUND' : 'TALLIED');
        $session->update([
            'matched_count' => $matchedCount,
            'matched_amount' => BankStatementParser::decimal($matchedPaise),
            'status' => $status,
            'summary' => $summary,
        ]);
        $summary['approval_state_hash'] = app(BrsApprovalEvidence::class)->states($session);
        $session->update(['summary' => $summary]);

        AuditLog::create([
            'user_id' => $actor->id,
            'action' => $auditAction,
            'entity_type' => 'direct_brs_session',
            'entity_id' => $session->id,
            'metadata' => ['count' => count($ids), 'maker_id' => $summary['maker_id'],
                'erp_entry_ids' => $ids, 'bank_line_ids' => array_keys($allStmtIds),
                'source_hash' => $summary['approval_source_hash'], 'note' => $cleanNote],
            'ip_address' => request()?->ip(),
        ]);

        return count($ids);
    }

    /**
     * Atomically pair selected unresolved ERP cash book entry/entries with unresolved Bank statement line(s)
     * inside an existing BRS session, enforcing exact signed paise conservation and refreshing all session proofs.
     *
     * @return array{matched_count:int, bank_count:int, status:string, amount:string, group_id:string}
     */
    public function manualMatchPairs(DirectBrsSession $session, array $erpEntryIds, array $bankLineIds, string $note, User $actor, bool $allowVariance = false): array
    {
        abort_unless($actor->is_active && $actor->hasAccess('reconciliation.approve')
            && ($actor->canViewAllData() || $actor->id === $session->user_id), 403);

        $erpIds = array_values(array_unique(array_map('intval', array_filter($erpEntryIds, fn ($v) => ctype_digit((string) $v) || is_int($v)))));
        $bankIds = array_values(array_unique(array_map('intval', array_filter($bankLineIds, fn ($v) => ctype_digit((string) $v) || is_int($v)))));
        $cleanNote = trim($note);
        if (! $erpIds || ! $bankIds || count($erpIds) > 100 || count($bankIds) > 100 || $cleanNote === '' || mb_strlen($cleanNote) > 2000) {
            throw ValidationException::withMessages(['manual_match' => 'Select 1–100 unresolved ERP entries and 1–100 unresolved Bank lines, and enter a match note (up to 2,000 chars).']);
        }

        $lock = Cache::lock('direct-brs-'.$session->user_id, 600);
        if (! $lock->get()) {
            throw ValidationException::withMessages(['manual_match' => 'Another BRS operation is active for this owner. Please wait.']);
        }

        try {
            return DB::transaction(function () use ($session, $erpIds, $bankIds, $cleanNote, $actor, $allowVariance) {
                $session = DirectBrsSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
                $this->assertSessionMutable($session, 'manual_match');
                $this->assertMakerCheckerSeparation($session, $actor);
                $fingerprint = $session->summary['approval_source_hash'] ?? '';
                if (! $fingerprint || ! hash_equals($fingerprint, app(BrsApprovalEvidence::class)->sources($session->cashBook, $session->statement, true))) {
                    throw ValidationException::withMessages(['manual_match' => 'Sources, account mapping, H2H responses or matching policy changed. Re-run reconciliation before making new manual matches.']);
                }

                $isLatestSession = (int) DirectBrsSession::where('erp_cash_book_id', $session->erp_cash_book_id)
                    ->where('bank_statement_id', $session->bank_statement_id)
                    ->max('id') === (int) $session->id;

                $res = $this->applyManualPairInTransaction($session, $isLatestSession, $erpIds, $bankIds, $cleanNote, $actor, $allowVariance);

                $this->recalculateSessionTotals($session);

                AuditLog::create([
                    'user_id' => $actor->id,
                    'action' => 'direct_brs_manual_matched',
                    'entity_type' => 'direct_brs_session',
                    'entity_id' => $session->id,
                    'metadata' => [
                        'group_id' => $res['group_id'],
                        'erp_entry_ids' => $res['erp_ids'],
                        'bank_line_ids' => $res['bank_ids'],
                        'net_amount' => BankStatementParser::decimal($res['erp_net']),
                        'note' => $cleanNote,
                    ],
                    'ip_address' => request()?->ip(),
                ]);

                return [
                    'matched_count' => $res['matched_count'],
                    'bank_count' => $res['bank_count'],
                    'status' => $res['status'],
                    'amount' => $res['amount'],
                    'group_id' => $res['group_id'],
                ];
            });
        } finally {
            $lock->release();
            $this->syncCashFlowLinks($actor->id, $session->user_id);
        }
    }

    /**
     * Atomically confirm multiple non-overlapping Suggested Counterpart groups in a single audit-logged transaction.
     *
     * @param  array<int, array{erp_entry_ids: array<int, int>, bank_line_ids: array<int, int>}>  $pairs
     */
    public function manualMatchBatch(DirectBrsSession $session, array $pairs, string $note, User $actor, bool $allowVariance = false): array
    {
        abort_unless($actor->is_active && $actor->hasAccess('reconciliation.approve')
            && ($actor->canViewAllData() || $actor->id === $session->user_id), 403);

        $cleanNote = trim($note);
        if (! $pairs || count($pairs) > 200 || $cleanNote === '' || mb_strlen($cleanNote) > 2000) {
            throw ValidationException::withMessages(['manual_match' => 'Select 1–200 suggested counterpart pairs and enter an audit note (up to 2,000 chars).']);
        }

        $normalized = [];
        $seenErp = [];
        $seenBank = [];
        foreach ($pairs as $pair) {
            $eIds = array_values(array_unique(array_map('intval', array_filter($pair['erp_entry_ids'] ?? [], fn ($v) => ctype_digit((string) $v) || is_int($v)))));
            $bIds = array_values(array_unique(array_map('intval', array_filter($pair['bank_line_ids'] ?? [], fn ($v) => ctype_digit((string) $v) || is_int($v)))));
            if (! $eIds || ! $bIds || count($eIds) > 20 || count($bIds) > 20) {
                throw ValidationException::withMessages(['manual_match' => 'Each suggested pair must include valid ERP and Bank IDs.']);
            }
            foreach ($eIds as $eid) {
                if (isset($seenErp[$eid])) {
                    throw ValidationException::withMessages(['manual_match' => 'Duplicate ERP entry detected across selected suggested pairs.']);
                }
                $seenErp[$eid] = true;
            }
            foreach ($bIds as $bid) {
                if (isset($seenBank[$bid])) {
                    throw ValidationException::withMessages(['manual_match' => 'Duplicate Bank line detected across selected suggested pairs.']);
                }
                $seenBank[$bid] = true;
            }
            $normalized[] = ['erp_ids' => $eIds, 'bank_ids' => $bIds];
        }

        $lock = Cache::lock('direct-brs-'.$session->user_id, 600);
        if (! $lock->get()) {
            throw ValidationException::withMessages(['manual_match' => 'Another BRS operation is active for this owner. Please wait.']);
        }

        try {
            return DB::transaction(function () use ($session, $normalized, $cleanNote, $actor, $allowVariance) {
                $session = DirectBrsSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
                $this->assertSessionMutable($session, 'manual_match');
                $this->assertMakerCheckerSeparation($session, $actor);
                $fingerprint = $session->summary['approval_source_hash'] ?? '';
                if (! $fingerprint || ! hash_equals($fingerprint, app(BrsApprovalEvidence::class)->sources($session->cashBook, $session->statement, true))) {
                    throw ValidationException::withMessages(['manual_match' => 'Sources, account mapping, H2H responses or matching policy changed. Re-run reconciliation before confirming suggested pairs.']);
                }

                $isLatestSession = (int) DirectBrsSession::where('erp_cash_book_id', $session->erp_cash_book_id)
                    ->where('bank_statement_id', $session->bank_statement_id)
                    ->max('id') === (int) $session->id;

                $erpTotal = 0;
                $bankTotal = 0;
                $absPaise = 0;
                $groupIds = [];
                foreach ($normalized as $pair) {
                    $res = $this->applyManualPairInTransaction($session, $isLatestSession, $pair['erp_ids'], $pair['bank_ids'], $cleanNote, $actor, $allowVariance);
                    $erpTotal += $res['matched_count'];
                    $bankTotal += $res['bank_count'];
                    $absPaise += $res['erp_abs'];
                    $groupIds[] = $res['group_id'];
                }

                $this->recalculateSessionTotals($session);

                AuditLog::create([
                    'user_id' => $actor->id,
                    'action' => 'direct_brs_manual_batch_matched',
                    'entity_type' => 'direct_brs_session',
                    'entity_id' => $session->id,
                    'metadata' => [
                        'pair_count' => count($groupIds),
                        'group_ids' => $groupIds,
                        'erp_count' => $erpTotal,
                        'bank_count' => $bankTotal,
                        'amount' => BankStatementParser::decimal($absPaise),
                        'note' => $cleanNote,
                    ],
                    'ip_address' => request()?->ip(),
                ]);

                return [
                    'pair_count' => count($groupIds),
                    'matched_count' => $erpTotal,
                    'bank_count' => $bankTotal,
                    'amount' => BankStatementParser::decimal($absPaise),
                ];
            });
        } finally {
            $lock->release();
            $this->syncCashFlowLinks($actor->id, $session->user_id);
        }
    }

    /**
     * Inspect eligible manual side-by-side groups from an earlier run on the same ERP/statement pair
     * without mutating any state (used for UI banner + carry-forward execution).
     *
     * @return array{source_session_id:int, eligible_groups:int, skipped_groups:int, total_source_groups:int, groups:array<int, array<string,mixed>>}|null
     */
    public function previewManualCarryForward(DirectBrsSession $target, ?DirectBrsSession $source = null, bool $shareOrg = false): ?array
    {
        $source ??= DirectBrsSession::where('erp_cash_book_id', $target->erp_cash_book_id)
            ->where('bank_statement_id', $target->bank_statement_id)
            ->when(! $shareOrg, fn ($q) => $q->where('user_id', $target->user_id))
            ->where('id', '<', $target->id)
            ->whereIn('id', DB::table('direct_brs_erp_states')
                ->whereIn('brs_status', ['matched', 'batch_matched'])
                ->where('match_rule', 'manual_side_by_side')
                ->select('direct_brs_session_id')
                ->distinct())
            ->latest('id')
            ->first();

        if (! $source || $source->id >= $target->id
            || $source->erp_cash_book_id !== $target->erp_cash_book_id
            || $source->bank_statement_id !== $target->bank_statement_id
            || (! $shareOrg && $source->user_id !== $target->user_id)) {
            return null;
        }

        $srcErp = ErpCashBookEntry::forBrsSession($source)
            ->whereIn('result.brs_status', ['matched', 'batch_matched'])
            ->where('result.match_rule', 'manual_side_by_side')
            ->orderBy('source_row')
            ->get();

        if ($srcErp->isEmpty()) {
            return null;
        }

        $tgtErpStatus = DB::table('direct_brs_erp_states')
            ->where('direct_brs_session_id', $target->id)
            ->pluck('brs_status', 'erp_cash_book_entry_id')
            ->all();

        $held = DB::table('direct_brs_erp_states')->where('direct_brs_session_id', $target->id)
            ->whereIn('discrepancy_type', ['h2h_rejection_conflict','source_balance_break'])
            ->pluck('erp_cash_book_entry_id')->flip();
        $tgtBankStatus = DB::table('direct_brs_line_states')
            ->where('direct_brs_session_id', $target->id)
            ->where(fn ($q) => $q->whereNull('match_rule')->orWhereNotIn('match_rule', ['source_balance_break','h2h_rejection_conflict']))
            ->pluck('brs_status', 'bank_statement_line_id')
            ->all();

        $groups = [];
        $eligible = 0;
        $skipped = 0;
        $blockedErp = ['matched', 'batch_matched', 'out_of_period'];
        $blockedBank = ['matched', 'batch_matched', 'duplicate', 'out_of_period', 'unbooked_sweep'];

        foreach ($srcErp->groupBy(fn ($e) => $e->match_group_id ?: ('erp-'.$e->id)) as $gid => $erps) {
            $leader = $erps->first();
            $ev = is_array($leader->match_evidence) ? $leader->match_evidence : [];
            $eIds = $erps->pluck('id')->map(fn ($v) => (int) $v)->unique()->values()->all();
            $bIds = [];
            foreach ($erps as $e) {
                if ($e->matched_statement_line_id) {
                    $bIds[] = (int) $e->matched_statement_line_id;
                }
                $eEv = is_array($e->match_evidence) ? $e->match_evidence : [];
                foreach ($eEv['group_statement_line_ids'] ?? [] as $bid) {
                    if ($bid) {
                        $bIds[] = (int) $bid;
                    }
                }
            }
            $bIds = array_values(array_unique($bIds));

            $ok = ! empty($eIds) && ! empty($bIds);
            foreach ($eIds as $eid) {
                if (isset($held[$eid]) || ! isset($tgtErpStatus[$eid]) || in_array($tgtErpStatus[$eid], $blockedErp, true)) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                foreach ($bIds as $bid) {
                    if (! isset($tgtBankStatus[$bid]) || in_array($tgtBankStatus[$bid], $blockedBank, true)) {
                        $ok = false;
                        break;
                    }
                }
            }

            if ($ok) {
                $eligible++;
                $origNote = trim((string) ($ev['manual_note'] ?? $leader->review_note ?? 'Manual match'));
                $hasVariance = ((int) ($ev['manual_variance_paise'] ?? $ev['variance_paise'] ?? 0)) !== 0;
                $groups[] = [
                    'source_group_id' => (string) $gid,
                    'erp_ids' => $eIds,
                    'bank_ids' => $bIds,
                    'note' => mb_substr("Carried forward from Run #{$source->id} — {$origNote}", 0, 2000),
                    'allow_variance' => $hasVariance,
                ];
            } else {
                $skipped++;
            }
        }

        return [
            'source_session_id' => (int) $source->id,
            'eligible_groups' => $eligible,
            'skipped_groups' => $skipped,
            'total_source_groups' => $eligible + $skipped,
            'groups' => $groups,
        ];
    }

    /**
     * Re-verify and carry forward non-conflicting manual side-by-side groups from an earlier run
     * on the exact same ERP cash book and bank statement.
     *
     * @return array{source_session_id:int, carried_groups:int, skipped_groups:int, erp_count:int, bank_count:int, amount:string, group_ids:array<int,string>}
     */
    public function carryForwardManualMatches(DirectBrsSession $target, DirectBrsSession $source, User $actor): array
    {
        abort_unless($actor->is_active && $actor->hasAccess('reconciliation.approve')
            && ($actor->canViewAllData() || $actor->id === $target->user_id), 403);

        if ($target->id <= $source->id
            || $target->erp_cash_book_id !== $source->erp_cash_book_id
            || $target->bank_statement_id !== $source->bank_statement_id
            || (! $actor->canViewAllData() && $target->user_id !== $source->user_id)) {
            throw ValidationException::withMessages(['manual_match' => 'Source and target sessions must belong to the exact same ERP book and bank statement.']);
        }

        $lock = Cache::lock('direct-brs-'.$target->user_id, 600);
        if (! $lock->get()) {
            throw ValidationException::withMessages(['manual_match' => 'Another BRS operation is active for this owner. Please wait.']);
        }

        try {
            return DB::transaction(function () use ($target, $source, $actor) {
                $target = DirectBrsSession::whereKey($target->id)->lockForUpdate()->firstOrFail();
                $this->assertSessionMutable($target, 'manual_match');
                $this->assertMakerCheckerSeparation($target, $actor);
                $fingerprint = $target->summary['approval_source_hash'] ?? '';
                if (! $fingerprint || ! hash_equals($fingerprint, app(BrsApprovalEvidence::class)->sources($target->cashBook, $target->statement, true))) {
                    throw ValidationException::withMessages(['manual_match' => 'Sources, account mapping, H2H responses or matching policy changed. Re-run reconciliation before carrying forward manual matches.']);
                }

                $source = DirectBrsSession::whereKey($source->id)->lockForUpdate()->firstOrFail();
                if (! hash_equals($source->summary['approval_state_hash'] ?? '', app(BrsApprovalEvidence::class)->states($source))) {
                    throw ValidationException::withMessages(['manual_match' => 'Previous allocation evidence has changed. Review the original run.']);
                }
                $preview = $this->previewManualCarryForward($target, $source, $actor->canViewAllData());
                if (! $preview || $preview['eligible_groups'] === 0) {
                    throw ValidationException::withMessages(['manual_match' => 'No eligible open manual matches remain to carry forward from Run #'.$source->id.'.']);
                }

                $isLatestSession = (int) DirectBrsSession::where('erp_cash_book_id', $target->erp_cash_book_id)
                    ->where('bank_statement_id', $target->bank_statement_id)
                    ->max('id') === (int) $target->id;

                $erpTotal = 0;
                $bankTotal = 0;
                $absPaise = 0;
                $groupIds = [];
                $carried = 0;
                $skipped = (int) $preview['skipped_groups'];

                foreach ($preview['groups'] as $grp) {
                    try {
                        $res = $this->applyManualPairInTransaction(
                            $target,
                            $isLatestSession,
                            $grp['erp_ids'],
                            $grp['bank_ids'],
                            $grp['note'],
                            $actor,
                            (bool) $grp['allow_variance']
                        );
                        $erpTotal += $res['matched_count'];
                        $bankTotal += $res['bank_count'];
                        $absPaise += $res['erp_abs'];
                        $groupIds[] = $res['group_id'];
                        $carried++;
                    } catch (ValidationException) {
                        $skipped++;
                    }
                }

                $this->recalculateSessionTotals($target);

                AuditLog::create([
                    'user_id' => $actor->id,
                    'action' => 'direct_brs_manual_carried_forward',
                    'entity_type' => 'direct_brs_session',
                    'entity_id' => $target->id,
                    'metadata' => [
                        'source_session_id' => $source->id,
                        'carried_groups' => $carried,
                        'skipped_groups' => $skipped,
                        'group_ids' => $groupIds,
                        'erp_count' => $erpTotal,
                        'bank_count' => $bankTotal,
                        'amount' => BankStatementParser::decimal($absPaise),
                    ],
                    'ip_address' => request()?->ip(),
                ]);

                return [
                    'source_session_id' => (int) $source->id,
                    'carried_groups' => $carried,
                    'skipped_groups' => $skipped,
                    'erp_count' => $erpTotal,
                    'bank_count' => $bankTotal,
                    'amount' => BankStatementParser::decimal($absPaise),
                    'group_ids' => $groupIds,
                ];
            });
        } finally {
            $lock->release();
            $this->syncCashFlowLinks($actor->id, $target->user_id);
        }
    }

    /** @return array{matched_count: int, bank_count: int, status: string, amount: string, erp_abs: int, erp_net: int, erp_ids: array<int, int>, bank_ids: array<int, int>, group_id: string} */
    private function applyManualPairInTransaction(DirectBrsSession $session, bool $isLatestSession, array $erpIds, array $bankIds, string $cleanNote, User $actor, bool $allowVariance): array
    {
        $erpStates = DB::table('direct_brs_erp_states as s')
            ->join('erp_cash_book_entries as e', 'e.id', '=', 's.erp_cash_book_entry_id')
            ->where('s.direct_brs_session_id', $session->id)
            ->whereIn('s.erp_cash_book_entry_id', $erpIds)
            ->select([
                's.id as state_id', 's.erp_cash_book_entry_id', 's.brs_status', 's.matched_statement_line_id',
                's.match_group_id', 's.match_rule', 's.discrepancy_type', 's.match_evidence', 's.resolution_status', 's.review_note',
                'e.amount', 'e.bank_direction',
            ])->get();

        if ($erpStates->count() !== count($erpIds)) {
            throw ValidationException::withMessages(['manual_match' => 'One or more selected ERP entries do not belong to this BRS session.']);
        }
        foreach ($erpStates as $es) {
            if (in_array($es->discrepancy_type, ['h2h_rejection_conflict','source_balance_break'], true)) {
                throw ValidationException::withMessages(['manual_match' => 'Resolve conflicting bank evidence before allocating this payment.']);
            }
            if (in_array($es->brs_status, ['matched', 'batch_matched', 'duplicate', 'out_of_period'], true)) {
                throw ValidationException::withMessages(['manual_match' => 'One or more selected ERP entries are already matched or outside the period. Refresh and try again.']);
            }
        }

        $bankStates = DirectBrsLineState::where('direct_brs_session_id', $session->id)
            ->whereIn('bank_statement_line_id', $bankIds)
            ->with('statementLine:id,amount,direction,source_row')
            ->get();

        if ($bankStates->count() !== count($bankIds)) {
            throw ValidationException::withMessages(['manual_match' => 'One or more selected bank statement lines do not belong to this BRS session.']);
        }
        foreach ($bankStates as $bs) {
            if (in_array($bs->match_rule, ['source_balance_break','h2h_rejection_conflict'], true) || ! $bs->statementLine || in_array($bs->brs_status, ['matched', 'batch_matched', 'duplicate', 'out_of_period', 'unbooked_sweep'], true)) {
                throw ValidationException::withMessages(['manual_match' => 'One or more selected bank lines are already matched or excluded (sweep/duplicate/out-of-period).']);
            }
        }

        $erpNet = 0;
        $erpAbs = 0;
        foreach ($erpStates as $es) {
            $p = BankStatementParser::paise((string) $es->amount);
            $erpAbs += $p;
            $erpNet += $p * ($es->bank_direction === 'DR' ? 1 : -1);
        }
        $bankNet = 0;
        foreach ($bankStates as $bs) {
            $p = BankStatementParser::paise((string) $bs->statementLine->amount);
            $bankNet += $p * ($bs->statementLine->direction === 'DR' ? 1 : -1);
        }

        $variancePaise = $bankNet - $erpNet;
        $absVariance = abs($variancePaise);
        $maxAuthorizedVariance = BrsAmountTolerance::limit();
        if (! BrsAmountTolerance::accepts($erpNet, $bankNet, $maxAuthorizedVariance) || ($variancePaise !== 0 && ! $allowVariance)) {
            $msg = $variancePaise !== 0 && $absVariance <= $maxAuthorizedVariance
                ? sprintf(
                    'Amounts differ by ₹%s (ERP ₹%s vs Bank ₹%s). Tick "Authorize rounding variance" and explain the difference to match.',
                    BankStatementParser::decimal($absVariance),
                    BankStatementParser::decimal($erpNet),
                    BankStatementParser::decimal($bankNet)
                )
                : sprintf(
                    'Amounts do not balance: ERP net ₹%s vs Bank net ₹%s (difference ₹%s). Net directions must agree and the whole-group difference must not exceed the configured INR 1.00 maximum.',
                    BankStatementParser::decimal($erpNet),
                    BankStatementParser::decimal($bankNet),
                    BankStatementParser::decimal($erpNet - $bankNet)
                );
            throw ValidationException::withMessages(['manual_match' => $msg]);
        }

        sort($erpIds);
        sort($bankIds);
        $isGroup = count($erpIds) > 1 || count($bankIds) > 1;
        $targetStatus = $isGroup ? 'batch_matched' : 'matched';
        $groupId = (string) Str::uuid();
        $stamp = now();

        $prevBankMap = [];
        foreach ($bankStates as $bs) {
            $prevBankMap[$bs->bank_statement_line_id] = [
                'brs_status' => $bs->brs_status,
                'match_rule' => $bs->match_rule,
                'discrepancy_note' => $bs->discrepancy_note,
                'variance_amount' => $bs->variance_amount,
                'resolution_status' => $bs->resolution_status,
                'review_note' => $bs->review_note,
            ];
        }

        $leaderWritten = false;
        foreach ($erpStates as $es) {
            $existingEv = $es->match_evidence ? json_decode($es->match_evidence, true) : [];
            $isLeader = ! $leaderWritten;
            $leaderWritten = true;
            $evidence = [
                'decision' => 'manual_side_by_side',
                'explanation' => ($variancePaise !== 0
                    ? 'Manually matched side-by-side with authorized ₹'.BankStatementParser::decimal($absVariance).' variance by '.$actor->name.': '
                    : 'Manually matched side-by-side by '.$actor->name.': ').$cleanNote,
                'erp_entry_ids' => $erpIds,
                'group_statement_line_ids' => $bankIds,
                'individual_allocation_known' => ! $isGroup,
                'signed_erp_paise' => $erpNet,
                'signed_bank_paise' => $bankNet,
                'manual_variance_paise' => $isLeader ? $variancePaise : 0,
                'manual_variance_group_leader' => $isLeader,
                'manual_matched_by' => $actor->id,
                'manual_matched_at' => $stamp->toIso8601String(),
                'manual_note' => $cleanNote,
                'previous_erp_state' => [
                    'brs_status' => $es->brs_status,
                    'match_rule' => $es->match_rule,
                    'discrepancy_type' => $es->discrepancy_type,
                    'matched_statement_line_id' => $es->matched_statement_line_id,
                    'match_group_id' => $es->match_group_id,
                    'resolution_status' => $es->resolution_status,
                    'review_note' => $es->review_note,
                    'explanation' => is_array($existingEv) ? ($existingEv['explanation'] ?? null) : null,
                ],
                'previous_bank_states' => $prevBankMap,
            ];
            $evJson = json_encode($evidence, JSON_THROW_ON_ERROR);

            DB::table('direct_brs_erp_states')->where('id', $es->state_id)->update([
                'brs_status' => $targetStatus,
                'matched_statement_line_id' => $bankIds[0],
                'match_group_id' => $groupId,
                'match_rule' => 'manual_side_by_side',
                'discrepancy_type' => null,
                'match_evidence' => $evJson,
                'resolution_status' => 'approved',
                'review_note' => $cleanNote,
                'updated_at' => $stamp,
            ]);

            if ($isLatestSession) {
                DB::table('erp_cash_book_entries')->where('id', $es->erp_cash_book_entry_id)->update([
                    'brs_status' => $targetStatus,
                    'matched_statement_line_id' => $bankIds[0],
                    'match_group_id' => $groupId,
                    'match_rule' => 'manual_side_by_side',
                    'discrepancy_type' => null,
                    'match_evidence' => $evJson,
                    'resolution_status' => 'approved',
                    'review_note' => $cleanNote,
                    'updated_at' => $stamp,
                ]);
            }
        }

        foreach ($bankStates as $idx => $bs) {
            $bs->update([
                'brs_status' => $targetStatus,
                'erp_cash_book_entry_id' => count($erpIds) === 1 ? $erpIds[0] : null,
                'erp_entry_ids' => $erpIds,
                'variance_amount' => ($idx === 0 && $absVariance > 0) ? BankStatementParser::decimal($absVariance) : '0.00',
                'match_rule' => 'manual_side_by_side',
                'resolution_status' => 'approved',
                'review_note' => $cleanNote,
                'discrepancy_note' => ($variancePaise !== 0
                    ? 'Manual match (authorized variance ₹'.BankStatementParser::decimal($absVariance).'): '
                    : 'Manual side-by-side match: ').$cleanNote,
            ]);
        }

        return [
            'matched_count' => count($erpIds),
            'bank_count' => count($bankIds),
            'status' => $targetStatus,
            'amount' => BankStatementParser::decimal($erpAbs),
            'erp_abs' => $erpAbs,
            'erp_net' => $erpNet,
            'erp_ids' => $erpIds,
            'bank_ids' => $bankIds,
            'group_id' => $groupId,
        ];
    }

    /**
     * Undo a previously saved manual side-by-side match group, restoring prior exception states cleanly.
     */
    public function unmatchManualGroup(DirectBrsSession $session, string $matchGroupId, string $note, User $actor): int
    {
        abort_unless($actor->is_active && $actor->hasAccess('reconciliation.approve')
            && ($actor->canViewAllData() || $actor->id === $session->user_id), 403);

        $cleanNote = trim($note) !== '' ? trim($note) : 'Manual match undone';
        $lock = Cache::lock('direct-brs-'.$session->user_id, 600);
        if (! $lock->get()) {
            throw ValidationException::withMessages(['manual_match' => 'Another BRS operation is active for this owner. Please wait.']);
        }

        try {
            return DB::transaction(function () use ($session, $matchGroupId, $cleanNote, $actor) {
                $session = DirectBrsSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
                $this->assertSessionMutable($session, 'manual_match');
                $this->assertMakerCheckerSeparation($session, $actor);
                $fingerprint = $session->summary['approval_source_hash'] ?? '';
                if (! $fingerprint || ! hash_equals($fingerprint, app(BrsApprovalEvidence::class)->sources($session->cashBook, $session->statement, true))) {
                    throw ValidationException::withMessages(['manual_match' => 'Sources, account mapping, H2H responses or matching policy changed. Re-run reconciliation before unmatching.']);
                }

                $erpStates = DB::table('direct_brs_erp_states')
                    ->where('direct_brs_session_id', $session->id)
                    ->where('match_group_id', $matchGroupId)
                    ->get();

                if ($erpStates->isEmpty()) {
                    throw ValidationException::withMessages(['manual_match' => 'Manual match group not found in this BRS session.']);
                }

                $allBankIds = [];
                $prevBankMap = [];
                foreach ($erpStates as $es) {
                    if ($es->match_rule !== 'manual_side_by_side') {
                        throw ValidationException::withMessages(['manual_match' => 'Only manual side-by-side matches can be unmatched here.']);
                    }
                    $ev = $es->match_evidence ? json_decode($es->match_evidence, true) : [];
                    foreach ($ev['group_statement_line_ids'] ?? [$es->matched_statement_line_id] as $bid) {
                        if ($bid) {
                            $allBankIds[(int) $bid] = true;
                        }
                    }
                    foreach ($ev['previous_bank_states'] ?? [] as $bid => $prev) {
                        $prevBankMap[(int) $bid] = $prev;
                    }
                }

                $isLatestSession = (int) DirectBrsSession::where('erp_cash_book_id', $session->erp_cash_book_id)
                    ->where('bank_statement_id', $session->bank_statement_id)
                    ->max('id') === (int) $session->id;
                $isAutomatic = in_array($session->summary['matching_mode'] ?? '', ['icici_automatic', 'sbi_automatic'], true);
                $stamp = now();

                foreach ($erpStates as $es) {
                    $ev = $es->match_evidence ? json_decode($es->match_evidence, true) : [];
                    $prev = $ev['previous_erp_state'] ?? null;
                    $restoredStatus = $prev['brs_status'] ?? ($isAutomatic ? 'manual_action' : 'unpresented');
                    $restoredType = $prev['discrepancy_type'] ?? ($isAutomatic ? 'insufficient_identity' : null);
                    $restoredEv = isset($prev['match_evidence']) && is_array($prev['match_evidence'])
                        ? json_encode($prev['match_evidence'], JSON_THROW_ON_ERROR)
                        : (! empty($prev['explanation']) ? json_encode(['explanation' => $prev['explanation']], JSON_THROW_ON_ERROR) : null);

                    $attrs = [
                        'brs_status' => $restoredStatus,
                        'matched_statement_line_id' => $prev['matched_statement_line_id'] ?? null,
                        'match_group_id' => $prev['match_group_id'] ?? null,
                        'match_rule' => $prev['match_rule'] ?? null,
                        'discrepancy_type' => $restoredType,
                        'match_evidence' => $restoredEv,
                        'resolution_status' => 'open',
                        'review_note' => 'Unmatched: '.$cleanNote,
                        'updated_at' => $stamp,
                    ];
                    DB::table('direct_brs_erp_states')->where('id', $es->id)->update($attrs);
                    if ($isLatestSession) {
                        DB::table('erp_cash_book_entries')->where('id', $es->erp_cash_book_entry_id)->update($attrs);
                    }
                }

                $bankStates = DirectBrsLineState::where('direct_brs_session_id', $session->id)
                    ->whereIn('bank_statement_line_id', array_keys($allBankIds))
                    ->with('statementLine:id,direction,narration')
                    ->get();

                foreach ($bankStates as $bs) {
                    $prev = $prevBankMap[$bs->bank_statement_line_id] ?? null;
                    $tax = $bs->statementLine ? StatementTaxonomy::classify($bs->statementLine->narration, $bs->statementLine->direction) : null;
                    $fallbackStatus = $isAutomatic
                        ? 'manual_action'
                        : match ($tax['key'] ?? '') {
                            'payment_bounce' => 'unbooked_bounce',
                            'bg_lc_charges', 'bank_fee_gst_itc' => 'unbooked_charge_gst',
                            'tax_statutory' => 'unbooked_tax',
                            default => ($bs->statementLine?->direction === 'DR' ? 'unbooked_debit' : 'unbooked_credit'),
                        };
                    $bs->update([
                        'brs_status' => $prev['brs_status'] ?? $fallbackStatus,
                        'erp_cash_book_entry_id' => null,
                        'erp_entry_ids' => null,
                        'variance_amount' => $prev['variance_amount'] ?? '0.00',
                        'match_rule' => $prev['match_rule'] ?? null,
                        'discrepancy_note' => $prev['discrepancy_note'] ?? (($tax['label'] ?? 'Unmatched bank entry').': restored to exceptions.'),
                        'resolution_status' => 'open',
                        'review_note' => 'Unmatched: '.$cleanNote,
                    ]);
                }

                $this->recalculateSessionTotals($session);

                AuditLog::create([
                    'user_id' => $actor->id,
                    'action' => 'direct_brs_manual_unmatched',
                    'entity_type' => 'direct_brs_session',
                    'entity_id' => $session->id,
                    'metadata' => [
                        'group_id' => $matchGroupId,
                        'erp_count' => $erpStates->count(),
                        'bank_ids' => array_keys($allBankIds),
                        'note' => $cleanNote,
                    ],
                    'ip_address' => request()?->ip(),
                ]);

                return $erpStates->count();
            });
        } finally {
            $lock->release();
            $this->syncCashFlowLinks($actor->id, $session->user_id);
        }
    }

    private function syncCashFlowLinks(int ...$userIds): void
    {
        foreach (array_unique($userIds) as $uid) {
            try {
                app(JobModuleLinkService::class)->syncOwner($uid);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Cross-module cash-flow link refresh after BRS failed', [
                    'user_id' => $uid,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Recompute all stored KPI totals, unresolved totals, unbooked buckets, exception breakdowns,
     * and tamper-evident state hashes from the persisted per-row states of the session.
     */
    private function recalculateSessionTotals(DirectBrsSession $session): void
    {
        $summary = $session->summary ?? [];
        $matchedCount = $matchedPaise = $unpresentedDr = $uncreditedCr = $unbookedDr = $unbookedCr = $variance = $bounces = 0;
        $sisoDr = $sisoCr = $sisoCount = 0;
        $manualVarianceNetPaise = $manualVarianceAbsPaise = $autoRoundingNet = $autoRoundingAbs = $autoRoundingCount = 0;
        $unresolved = ['erp_dr' => 0, 'erp_cr' => 0, 'bank_dr' => 0, 'bank_cr' => 0];
        $exceptionReasons = [];
        $buckets = [];

        DB::table('direct_brs_erp_states as s')
            ->join('erp_cash_book_entries as e', 'e.id', '=', 's.erp_cash_book_entry_id')
            ->where('s.direct_brs_session_id', $session->id)
            ->select(['s.id', 's.brs_status', 's.match_rule', 's.discrepancy_type', 's.match_evidence', 'e.amount', 'e.bank_direction'])
            ->orderBy('s.id')
            ->chunkById(1000, function ($rows) use (&$matchedCount, &$matchedPaise, &$unresolved, &$unpresentedDr, &$uncreditedCr, &$exceptionReasons, &$manualVarianceNetPaise, &$manualVarianceAbsPaise, &$autoRoundingNet, &$autoRoundingAbs, &$autoRoundingCount, &$variance) {
                foreach ($rows as $r) {
                    if ($r->brs_status === 'out_of_period') {
                        continue;
                    }
                    $p = BankStatementParser::paise((string) $r->amount);
                    if (in_array($r->brs_status, ['matched', 'batch_matched'], true)) {
                        $matchedCount++;
                        $matchedPaise += $p;
                        if ($r->match_rule === 'manual_side_by_side' && $r->match_evidence) {
                            $ev = json_decode($r->match_evidence, true);
                            if (! empty($ev['manual_variance_group_leader']) && ! empty($ev['manual_variance_paise'])) {
                                $mv = (int) $ev['manual_variance_paise'];
                                $manualVarianceNetPaise += $mv;
                                $manualVarianceAbsPaise += abs($mv);
                                $variance += abs($mv);
                            }
                        }
                        if ($r->match_rule !== 'manual_side_by_side' && $r->match_evidence) {
                            $ev = json_decode($r->match_evidence, true);
                            if (!empty($ev['rounding_group_leader']) && !empty($ev['rounding_adjustment_paise'])) {
                                $delta = (int)$ev['rounding_adjustment_paise'];
                                $autoRoundingNet += $delta; $autoRoundingAbs += abs($delta); $autoRoundingCount++;
                                $variance += abs($delta);
                            }
                        }
                    } else {
                        $unresolved['erp_'.strtolower($r->bank_direction)] += $p;
                        if (in_array($r->brs_status, ['unpresented', 'manual_action'], true)) {
                            if ($r->bank_direction === 'DR') {
                                $unpresentedDr += $p;
                            } else {
                                $uncreditedCr += $p;
                            }
                        }
                        if ($r->discrepancy_type) {
                            $exceptionReasons[$r->discrepancy_type] = ($exceptionReasons[$r->discrepancy_type] ?? 0) + 1;
                        }
                    }
                }
            }, 's.id', 'id');

        DirectBrsLineState::where('direct_brs_session_id', $session->id)
            ->with('statementLine:id,direction,amount,narration')
            ->orderBy('id')
            ->chunkById(1000, function ($rows) use (&$sisoCount, &$sisoDr, &$sisoCr, &$unresolved, &$variance, &$bounces, &$buckets, &$unbookedDr, &$unbookedCr) {
                foreach ($rows as $st) {
                    $sl = $st->statementLine;
                    if (! $sl || in_array($st->brs_status, ['duplicate', 'out_of_period'], true)) {
                        continue;
                    }
                    $p = BankStatementParser::paise((string) $sl->amount);
                    if ($st->brs_status === 'unbooked_sweep') {
                        $sisoCount++;
                        if ($sl->direction === 'DR') {
                            $sisoDr += $p;
                        } else {
                            $sisoCr += $p;
                        }
                        continue;
                    }
                    if (! in_array($st->brs_status, ['matched', 'batch_matched'], true)) {
                        $unresolved['bank_'.strtolower($sl->direction)] += $p;
                    }
                    if ($st->brs_status === 'amount_mismatch') {
                        $variance += abs(BankStatementParser::paise((string) $st->variance_amount));
                    }
                    if (str_starts_with($st->brs_status, 'unbooked_')) {
                        $bounces += $st->brs_status === 'unbooked_bounce' ? 1 : 0;
                        $tax = StatementTaxonomy::classify($sl->narration, $sl->direction);
                        $buckets[$tax['label']] ??= ['count' => 0, 'dr_paise' => 0, 'cr_paise' => 0];
                        $buckets[$tax['label']]['count']++;
                        $buckets[$tax['label']][strtolower($sl->direction).'_paise'] += $p;
                        if ($sl->direction === 'DR') {
                            $unbookedDr += $p;
                        } else {
                            $unbookedCr += $p;
                        }
                    }
                }
            });

        $bankClosing = $session->bank_closing_balance !== null ? BankStatementParser::paise((string) $session->bank_closing_balance) : null;
        $erpClosing = $session->erp_closing_balance !== null ? BankStatementParser::paise((string) $session->erp_closing_balance) : null;
        $reconciled = $bankClosing === null ? null : $bankClosing - $unresolved['erp_dr'] + $unresolved['erp_cr'] + $unresolved['bank_dr'] - $unresolved['bank_cr'] + $sisoDr - $sisoCr;
        $unadjustedProof = $reconciled !== null && $erpClosing !== null ? BankStatementParser::decimal($reconciled - $erpClosing) : null;
        if ($reconciled !== null) $reconciled += $manualVarianceNetPaise + $autoRoundingNet;
        $proof = ($reconciled !== null && $erpClosing !== null) ? BankStatementParser::decimal($reconciled - $erpClosing) : null;

        $breaksSumPaise = BankStatementParser::paise((string) ($summary['statement_breaks_total'] ?? '0.00'));
        $openDiffPaise = ($summary['opening_difference'] ?? null) !== null
            ? BankStatementParser::paise(Money::parse((string) $summary['opening_difference']) ?? '0.00')
            : null;
        $adjustedProof = ($proof !== null && $openDiffPaise !== null)
            ? BankStatementParser::decimal(BankStatementParser::paise($proof) - $openDiffPaise - $breaksSumPaise)
            : null;

        $checks = $summary['source_checks'] ?? [];
        $status = ($checks || $proof !== '0.00' || $variance > $autoRoundingAbs + $manualVarianceAbsPaise)
            ? 'CRITICAL_VARIANCE'
            : (array_sum($unresolved) > 0 ? 'DISCREPANCIES_FOUND' : 'TALLIED');

        $summary['reconciled_from_bank'] = $reconciled === null ? null : BankStatementParser::decimal($reconciled);
        $summary['manual_variance_net'] = BankStatementParser::decimal($manualVarianceNetPaise);
        $summary['manual_variance_absolute'] = BankStatementParser::decimal($manualVarianceAbsPaise);
        $summary['unadjusted_proof_difference'] = $unadjustedProof;
        $summary['rounding_adjustments'] = ['limit'=>$summary['rounding_adjustments']['limit'] ?? '0.00',
            'group_count'=>$autoRoundingCount, 'net'=>BankStatementParser::decimal($autoRoundingNet), 'absolute'=>BankStatementParser::decimal($autoRoundingAbs)];
        $summary['adjusted_proof_difference'] = $adjustedProof;
        $summary['unresolved_totals'] = array_map(fn ($v) => BankStatementParser::decimal($v), $unresolved);
        $summary['siso_sweeps'] = [
            'count' => $sisoCount,
            'dr' => BankStatementParser::decimal($sisoDr),
            'cr' => BankStatementParser::decimal($sisoCr),
            'net' => BankStatementParser::decimal($sisoCr - $sisoDr),
        ];
        $summary['bounce_count'] = $bounces;
        $summary['unbooked_buckets'] = array_map(fn ($b) => $b + [
            'dr' => BankStatementParser::decimal($b['dr_paise']),
            'cr' => BankStatementParser::decimal($b['cr_paise']),
        ], $buckets);
        if (isset($summary['automatic_rules'])) {
            $summary['automatic_rules']['erp_exception_reasons'] = $exceptionReasons;
        }

        $session->update([
            'status' => $status,
            'matched_count' => $matchedCount,
            'matched_amount' => BankStatementParser::decimal($matchedPaise),
            'unpresented_erp_dr_amount' => BankStatementParser::decimal($unpresentedDr),
            'uncredited_erp_cr_amount' => BankStatementParser::decimal($uncreditedCr),
            'unbooked_bank_dr_amount' => BankStatementParser::decimal($unbookedDr),
            'unbooked_bank_cr_amount' => BankStatementParser::decimal($unbookedCr),
            'variance_amount' => BankStatementParser::decimal($variance),
            'proof_difference' => $proof,
            'summary' => $summary,
        ]);
        $summary['approval_state_hash'] = app(BrsApprovalEvidence::class)->states($session);
        $session->update(['summary' => $summary]);
    }

    private function erpPlan(string $status, ?int $stmtLineId, ?string $rule, ?string $discType, ?string $note, ?string $batchGroup = null): array
    {
        return [
            'brs_status' => $status,
            'matched_statement_line_id' => $stmtLineId,
            'match_rule' => $rule,
            'discrepancy_type' => $discType,
            'match_evidence' => $note ? ['explanation' => $note] : null,
            'match_group_id' => $batchGroup,
        ];
    }

    private function stmtPlan(string $status, ?int $erpId, ?array $erpIds, string $variance, ?string $rule, ?string $note): array
    {
        return [
            'brs_status' => $status,
            'erp_cash_book_entry_id' => $erpId,
            'erp_entry_ids' => $erpIds,
            'variance_amount' => $variance,
            'match_rule' => $rule,
            'discrepancy_note' => $note,
        ];
    }

    private function statementRefKeys(BankStatementLine $line): array
    {
        $keys = [];
        $refs = $line->references ?? [];
        foreach ($this->extractServiceRefs((string) $line->narration) as $serviceVal) {
            $refs[] = ['type' => 'BANK_SERVICE', 'value' => $serviceVal];
        }
        foreach ($refs as $ref) {
            $type = $ref['type'] ?? 'REF';
            $val = strtoupper(trim((string) ($ref['value'] ?? '')));
            if ($val === '') {
                continue;
            }
            $keys['TYPED:'.$type.':'.$val] = true;
            $keys['RAW:'.$val] = true;
            $trimmed = ltrim($val, '0');
            if (strlen($trimmed) >= 5) {
                $keys['PAD:'.$trimmed] = true;
                $keys['RAW:'.$trimmed] = true;
            }
        }
        if ($line->statement_transaction_id) {
            $id = strtoupper(trim($line->statement_transaction_id));
            $keys['RAW:'.$id] = true;
        }
        // Index explicit slash/space alphanumeric tokens (e.g. CMS/BATCH999/...) for ERP N:1 / check lookup
        if (preg_match_all('/(?:^|[\/\s:#-])([A-Z0-9-]{5,35})(?=[\/\s:#-]|$)/', strtoupper($line->narration), $m)) {
            foreach ($m[1] as $token) {
                if (preg_match('/\d/', $token) && ! preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/D', $token)) {
                    $keys['RAW:'.$token] = true;
                }
            }
        }

        return array_keys($keys);
    }

    private function erpRefKeys(ErpCashBookEntry $erp): array
    {
        $keys = [];
        $refs = $erp->references ?? [];
        foreach ($this->extractServiceRefs($erp->reference.' '.$erp->invoice_num.' '.$erp->description) as $serviceVal) {
            $refs[] = ['type' => 'BANK_SERVICE', 'value' => $serviceVal];
        }
        foreach ($refs as $ref) {
            $type = $ref['type'] ?? 'CHECK';
            $val = strtoupper(trim((string) ($ref['value'] ?? '')));
            if ($val === '') {
                continue;
            }
            if ($type !== 'CHECK') {
                $keys['TYPED:'.$type.':'.$val] = true;
            }
            $keys['RAW:'.$val] = true;
            $trimmed = ltrim($val, '0');
            if (strlen($trimmed) >= 5) {
                $keys['PAD:'.$trimmed] = true;
                $keys['RAW:'.$trimmed] = true;
            }
        }
        if ($erp->reference) {
            $refUpper = strtoupper(trim($erp->reference));
            $keys['RAW:'.$refUpper] = true;
            $trimmed = ltrim($refUpper, '0');
            if (strlen($trimmed) >= 5) {
                $keys['PAD:'.$trimmed] = true;
                $keys['RAW:'.$trimmed] = true;
            }
        }

        return array_keys($keys);
    }

    private function sharesExactTypedOrRawRef(ErpCashBookEntry $erp, BankStatementLine $sl): bool
    {
        if ($this->hasReferenceConflict($erp, $sl)) {
            return false;
        }
        $erpRaw = $erp->reference ? strtoupper(trim($erp->reference)) : '';
        $slRefs = $sl->references ?? [];
        foreach ($this->extractServiceRefs((string) $sl->narration) as $serviceVal) {
            $slRefs[] = ['type' => 'BANK_SERVICE', 'value' => $serviceVal];
        }
        $erpRefs = $erp->references ?? [];
        foreach ($this->extractServiceRefs($erp->reference.' '.$erp->invoice_num.' '.$erp->description) as $serviceVal) {
            $erpRefs[] = ['type' => 'BANK_SERVICE', 'value' => $serviceVal];
        }
        foreach ($slRefs as $sref) {
            $sval = strtoupper(trim((string) ($sref['value'] ?? '')));
            if ($sval === '') {
                continue;
            }
            if ($erpRaw !== '' && ($sval === $erpRaw || ($sref['type'].$sval) === $erpRaw || ($sref['type'].'/'.$sval) === $erpRaw)) {
                return true;
            }
            foreach ($erpRefs as $eref) {
                if (($eref['type'] ?? '') === ($sref['type'] ?? '') && strtoupper((string) ($eref['value'] ?? '')) === $sval) {
                    return true;
                }
            }
        }
        if ($erpRaw !== '' && $sl->statement_transaction_id && strtoupper(trim($sl->statement_transaction_id)) === $erpRaw) {
            return true;
        }

        return false;
    }

    private function hasVendorHint(ErpCashBookEntry $erp, BankStatementLine $sl): bool
    {
        $key = $erp->id.':'.$sl->id;
        return $this->vendorHintCache[$key] ??= $this->computeVendorHint($erp, $sl);
    }

    private function computeVendorHint(ErpCashBookEntry $erp, BankStatementLine $sl): bool
    {
        $rawVendor = strtoupper((string) $erp->vendor_name);
        $rawInv = strtoupper((string) $erp->invoice_num);
        $rawDesc = strtoupper((string) $erp->description);
        $rawNarr = strtoupper((string) $sl->narration);

        $vendor = preg_replace('/^\d{4,8}\s*-\s*/', '', $rawVendor);
        $vendorClean = preg_replace('/[^A-Z0-9\s]/', ' ', $vendor);
        $narrationClean = preg_replace('/[^A-Z0-9\s]/', ' ', $rawNarr);
        $narrCompact = preg_replace('/[^A-Z0-9]/', '', $rawNarr);
        $fullCompact = preg_replace('/[^A-Z0-9]/', '', $vendor);
        if (strlen($fullCompact) >= 8 && str_contains($narrCompact, substr($fullCompact, 0, min(18, strlen($fullCompact))))) {
            return true;
        }

        $stopWords = ['LIMITED', 'PRIVATE', 'INDIA', 'COMPANY', 'CORP', 'PVT', 'LTD', 'THE', 'CMD', 'SRI', 'SHRI', 'MRS'];
        $tokens = [];
        foreach (preg_split('/\s+/', trim($vendorClean)) ?: [] as $token) {
            if ($token !== '' && ! in_array($token, $stopWords, true)) {
                $tokens[] = $token;
                if (strlen($token) >= 4 && str_contains($narrationClean, $token)) {
                    return true;
                }
            }
        }

        // ICICI NEFT/RTGS narrations remove spaces and truncate names around 15 chars (e.g. BHOLAPRASADKAHA, DEBASISDAS).
        $nameTokens = array_values(array_filter($tokens, fn ($t) => strlen($t) >= 3 && ! ctype_digit($t)));
        $vendorCompact = implode('', $nameTokens);
        if (strlen($vendorCompact) >= 8) {
            if (str_contains($narrCompact, $vendorCompact) || str_contains($narrCompact, substr($vendorCompact, 0, min(14, strlen($vendorCompact))))) {
                return true;
            }
        }
        if (count($nameTokens) >= 2) {
            $first = $nameTokens[0];
            $last = $nameTokens[count($nameTokens) - 1];
            $firstMatch = strlen($first) >= 4 && str_contains($narrCompact, $first);
            $lastPrefix = strlen($last) >= 5 ? substr($last, 0, 4) : $last;
            $lastMatch = strlen($lastPrefix) >= 3 && str_contains($narrCompact, $lastPrefix);
            if ($firstMatch && $lastMatch && (strlen($first) + strlen($lastPrefix)) >= 8) {
                return true;
            }
            if (self::phoneticTokensMatch($nameTokens, $narrCompact)) {
                return true;
            }
        }

        // Corporate travel batch (ERP invoice BALMER/... -> ICICI CMS/.../BALMER LAWRIE)
        if (str_starts_with(trim($rawInv), 'BALMER/') && str_contains($rawNarr, 'BALMER LAWRIE')) {
            return true;
        }
        // Corporate prepaid cards (ERP CASH CARD or /CARD/ or /CAR/ -> ICICI INF/NEFT/.../PREPAID CARD)
        if (str_contains($rawNarr, 'PREPAID CARD') && (str_contains($rawDesc, 'CASH CARD') || preg_match('#/CAR(?:D)?/#', $rawInv) || str_contains($rawVendor, '-CARD-'))) {
            return true;
        }
        // ICICI Bank stamp paper service memos
        if (str_contains($rawNarr, 'BG STAMP PAPER') && str_contains($rawDesc, 'BG STAMP PAPER') && str_contains($rawVendor, 'ICICI')) {
            return true;
        }

        return $this->hasStatutoryTaxHint($rawVendor, $rawInv, $rawDesc, $rawNarr);
    }

    private function hasStatutoryTaxHint(string $vendor, string $inv, string $desc, string $narr): bool
    {
        $erpText = $vendor.' '.$inv.' '.$desc;
        if (preg_match('/^GIB\/\d+\/\s*(DTAX|GST|EPFO|STAX)\b/', $narr, $m)) {
            return match ($m[1]) {
                'GST' => str_contains($erpText, 'GOODS AND SERVICES TAX') || str_contains($erpText, 'GST') || str_starts_with(trim($inv), 'BVG-'),
                'DTAX' => str_contains($erpText, 'INCOME TAX') || str_contains($erpText, 'TDS') || str_contains($inv, '/ITD/') || str_contains($inv, '55555/'),
                'EPFO' => str_contains($erpText, 'PROVIDENT FUND') || str_contains($erpText, 'EPFO') || str_starts_with(trim($inv), 'PF-'),
                'STAX' => str_contains($erpText, 'PROFESSIONAL TAX') || str_contains($erpText, 'P.TAX') || str_contains($erpText, 'P-TAX'),
                default => false,
            };
        }
        if (str_starts_with($narr, 'BIL/ONL/')) {
            if (preg_match('/GRIPS|DIRC\s+OF\s+A|DIRECTORAT|P\s*TAX/', $narr) && preg_match('/PROFESSIONAL\s*TAX|P[\.\-\s]?TAX/', $erpText)) {
                return true;
            }
            if (str_contains($narr, 'WORLDLINE') && preg_match('/ALC|LABOR|LABOUR|PROFESSIONAL\s*TAX/', $erpText)) {
                return true;
            }
            if (str_contains($narr, 'SBI MOPS') && preg_match('/TENDER\s*FEE|PROFESSIONAL\s*TAX|P[\.\-\s]?TAX/', $erpText)) {
                return true;
            }
        }
        if (preg_match('/\b(?:CBDT|OLTAS|TIN)\b/', $narr) && (str_contains($erpText, 'INCOME TAX') || str_contains($erpText, 'TDS') || str_contains($inv, '/ITD/'))) {
            return true;
        }
        if (str_contains($narr, 'ESIC') && (str_contains($erpText, 'ESIC') || str_contains($erpText, 'EMPLOYEES STATE INSURANCE'))) {
            return true;
        }

        return false;
    }

    /**
     * Normalize Indian phonetic spellings (LAXMI/LAKSHMI, GONESH/GANESH, PARASURAM/PARASHURAM,
     * SOMENATH/SOMNATH, SANTINATH/SHANTINATH) to link HRMS vs Bank master records safely.
     */
    public static function phoneticTokensMatch(array $nameTokens, string $narrCompact): bool
    {
        if (count($nameTokens) < 2) {
            return false;
        }
        $norm = static function (string $s): string {
            $s = str_replace(['KSH', 'X', 'SH', 'PH', 'TH', 'DH', 'BH', 'GH', 'CHH', 'OO', 'EE', 'AU', 'OU'], ['KS', 'KS', 'S', 'F', 'T', 'D', 'B', 'G', 'C', 'U', 'I', 'O', 'O'], strtoupper($s));
            $s = preg_replace('/(.)\1+/', '$1', $s);
            if (strlen($s) <= 2) {
                return $s;
            }

            return $s[0].str_replace(['A', 'E', 'I', 'O', 'U'], '', substr($s, 1));
        };
        $narrPhon = $norm($narrCompact);
        $first = $norm($nameTokens[0]);
        $last = $norm($nameTokens[count($nameTokens) - 1]);
        $firstPrefix = strlen($first) >= 4 ? substr($first, 0, 4) : $first;
        $lastPrefix = strlen($last) >= 4 ? substr($last, 0, 3) : $last;

        return strlen($firstPrefix) >= 3 && strlen($lastPrefix) >= 2
            && str_contains($narrPhon, $firstPrefix)
            && str_contains($narrPhon, $lastPrefix)
            && (strlen($firstPrefix) + strlen($lastPrefix)) >= 6;
    }

    private function extractServiceRefs(string $text): array
    {
        $upper = strtoupper($text);
        $found = [];
        foreach ([
            '/\bNTS\/(?:(?:DE|CAN-RE|AMEND-RE)-)?([A-Z0-9]{6,40})(?=[:\/\s-]|$)/',
            '/\bGSTREV:([A-Z0-9]{6,40})(?=[:\/\s-]|$)/',
            '/\*\*REV\s+([A-Z0-9]{6,40})\b/',
        ] as $pattern) {
            if (preg_match_all($pattern, $upper, $m)) {
                foreach ($m[1] as $val) {
                    $found[$val] = true;
                }
            }
        }

        return array_keys($found);
    }

    private function hasErpBankServiceRef(ErpCashBookEntry $erp): bool
    {
        return $this->extractServiceRefs($erp->reference.' '.$erp->invoice_num.' '.$erp->description) !== [];
    }

    private function sharesBankServiceRef(ErpCashBookEntry $erp, BankStatementLine $sl): bool
    {
        $erpSvc = $this->extractServiceRefs($erp->reference.' '.$erp->invoice_num.' '.$erp->description);
        $stmtSvc = $this->extractServiceRefs((string) $sl->narration);

        return (bool) array_intersect($erpSvc, $stmtSvc);
    }

    /**
     * N:1 Consolidated same-vendor + same-date ERP rows (including Net DR-CR TDS/reversal batches) AND cross-date EMP Salary+TA clusters (<=12d).
     */
    private function matchVendorDateBatches($erpEntries, $activeStmtLines, array &$claimedErp, array &$claimedStmt, array &$erpResults, array &$stmtResults, int $windowDays): void
    {
        $byStmtDirAmt = [];
        foreach ($activeStmtLines as $sl) {
            if (! isset($claimedStmt[$sl->id])) {
                $byStmtDirAmt[$sl->direction.'|'.$sl->amount][] = $sl;
            }
        }
        $refGroups = [];
        $groups = [];
        foreach ($erpEntries as $erp) {
            if (isset($claimedErp[$erp->id])) {
                continue;
            }
            $vk = $this->canonicalVendorKey((string) $erp->vendor_name);
            if ($vk !== '') {
                $ref = strtoupper(trim((string) $erp->reference));
                if ($ref !== '' && $ref !== '-') {
                    $refGroups[$erp->entry_date->toDateString().'|'.$vk.'|'.$ref][] = $erp;
                }
                $groups[$erp->entry_date->toDateString().'|'.$vk][] = $erp;
            }
        }
        $this->allocateNetVendorGroups($refGroups, $byStmtDirAmt, $claimedErp, $claimedStmt, $erpResults, $stmtResults, $windowDays, 'N:1 Consolidated Voucher-Ref Vendor Batch');
        $this->allocateNetVendorGroups($groups, $byStmtDirAmt, $claimedErp, $claimedStmt, $erpResults, $stmtResults, $windowDays, 'N:1 Consolidated Vendor/Payroll Batch');

        $empBuckets = [];
        foreach ($erpEntries as $erp) {
            if (isset($claimedErp[$erp->id])) {
                continue;
            }
            $vk = $this->canonicalVendorKey((string) $erp->vendor_name);
            if (str_starts_with($vk, 'EMP:')) {
                $empBuckets[$vk][] = $erp;
            }
        }
        $crossGroups = [];
        foreach ($empBuckets as $vk => $list) {
            if (count($list) < 2) {
                continue;
            }
            usort($list, fn ($a, $b) => $a->entry_date->timestamp <=> $b->entry_date->timestamp);
            $cluster = [$list[0]];
            for ($i = 1; $i < count($list); $i++) {
                if (abs($list[$i]->entry_date->diffInDays($cluster[0]->entry_date)) <= 15) {
                    $cluster[] = $list[$i];
                } else {
                    if (count($cluster) >= 2 && count($cluster) <= 10) {
                        $crossGroups[$vk.'|'.$cluster[0]->entry_date->toDateString()] = $cluster;
                    }
                    $cluster = [$list[$i]];
                }
            }
            if (count($cluster) >= 2 && count($cluster) <= 10) {
                $crossGroups[$vk.'|'.$cluster[0]->entry_date->toDateString()] = $cluster;
            }
        }
        $this->allocateNetVendorGroups($crossGroups, $byStmtDirAmt, $claimedErp, $claimedStmt, $erpResults, $stmtResults, $windowDays, 'N:1 Cross-Date Employee Salary/TA Batch');
    }

    private function allocateNetVendorGroups(array $groups, array $byStmtDirAmt, array &$claimedErp, array &$claimedStmt, array &$erpResults, array &$stmtResults, int $windowDays, string $label): void
    {
        $proposals = $revBank = [];
        foreach ($groups as $gk => $group) {
            $unclaimedGroup = array_values(array_filter($group, fn ($e) => ! isset($claimedErp[$e->id])));
            if (count($unclaimedGroup) < 2 || count($unclaimedGroup) > 15) {
                continue;
            }
            $netPaise = 0;
            foreach ($unclaimedGroup as $e) {
                $p = BankStatementParser::paise($e->amount);
                $netPaise += ($e->bank_direction === 'DR' ? $p : -$p);
            }
            if ($netPaise === 0) {
                continue;
            }
            $dir = $netPaise > 0 ? 'DR' : 'CR';
            $absDec = BankStatementParser::decimal(abs($netPaise));
            $pool = $byStmtDirAmt[$dir.'|'.$absDec] ?? [];
            if (count($pool) > 50) {
                continue;
            }
            $refDate = $unclaimedGroup[0]->entry_date;
            $cands = [];
            foreach ($pool as $sl) {
                $allWithin = true;
                foreach ($unclaimedGroup as $member) {
                    $allWithin = $allWithin && abs($sl->value_date->diffInDays($member->entry_date)) <= $windowDays;
                }
                if (! isset($claimedStmt[$sl->id]) && $allWithin && $this->hasVendorHint($unclaimedGroup[0], $sl)) {
                    $cands[$sl->id] = $sl;
                }
            }
            if (count($cands) === 1) {
                $sid = array_key_first($cands);
                $proposals[$gk] = ['group' => $unclaimedGroup, 'sid' => $sid, 'sum' => $absDec];
                $revBank[$sid][$gk] = true;
            }
        }
        foreach ($proposals as $p) {
            $sid = $p['sid'];
            if (count($revBank[$sid] ?? []) !== 1 || isset($claimedStmt[$sid])) {
                continue;
            }
            $groupId = (string) Str::uuid();
            $erpIds = array_map(fn ($e) => $e->id, $p['group']);
            $note = $label.' ('.count($erpIds).' ERP entries = ₹'.Money::format($p['sum']).' matching bank line). Review & confirm.';
            foreach ($p['group'] as $erp) {
                $erpResults[$erp->id] = $this->erpPlan('review', $sid, 'vendor_batch_sum_review', null, $note, $groupId);
                $claimedErp[$erp->id] = true;
            }
            $stmtResults[$sid] = $this->stmtPlan('review', $erpIds[0], $erpIds, '0.00', 'vendor_batch_sum_review', $note);
            $claimedStmt[$sid] = true;
        }
    }

    /**
     * Delayed clearing suggestions (beyond narrow ±tolerance up to 15 days) for unclaimed payroll/statutory/vendor rows.
     */
    private function matchDelayedSuggestions($erpEntries, $activeStmtLines, array &$claimedErp, array &$claimedStmt, array &$erpResults, array &$stmtResults, array $bridge, int $minDays, int $maxDays): void
    {
        if ($maxDays <= $minDays) {
            return;
        }
        $byAmt = $sugg = $rev = [];
        foreach ($activeStmtLines as $sl) {
            if (! isset($claimedStmt[$sl->id])) {
                $byAmt[$sl->direction.'|'.$sl->amount][] = $sl;
            }
        }
        foreach ($erpEntries as $erp) {
            if (isset($claimedErp[$erp->id]) || BankStatementParser::paise($erp->amount) < 10000) {
                continue;
            }
            $pool = $byAmt[$erp->bank_direction.'|'.$erp->amount] ?? [];
            if (count($pool) > 100) {
                continue;
            }
            foreach ($pool as $sl) {
                $days = $erp->entry_date->diffInDays($sl->value_date);
                if ($days > $minDays && $days <= $maxDays && $this->hasVendorHint($erp, $sl)) {
                    $sugg[$erp->id][$sl->id] = $days;
                    $rev[$sl->id][$erp->id] = true;
                }
            }
        }
        foreach ($sugg as $id => $cands) {
            $sid = array_key_first($cands);
            if (count($cands) === 1 && count($rev[$sid] ?? []) === 1 && ! isset($claimedErp[$id]) && ! isset($claimedStmt[$sid])) {
                $days = $cands[$sid];
                $sl = $activeStmtLines[$sid];
                $via = $bridge['entries'][$id] ?? $bridge['corroborations'][$id] ?? null;
                $h2h = $via && abs($sl->value_date->diffInDays(Carbon::parse($via['date']))) <= $maxDays;
                $rule = $h2h ? 'payment_response_review' : 'delayed_clearing_review';
                $note = $h2h
                    ? '3-Way H2H Delayed Clearing (+'.$days.'d): Response #'.$via['payment_id'].' (Inv '.($via['invoice_id'] ?: 'N/A').') corroborates this delayed pair.'
                    : 'Delayed clearing (+'.$days.'d beyond ±'.$minDays.'d window): exact amount, direction & party match. Review & confirm.';
                $erpResults[$id] = $this->erpPlan('review', $sid, $rule, null, $note);
                if ($h2h) {
                    $erpResults[$id]['match_evidence']['payment_bridge'] = $via;
                }
                $stmtResults[$sid] = $this->stmtPlan('review', $id, [$id], '0.00', $rule, $note);
                $claimedErp[$id] = $claimedStmt[$sid] = true;
            }
        }
    }

    /**
     * 1:N Split bank tranches (e.g. >₹5 Cr RTGS / GST / EPFO splits) where 1 ERP entry equals the unique sum of 2..5 party-verified bank lines.
     */
    private function matchSplitBankTranches($erpEntries, $activeStmtLines, array &$claimedErp, array &$claimedStmt, array &$erpResults, array &$stmtResults, int $windowDays): void
    {
        $unclaimedStmt = $activeStmtLines->filter(fn ($sl) => ! isset($claimedStmt[$sl->id]))->values();
        $byDay = [];
        foreach ($unclaimedStmt as $sl) {
            $byDay[$sl->direction][$this->day($sl, 'value_date')][] = $sl;
        }
        $proposals = $revStmt = [];
        foreach ($erpEntries as $erp) {
            if (isset($claimedErp[$erp->id])) {
                continue;
            }
            $target = BankStatementParser::paise($erp->amount);
            if ($target < 50000) {
                continue;
            }
            $partyLines = [];
            $pool = [];
            $day = $this->day($erp, 'entry_date');
            for ($d = $day - $windowDays; $d <= $day + $windowDays; $d++) {
                array_push($pool, ...($byDay[$erp->bank_direction][$d] ?? []));
            }
            foreach ($pool as $sl) {
                $sp = BankStatementParser::paise($sl->amount);
                if ($sp <= 0 || $sp >= $target) {
                    continue;
                }
                if ($this->hasVendorHint($erp, $sl)) {
                    $partyLines[] = ['id' => $sl->id, 'paise' => $sp];
                }
            }
            if (count($partyLines) < 2 || count($partyLines) > 10) {
                continue;
            }
            $subset = $this->findUniqueSubsetSum($partyLines, $target);
            if ($subset !== null && count($subset) >= 2) {
                $proposals[$erp->id] = $subset;
                foreach ($subset as $sid) {
                    $revStmt[$sid][$erp->id] = true;
                }
            }
        }
        foreach ($proposals as $erpId => $sids) {
            if (isset($claimedErp[$erpId])) {
                continue;
            }
            $clean = true;
            foreach ($sids as $sid) {
                if (isset($claimedStmt[$sid]) || count($revStmt[$sid] ?? []) !== 1) {
                    $clean = false;
                    break;
                }
            }
            if (! $clean) {
                continue;
            }
            $groupId = (string) Str::uuid();
            $note = '1:N Bank Split Tranches (1 ERP entry = sum of '.count($sids).' bank tranches). Review & confirm.';
            $erpResults[$erpId] = $this->erpPlan('review', $sids[0], 'split_bank_tranche_review', null, $note, $groupId);
            $erpResults[$erpId]['match_evidence']['split_statement_line_ids'] = $sids;
            $claimedErp[$erpId] = true;
            foreach ($sids as $sid) {
                $stmtResults[$sid] = $this->stmtPlan('review', $erpId, [$erpId], '0.00', 'split_bank_tranche_review', $note);
                $claimedStmt[$sid] = true;
            }
        }
    }

    /** Returns matching statement line IDs ONLY if exactly one subset (size 2..5) hits target paise within node budget. */
    private function findUniqueSubsetSum(array $items, int $target, int $maxNodes = 25000): ?array
    {
        $hits = [];
        $n = count($items);
        $nodes = 0;
        $aborted = false;
        $dfs = static function (int $idx, int $rem, array $picked) use (&$dfs, &$hits, &$nodes, &$aborted, $items, $n, $maxNodes): void {
            if ($aborted || count($hits) > 1) {
                return;
            }
            if (++$nodes > $maxNodes) {
                $aborted = true;

                return;
            }
            if ($rem === 0 && count($picked) >= 2) {
                $hits[] = $picked;

                return;
            }
            if ($idx >= $n || $rem <= 0 || count($picked) >= 5) {
                return;
            }
            if ($items[$idx]['paise'] <= $rem) {
                $picked[] = $items[$idx]['id'];
                $dfs($idx + 1, $rem - $items[$idx]['paise'], $picked);
                array_pop($picked);
            }
            $dfs($idx + 1, $rem, $picked);
        };
        $dfs(0, $target, []);

        return (! $aborted && count($hits) === 1) ? $hits[0] : null;
    }

    /**
     * K===K identical-amount duplicate transactions on the same day for the exact same party (e.g. 2x JCC ₹29,252 or 4x Balmer ₹199).
     */
    private function matchEqualCountPartyDuplicates($erpEntries, $activeStmtLines, array &$claimedErp, array &$claimedStmt, array &$erpResults, array &$stmtResults, int $tolerance): void
    {
        $stmtBuckets = [];
        foreach ($activeStmtLines as $sl) {
            if (! isset($claimedStmt[$sl->id])) {
                $stmtBuckets[$sl->direction.'|'.$sl->amount][] = $sl;
            }
        }
        $erpBuckets = [];
        foreach ($erpEntries as $erp) {
            if (! isset($claimedErp[$erp->id])) {
                $vk = $this->canonicalVendorKey((string) $erp->vendor_name);
                $erpKey = $erp->bank_direction.'|'.$erp->amount.'|'.$erp->entry_date->toDateString().'|'.(str_starts_with(strtoupper((string) $erp->invoice_num), 'BALMER/') ? 'BALMER' : $vk);
                $erpBuckets[$erpKey][] = $erp;
            }
        }
        foreach ($erpBuckets as $erps) {
            if (count($erps) < 2 || count($erps) > 20) {
                continue;
            }
            $pool = $stmtBuckets[$erps[0]->bank_direction.'|'.$erps[0]->amount] ?? [];
            if (count($pool) > 40) {
                continue;
            }
            $matchingStmts = [];
            foreach ($pool as $sl) {
                if (! isset($claimedStmt[$sl->id]) && $this->day($sl, 'value_date') === $this->day($erps[0], 'entry_date') && $this->hasVendorHint($erps[0], $sl)) {
                    $matchingStmts[] = $sl;
                }
            }
            if (count($matchingStmts) !== count($erps)) {
                continue;
            }
            $extConflict = false;
            $bucketIds = array_flip(array_map(fn ($e) => $e->id, $erps));
            foreach ($erpEntries as $other) {
                if (isset($claimedErp[$other->id]) || isset($bucketIds[$other->id]) || $other->bank_direction !== $erps[0]->bank_direction || $other->amount !== $erps[0]->amount) {
                    continue;
                }
                foreach ($matchingStmts as $candidate) {
                    if (abs($this->day($candidate, 'value_date') - $this->day($other, 'entry_date')) <= $tolerance && $this->hasVendorHint($other, $candidate)) {
                        $extConflict = true;
                        break 2;
                    }
                }
            }
            if ($extConflict) {
                continue;
            }
            $groupId = (string) Str::uuid();
            $sids = array_map(fn ($s) => $s->id, $matchingStmts);
            $eids = array_map(fn ($e) => $e->id, $erps);
            $note = 'Equal-count party group: '.count($erps).' ERP rows and '.count($sids).' bank rows on the same day. Exact group total; individual invoice allocation is unknown. Confirm the whole group.';
            foreach ($erps as $erp) {
                // The first line is a navigation anchor, never an inferred invoice allocation.
                $erpResults[$erp->id] = $this->erpPlan('review', $sids[0], 'equal_amount_party_review', null, $note, $groupId);
                $erpResults[$erp->id]['match_evidence']['group_statement_line_ids'] = $sids;
                $erpResults[$erp->id]['match_evidence']['individual_allocation_known'] = false;
                $claimedErp[$erp->id] = true;
            }
            foreach ($matchingStmts as $sl) {
                $stmtResults[$sl->id] = $this->stmtPlan('review', null, $eids, '0.00', 'equal_amount_party_review', $note);
                $claimedStmt[$sl->id] = true;
            }
        }
    }

    private function canonicalVendorKey(string $vendor): string
    {
        $upper = strtoupper(trim($vendor));
        if (preg_match('/^(\d{4,8})\s*-/', $upper, $m)) {
            return 'EMP:'.$m[1];
        }
        $clean = preg_replace('/\s+/', ' ', preg_replace('/[^A-Z0-9\s]/', ' ', $upper));

        return trim((string) $clean);
    }

    private function day($row, string $field): int
    {
        return (int) floor(strtotime(substr($row->getRawOriginal($field), 0, 10).' UTC') / 86400);
    }

    private function hasReferenceConflict(ErpCashBookEntry $erp, BankStatementLine $line): bool
    {
        $left = $right = [];
        foreach ($erp->references ?? [] as $ref) {
            if (! in_array($ref['type'] ?? '', ['CHECK', 'BANK_SERVICE'], true)) {
                $left[$ref['type']][$ref['value']] = true;
            }
        }
        foreach ($line->references ?? [] as $ref) {
            $right[$ref['type']][$ref['value']] = true;
        }
        foreach ($left as $type => $values) {
            if (isset($right[$type]) && ! array_intersect_key($values, $right[$type])) {
                return true;
            }
        }

        return false;
    }
}
