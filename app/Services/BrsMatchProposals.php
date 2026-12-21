<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\DirectBrsSession;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class BrsMatchProposals
{
    public function isMaker(DirectBrsSession $session, User $actor): bool
    {
        return config('bankfiles.brs_require_maker_checker', false)
            && (int) ($session->summary['maker_id'] ?? $session->user_id) === (int) $actor->id;
    }

    private function pending(DirectBrsSession $session)
    {
        return DB::table('brs_match_proposals')->where('direct_brs_session_id', $session->id);
    }

    private function openRows(DirectBrsSession $session): array
    {
        $blocked = ['matched', 'batch_matched', 'duplicate', 'out_of_period', 'unbooked_sweep'];
        $conflicts = ['source_balance_break', 'h2h_rejection_conflict'];
        $erp = DB::table('direct_brs_erp_states as s')
            ->join('erp_cash_book_entries as e', 'e.id', '=', 's.erp_cash_book_entry_id')
            ->where('s.direct_brs_session_id', $session->id)->where('e.erp_cash_book_id', $session->erp_cash_book_id)
            ->whereNotIn('s.brs_status', $blocked)
            ->where(fn ($q) => $q->whereNull('s.discrepancy_type')->orWhereNotIn('s.discrepancy_type', $conflicts))
            ->get(['e.id', 'e.source_row', 'e.vendor_name as label', 'e.entry_date as day', 'e.amount', 'e.bank_direction as direction'])->keyBy('id');
        $bank = DB::table('direct_brs_line_states as s')
            ->join('bank_statement_lines as b', 'b.id', '=', 's.bank_statement_line_id')
            ->where('s.direct_brs_session_id', $session->id)->where('b.bank_statement_id', $session->bank_statement_id)
            ->whereNotIn('s.brs_status', $blocked)
            ->where(fn ($q) => $q->whereNull('s.match_rule')->orWhereNotIn('s.match_rule', $conflicts))
            ->get(['b.id', 'b.source_row', 'b.narration as label', 'b.value_date as day', 'b.amount', 'b.direction'])->keyBy('id');

        return ['erp_entry_ids' => $erp, 'bank_line_ids' => $bank];
    }

    public function review(DirectBrsSession $session): Collection
    {
        $records = $this->pending($session)->orderBy('id')->get();
        if ($records->isEmpty()) {
            return $records;
        }
        $rows = $this->openRows($session);

        return $records->filter(function ($record) use ($rows) {
            $record->pair = json_decode($record->pair, true, flags: JSON_THROW_ON_ERROR);
            foreach ($rows as $side => $available) {
                $record->details[$side] = $available->only($record->pair[$side]);
                if ($record->details[$side]->count() !== count($record->pair[$side])) {
                    return false;
                }
            }

            return true;
        });
    }

    private function locked(DirectBrsSession $session): DirectBrsSession
    {
        $session = DirectBrsSession::lockForUpdate()->findOrFail($session->id);
        if (! in_array($session->close_status ?: 'OPEN', ['OPEN', 'REVIEW'], true)) {
            throw ValidationException::withMessages(['manual_match' => 'This run is locked.']);
        }

        return $session;
    }

    public function save(DirectBrsSession $session, User $actor, array $pairs, string $note): void
    {
        DB::transaction(function () use ($session, $actor, $pairs, $note) {
            $session = $this->locked($session);
            abort_unless($this->isMaker($session, $actor) && $actor->hasAccess('reconciliation.run'), 403);
            $evidence = app(BrsApprovalEvidence::class);
            if (! hash_equals($session->summary['approval_state_hash'] ?? '', $evidence->states($session))
                || ! hash_equals($session->summary['approval_source_hash'] ?? '', $evidence->sources($session->cashBook, $session->statement))) {
                throw ValidationException::withMessages(['manual_match' => 'The run changed. Refresh reconciliation before proposing matches.']);
            }
            $rows = $this->openRows($session);
            $used = [];
            foreach ($this->review($session) as $record) {
                foreach ($record->pair as $side => $ids) {
                    foreach ($ids as $id) {
                        $used[$side][$id] = true;
                    }
                }
            }
            $ids = [];
            foreach ($pairs as $pair) {
                $net = [];
                foreach ($rows as $side => $available) {
                    $net[$side] = 0;
                    foreach ($pair[$side] as $id) {
                        $row = $available->get($id);
                        if (! $row || isset($used[$side][$id])) {
                            throw ValidationException::withMessages(['manual_match' => 'A row is unavailable or already proposed. Remove overlapping selections.']);
                        }
                        $used[$side][$id] = true;
                        $net[$side] += BankStatementParser::paise((string) $row->amount) * ($row->direction === 'DR' ? 1 : -1);
                    }
                }
                if (! $net['erp_entry_ids'] || $net['erp_entry_ids'] !== $net['bank_line_ids']) {
                    throw ValidationException::withMessages(['manual_match' => 'Each proposal needs equal, non-zero signed amounts.']);
                }
                $ids[] = $this->pending($session)->insertGetId([
                    'direct_brs_session_id' => $session->id, 'maker_id' => $actor->id,
                    'pair' => json_encode($pair, JSON_THROW_ON_ERROR), 'note' => $note, 'created_at' => now(),
                ]);
            }
            $this->audit($session, $actor, 'submitted', ['ids' => $ids, 'pairs' => $pairs, 'note' => $note]);
        });
    }

    public function decide(DirectBrsSession $session, User $actor, array $ids, ?string $checkerNote): void
    {
        DB::transaction(function () use ($session, $actor, $ids, $checkerNote) {
            $session = $this->locked($session);
            $withdraw = $checkerNote === null;
            if ($withdraw) {
                abort_unless($this->isMaker($session, $actor) && $actor->hasAccess('reconciliation.run'), 403);
            } else {
                abort_unless(! $this->isMaker($session, $actor) && $actor->hasAccess('reconciliation.approve'), 403);
            }
            $selected = $this->review($session)->whereIn('id', $ids);
            if ($selected->count() !== count($ids)) {
                throw ValidationException::withMessages(['manual_match' => 'A proposal changed. Refresh this run and review the remaining proposals.']);
            }
            foreach ($selected as $record) {
                abort_unless(((int) $record->maker_id === (int) $actor->id) === $withdraw, 403);
            }
            if (! $withdraw) {
                app(DirectBrsReconciliationService::class)->manualMatchBatch($session, $selected->pluck('pair')->all(), $checkerNote, $actor);
            }
            $this->pending($session)->whereIn('id', $ids)->delete();
            $this->audit($session, $actor, $withdraw ? 'withdrawn' : 'confirmed', ['ids' => $ids]);
        });
    }

    private function audit(DirectBrsSession $session, User $actor, string $action, array $metadata): void
    {
        AuditLog::create(['user_id' => $actor->id, 'action' => 'brs_proposals_'.$action,
            'entity_type' => 'direct_brs_session', 'entity_id' => $session->id, 'metadata' => $metadata]);
    }
}
