<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

use Illuminate\Database\Eloquent\SoftDeletes;

class BankTransaction extends Model
{
    use HasFactory, SoftDeletes;

    protected $guarded = ['id', 'distinct_settlement'];

    protected static function booted(): void
    {
        static::saving(function (self $payment) {
            if ($payment->exists && $payment->getRawOriginal('distinct_settlement')
                && $payment->isDirty(['bank_file_id', 'bank_status', 'import_status', 'transaction_id', 'transaction_date',
                    'debit_account_no', 'beneficiary_account_no', 'amount', 'payment_identity', 'invoice_id',
                    'payment_ref_no', 'utr_bank_remarks'])) {
                // Any change invalidates the evidence for the whole original group.
                self::where('bank_file_id', $payment->getRawOriginal('bank_file_id'))
                    ->where('payment_identity', $payment->getRawOriginal('payment_identity'))
                    ->toBase()->update(['distinct_settlement' => false]);
                $payment->distinct_settlement = false;
            }
            if ($payment->isDirty(['debit_account_no', 'payment_ref_no', 'customer_ref_no', 'instrument_no', 'utr_bank_remarks', 'transaction_id'])) {
                $payment->brs_references_indexed_at = null;
            }
        });
        static::saved(fn (self $payment) => app(\App\Services\BrsResponseReferenceIndex::class)->sync($payment));
    }

    protected $casts = [
        'amount' => 'decimal:2',
        'transaction_date' => 'datetime',
        'liquidation_date' => 'datetime',
        'payload_json' => 'array',
    ];

    public function file(): BelongsTo
    {
        return $this->belongsTo(BankFile::class, 'bank_file_id');
    }

    public function errors(): HasMany
    {
        return $this->hasMany(ProcessingError::class);
    }

    public function statementLines(): HasMany
    {
        return $this->hasMany(BankStatementLine::class, 'bank_transaction_id');
    }

    public function expectedPayments(): HasMany
    {
        return $this->hasMany(ExpectedPayment::class, 'bank_transaction_id');
    }

    public function cashFlowLines(): HasMany
    {
        return $this->hasMany(\App\Modules\JobCashFlow\Models\CashFlowLine::class, 'bank_transaction_id');
    }
}
