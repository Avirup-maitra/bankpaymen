<?php

namespace App\Modules\JobCashFlow\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class CashFlowJobProfile extends Model
{
    protected $table = 'job_cash_flow_profiles';

    protected $guarded = ['id'];

    protected $casts = [
        'contract_value' => 'decimal:2',
        'budgeted_cost' => 'decimal:2',
        'planned_start_date' => 'date',
        'planned_end_date' => 'date',
        'forecast_end_date' => 'date',
        'actual_end_date' => 'date',
        'progress_percent' => 'decimal:2',
        'recoverable_claims' => 'decimal:2',
    ];

    public function owner()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
