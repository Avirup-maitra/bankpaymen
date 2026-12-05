<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BankStatementLine extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['value_date' => 'date', 'amount' => 'decimal:2', 'balance' => 'decimal:2', 'references' => 'array', 'match_evidence' => 'array', 'checked_at' => 'datetime', 'approved_at' => 'datetime'];

    public const STATUSES = [
        'ready' => 'Awaiting matching', 'matched' => 'Matched with invoice', 'invoice_missing' => 'Payment found, invoice missing',
        'unmatched' => 'Payment not found', 'ambiguous' => 'Multiple possible matches', 'amount_mismatch' => 'Amount differs',
        'payment_status' => 'Payment status needs review', 'return_review' => 'Possible reversal / return', 'review' => 'Review required',
        'no_reference' => 'No supported reference', 'credit' => 'Credit entry', 'charges' => 'Bank charges / tax', 'bank_service' => 'Bank service entry', 'duplicate' => 'Duplicate entry',
    ];

    public function statement()
    {
        return $this->belongsTo(BankStatement::class, 'bank_statement_id');
    }

    public function transaction()
    {
        return $this->belongsTo(BankTransaction::class, 'bank_transaction_id');
    }

    public function cashFlowLines()
    {
        return $this->hasMany(\App\Modules\JobCashFlow\Models\CashFlowLine::class, 'bank_statement_line_id');
    }
}
