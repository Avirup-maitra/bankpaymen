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
            $session = DirectBrsSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            $from = strtoupper((string) ($session->close_status ?: 'OPEN'));

            if (! self::canTransition($from, $to)) {
                throw ValidationException::withMessages([
                    'close_status' => "Invalid BRS close transition from {$from} to {$to}.",
                ]);
            }

            if ($to === 'APPROVED') {
                abort_unless($actor->hasAccess('reconciliation.approve'), 403);
                if (config('bankfiles.brs_require_maker_checker', false)) {
                    $makerId = (int) ($session->summary['maker_id'] ?? $session->user_id);
                    if ($makerId > 0 && $makerId === (int) $actor->id) {
                        throw ValidationException::withMessages([
                            'close_status' => 'Maker-checker policy is enabled: a different Finance checker must approve closing this BRS session.',
                        ]);
                    }
                }
                $adjDiff = $session->summary['adjusted_proof_difference'] ?? null;
                $adjParsed = $adjDiff !== null ? \App\Support\Money::parse((string) $adjDiff) : null;
                if ($adjParsed === null || BankStatementParser::paise($adjParsed) !== 0) {
                    throw ValidationException::withMessages([
                        'close_status' => 'Adjusted proof difference must be ₹0.00 before approving period close.',
                    ]);
                }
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
}
