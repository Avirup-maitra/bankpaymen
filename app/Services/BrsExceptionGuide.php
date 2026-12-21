<?php

namespace App\Services;

use App\Models\DirectBrsSession;
use App\Models\ErpCashBookEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/** Narrow the existing open ledgers for inspection. Never select or assign rows. */
final class BrsExceptionGuide
{
    private const ADVICE = [
        'no_bank_counterpart' => ['No bank entry was confirmed for this posting.', 'Check the clearing date on the payment advice. For a combined payment, check the full batch against the statement.'],
        'insufficient_identity' => ['The bank details do not establish who received or sent the funds.', 'Compare the UTR, cheque number and party with the original advice. An equal amount alone is insufficient.'],
        'ambiguous_candidates' => ['More than one transaction could explain this entry.', 'Compare the UTR or cheque number and party. Leave the entry open if you cannot identify a unique payment.'],
        'ambiguous_split' => ['Several combinations of bank lines could make up this payment.', 'Check the reference on each instalment against the remittance advice before grouping the lines.'],
        'amount_mismatch' => ['The amounts differ.', 'Check for a separate bank charge, deduction or reversal. Use the advice to explain any difference.'],
        'direction_mismatch' => ['The debit and credit directions disagree.', 'Check the ERP payment column and look for a reversal. Correct the posting if the direction is wrong.'],
        'date_mismatch' => ['The clearing date is outside the matching window.', 'Compare the posting date with the bank value date. Check the next statement for a delayed clearing.'],
        'source_balance_break' => ['The statement balance does not follow from the surrounding entries.', 'Check the original statement for missing or repeated lines. Correct the source before matching.'],
        'h2h_rejection_conflict' => ['Bank payment responses include a rejection or conflicting settlement information.', 'Check the latest bank response and any return or reversal with Finance before proceeding.'],
        'candidate_limit' => ['Too many possible combinations were found to verify the payment automatically.', 'Use the payment advice to narrow the list by date and reference.'],
        'unbooked_charge_gst' => ['This looks like a bank charge or tax without a confirmed ERP posting.', 'Check the bank advice and the charges ledger. Check whether a voucher already covers several charges.'],
        'unbooked_bounce' => ['The bank recorded a possible return or bounce.', 'Check the original payment and reversal together with the bank response.'],
        'unbooked_debit' => ['This bank debit has no confirmed ERP match.', 'Check the payment register for the debit reference, charges or a combined payment.'],
        'unbooked_credit' => ['This bank credit has no confirmed ERP match.', 'Check the receipt register and remittance advice for the payer and invoice references.'],
    ];

