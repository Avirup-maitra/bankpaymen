<?php

namespace App\Modules\JobCashFlow\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class CashFlowSyncState extends Model
{
    protected $table = 'cash_flow_sync_states';

    protected $guarded = ['id'];

    protected $casts = [
        'last_synced_at' => 'datetime',
        'last_delta_date' => 'date',
    ];

    public const TIERS = [
        'high' => 'High · Daily Refresh',
        'normal' => 'Normal · Weekly Refresh',
        'dormant' => 'Dormant · Monthly / Closed',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
