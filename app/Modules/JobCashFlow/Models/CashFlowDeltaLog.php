<?php

namespace App\Modules\JobCashFlow\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class CashFlowDeltaLog extends Model
{
    protected $table = 'cash_flow_delta_logs';

    protected $guarded = ['id'];

    protected $casts = [
        'metadata' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