    public function focus(DirectBrsSession $run, User $viewer, Builder $erp, Builder $bank, array $filters): ?array
    {
        $erpSide = ! empty($filters['guide_erp']);
        if (! $erpSide && empty($filters['guide_bank'])) {
            return null;
        }
        $ids = [];
        $prior = null;
        $group = [];
        $members = [];
        if ($erpSide) {
            $row = (clone $erp)->whereKey($filters['guide_erp'])->first();
            if ($row) {
                $reason = $row->discrepancy_type ?: $row->brs_status;
                $date = $row->entry_date;
                $direction = $row->bank_direction;
                $ids = $row->match_evidence['candidate_bank_line_ids'] ?? [$row->match_evidence['candidate_bank_line_id'] ?? null];
                $prior = app(BrsWorkReview::class)->previous($run, $viewer);
                if ($prior) {
                    $old = ErpCashBookEntry::forBrsSession(DirectBrsSession::findOrFail($prior))
                        ->whereKey($row->id)->whereIn('result.brs_status', ['matched', 'batch_matched'])->first();
                    if ($old) {
                        $group = array_values(array_filter($old->match_evidence['group_statement_line_ids'] ?? [$old->matched_statement_line_id]));
                        $members = $old->match_evidence['erp_entry_ids'] ?? [$old->id];
                    }
                }
            }
        } else {
            $state = (clone $bank)->where('direct_brs_line_states.bank_statement_line_id', $filters['guide_bank'])->first();
            $row = $state?->statementLine;
            if ($row) {
                $reason = in_array($state->match_rule, ['source_balance_break', 'h2h_rejection_conflict'], true)
                    ? $state->match_rule : $state->brs_status;
                $date = $row->value_date;
                $direction = $row->direction;
                $ids = $state->erp_entry_ids ?: [$state->erp_cash_book_entry_id];
            }
        }
        if (! $row) {
            return ['unavailable' => true];
        }
        if ($erpSide) {
            $next = (clone $erp)->where('result.discrepancy_type', $row->discrepancy_type)
                ->where('result.brs_status', $row->brs_status)
                ->where('erp_cash_book_entries.source_row', '>', $row->source_row)
                ->reorder('erp_cash_book_entries.source_row')->first()?->id;
        } else {
            $next = (clone $bank)->where('direct_brs_line_states.brs_status', $state->brs_status)
                ->where('direct_brs_line_states.match_rule', $state->match_rule)
                ->where('_bsl.source_row', '>', $row->source_row)
                ->reorder('_bsl.source_row')->first()?->bank_statement_line_id;
        }
        $blocked = in_array($reason, ['source_balance_break', 'h2h_rejection_conflict'], true);
        $ids = array_values(array_filter($ids));
        $options = [];
        if ($ids && ! $blocked) {
            $options['evidence'] = 'Referenced rows';
        }
        if ($group && ! $blocked) {
            $options['previous'] = "Earlier group from run #{$prior}";
        }
        $options += ['amount' => 'Same amount', 'dates' => 'Nearby dates'];
        $mode = $filters['compare'] ?? '';
        if (! isset($options[$mode])) {
            $mode = array_key_first($options);
        }
        $start = $date->copy()->subDays($run->date_tolerance)->toDateString();
        $end = $date->copy()->addDays($run->date_tolerance)->toDateString();
        if ($mode === 'previous') {
            $erp->whereIntegerInRaw('result.erp_cash_book_entry_id', array_unique([...$members, $row->id]));
            $bank->whereIntegerInRaw('direct_brs_line_states.bank_statement_line_id', $group);
        } else {
            $compare = function ($query) use ($mode, $row, $start, $end, $erpSide) {
                if ($mode === 'amount') {
                    $query->where('amount', $row->amount);
                } else {
                    $query->whereBetween($erpSide ? 'value_date' : 'entry_date', [$start, $end]);
                }
            };
            if ($erpSide) {
                $erp->whereKey($row->id);
                if ($mode === 'evidence') {
                    $bank->whereIntegerInRaw('direct_brs_line_states.bank_statement_line_id', $ids);
                } else {
                    $bank->whereHas('statementLine', $compare);
                }
            } else {
                $bank->where('direct_brs_line_states.bank_statement_line_id', $row->id);
                if ($mode === 'evidence') {
                    $erp->whereIntegerInRaw('result.erp_cash_book_entry_id', $ids);
                } else {
                    $compare($erp);
                }
            }
        }
        [$why, $action] = self::ADVICE[$reason] ?? [
            'The available evidence did not establish a unique match.',
            'Compare the party, dates, debit or credit direction and payment reference with the source documents.',
        ];

        $totals = null;
        if ($erpSide && ! $blocked && in_array($mode, ['previous', 'evidence'], true)) {
            $totals = $this->totals($erp, $bank, $mode === 'previous' ? count($members) : 1,
                $mode === 'previous' ? count($group) : count($ids));
            if ($reason === 'no_bank_counterpart' && $mode === 'evidence' && count($ids) > 1 && $totals) {
                $why = 'This posting may have cleared in several payments.';
                $action = 'Check the UTR and recipient on each bank line against the payment advice.';
            }
        }

        return compact('next', 'totals', 'row', 'erpSide', 'reason', 'date', 'direction', 'mode', 'options', 'start', 'end', 'blocked', 'why', 'action');
    }

    /** Never display totals for a partial group or a page of search results. */
    private function totals(Builder $erp, Builder $bank, int $expectedErp, int $expectedBank): ?array
    {
        $entries = (clone $erp)->get();
        $lines = (clone $bank)->get()->pluck('statementLine')->filter();
        if (! $expectedErp || ! $expectedBank || $entries->count() !== $expectedErp || $lines->count() !== $expectedBank) {
            return null;
        }
        $net = static fn ($rows, $field) => $rows->sum(fn ($item) => BankStatementParser::paise((string) $item->amount)
            * ($item->$field === 'DR' ? -1 : 1));
        $book = $net($entries, 'bank_direction');
        $statement = $net($lines, 'direction');

        return [
            'erp' => BankStatementParser::decimal($book),
            'bank' => BankStatementParser::decimal($statement),
            'difference' => BankStatementParser::decimal(abs($book - $statement)),
        ];
    }
}
