<?php

namespace App\Modules\JobCashFlow\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class CashFlowReport extends Model
{
    protected $table = 'job_cash_flow_reports';

    protected $guarded = ['id'];

    protected $casts = ['period_from' => 'date', 'period_to' => 'date', 'activity_from' => 'date', 'activity_to' => 'date', 'opening_balance' => 'decimal:2', 'reported_closing' => 'decimal:2', 'controls' => 'array', 'warnings' => 'array', 'is_consolidated' => 'boolean'];

    public function scopeSnapshots($query)
    {
        return $query->where('is_consolidated', false);
    }

    public function scopeLatestPeriod($query)
    {
        return $query->orderByDesc('is_consolidated')->orderByDesc('period_to')->orderByDesc('period_from')->orderByDesc('id');
    }

    public function scopeCurrentJobs($query, User $user)
    {
        return $query->visible($user)->where('id', function ($latest) use ($user) {
            $latest->select('candidate.id')->from('job_cash_flow_reports as candidate')
                ->whereColumn('candidate.job_code', 'job_cash_flow_reports.job_code')
                ->when(! $user->canViewAllData(), fn ($q) => $q->where('candidate.user_id', $user->id))
                ->orderByDesc('candidate.is_consolidated')->orderByDesc('candidate.period_to')->orderByDesc('candidate.period_from')->orderByDesc('candidate.id')->limit(1);
        });
    }

    public function getCalculatedClosingAttribute(): ?string
    {
        return collect($this->controls)->firstWhere('label', 'Closing = opening + collections - transfers - signed site expenses')['calculated'] ?? null;
    }

    public function lines()
    {
        return $this->hasMany(CashFlowLine::class, 'report_id');
    }

    public function months()
    {
        return $this->hasMany(CashFlowMonth::class, 'report_id');
    }

    public function owner()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function sbuMapping()
    {
        return $this->hasOne(JobSbuMapping::class, 'job_code', 'job_code');
    }

    public function scopeVisible($query, User $user)
    {
        return $user->canViewAllData() ? $query : $query->where('user_id', $user->id);
    }
}
