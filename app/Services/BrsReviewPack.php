<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\DirectBrsSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class BrsReviewPack
{
    public function __construct(private BrsMatchProposals $proposals, private BrsApprovalEvidence $evidence) {}

    public static function closed(DirectBrsSession $run): bool
    {
        return in_array($run->close_status, ['APPROVED', 'EXPORTED_TO_ORACLE', 'POSTED'], true);
    }

    public static function submission(DirectBrsSession $run): ?AuditLog
    {
        if ($run->close_status !== 'REVIEW') {
            return null;
        }
        $event = AuditLog::where('entity_type', 'direct_brs_session')->where('entity_id', $run->id)
            ->whereIn('action', ['brs_pack_submitted', 'brs_pack_checked', 'direct_brs_close_status_changed'])
            ->latest('id')->first();

        return $event?->action === 'brs_pack_submitted' ? $event : null;
    }

    /** Version the decisions, excluding volatile print times and audit page views. */
    public function snapshot(DirectBrsSession $run): array
    {
        $pending = $this->proposals->review($run);
        $submission = self::submission($run);
        $hash = hash_init('sha256');
        hash_update($hash, json_encode([$run->id, $run->summary['approval_state_hash'] ?? null,
            $run->summary['approval_source_hash'] ?? null, $run->approved_by, $run->approved_at], JSON_THROW_ON_ERROR));
        foreach ($pending as $record) {
            hash_update($hash, json_encode([$record->id, $record->maker_id, $record->pair, $record->note], JSON_THROW_ON_ERROR));
        }
        foreach (['direct_brs_erp_states', 'direct_brs_line_states'] as $table) {
            DB::table($table)->where('direct_brs_session_id', $run->id)->select('id', 'resolution_status', 'review_note')
                ->orderBy('id')->chunkById(500, function ($rows) use ($hash) {
                    foreach ($rows as $row) {
                        hash_update($hash, json_encode($row, JSON_THROW_ON_ERROR));
                    }
                });
        }
        $version = hash_final($hash);
        $code = $run->id.'-'.strtoupper(substr($version, 0, 12));
        $current = $submission && hash_equals($submission->metadata['version'] ?? '', $version);

        return compact('pending', 'submission', 'version', 'code', 'current');
    }

    public function bankRows(DirectBrsSession $run): array
    {
        $rows = [];
        $states = DB::table('direct_brs_line_states as s')
            ->join('bank_statement_lines as b', 'b.id', '=', 's.bank_statement_line_id')
            ->where('s.direct_brs_session_id', $run->id)
            ->whereIn('s.brs_status', ['matched', 'batch_matched'])
            ->select('s.erp_cash_book_entry_id', 's.erp_entry_ids', 'b.source_row')
            ->orderBy('b.source_row')->cursor();
        foreach ($states as $state) {
            $ids = json_decode($state->erp_entry_ids ?? '[]', true) ?: [$state->erp_cash_book_entry_id];
            foreach ($ids as $id) {
                $rows[$id][] = $state->source_row;
            }
        }

        return $rows;
    }

    private function lock(DirectBrsSession $run, User $actor, string $version): array
    {
        User::whereKey($run->user_id)->lockForUpdate()->firstOrFail();
        $run = DirectBrsSession::lockForUpdate()->findOrFail($run->id);
        $actor->refresh();
        abort_unless($actor->is_active && ($actor->canViewAllData() || $actor->id === $run->user_id), 403);
        if (! in_array($run->close_status ?: 'OPEN', ['OPEN', 'REVIEW'], true)) {
            throw ValidationException::withMessages(['pack' => 'This period is locked.']);
        }
        $pack = $this->snapshot($run);
        if (! hash_equals($pack['version'], $version)
            || ! hash_equals($run->summary['approval_state_hash'] ?? '', $this->evidence->states($run))
            || ! hash_equals($run->summary['approval_source_hash'] ?? '', $this->evidence->sources($run->cashBook, $run->statement, true))) {
            throw ValidationException::withMessages(['pack' => 'The report or its source changed. Refresh the run and review a current printout before continuing.']);
        }

        return [$run, $pack];
    }

    public function submit(DirectBrsSession $run, User $actor, string $version, array $pairs = [], string $note = ''): void
    {
        DB::transaction(function () use ($run, $actor, $version, $pairs, $note) {
            [$run, $pack] = $this->lock($run, $actor, $version);
            abort_unless($actor->hasAccess('reconciliation.run') && $actor->id === (int) ($run->summary['maker_id'] ?? $run->user_id), 403);
            // Verify the displayed version first, then submit the entire updated draft atomically.
            if ($pairs) {
                $this->proposals->save($run, $actor, $pairs, $note);
                $pack = $this->snapshot($run);
            }
            if ($pack['current']) {
                return;
            }
            $run->update(['close_status' => 'REVIEW']);
            $this->record($run, $actor, 'brs_pack_submitted', $pack);
        });
    }

    public function confirm(DirectBrsSession $run, User $actor, string $version, int $submissionId): string
    {
        return DB::transaction(function () use ($run, $actor, $version, $submissionId) {
            [$run, $pack] = $this->lock($run, $actor, $version);
            abort_unless($actor->hasAccess('reconciliation.approve') && $actor->id !== (int) ($run->summary['maker_id'] ?? $run->user_id), 403);
            if (! $pack['current'] || $pack['submission']->id !== $submissionId) {
                throw ValidationException::withMessages(['pack' => 'This submission is no longer current. Ask the preparer to submit the updated report.']);
            }
            $note = 'Independently verified BRS report '.$pack['code'];
            $ids = $pack['pending']->pluck('id');
            foreach ($ids->chunk(200) as $chunk) {
                $this->proposals->decide($run, $actor, $chunk->values()->all(), $note);
            }
            $workflow = app(BrsCloseWorkflow::class);
            $this->record($run, $actor, 'brs_pack_checked', $pack);
            try {
                $workflow->transition($run, 'APPROVED', $actor, null, $note);
            } catch (ValidationException $e) {
                if ($ids->isEmpty()) {
                    throw $e;
                }
                // The checker explicitly confirmed these pairs. Keep them and return the
                // period for correction if any independent period-close control failed.
                $workflow->transition($run, 'OPEN', $actor, null, 'Period close blocked. '.$e->getMessage());

                return $ids->count().' proposals confirmed. Period remains open. '.$e->getMessage();
            }

            $this->record($run, $actor, 'brs_pack_approved', $pack);

            return ($ids->isEmpty() ? '' : $ids->count().' proposals confirmed. ').'Period approved. The final report is ready.';
        });
    }

    private function record(DirectBrsSession $run, User $actor, string $action, array $pack): void
    {
        AuditLog::create(['user_id' => $actor->id, 'entity_type' => 'direct_brs_session', 'entity_id' => $run->id,
            'action' => $action, 'ip_address' => request()?->ip(), 'metadata' => [
                'version' => $pack['version'], 'code' => $pack['code'], 'proposal_ids' => $pack['pending']->pluck('id')->all(),
                'submission_id' => $pack['submission']?->id,
            ]]);
    }
}
