<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\DirectBrsSession;
use Carbon\Carbon;

/**
 * Retrieves and formats the complete immutable reconciliation audit trail
 * (user ID, employee number, role, timestamp, IP address, action, and details)
 * for any Two-Book BRS session from audit_logs (zero N+1 queries).
 */
class BrsAuditTrailService
{
    public const ACTION_LABELS = [
        'brs_pack_submitted' => ['label' => 'Report Submitted for Approval', 'tone' => 'info'],
        'brs_pack_checked' => ['label' => 'Report Checked', 'tone' => 'info'],
        'brs_pack_approved' => ['label' => 'Report and Period Approved', 'tone' => 'ok'],
        'brs_proposals_submitted' => ['label' => 'Proposals Saved', 'tone' => 'info'],
        'brs_proposals_confirmed' => ['label' => 'Proposals Confirmed', 'tone' => 'ok'],
        'brs_proposals_withdrawn' => ['label' => 'Proposals Withdrawn', 'tone' => 'warn'],
        'direct_brs_erp_imported' => ['label' => 'ERP Cash Book Imported', 'tone' => 'info'],
        'statement_imported' => ['label' => 'Bank Statement Imported', 'tone' => 'info'],
        'statement_superseded' => ['label' => 'Statement Superseded', 'tone' => 'warn'],
        'statement_superseded_and_canonicalized' => ['label' => 'Statement Canonicalized', 'tone' => 'warn'],
        'direct_brs_reconciled' => ['label' => 'BRS Run / Rechecked', 'tone' => 'ok'],
        'direct_brs_manual_matched' => ['label' => 'Manual Side-by-Side Match', 'tone' => 'ok'],
        'direct_brs_manual_batch_matched' => ['label' => 'Manual Batch Match', 'tone' => 'ok'],
        'direct_brs_manual_carried_forward' => ['label' => 'Manual Matches Carried Forward', 'tone' => 'ok'],
        'direct_brs_manual_unmatched' => ['label' => 'Manual Match Undone', 'tone' => 'warn'],
        'direct_brs_review_approved' => ['label' => 'Review Pairs Approved', 'tone' => 'ok'],
        'direct_brs_review_bulk_approved' => ['label' => 'Bulk Review Approved', 'tone' => 'ok'],
        'direct_brs_erp_resolved' => ['label' => 'ERP Exception Tagged', 'tone' => 'info'],
        'direct_brs_stmt_resolved' => ['label' => 'Bank Exception Tagged', 'tone' => 'info'],
        'direct_brs_close_status_changed' => ['label' => 'Close Status Updated', 'tone' => 'ok'],
        'direct_brs_bounces_raised' => ['label' => 'Bounce Exceptions Raised', 'tone' => 'warn'],
        'direct_brs_exported' => ['label' => 'CSV Report Exported', 'tone' => 'info'],
        'direct_brs_printed' => ['label' => 'Report Viewed / Printed', 'tone' => 'info'],
    ];

