<?php

namespace App\Services;

use App\Models\BankStatement;
use App\Models\DirectBrsSession;
use Illuminate\Support\Facades\DB;

/**
 * Detects overlapping statement date windows and cross-session double-cleared
 * ERP/Bank line claims across separate active BRS sessions.
 */
class BrsOverlapDetector
{
    /**
     * Pure date-range overlap check (inclusive YYYY-MM-DD strings).
     */
    public static function rangesOverlap(?string $startA, ?string $endA, ?string $startB, ?string $endB): bool
    {
        if (! $startA || ! $endA || ! $startB || ! $endB) {
            return false;
        }

        return $startA <= $endB && $startB <= $endA;
    }

    /**
     * Find overlapping active bank statements for the same owner, bank, and account.
     * Strictly preserves leading zeros for ICICI and normalizes 11<->17 padding for SBI.
     *
     * @return list<array{statement_id: int, account_number: string, date_from: string, date_to: string}>
     */
    public function overlappingStatements(BankStatement $statement): array
    {
        if (! $statement->date_from || ! $statement->date_to) {
            return [];
        }

        $accountNumbers = DirectBrsPaymentBridge::accountNumbersForBank(
            (string) $statement->bank_type,
            (string) $statement->account_number
        );

        $from = $statement->date_from->toDateString();
        $to = $statement->date_to->toDateString();

        $others = BankStatement::query()
            ->where('user_id', $statement->user_id)
            ->where('bank_type', $statement->bank_type)
            ->whereIn('account_number', $accountNumbers)
            ->where('id', '!=', $statement->id)
            ->where('status', '!=', 'superseded')
            ->whereNotNull('date_from')
            ->whereNotNull('date_to')
            ->orderBy('date_from')
            ->get(['id', 'account_number', 'date_from', 'date_to']);

        $hits = [];
        foreach ($others as $other) {
            $otherFrom = $other->date_from->toDateString();
            $otherTo = $other->date_to->toDateString();
            if (self::rangesOverlap($from, $to, $otherFrom, $otherTo)) {
                $hits[] = [
                    'statement_id' => (int) $other->id,
                    'account_number' => (string) $other->account_number,
                    'date_from' => $otherFrom,
                    'date_to' => $otherTo,
                ];
            }
        }

        return $hits;
    }

    /**
     * Check whether any matched/batch_matched statement line or ERP entry in $session
     * is already finalized in a different (erp_cash_book_id, bank_statement_id) BRS session.
     *
     * @return array{overlapping_statements: list<array<string, mixed>>, double_cleared_bank_lines: list<int>, double_cleared_erp_entries: list<int>}
     */
    public function auditSession(DirectBrsSession $session): array
    {
        $statement = $session->statement;
        $overlappingStatements = $statement ? $this->overlappingStatements($statement) : [];

        $doubleBankIds = DB::table('direct_brs_line_states as a')
            ->join('direct_brs_line_states as b', 'b.bank_statement_line_id', '=', 'a.bank_statement_line_id')
            ->join('direct_brs_sessions as sb', 'sb.id', '=', 'b.direct_brs_session_id')
            ->join('bank_statements as bs', 'bs.id', '=', 'sb.bank_statement_id')
            ->where('a.direct_brs_session_id', $session->id)
            ->where('b.direct_brs_session_id', '!=', $session->id)
            ->where('bs.status', '!=', 'superseded')
            ->where(function ($q) use ($session) {
                $q->where('sb.erp_cash_book_id', '!=', $session->erp_cash_book_id)
                    ->orWhere('sb.bank_statement_id', '!=', $session->bank_statement_id);
            })
            ->whereIn('a.brs_status', ['matched', 'batch_matched'])
            ->whereIn('b.brs_status', ['matched', 'batch_matched'])
            ->distinct()
            ->limit(200)
            ->pluck('a.bank_statement_line_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $doubleErpIds = DB::table('direct_brs_erp_states as a')
            ->join('direct_brs_erp_states as b', 'b.erp_cash_book_entry_id', '=', 'a.erp_cash_book_entry_id')
            ->join('direct_brs_sessions as sb', 'sb.id', '=', 'b.direct_brs_session_id')
            ->join('bank_statements as bs', 'bs.id', '=', 'sb.bank_statement_id')
            ->where('a.direct_brs_session_id', $session->id)
            ->where('b.direct_brs_session_id', '!=', $session->id)
            ->where('bs.status', '!=', 'superseded')
            ->where(function ($q) use ($session) {
                $q->where('sb.erp_cash_book_id', '!=', $session->erp_cash_book_id)
                    ->orWhere('sb.bank_statement_id', '!=', $session->bank_statement_id);
            })
            ->whereIn('a.brs_status', ['matched', 'batch_matched'])
            ->whereIn('b.brs_status', ['matched', 'batch_matched'])
            ->distinct()
            ->limit(200)
            ->pluck('a.erp_cash_book_entry_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return [
            'overlapping_statements' => $overlappingStatements,
            'double_cleared_bank_lines' => $doubleBankIds,
            'double_cleared_erp_entries' => $doubleErpIds,
        ];
    }
}
