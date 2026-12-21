<?php

namespace App\Services;

use App\Models\DirectBrsSession;
use Illuminate\Support\Facades\DB;

/** Read-only comparison. A historical confirmation never approves a new allocation. */
final class BrsPriorSuggestions
{
    public function __construct(private BrsApprovalEvidence $evidence) {}

    public function confirmed(DirectBrsSession $target, array $batch): array
    {
        if (! $batch || BrsReviewPack::closed($target)) {
            return [];
        }
        $statement = $target->statement;
        $previous = DirectBrsSession::where('user_id', $target->user_id)->where('id', '<', $target->id)
            ->where('summary->period_from', $target->summary['period_from'] ?? '')
            ->where('summary->period_to', $target->summary['period_to'] ?? '')
            ->whereHas('statement', fn ($q) => $q->where('bank_type', $statement->bank_type)
                ->where('account_number', $statement->account_number))
            // Intermediate rechecks may have no manual decisions. Stop at an undo as well.
            ->where(function ($q) {
                $q->whereExists(fn ($rows) => $rows->selectRaw('1')->from('direct_brs_erp_states')
                    ->whereColumn('direct_brs_session_id', 'direct_brs_sessions.id')->where('match_rule', 'manual_side_by_side'))
                    ->orWhereExists(fn ($events) => $events->selectRaw('1')->from('audit_logs')
                        ->whereColumn('entity_id', 'direct_brs_sessions.id')->where('entity_type', 'direct_brs_session')
                        ->where('action', 'direct_brs_manual_unmatched'));
            })->latest('id')->first();
        if (! $previous) {
            return [];
        }
        $groups = DB::table('direct_brs_erp_states')->where('direct_brs_session_id', $previous->id)
            ->whereIn('brs_status', ['matched', 'batch_matched'])->where('match_rule', 'manual_side_by_side')
            ->get(['erp_cash_book_entry_id', 'match_evidence']);
        if ($groups->isEmpty() || ! hash_equals($previous->summary['approval_state_hash'] ?? '', $this->evidence->states($previous))) {
            return [];
        }
        $erp = $this->crosswalk('erp_cash_book_entries', 'erp_cash_book_id', $previous, $target,
            ['entry_date', 'invoice_num', 'vendor_name', 'reference', 'references', 'description', 'bank_direction', 'amount']);
        $bank = $this->crosswalk('bank_statement_lines', 'bank_statement_id', $previous, $target,
            ['statement_transaction_id', 'value_date', 'posted_at_text', 'narration', 'direction', 'amount', 'balance', 'references']);
        $candidates = array_column($batch, 'bank_ids', 'erp_id');
        $prior = [];
        foreach ($groups as $group) {
            $proof = json_decode($group->match_evidence ?? '', true);
            $old = $group->erp_cash_book_entry_id;
            $id = $erp[$old] ?? null;
            if (! isset($candidates[$id]) || ($proof['manual_variance_paise'] ?? null) !== 0
                || array_map('intval', $proof['erp_entry_ids'] ?? []) !== [(int) $old]) {
                continue;
            }
            $lines = array_map(fn ($line) => $bank[$line] ?? null, $proof['group_statement_line_ids'] ?? []);
            $current = $candidates[$id];
            sort($lines);
            sort($current);
            if ($lines && $lines === $current) {
                $prior[$id] = $previous->id;
            }
        }

        return $prior;
    }

    /** Only identical, unique rows on both sides survive a corrected file. */
    private function crosswalk(string $table, string $key, DirectBrsSession $before, DirectBrsSession $after, array $columns): array
    {
        if ($before->$key === $after->$key) {
            return DB::table($table)->where($key, $before->$key)->pluck('id', 'id')->all();
        }
        $index = [];
        foreach (DB::table($table)->whereIn($key, [$before->$key, $after->$key])->select(['id', $key, ...$columns])->cursor() as $row) {
            $data = (array) $row;
            unset($data['id'], $data[$key]);
            $fingerprint = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
            $index[$fingerprint][$row->$key][] = $row->id;
        }
        $map = [];
        foreach ($index as $matches) {
            if (count($matches[$before->$key] ?? []) === 1 && count($matches[$after->$key] ?? []) === 1) {
                $map[$matches[$before->$key][0]] = $matches[$after->$key][0];
            }
        }

        return $map;
    }
}
