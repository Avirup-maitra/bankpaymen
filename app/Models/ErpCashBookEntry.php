<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ErpCashBookEntry extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'entry_date' => 'date',
        'amount' => 'decimal:2',
        'references' => 'array',
        'match_evidence' => 'array',
        'checked_at' => 'datetime',
    ];

    public const BRS_STATUSES = [
        'ready' => 'Awaiting BRS',
        'matched' => 'Matched with Statement',
        'batch_matched' => 'Batch Matched (N:1)',
        'review' => 'Suggested Match (Review)',
        'manual_action' => 'Non-Reconciled (Manual Action Required)',
        'ambiguous' => 'Competing Candidates (Review)',
        'out_of_period' => 'Outside Selected Period',
        'amount_mismatch' => 'Amount Discrepancy',
        'direction_mismatch' => 'DR/CR Polarity Mismatch',
        'date_mismatch' => 'Date Outside Window',
        'unpresented' => 'Unpresented / Uncleared in Bank',
    ];

    public const RESOLUTIONS = [
        'open' => 'Open',
        'timing_difference' => 'Timing Difference (Next Period)',
        'pending_erp_jv' => 'ERP Correction / Reversal Needed',
        'escalated_bank' => 'Escalated to Bank',
        'approved' => 'Reviewed (Note Only)',
    ];

    public function cashBook()
    {
        return $this->belongsTo(ErpCashBook::class, 'erp_cash_book_id');
    }

    /** Retain source identity while overlaying this run's immutable matching result. */
    public function scopeForBrsSession($query, DirectBrsSession $session)
    {
        $fields = ['brs_status', 'matched_statement_line_id', 'match_group_id', 'match_rule', 'discrepancy_type',
            'match_evidence', 'resolution_status', 'review_note'];

        return $query->join('direct_brs_erp_states as result', 'result.erp_cash_book_entry_id', '=', 'erp_cash_book_entries.id')
            ->where('result.direct_brs_session_id', $session->id)
            ->select('erp_cash_book_entries.*')->addSelect(array_map(fn ($f) => 'result.'.$f.' as '.$f, $fields));
    }

    public function statementLine()
    {
        return $this->belongsTo(BankStatementLine::class, 'matched_statement_line_id');
    }
}
