<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DirectBrsLineState extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'erp_entry_ids' => 'array',
        'variance_amount' => 'decimal:2',
        'evidence' => 'array',
    ];

    public const BRS_STATUSES = [
        'matched' => 'Matched with ERP',
        'batch_matched' => 'Matched to ERP Batch (N:1)',
        'review' => 'Suggested ERP Match',
        'manual_action' => 'Non-Reconciled (Manual Action Required)',
        'ambiguous' => 'Competing ERP Candidates',
        'out_of_period' => 'Outside Selected Period',
        'amount_mismatch' => 'Amount Discrepancy vs ERP',
        'direction_mismatch' => 'DR/CR Opposite vs ERP',
        'date_mismatch' => 'Cleared Outside Date Window',
        'unbooked_bounce' => 'Unbooked Return / Bounce in Bank',
        'unbooked_charge_gst' => 'Unbooked Bank Charge / GST ITC',
        'unbooked_tax' => 'Unbooked Statutory / Tax Challan',
        'unbooked_sweep' => 'Sweep In / Out (SISO Facility — Excluded)',
        'unbooked_debit' => 'Other Unbooked Bank Debit',
        'unbooked_credit' => 'Unbooked Bank Receipt / Credit',
        'duplicate' => 'Neutralized Bank Portal Duplicate',
    ];

    public function session()
    {
        return $this->belongsTo(DirectBrsSession::class, 'direct_brs_session_id');
    }

    public function statementLine()
    {
        return $this->belongsTo(BankStatementLine::class, 'bank_statement_line_id');
    }

    public function erpEntry()
    {
        return $this->belongsTo(ErpCashBookEntry::class, 'erp_cash_book_entry_id');
    }
}
