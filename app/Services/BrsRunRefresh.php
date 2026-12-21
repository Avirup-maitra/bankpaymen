<?php

namespace App\Services;

use App\Models\DirectBrsSession;
use App\Models\ErpCashBookEntry;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** Restores checkbox selections only. Refreshing never writes proposals or approvals. */
final class BrsRunRefresh
{
    public function __construct(private BrsApprovalEvidence $evidence) {}

    public function current(DirectBrsSession $run): bool
    {
        return $run->statement->status !== 'superseded'
            && hash_equals($run->summary['approval_state_hash'] ?? '', $this->evidence->states($run))
            && hash_equals($run->summary['approval_source_hash'] ?? '', $this->evidence->sources($run->cashBook, $run->statement));
    }

    public function newer(DirectBrsSession $old, User $user): ?DirectBrsSession
    {
        return DirectBrsSession::visible($user)->where('user_id', $old->user_id)
            ->where('erp_cash_book_id', $old->erp_cash_book_id)->where('bank_statement_id', $old->bank_statement_id)
            ->where('date_tolerance', $old->date_tolerance)
            ->where('summary->period_from', $old->summary['period_from'] ?? '')
            ->where('summary->period_to', $old->summary['period_to'] ?? '')
            ->where('id', '>', $old->id)->latest('id')->first();
    }

    public function refresh(DirectBrsSession $old, User $actor): DirectBrsSession
    {
        abort_unless($actor->hasAccess('reconciliation.run') && ($actor->canViewAllData() || $actor->id === $old->user_id), 403);
        $from = $old->summary['period_from'] ?? null;
        $to = $old->summary['period_to'] ?? null;
        if (BrsReviewPack::closed($old) || ! $from || ! $to || $old->statement->status === 'superseded') {
            throw ValidationException::withMessages(['refresh' => 'Open the current period from the bank dashboard. This report is historical.']);
        }
        $newer = $this->newer($old, $actor);
        if ($newer && (BrsReviewPack::closed($newer) || $this->current($newer))) {
            return $newer;
        }
        if ($this->current($old)) {
            return $old;
        }

        return app(DirectBrsReconciliationService::class)->reconcile(
            $old->cashBook, $old->statement, $actor, (int) $old->date_tolerance, $from, $to
        );
    }

    public function skippedRows(DirectBrsSession $run, array $skipped, Collection $usedErp): array
    {
        if (! $skipped) {
            return [];
        }
        $ids = array_map(fn ($key) => (int) explode('|', $key)[0], $skipped);
        $rows = ErpCashBookEntry::forBrsSession($run)->whereIn('erp_cash_book_entries.id', $ids)->get();
        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'row' => $row->source_row,
                'reason' => match (true) {
                    $usedErp->has($row->id) => 'Already proposed',
                    in_array($row->brs_status, ['matched', 'batch_matched'], true) => 'Already matched',
                    $row->brs_status === 'out_of_period' => 'Outside this period',
                    (bool) $row->discrepancy_type => BrsSessionSummaryService::exceptionMeta($row->discrepancy_type)['label'],
                    default => 'The suggested bank rows changed',
                },
            ];
        }

        return $result;
    }

    public function selections(array $batch, array $requested): array
    {
        $eligible = [];
        foreach ($batch as $pair) {
            $key = $pair['erp_id'].'|'.implode(',', $pair['bank_ids']);
            $eligible[$key] = true;
        }

        return array_keys(array_intersect_key($eligible, array_flip(array_filter($requested, 'is_string'))));
    }
}
