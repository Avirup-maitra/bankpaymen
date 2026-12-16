<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\DirectBrsSession;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Computes exact-paise BRS ageing buckets for open (unpresented / uncredited) ERP items,
 * prepares carry-forward opening items for the next month's BRS session, and idempotently
 * raises ExceptionCase records for bank payment bounces (NEFT-RETURN / reversals).
 */
class BrsAgeingAndBounceService
{
    public const BUCKETS = ['0_30', '31_60', '61_90', '90_plus'];

    /**
     * Bucket pure open-item rows (amount string + entry_date string + direction DR|CR)
     * with exact integer paise conservation.
     *
     * @param  iterable<int, object|array<string, mixed>>  $rows
     * @return array{as_of: string, total_count: int, total_paise: int, total_amount: string, stale_90_plus_count: int, buckets: array<string, array{count: int, dr_paise: int, cr_paise: int, total_paise: int, dr_amount: string, cr_amount: string, total_amount: string}>}
     */
    public static function bucketRows(iterable $rows, Carbon $asOf): array
    {
        $buckets = [];
        foreach (self::BUCKETS as $key) {
            $buckets[$key] = ['count' => 0, 'dr_paise' => 0, 'cr_paise' => 0, 'total_paise' => 0, 'dr_amount' => '0.00', 'cr_amount' => '0.00', 'total_amount' => '0.00'];
        }

        $totalCount = 0;
        $totalPaise = 0;

        foreach ($rows as $row) {
            $data = is_array($row) ? $row : (array) $row;
            $entryDate = isset($data['entry_date']) ? Carbon::parse((string) $data['entry_date'])->startOfDay() : $asOf->copy()->startOfDay();
            $ageDays = max(0, (int) $entryDate->diffInDays($asOf->copy()->startOfDay(), false));
            $bucket = match (true) {
                $ageDays <= 30 => '0_30',
                $ageDays <= 60 => '31_60',
                $ageDays <= 90 => '61_90',
                default => '90_plus',
            };

            $paise = BankStatementParser::paise((string) ($data['amount'] ?? '0.00'));
            $dir = strtoupper((string) ($data['bank_direction'] ?? 'DR'));

            $buckets[$bucket]['count']++;
            if ($dir === 'CR') {
                $buckets[$bucket]['cr_paise'] += $paise;
            } else {
                $buckets[$bucket]['dr_paise'] += $paise;
            }
            $buckets[$bucket]['total_paise'] += $paise;
            $totalCount++;
            $totalPaise += $paise;
        }

        foreach (self::BUCKETS as $key) {
            $buckets[$key]['dr_amount'] = BankStatementParser::decimal($buckets[$key]['dr_paise']);
            $buckets[$key]['cr_amount'] = BankStatementParser::decimal($buckets[$key]['cr_paise']);
            $buckets[$key]['total_amount'] = BankStatementParser::decimal($buckets[$key]['total_paise']);
        }

        return [
            'as_of' => $asOf->toDateString(),
            'total_count' => $totalCount,
            'total_paise' => $totalPaise,
            'total_amount' => BankStatementParser::decimal($totalPaise),
            'stale_90_plus_count' => $buckets['90_plus']['count'],
            'buckets' => $buckets,
        ];
    }

    /**
     * Compute open-item ageing for a live DirectBrsSession.
     */
    public function ageingForSession(DirectBrsSession $session, ?Carbon $asOf = null): array
    {
        $cutoff = $asOf ?? ($session->statement?->date_to ? Carbon::parse($session->statement->date_to) : now());

        $openRows = DB::table('direct_brs_erp_states as s')
            ->join('erp_cash_book_entries as e', 'e.id', '=', 's.erp_cash_book_entry_id')
            ->where('s.direct_brs_session_id', $session->id)
            ->whereNotIn('s.brs_status', ['matched', 'batch_matched', 'out_of_period'])
            ->select(['e.id', 'e.entry_date', 'e.amount', 'e.bank_direction', 'e.reference', 'e.vendor_name', 's.brs_status'])
            ->cursor();

        return self::bucketRows($openRows, $cutoff);
    }

    /**
     * Extract closing open ERP items from a prior session to track as carry-forward opening items.
     *
     * @return list<array{erp_entry_id: int, entry_date: string, reference: string, vendor_name: string, bank_direction: string, amount: string, brs_status: string}>
     */
    public function carryForwardCandidates(DirectBrsSession $previousSession): array
    {
        return DB::table('direct_brs_erp_states as s')
            ->join('erp_cash_book_entries as e', 'e.id', '=', 's.erp_cash_book_entry_id')
            ->where('s.direct_brs_session_id', $previousSession->id)
            ->whereNotIn('s.brs_status', ['matched', 'batch_matched', 'out_of_period'])
            ->orderBy('e.entry_date')
            ->orderBy('e.id')
            ->get(['e.id as erp_entry_id', 'e.entry_date', 'e.reference', 'e.vendor_name', 'e.bank_direction', 'e.amount', 's.brs_status'])
            ->map(fn ($r) => [
                'erp_entry_id' => (int) $r->erp_entry_id,
                'entry_date' => (string) $r->entry_date,
                'reference' => (string) ($r->reference ?? ''),
                'vendor_name' => (string) ($r->vendor_name ?? ''),
                'bank_direction' => (string) $r->bank_direction,
                'amount' => (string) $r->amount,
                'brs_status' => (string) $r->brs_status,
            ])
            ->all();
    }

    /**
     * Idempotently raise open exception_cases rows for payment_bounce bank statement lines
     * in the given BRS session so Treasury Ops can track return resolution with SLA ownership.
     */
    public function raiseBounceExceptionCases(DirectBrsSession $session, ?User $actor = null): int
    {
        $created = 0;

        $lines = DB::table('direct_brs_line_states as s')
            ->join('bank_statement_lines as l', 'l.id', '=', 's.bank_statement_line_id')
            ->where('s.direct_brs_session_id', $session->id)
            ->whereNull('l.duplicate_of_id')
            ->select(['l.id', 'l.value_date', 'l.direction', 'l.amount', 'l.narration'])
            ->cursor();

        foreach ($lines as $line) {
            if (StatementTaxonomy::classify((string) $line->narration, (string) $line->direction)['key'] !== 'payment_bounce') {
                continue;
            }

            $exists = DB::table('exception_cases')
                ->where('entity_type', 'statement_line')
                ->where('entity_id', $line->id)
                ->exists();

            if ($exists) {
                continue;
            }

            $note = sprintf(
                'Auto-raised payment bounce from BRS session #%d (%s %s INR %s): %s',
                $session->id,
                $line->value_date,
                $line->direction,
                $line->amount,
                mb_substr((string) $line->narration, 0, 500)
            );

            DB::table('exception_cases')->insert([
                'entity_type' => 'statement_line',
                'entity_id' => $line->id,
                'status' => 'open',
                'assigned_to' => null,
                'note' => $note,
                'updated_by' => $actor?->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $created++;
        }

        if ($created > 0) {
            AuditLog::create([
                'user_id' => $actor?->id,
                'action' => 'brs_bounce_exceptions_raised',
                'entity_type' => 'direct_brs_session',
                'entity_id' => $session->id,
                'metadata' => ['count' => $created],
                'ip_address' => request()?->ip(),
            ]);
        }

        return $created;
    }
}
