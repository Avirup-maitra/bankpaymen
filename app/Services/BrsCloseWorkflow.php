<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\DirectBrsSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Enforces explicit period-close and Oracle R12 posting lifecycle transitions
 * on DirectBrsSession records.
 *
 * OPEN -> REVIEW -> APPROVED -> EXPORTED_TO_ORACLE -> POSTED
 */
class BrsCloseWorkflow
{
    public const STATUSES = [
        'OPEN',
        'REVIEW',
        'APPROVED',
        'EXPORTED_TO_ORACLE',
        'POSTED',
    ];

    /** @var array<string, list<string>> */
    public const TRANSITIONS = [
        'OPEN' => ['REVIEW'],
        'REVIEW' => ['OPEN', 'APPROVED'],
        'APPROVED' => ['EXPORTED_TO_ORACLE'],
        'EXPORTED_TO_ORACLE' => ['POSTED'],
        'POSTED' => [],
    ];

    public static function canTransition(string $from, string $to): bool
    {
        $from = strtoupper(trim($from));
        $to = strtoupper(trim($to));

        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    public function transition(DirectBrsSession $session, string $toStatus, User $actor, ?string $oracleBatchRef = null, ?string $note = null): DirectBrsSession
    {
        $to = strtoupper(trim($toStatus));

        if (! in_array($to, self::STATUSES, true)) {
            throw ValidationException::withMessages(['close_status' => "Unknown close status '{$to}'."]);
        }

        return DB::transaction(function () use ($session, $to, $actor, $oracleBatchRef, $note) {
            // Serialize closes for the same owner, even across separately imported books.
            User::whereKey($session->user_id)->lockForUpdate()->firstOrFail();
            $actor->refresh();
            abort_unless($actor->is_active && $actor->hasAccess('reconciliation.approve')
                && ($actor->canViewAllData() || $actor->id === $session->user_id), 403);
            $session = DirectBrsSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            $from = strtoupper((string) ($session->close_status ?: 'OPEN'));

            if (! self::canTransition($from, $to)) {
                throw ValidationException::withMessages([
                    'close_status' => "Invalid BRS close transition from {$from} to {$to}.",
                ]);
            }

            if (in_array($to, ['APPROVED', 'EXPORTED_TO_ORACLE', 'POSTED'], true)) {
                $this->assertCloseable($session, $actor, $to);
            }

            if ($to === 'POSTED' && trim((string) $oracleBatchRef) === '') {
                throw ValidationException::withMessages([
                    'oracle_batch_ref' => 'Oracle Batch / Request ID is required to mark a session as POSTED.',
                ]);
            }

            $updates = ['close_status' => $to];
            if ($to === 'APPROVED') {
                $updates['approved_by'] = $actor->id;
                $updates['approved_at'] = now();
            }
            if ($oracleBatchRef !== null && trim($oracleBatchRef) !== '') {
                $updates['oracle_batch_ref'] = trim($oracleBatchRef);
            }
            if ($to === 'POSTED') {
                $updates['oracle_posted_at'] = now();
            }

            $session->forceFill($updates)->save();

            AuditLog::create([
                'user_id' => $actor->id,
                'action' => 'direct_brs_close_status_changed',
                'entity_type' => 'direct_brs_session',
                'entity_id' => $session->id,
                'metadata' => [
                    'from' => $from,
                    'to' => $to,
                    'oracle_batch_ref' => $oracleBatchRef ? trim($oracleBatchRef) : null,
                    'note' => $note ? trim($note) : null,
                ],
                'ip_address' => request()?->ip(),
            ]);

            return $session->fresh();
        });
    }

    private function assertCloseable(DirectBrsSession $session, User $actor, string $to): void
    {
        $summary = $session->summary;
        $deny = static function (string $message): never {
            throw ValidationException::withMessages(['close_status' => $message]);
        };
        if ($to === 'APPROVED' && (int) ($summary['maker_id'] ?? $session->user_id) === (int) $actor->id) {
            $deny('A different Finance checker must approve period close.');
        }
        if ($to === 'APPROVED' && BrsReviewPack::submission($session)) {
            $deny('Use the submitted report to confirm this period or return it to Open for corrections.');
        }
        if ($to === 'APPROVED' && app(BrsMatchProposals::class)->review($session)->isNotEmpty()) {
            $deny('Confirm or withdraw pending proposals before closing this period.');
        }
        $evidence = app(BrsApprovalEvidence::class);
        if (! hash_equals($summary['approval_state_hash'] ?? '', $evidence->states($session))
            || ! hash_equals($summary['approval_source_hash'] ?? '', $evidence->sources($session->cashBook, $session->statement, true))) {
            $deny('Inputs, allocation or matching policy changed. Reconcile again before closing.');
        }
        foreach (['adjusted_proof_difference', 'erp_source_difference', 'opening_difference', 'statement_breaks_total'] as $key) {
            $value = \App\Support\Money::parse((string) ($summary[$key] ?? ''));
            if ($value === null || BankStatementParser::paise($value) !== 0) {
                $deny("Unverified or non-zero {$key}. Correct the source or opening balance before closing.");
            }
        }
        if (!empty($summary['source_checks']) || !empty($summary['balance_breaks']) || $session->statement->status === 'superseded') {
            $deny('Resolve all source checks and balance breaks before closing.');
        }
        foreach (['direct_brs_erp_states', 'direct_brs_line_states'] as $table) {
            $open = DB::table($table)->where('direct_brs_session_id', $session->id)
                ->whereNotIn('brs_status', ['matched','batch_matched','duplicate','out_of_period','unbooked_sweep']);
            if ($open->where(function ($q) use ($table) {
                $q->whereNull('resolution_status')->orWhere('resolution_status', '<>', 'timing_difference')
                    ->orWhereNull('review_note')->orWhereRaw("TRIM(review_note) = ''");
                if ($table === 'direct_brs_erp_states') {
                    $q->orWhereNotIn('discrepancy_type', ['no_bank_counterpart','date_mismatch'])->orWhereNull('discrepancy_type');
                } else {
                    $q->orWhereNotIn('brs_status', ['unbooked_debit','unbooked_credit']);
                }
            })->exists()) {
                $deny('Resolve outstanding items. Only documented timing differences can carry into the next period.');
            }
        }
        $statement = $session->statement;
        $others = DirectBrsSession::where('user_id', $session->user_id)
            ->whereKeyNot($session->id)->whereIn('close_status', ['APPROVED','EXPORTED_TO_ORACLE','POSTED'])
            ->whereHas('statement', fn ($q) => $q->where('bank_type', $statement->bank_type)
                ->whereIn('account_number', DirectBrsPaymentBridge::accountNumbersForBank($statement->bank_type, $statement->account_number)));
        foreach ($others->select(['id','summary'])->cursor() as $prior) {
            if (($prior->summary['period_from'] ?? '') <= $summary['period_to']
                && ($prior->summary['period_to'] ?? '9999-12-31') >= $summary['period_from']) {
                $deny("This account already has an overlapping approved period in run #{$prior->id}.");
            }
        }
    }
}
