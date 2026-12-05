<?php

namespace App\Modules\JobCashFlow\Models;

use Illuminate\Database\Eloquent\Model;

class CashFlowMonth extends Model
{
    protected $table = 'job_cash_flow_months';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['month' => 'date', 'collections' => 'decimal:2', 'transfers' => 'decimal:2', 'expenses' => 'decimal:2'];
}
