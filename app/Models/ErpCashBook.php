<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ErpCashBook extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'date_from' => 'date',
        'date_to' => 'date',
        'opening_balance' => 'decimal:2',
        'closing_balance' => 'decimal:2',
        'debit_total' => 'decimal:2',
        'credit_total' => 'decimal:2',
        'controls' => 'array',
        'matched_at' => 'datetime',
    ];

    public function entries()
    {
        return $this->hasMany(ErpCashBookEntry::class);
    }

    public function owner()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function sessions()
    {
        return $this->hasMany(DirectBrsSession::class);
    }

    public function scopeVisible($query, User $user)
    {
        return $query->when(! $user->canViewAllData(), fn ($q) => $q->where('user_id', $user->id));
    }
}
