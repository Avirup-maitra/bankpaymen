<?php

namespace App\Modules\JobCashFlow\Models;

use Illuminate\Database\Eloquent\Model;

class CashFlowLine extends Model
{
    protected $table = 'job_cash_flow_lines';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['invoice_date' => 'date', 'flow_date' => 'date', 'invoice_amount' => 'decimal:2', 'amount' => 'decimal:2', 'linked_at' => 'datetime'];

    public const KINDS = ['collection' => 'Corporate collection', 'transfer' => 'HO to zone transfer', 'expense' => 'Site expense'];

    public const LINK_STATUSES = [
        'brs_cleared' => 'BRS cleared in statement',
        'brs_review' => 'BRS statement under review',
        'bank_paid' => 'Bank paid (awaiting BRS)',
        'bank_rejected' => 'Bank rejected / returned',
        'bank_pending' => 'Bank response pending',
        'erp_only' => 'In ERP register (awaiting bank)',
        'unlinked' => 'ERP cash flow only',
    ];

    public function report()
    {
        return $this->belongsTo(CashFlowReport::class, 'report_id');
    }

    public function bankTransaction()
    {
        return $this->belongsTo(\App\Models\BankTransaction::class, 'bank_transaction_id');
    }

    public function expectedPayment()
    {
        return $this->belongsTo(\App\Models\ExpectedPayment::class, 'expected_payment_id');
    }

    public function statementLine()
    {
        return $this->belongsTo(\App\Models\BankStatementLine::class, 'bank_statement_line_id');
    }
}
