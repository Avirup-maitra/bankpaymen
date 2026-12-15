<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DirectBrsSession extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'bank_closing_balance' => 'decimal:2',
        'erp_closing_balance' => 'decimal:2',
        'matched_amount' => 'decimal:2',
        'unpresented_erp_dr_amount' => 'decimal:2',
        'uncredited_erp_cr_amount' => 'decimal:2',
        'unbooked_bank_dr_amount' => 'decimal:2',
        'unbooked_bank_cr_amount' => 'decimal:2',
        'variance_amount' => 'decimal:2',
        'proof_difference' => 'decimal:2',
        'summary' => 'array',
        'completed_at' => 'datetime',
        'approved_at' => 'datetime',
        'oracle_posted_at' => 'datetime',
    ];

    public function cashBook()
    {
        return $this->belongsTo(ErpCashBook::class, 'erp_cash_book_id');
    }

    public function statement()
    {
        return $this->belongsTo(BankStatement::class, 'bank_statement_id');
    }

    public function lineStates()
    {
        return $this->hasMany(DirectBrsLineState::class);
    }

    public function owner()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function scopeVisible($query, User $user)
    {
        return $query->when(! $user->canViewAllData(), fn ($q) => $q->where('user_id', $user->id));
    }
}
