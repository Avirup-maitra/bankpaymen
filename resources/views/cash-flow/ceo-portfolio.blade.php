@if(!empty($ceoPortfolio))
@php $pt = $ceoPortfolio['totals']; @endphp
<section class="report-panel cf-ceo-panel">
    <div class="panel-heading">
        <div>
            <p class="eyebrow">MANAGEMENT PORTFOLIO · {{ number_format($ceoPortfolio['job_count']) }} JOBS TRACKED</p>
            <h2>Profitability, Old / Loss Jobs, Completion Outlook &amp; Bank Truth</h2>
            <p class="muted">Unified view combining Client Cash Received, HO-to-Zonal Transfers, Vendor Payouts, Remaining Completion Cost &amp; Live Bank/BRS Clearance.</p>
        </div>
        <div class="cf-actions">
            @can('cash-flow.import')
                <form method="POST" action="{{ route('cash-flow.sync-links') }}">
                    @csrf
                    <button type="submit" class="button secondary">Sync Bank &amp; BRS links</button>
                </form>
            @endcan
        </div>
    </div>

    <div class="cf-ceo-kpis">
        <div class="cf-exec-card cf-collections">
            <span>Client Cash Received</span>
            <strong>₹{{ \App\Support\Money::format($pt['collections']) }}</strong>
            <small>Retained at HO: ₹{{ \App\Support\Money::format($pt['retained_at_ho']) }} · Zone transfers: ₹{{ \App\Support\Money::format($pt['transfers']) }}</small>
        </div>
        <div class="cf-exec-card cf-expense">
            <span>Disbursed to Vendors / Suppliers</span>
            <strong>₹{{ \App\Support\Money::format($pt['paid_vendors']) }}</strong>
            <small>Net site expense: ₹{{ \App\Support\Money::format($pt['paid_net']) }} · Bank confirmed paid: ₹{{ \App\Support\Money::format($pt['bank_paid']) }}</small>
        </div>
        <div class="cf-exec-card">
            <span>Portfolio Cash Surplus / P&amp;L</span>
            @php $pnlVal = (int)$pt['baselined_count'] > 0 ? $pt['projected_pnl'] : $pt['cash_margin']; @endphp
            <strong class="{{ (float)$pnlVal >= 0 ? 'cf-pos' : 'cf-neg' }}">₹{{ \App\Support\Money::format($pnlVal) }}</strong>
            <small>
                @if((int)$pt['baselined_count'] > 0)Contract P&amp;L ({{ $pt['baselined_count'] }} baselined) · @endif
                Operating cash margin: ₹{{ \App\Support\Money::format($pt['cash_margin']) }}
            </small>
        </div>
        <div class="cf-exec-card">
            <span>Profit vs. Loss &amp; Old Jobs</span>
            <strong>{{ $pt['profit_jobs_count'] }} Profit · {{ $pt['loss_jobs_count'] }} Loss</strong>
            <small>{{ $pt['old_jobs_count'] }} old / overdue / stalled jobs · Cost overrun: ₹{{ \App\Support\Money::format($pt['projected_extra_cost']) }}</small>
        </div>
        <div class="cf-exec-card">
            <span>Cost &amp; Cash Needed to Finish</span>
            <strong>₹{{ \App\Support\Money::format($pt['remaining_cost_to_complete']) }}</strong>
            <small>Fresh cash gap after cash &amp; recovery: ₹{{ \App\Support\Money::format($pt['net_cash_needed_to_finish']) }} · BRS cleared: ₹{{ \App\Support\Money::format($pt['brs_cleared']) }}</small>
        </div>
    </div>

    <div class="cf-ceo-tables">
        <div class="cf-ceo-block">
            <div class="panel-heading">
                <div>
                    <h3>Job Profit &amp; Client → Zonal → Vendor Ranking</h3>
                    <p class="muted">@if(count($ceoPortfolio['jobs']) > 15)Showing first 15 of {{ number_format(count($ceoPortfolio['jobs'])) }} jobs — compare client receipts, zonal transfers, supplier payouts and net Profit/Loss.@else Compare client receipts, zonal transfers, supplier payouts and net Profit/Loss across every job.@endif</p>
                </div>
            </div>
            <div class="table-scroll">
                <table class="enterprise-table cf-ceo-table">
                    <thead>
                        <tr>
                            <th>Job</th>
                            <th>Client Received</th>
                            <th>HO → Zone</th>
                            <th>Vendor Paid</th>
                            <th>Profit / (Loss)</th>
                            <th>Bank / BRS Cleared</th>
                            <th>Time Lapsed / Finish</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach(array_slice($ceoPortfolio['jobs'], 0, 15) as $item)
                            <tr>
                                <td>
                                    <a class="text-link" href="{{ $item['job_url'] }}"><strong>{{ $item['job_code'] }}</strong></a>
                                    <small>{{ $item['job_name'] }}</small>
                                </td>
                                <td class="amount">₹{{ \App\Support\Money::format($item['collections']) }}</td>
                                <td class="amount">₹{{ \App\Support\Money::format($item['transfers']) }}</td>
                                <td class="amount">₹{{ \App\Support\Money::format($item['paid_vendors']) }}</td>
                                <td class="amount">
                                    <strong class="{{ (float)$item['effective_pnl'] >= 0 ? 'cf-pos' : 'cf-neg' }}">₹{{ \App\Support\Money::format($item['effective_pnl']) }}</strong>
                                    <small>{{ $item['is_baselined'] ? 'Contract EAC P&L' : 'Cash operating' }}@if($item['margin_pct'] !== null) ({{ number_format($item['margin_pct'], 1) }}%)@endif</small>
                                </td>
                                <td class="amount">
                                    ₹{{ \App\Support\Money::format($item['bank_paid']) }}
                                    <small>BRS: ₹{{ \App\Support\Money::format($item['brs_cleared']) }}</small>
                                </td>
                                <td>
                                    <span>{{ number_format($item['time_lapsed_days']) }}d lapsed</span>
                                    @if($item['remaining_cost_to_complete'] !== null)
                                        <small>Need ₹{{ \App\Support\Money::format($item['remaining_cost_to_complete']) }}@if($item['estimated_months_remaining'] !== null) (~{{ number_format($item['estimated_months_remaining'], 1) }} mo)@endif</small>
                                    @else
                                        <small>{{ $item['effective_forecast_date'] ? 'Est. '.\Carbon\Carbon::parse($item['effective_forecast_date'])->format('d M Y') : 'Baseline pending' }}</small>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        @if(!empty($ceoPortfolio['loss_makers']) || !empty($ceoPortfolio['old_jobs']))
            <div class="cf-ceo-watchlist-grid">
                <div class="cf-ceo-block">
                    <h3>Loss / Cost-Overrun Jobs &amp; Drivers</h3>
                    @if(!empty($ceoPortfolio['loss_makers']))
                        <ul class="cf-watch-list">
                            @foreach($ceoPortfolio['loss_makers'] as $lossJob)
                                <li>
                                    <div class="cf-watch-head">
                                        <a class="text-link" href="{{ $lossJob['job_url'] }}"><strong>{{ $lossJob['job_code'] }} · {{ $lossJob['job_name'] }}</strong></a>
                                        <strong class="cf-neg">₹{{ \App\Support\Money::format($lossJob['effective_pnl']) }}</strong>
                                    </div>
                                    @if(!empty($lossJob['loss_drivers']))
                                        <small>{{ implode(' · ', $lossJob['loss_drivers']) }}</small>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <p class="muted">No loss-making or cost-overrun jobs detected in the active portfolio.</p>
                    @endif
                </div>

                <div class="cf-ceo-block">
                    <h3>Old / Overdue / Stalled Jobs &amp; Completion Need</h3>
                    @if(!empty($ceoPortfolio['old_jobs']))
                        <ul class="cf-watch-list">
                            @foreach($ceoPortfolio['old_jobs'] as $oldJob)
                                <li>
                                    <div class="cf-watch-head">
                                        <a class="text-link" href="{{ $oldJob['job_url'] }}"><strong>{{ $oldJob['job_code'] }} · {{ $oldJob['job_name'] }}</strong></a>
                                        <span class="status-badge status-review">{{ number_format($oldJob['time_lapsed_days']) }}d lapsed</span>
                                    </div>
                                    <small>
                                        Last activity: {{ \Carbon\Carbon::parse($oldJob['activity_to'])->format('d M Y') }}
                                        @if($oldJob['schedule_variance_days'] !== null && $oldJob['schedule_variance_days'] > 0) · Delayed {{ $oldJob['schedule_variance_days'] }}d @endif
                                        @if($oldJob['remaining_cost_to_complete'] !== null) · Remaining cost ₹{{ \App\Support\Money::format($oldJob['remaining_cost_to_complete']) }} @endif
                                        @if($oldJob['estimated_months_remaining'] !== null) (~{{ number_format($oldJob['estimated_months_remaining'], 1) }} mo) @endif
                                    </small>
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <p class="muted">No aged, delayed or collection-stalled jobs flagged.</p>
                    @endif
                </div>
            </div>
        @endif
    </div>
</section>
@endif
