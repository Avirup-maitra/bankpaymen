@php $exec = $data['executive'] ?? null; @endphp
@if($exec)
<section class="report-panel cf-exec-panel">
    <div class="panel-heading">
        <div>
            <p class="eyebrow">HIGHER MANAGEMENT BRIEF · PROFIT, SCHEDULE, OVERRUN &amp; RECOVERY</p>
            <h2>Executive job health &amp; completion outlook</h2>
            <p class="muted">Combines uploaded ERP cash flow with contract budget, completion schedule and claimable recovery targets.</p>
        </div>
        <div class="cf-actions">
            <span class="status-badge status-{{ $exec['pnl_tone'] }}">{{ $exec['pnl_label'] }}</span>
            <span class="status-badge status-{{ $exec['schedule_tone'] }}">{{ $exec['schedule_status'] }}</span>
            <span class="status-badge status-{{ $exec['ageing_tone'] }}">{{ $exec['ageing_label'] }}</span>
        </div>
    </div>

    <div class="cf-waterfall-strip" aria-label="Client to Zonal to Vendor money flow">
        <div class="cf-wf-step">
            <span>1. Received from Client</span>
            <strong>₹{{ \App\Support\Money::format($data['totals']['collections']) }}</strong>
        </div>
        <span class="cf-wf-arrow" aria-hidden="true">→</span>
        <div class="cf-wf-step">
            <span>2. Transferred to Zonal Office</span>
            <strong>₹{{ \App\Support\Money::format($data['totals']['transfers']) }}</strong>
        </div>
        <span class="cf-wf-arrow" aria-hidden="true">→</span>
        <div class="cf-wf-step">
            <span>3. Disbursed to Vendors</span>
            <strong>₹{{ \App\Support\Money::format($data['totals']['positive_expenses']) }}</strong>
        </div>
        <span class="cf-wf-arrow" aria-hidden="true">=</span>
        <div class="cf-wf-step">
            <span>4. {{ $exec['projected_pnl'] !== null ? 'Contract Profit / (Loss)' : 'Operating Surplus / (Deficit)' }}</span>
            @php $wfPnl = $exec['projected_pnl'] ?? $exec['cash_margin']; @endphp
            <strong class="{{ (float)$wfPnl >= 0 ? 'cf-pos' : 'cf-neg' }}">₹{{ \App\Support\Money::format($wfPnl) }}</strong>
        </div>
    </div>

    @if(!empty($exec['loss_drivers']))
        <div class="notice cf-warning">
            <strong>Margin / Schedule Risk Drivers:</strong> {{ implode(' · ', $exec['loss_drivers']) }}
        </div>
    @endif

    <div class="cf-exec-kpis cf-exec-kpis-6">
        <div class="cf-exec-card">
            <span>Profit / Loss outlook</span>
            @if($exec['projected_pnl'] !== null)
                <strong class="{{ (float)$exec['projected_pnl'] >= 0 ? 'cf-pos' : 'cf-neg' }}">₹{{ \App\Support\Money::format($exec['projected_pnl']) }}</strong>
                <small>{{ (float)$exec['projected_pnl'] >= 0 ? 'Projected profit' : 'Projected loss' }}@if($exec['projected_margin_pct'] !== null) ({{ number_format($exec['projected_margin_pct'], 1) }}% margin)@endif · Cash margin: ₹{{ \App\Support\Money::format($exec['cash_margin']) }}</small>
            @else
                <strong class="{{ (float)$exec['cash_margin'] >= 0 ? 'cf-pos' : 'cf-neg' }}">₹{{ \App\Support\Money::format($exec['cash_margin']) }}</strong>
                <small>Cash operating margin (collections minus net expenses). Enter Contract Value &amp; Budgeted Cost below for true P&amp;L.</small>
            @endif
        </div>

        <div class="cf-exec-card">
            <span>Completion schedule &amp; forecast</span>
            @if($exec['effective_forecast_date'])
                <strong>{{ \Carbon\Carbon::parse($exec['effective_forecast_date'])->format('d M Y') }}</strong>
                <small>
                    @if($exec['actual_end_date'])Actual completion
                    @elseif($exec['forecast_end_date'])Forecast completion
                    @else Pace-projected completion
                    @endif
                    @if($exec['planned_end_date']) · Planned: {{ \Carbon\Carbon::parse($exec['planned_end_date'])->format('d M Y') }}@endif
                    @if($exec['progress_percent'] !== null) · {{ number_format($exec['progress_percent'], 1) }}% done @endif
                </small>
            @elseif($exec['planned_end_date'])
                <strong>{{ \Carbon\Carbon::parse($exec['planned_end_date'])->format('d M Y') }}</strong>
                <small>Planned completion date (add progress % or forecast date to project future completion)</small>
            @else
                <strong>Not configured</strong>
                <small>Last recorded cash activity: {{ $report->activity_to->format('d M Y') }}</small>
            @endif
        </div>

        <div class="cf-exec-card">
            <span>Extra cost running (overrun)</span>
            @if($exec['projected_extra_cost'] !== null)
                <strong class="{{ (float)$exec['projected_extra_cost'] > 0 ? 'cf-neg' : 'cf-pos' }}">₹{{ \App\Support\Money::format($exec['projected_extra_cost']) }}</strong>
                <small>
                    EAC ₹{{ \App\Support\Money::format($exec['eac']) }} vs Budget ₹{{ \App\Support\Money::format($exec['budgeted_cost']) }}
                    @if($exec['cost_overrun_to_date'] !== null) · To-date variance: ₹{{ \App\Support\Money::format($exec['cost_overrun_to_date']) }}@endif
                </small>
            @else
                <strong>₹{{ \App\Support\Money::format($exec['monthly_burn_rate']) }}/mo</strong>
                <small>Avg monthly payout burn across {{ $exec['active_months'] }} active months · Net invoiced cost: ₹{{ \App\Support\Money::format($exec['actual_cost']) }}</small>
            @endif
        </div>

        <div class="cf-exec-card">
            <span>Recoverable cost &amp; receivables</span>
            <strong>₹{{ \App\Support\Money::format($exec['total_recoverable']) }}</strong>
            <small>
                @if($exec['remaining_receivable'] !== null)Contract balance ₹{{ \App\Support\Money::format($exec['remaining_receivable']) }} + @endif
                Claims/Retention ₹{{ \App\Support\Money::format($exec['recoverable_claims']) }} · ERP variance review pool: ₹{{ \App\Support\Money::format($exec['erp_variance_pool']) }}
            </small>
        </div>

        <div class="cf-exec-card">
            <span>Time lapsed &amp; job ageing</span>
            <strong>{{ number_format($exec['time_lapsed_days']) }} days lapsed</strong>
            <small>
                Active cash span: {{ number_format($exec['activity_span_days']) }}d · Last activity {{ number_format($exec['days_since_activity']) }}d ago
                @if($exec['days_since_last_collection'] !== null) · Last receipt {{ number_format($exec['days_since_last_collection']) }}d ago @endif
            </small>
        </div>

        <div class="cf-exec-card">
            <span>Time &amp; resource needed to complete</span>
            @if($exec['remaining_cost_to_complete'] !== null)
                <strong>₹{{ \App\Support\Money::format($exec['remaining_cost_to_complete']) }}</strong>
                <small>
                    Remaining cost to finish
                    @if($exec['estimated_months_remaining'] !== null) · Est. ~{{ number_format($exec['estimated_months_remaining'], 1) }} months at ₹{{ \App\Support\Money::format($exec['monthly_burn_rate']) }}/mo @endif
                    @if($exec['net_cash_needed_to_finish'] !== null) · Fresh cash gap: ₹{{ \App\Support\Money::format($exec['net_cash_needed_to_finish']) }} @endif
                </small>
            @else
                <strong>Baseline needed</strong>
                <small>Enter Budgeted Cost &amp; % Progress below to quantify remaining cost and months to finish.</small>
            @endif
        </div>
    </div>

    @if($exec['configured'])
        <div class="cf-exec-charts">
            <div class="cf-exec-chart-box">
                <h3>Contract, budget vs actual &amp; forecast cost (EAC)</h3>
                <div class="cf-chart cf-chart-sm"><canvas id="cf-exec-pnl" role="img" aria-label="Contract, budget vs actual and forecast cost"></canvas></div>
            </div>
            <div class="cf-exec-chart-box">
                <h3>Cost recovery outlook (received + recoverable vs total cost)</h3>
                <div class="cf-chart cf-chart-sm"><canvas id="cf-exec-recovery" role="img" aria-label="Cost recovery outlook"></canvas></div>
            </div>
        </div>
    @endif

    @can('cash-flow.import')
        <details class="cf-exec-form-wrap" @if($errors->hasAny(['contract_value','budgeted_cost','planned_start_date','planned_end_date','forecast_end_date','actual_end_date','progress_percent','recoverable_claims','notes']) || !$exec['configured']) open @endif>
            <summary>{{ $exec['configured'] ? 'Update job baseline, schedule & recoverable claims' : 'Configure contract value, budget, schedule & recoverable claims for job '.$report->job_code }}</summary>
            <form method="POST" action="{{ route('cash-flow.job.profile', $report->job_code) }}" class="cf-exec-form">
                @csrf
                <label>Contract / Order Value (₹)
                    <input type="number" step="0.01" min="0" name="contract_value" value="{{ old('contract_value', $profile?->contract_value) }}" placeholder="e.g. 120000000.00">
                    @error('contract_value')<small class="cf-neg">{{ $message }}</small>@enderror
                </label>
                <label>Budgeted / Estimated Cost (₹)
                    <input type="number" step="0.01" min="0" name="budgeted_cost" value="{{ old('budgeted_cost', $profile?->budgeted_cost) }}" placeholder="e.g. 95000000.00">
                    @error('budgeted_cost')<small class="cf-neg">{{ $message }}</small>@enderror
                </label>
                <label>Work / Billing Progress (%)
                    <input type="number" step="0.1" min="0" max="100" name="progress_percent" value="{{ old('progress_percent', $profile?->progress_percent) }}" placeholder="0–100">
                    @error('progress_percent')<small class="cf-neg">{{ $message }}</small>@enderror
                </label>
                <label>Recoverable Claims / Retention (₹)
                    <input type="number" step="0.01" min="0" name="recoverable_claims" value="{{ old('recoverable_claims', $profile?->recoverable_claims) }}" placeholder="e.g. 8500000.00">
                    @error('recoverable_claims')<small class="cf-neg">{{ $message }}</small>@enderror
                </label>
                <label>Planned Start Date
                    <input type="date" name="planned_start_date" value="{{ old('planned_start_date', $profile?->planned_start_date?->toDateString()) }}">
                    @error('planned_start_date')<small class="cf-neg">{{ $message }}</small>@enderror
                </label>
                <label>Planned Completion Date
                    <input type="date" name="planned_end_date" value="{{ old('planned_end_date', $profile?->planned_end_date?->toDateString()) }}">
                    @error('planned_end_date')<small class="cf-neg">{{ $message }}</small>@enderror
                </label>
                <label>Forecast Completion Date (Future)
                    <input type="date" name="forecast_end_date" value="{{ old('forecast_end_date', $profile?->forecast_end_date?->toDateString()) }}">
                    @error('forecast_end_date')<small class="cf-neg">{{ $message }}</small>@enderror
                </label>
                <label>Actual Completion Date
                    <input type="date" name="actual_end_date" value="{{ old('actual_end_date', $profile?->actual_end_date?->toDateString()) }}">
                    @error('actual_end_date')<small class="cf-neg">{{ $message }}</small>@enderror
                </label>
                <label class="cf-exec-notes">Management Notes (Cost overrun drivers / recovery action)
                    <textarea name="notes" rows="2" maxlength="2000" placeholder="Optional notes on delays, extra claims, or cost recovery plan…">{{ old('notes', $profile?->notes) }}</textarea>
                    @error('notes')<small class="cf-neg">{{ $message }}</small>@enderror
                </label>
                <div class="cf-exec-submit">
                    <button class="button primary" type="submit">Save job baseline &amp; recalculate</button>
                </div>
            </form>
        </details>
    @elseif($exec['notes'])
        <p class="cf-source-note"><strong>Management notes:</strong> {{ $exec['notes'] }}</p>
    @endcan
</section>
@endif
