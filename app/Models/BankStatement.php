<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BankStatement extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['status' => 'imported', 'date_tolerance' => 3];

    protected $casts = ['date_from' => 'date', 'date_to' => 'date', 'debit_total' => 'decimal:2', 'credit_total' => 'decimal:2', 'controls' => 'array', 'matched_at' => 'datetime'];

    public function lines()
    {
        return $this->hasMany(BankStatementLine::class);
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