    /**
     * @return array{total: int, truncated: bool, latest: ?array<string, mixed>, events: list<array<string, mixed>>}
     */
    public function forSession(DirectBrsSession $session, int $limit = 200): array
    {
        $sessionId = (int) $session->id;
        $stmtId = (int) $session->bank_statement_id;
        $bookId = (int) $session->erp_cash_book_id;

        $baseQuery = AuditLog::query()
            ->with('user:id,name,email,employee_no,role')
            ->where(function ($q) use ($sessionId, $stmtId, $bookId) {
                $q->where(fn ($s) => $s->where('entity_type', 'direct_brs_session')->where('entity_id', $sessionId));
                if ($stmtId > 0) {
                    $q->orWhere(fn ($s) => $s->where('entity_type', 'bank_statement')->where('entity_id', $stmtId));
                }
                if ($bookId > 0) {
                    $q->orWhere(fn ($s) => $s->where('entity_type', 'erp_cash_book')->where('entity_id', $bookId));
                }
                $q->orWhere(fn ($s) => $s
                    ->whereIn('action', ['direct_brs_erp_resolved', 'direct_brs_stmt_resolved'])
                    ->where('metadata->session_id', $sessionId));
            });

        $total = (clone $baseQuery)->count();
        $rows = (clone $baseQuery)->orderByDesc('id')->limit($limit)->get();

        $events = [];
        foreach ($rows as $log) {
            $meta = is_array($log->metadata) ? $log->metadata : [];
            $info = self::ACTION_LABELS[$log->action] ?? [
                'label' => ucwords(str_replace('_', ' ', (string) $log->action)),
                'tone' => 'info',
            ];
            $ts = $log->created_at ? Carbon::parse($log->created_at)->timezone('Asia/Kolkata')->format('d M Y, H:i:s').' IST' : '—';

            $events[] = [
                'id' => (int) $log->id,
                'timestamp' => $ts,
                'user_id' => $log->user_id !== null ? (int) $log->user_id : null,
                'user_name' => $log->user?->name ?? ($log->user_id ? 'User #'.$log->user_id : 'System'),
                'user_employee_no' => $log->user?->employee_no ?: null,
                'user_role' => $log->user?->role ?: null,
                'user_email' => $log->user?->email ?: null,
                'action' => (string) $log->action,
                'action_label' => $info['label'],
                'tone' => $info['tone'],
                'detail' => self::summarizeMetadata((string) $log->action, $meta),
                'ip_address' => $log->ip_address ?: '—',
            ];
        }

        return [
            'total' => $total,
            'truncated' => $total > count($events),
            'latest' => $events[0] ?? null,
            'events' => $events,
        ];
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function summarizeMetadata(string $action, array $meta): string
    {
        return match ($action) {
            'direct_brs_reconciled' => trim(sprintf(
                'Matched: %s · Status: %s · Proof Diff: ₹%s',
                number_format((int) ($meta['matched_count'] ?? 0)),
                str_replace('_', ' ', (string) ($meta['status'] ?? '—')),
                \App\Support\Money::format((string) ($meta['proof_difference'] ?? '0.00'))
            )),
            'direct_brs_manual_matched' => trim(sprintf(
                '%d ERP ↔ %d Bank · ₹%s%s',
                count($meta['erp_entry_ids'] ?? []),
                count($meta['bank_line_ids'] ?? []),
                \App\Support\Money::format((string) ($meta['net_amount'] ?? '0.00')),
                ! empty($meta['note']) ? ' — '.$meta['note'] : ''
            )),
            'direct_brs_manual_batch_matched' => trim(sprintf(
                '%d group(s) (%d ERP ↔ %d Bank) · ₹%s%s',
                (int) ($meta['pair_count'] ?? 0),
                (int) ($meta['erp_count'] ?? 0),
                (int) ($meta['bank_count'] ?? 0),
                \App\Support\Money::format((string) ($meta['amount'] ?? '0.00')),
                ! empty($meta['note']) ? ' — '.$meta['note'] : ''
            )),
            'direct_brs_manual_carried_forward' => trim(sprintf(
                'From Run #%d: %d carried (%d ERP ↔ %d Bank), %d skipped',
                (int) ($meta['source_session_id'] ?? 0),
                (int) ($meta['carried_groups'] ?? 0),
                (int) ($meta['erp_count'] ?? 0),
                (int) ($meta['bank_count'] ?? 0),
                (int) ($meta['skipped_groups'] ?? 0)
            )),
            'direct_brs_manual_unmatched' => trim(sprintf(
                '%d ERP ↔ %d Bank undone%s',
                (int) ($meta['erp_count'] ?? 0),
                count($meta['bank_ids'] ?? []),
                ! empty($meta['note']) ? ' — '.$meta['note'] : ''
            )),
            'brs_pack_submitted', 'brs_pack_checked', 'brs_pack_approved' => 'Report '.($meta['code'] ?? '—').' · '.count($meta['proposal_ids'] ?? []).' proposals',
            'brs_proposals_submitted', 'brs_proposals_confirmed', 'brs_proposals_withdrawn' => count($meta['ids'] ?? []).' proposals',
            'direct_brs_close_status_changed' => trim(sprintf(
                '%s → %s%s%s',
                (string) ($meta['from'] ?? '—'),
                (string) ($meta['to'] ?? '—'),
                ! empty($meta['oracle_batch_ref']) ? ' · Oracle Ref: '.$meta['oracle_batch_ref'] : '',
                ! empty($meta['note']) ? ' — '.$meta['note'] : ''
            )),
            'direct_brs_erp_resolved', 'direct_brs_stmt_resolved' => trim(sprintf(
                'Status: %s%s',
                (string) ($meta['resolution'] ?? '—'),
                ! empty($meta['note']) ? ' — '.$meta['note'] : ''
            )),
            'direct_brs_erp_imported' => trim(sprintf(
                '%s (%s rows, %s column)',
                (string) ($meta['filename'] ?? 'ERP Cash Book'),
                number_format((int) ($meta['rows'] ?? 0)),
                (string) ($meta['payment_side'] ?? 'debit')
            )),
            'statement_imported' => trim(sprintf(
                '%s rows%s',
                number_format((int) ($meta['rows'] ?? 0)),
                ! empty($meta['supersedes_id']) ? ' · Replaced Statement #'.$meta['supersedes_id'] : ''
            )),
            'statement_superseded' => 'Replaced by corrected upload'.(! empty($meta['reason']) ? ' ('.str_replace('_', ' ', (string) $meta['reason']).')' : ''),
            'direct_brs_exported' => 'Section: '.((string) ($meta['section'] ?? $meta['tab'] ?? 'Full Pack')),
            'direct_brs_printed' => 'View: '.((string) ($meta['tab'] ?? 'summary')).(! empty($meta['full']) ? ' (full itemized)' : ''),
            default => ! empty($meta['note'])
                ? (string) $meta['note']
                : (isset($meta['count']) ? 'Count: '.(int) $meta['count'] : '—'),
        };
    }
}
