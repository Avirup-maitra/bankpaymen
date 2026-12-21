<?php

namespace App\Services;

use App\Models\DirectBrsSession;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class BrsWorkReview
{
    private const MATCHED = ['matched', 'batch_matched'];

    /** Source row identities are comparable only for the same inputs and cutoff. */
    public function previous(DirectBrsSession $run, User $viewer): ?int
    {
        $from = $run->summary['period_from'] ?? null;
        $to = $run->summary['period_to'] ?? null;
        if (! $from || ! $to) {
            return null;
        }

        return DirectBrsSession::visible($viewer)->where('user_id', $run->user_id)
            ->where('erp_cash_book_id', $run->erp_cash_book_id)
            ->where('bank_statement_id', $run->bank_statement_id)
            ->where('summary->period_from', $from)->where('summary->period_to', $to)
            ->where('id', '<', $run->id)->max('id');
    }

    public function summary(DirectBrsSession $run, User $viewer): array
    {
        $previous = $this->previous($run, $viewer);
        $query = DB::table('direct_brs_erp_states as now_state')
            ->where('now_state.direct_brs_session_id', $run->id)
            ->select('now_state.brs_status', 'now_state.discrepancy_type');
        if ($previous) {
            $query->leftJoin('direct_brs_erp_states as old_state', function ($join) use ($previous) {
                $join->on('old_state.erp_cash_book_entry_id', '=', 'now_state.erp_cash_book_entry_id')
                    ->where('old_state.direct_brs_session_id', $previous);
            })->addSelect('old_state.brs_status as previous_status');
        }
        $reopened = $newMatches = 0;
        $reasons = [];
        foreach ($query->cursor() as $row) {
            $wasMatched = in_array($row->previous_status ?? null, self::MATCHED, true);
            if (in_array($row->brs_status, self::MATCHED, true)) {
                if ($previous && ! $wasMatched) {
                    $newMatches++;
                }

                continue;
            }
            if ($row->brs_status === 'out_of_period') {
                continue;
            }
            $reopened += (int) $wasMatched;
            $reason = $row->discrepancy_type;
            if ($reason) {
                $reasons[$reason] ??= ['count' => 0, 'reopened' => 0] + BrsSessionSummaryService::exceptionMeta($reason);
                $reasons[$reason]['count']++;
                $reasons[$reason]['reopened'] += (int) $wasMatched;
            }
        }
        uasort($reasons, fn ($a, $b) => $b['count'] <=> $a['count']);

        return compact('previous', 'reopened', 'newMatches', 'reasons');
    }

    public function filter(Builder $erp, DirectBrsSession $run, User $viewer, array $filters): void
    {
        if (! empty($filters['erp_reason'])) {
            $erp->where('result.discrepancy_type', $filters['erp_reason']);
        }
        if (! empty($filters['reopened'])) {
            $previous = $this->previous($run, $viewer);
            $erp->whereIn('result.erp_cash_book_entry_id', DB::table('direct_brs_erp_states')
                ->where('direct_brs_session_id', $previous ?? 0)->whereIn('brs_status', self::MATCHED)
                ->select('erp_cash_book_entry_id'));
        }
    }
}
