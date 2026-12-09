<x-app-layout>
@push('styles')
<link rel="stylesheet" href="{{ asset('css/job-cash-flow.css') }}?v={{ filemtime(public_path('css/job-cash-flow.css')) }}">
@endpush
@php $pt = $brief['totals']; @endphp
<div class="payment-overview cash-flow-workspace ceo-workspace">
    <div class="overview-heading">
        <div>
            <p class="eyebrow">MANAGEMENT DASHBOARD</p>
            <h1>Portfolio Health, Profitability &amp; Cash Command</h1>
            <p class="muted">Clear management overview of every active job: Client Receipts, HO-to-Zonal Funding, Vendor Disbursements, Profit / Loss &amp; Bank-Verified Reality.</p>
        </div>
        <div class="cf-actions">
            <button type="button" class="button secondary" onclick="window.print()">Print management brief</button>
            @can('ceo.export')
                <a class="button primary" href="{{ route('ceo.export-portfolio', request()->only('filter', 'q', 'sbu')) }}">Export Portfolio CSV ↓</a>
            @endcan
        </div>
    </div>

    @include('ceo.search-bar')

    @if(!empty($brief['utilization']))
        <section class="report-panel cf-util-panel">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">CAPITAL &amp; RECONCILIATION UTILIZATION</p>
                    <h2>How Effectively Cash Flows From Client → HO → Zone → Bank Clearance</h2>
                </div>
            </div>
            <div class="cf-util-grid">
                @foreach($brief['utilization'] as $u)
                    <div class="cf-util-card">
                        <div class="cf-util-head">
                            <span>{{ $u['label'] }}</span>
                            <strong>{{ number_format($u['pct'], 1) }}%</strong>
                        </div>
                        <div class="cf-util-track" role="progressbar" aria-valuenow="{{ min(100, round($u['pct'])) }}" aria-valuemin="0" aria-valuemax="100" aria-label="{{ $u['label'] }}">
                            <div class="cf-util-fill cf-fill-{{ $u['tone'] }}" style="width: {{ number_format($u['bar_pct'], 1, '.', '') }}%"></div>
                        </div>
                        <small>{{ $u['note'] }}</small>
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    <div class="ceo-kpi-strip">
        <div class="metric cf-metric cf-collections">
            <span>Client Cash Received</span>
            <strong>₹{{ \App\Support\Money::format($pt['collections']) }}</strong>
            <small>Retained at HO: ₹{{ \App\Support\Money::format($pt['retained_at_ho']) }} · Contract Value: ₹{{ \App\Support\Money::format($pt['contract_value']) }}</small>
        </div>
        <div class="metric cf-metric">
            <span>HO → Zonal Transfers</span>
            <strong>₹{{ \App\Support\Money::format($pt['transfers']) }}</strong>
            <small>Working funds released from Corporate to site zones across {{ number_format($brief['job_count']) }} jobs</small>
        </div>
        <div class="metric cf-metric cf-expense">
            <span>Disbursed to Vendors</span>
            <strong>₹{{ \App\Support\Money::format($pt['paid_vendors']) }}</strong>
            <small>Bank confirmed paid: ₹{{ \App\Support\Money::format($pt['bank_paid']) }} · Auto-BRS cleared: ₹{{ \App\Support\Money::format($pt['brs_cleared']) }}</small>
        </div>
        <div class="metric cf-metric">
            <span>Portfolio Net Profit / (Loss)</span>
            @php $mainPnl = (int)$pt['baselined_count'] > 0 ? $pt['projected_pnl'] : $pt['cash_margin']; @endphp
            <strong class="{{ (float)$mainPnl >= 0 ? 'cf-pos' : 'cf-neg' }}">₹{{ \App\Support\Money::format($mainPnl) }}</strong>
            <small>
                @if((int)$pt['baselined_count'] > 0)Contract EAC P&amp;L ({{ $pt['baselined_count'] }} jobs baselined) · @endif
                Operating cash margin: ₹{{ \App\Support\Money::format($pt['cash_margin']) }}
            </small>
        </div>
        <div class="metric cf-metric">
            <span>Jobs Requiring Attention</span>
            <strong>{{ $pt['loss_jobs_count'] }} Loss · {{ $pt['old_jobs_count'] }} Old</strong>
            <small>{{ $pt['profit_jobs_count'] }} profitable jobs · Overrun pool: ₹{{ \App\Support\Money::format($pt['projected_extra_cost']) }}</small>
        </div>
        <div class="metric cf-metric">
            <span>Cost &amp; Cash Needed to Finish</span>
            <strong>₹{{ \App\Support\Money::format($pt['remaining_cost_to_complete']) }}</strong>
            <small>Fresh cash gap after receivables/claims: ₹{{ \App\Support\Money::format($pt['net_cash_needed_to_finish']) }}</small>
        </div>
    </div>

    <div class="notice ceo-precision-bar">
        <strong>Data Precision Status:</strong>
        <span>{{ number_format($pt['verified_reports_count']) }} of {{ number_format($brief['job_count']) }} jobs passed all ERP source arithmetic controls</span>
        @if((int)$pt['review_reports_count'] > 0) · <span>{{ number_format($pt['review_reports_count']) }} job(s) have source total differences flagged for Finance</span>@endif
        @if((int)$pt['unbaselined_count'] > 0) · <span>{{ number_format($pt['unbaselined_count']) }} job(s) await Contract/Budget baseline (showing operating cash surplus/deficit instead of EAC P&amp;L)</span>@endif
        @if(!empty($brief['bank_rejected_jobs'])) · <span class="cf-neg">Bank payout rejections detected on {{ count($brief['bank_rejected_jobs']) }} job(s) totaling ₹{{ \App\Support\Money::format($pt['bank_rejected']) }}</span>@endif
    </div>

    @if(!empty($brief['bank_rejected_jobs']))
        <section class="report-panel ceo-verdict-banner ceo-tone-rejected">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">IMMEDIATE BANK PAYOUT EXCEPTIONS</p>
                    <h2>Bank-Rejected / Returned Vendor Disbursements</h2>
                    <p class="muted">Payments failed or returned at ICICI/SBI requiring reissue or account verification before vendors stall site progress.</p>
                </div>
            </div>
            <ul class="cf-watch-list">
                @foreach($brief['bank_rejected_jobs'] as $rejJob)
                    <li>
                        <div class="cf-watch-head">
                            <a class="text-link" href="{{ $rejJob['ceo_job_url'] }}"><strong>{{ $rejJob['job_code'] }} · {{ $rejJob['job_name'] }}</strong></a>
                            <strong class="cf-neg">₹{{ \App\Support\Money::format($rejJob['bank_rejected']) }} rejected</strong>
                        </div>
                        <small>{{ $rejJob['sbu'] }} · Confirmed paid: ₹{{ \App\Support\Money::format($rejJob['bank_paid']) }} · Auto-BRS cleared: ₹{{ \App\Support\Money::format($rejJob['brs_cleared']) }}</small>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if($brief['job_count'] > 0)
        <div id="ceo-chart-error" class="notice" hidden>Charts could not render. All figures remain visible in the tables below.</div>
        <div class="cf-chart-grid">
            <section class="report-panel cf-chart-panel">
                <div class="panel-heading"><div><h2>Profit vs. Loss by Job (INR)</h2><p class="muted">Effective Profit or (Loss) ranking — quickly spot highest-margin earners vs. cash-bleeding jobs.</p></div><span class="panel-tag">Click bar ↗</span></div>
                <div class="cf-chart"><canvas id="ceo-portfolio-pnl" role="img" aria-label="Profit vs Loss by Job"></canvas></div>
            </section>
            <section class="report-panel cf-chart-panel">
                <div class="panel-heading"><div><h2>Client Receipts vs. Zonal Transfers vs. Vendor Payouts</h2><p class="muted">Side-by-side cash movement per job to spot trapped HO funds or unfunded site spend.</p></div><span class="panel-tag">Click bar ↗</span></div>
                <div class="cf-chart"><canvas id="ceo-portfolio-flow" role="img" aria-label="Client receipts vs transfers vs vendor payouts"></canvas></div>
            </section>
            <section class="report-panel cf-chart-panel">
                <div class="panel-heading"><div><h2>SBU / Business Unit Performance</h2><p class="muted">Client Collections, Vendor Disbursements and Net Profit/Surplus by SBU.</p></div><span class="panel-tag">Click bar to filter</span></div>
                <div class="cf-chart"><canvas id="ceo-sbu-chart" role="img" aria-label="SBU performance comparison"></canvas></div>
            </section>
            <section class="report-panel cf-chart-panel">
                <div class="panel-heading"><div><h2>Bank-Verified Paid vs. Auto-BRS Cleared</h2><p class="muted">ERP vendor disbursements cross-checked against actual bank payouts and cleared statements.</p></div><span class="panel-tag">Click bar ↗</span></div>
                <div class="cf-chart"><canvas id="ceo-bank-brs-chart" role="img" aria-label="Bank paid vs Auto-BRS cleared"></canvas></div>
            </section>
        </div>
    @endif

    @if(!empty($brief['loss_makers']) || !empty($brief['old_jobs']))
        <div class="cf-ceo-watchlist-grid">
            <section class="report-panel cf-ceo-block">
                <div class="panel-heading"><div><p class="eyebrow">LOSS &amp; COST-OVERRUN ALERTS</p><h2>Why Jobs Are Making Loss</h2></div></div>
                @if(!empty($brief['loss_makers']))
                    <ul class="cf-watch-list">
                        @foreach($brief['loss_makers'] as $lossJob)
                            <li>
                                <div class="cf-watch-head">
                                    <a class="text-link" href="{{ route('ceo.job', $lossJob['job_code']) }}"><strong>{{ $lossJob['job_code'] }} · {{ $lossJob['job_name'] }}</strong></a>
                                    <strong class="cf-neg">₹{{ \App\Support\Money::format($lossJob['effective_pnl']) }}</strong>
                                </div>
                                <small>{{ !empty($lossJob['loss_drivers']) ? implode(' · ', $lossJob['loss_drivers']) : 'Expenses exceed client cash received' }}</small>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="muted">No loss-making or cost-overrun jobs in this portfolio.</p>
                @endif
            </section>

            <section class="report-panel cf-ceo-block">
                <div class="panel-heading"><div><p class="eyebrow">AGEING &amp; COMPLETION WATCH</p><h2>Old / Delayed Jobs &amp; Resources Needed</h2></div></div>
                @if(!empty($brief['old_jobs']))
                    <ul class="cf-watch-list">
                        @foreach($brief['old_jobs'] as $oldJob)
                            <li>
                                <div class="cf-watch-head">
                                    <a class="text-link" href="{{ route('ceo.job', $oldJob['job_code']) }}"><strong>{{ $oldJob['job_code'] }} · {{ $oldJob['job_name'] }}</strong></a>
                                    <span class="status-badge status-review">{{ number_format($oldJob['time_lapsed_days']) }}d lapsed</span>
                                </div>
                                <small>
                                    Last cash date: {{ \Carbon\Carbon::parse($oldJob['activity_to'])->format('d M Y') }}
                                    @if($oldJob['schedule_variance_days'] !== null && $oldJob['schedule_variance_days'] > 0) · Overdue {{ $oldJob['schedule_variance_days'] }}d @endif
                                    @if($oldJob['remaining_cost_to_complete'] !== null) · Remaining cost ₹{{ \App\Support\Money::format($oldJob['remaining_cost_to_complete']) }} @endif
                                    @if($oldJob['estimated_months_remaining'] !== null) (~{{ number_format($oldJob['estimated_months_remaining'], 1) }} mo) @endif
                                </small>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="muted">No overdue or collection-stalled jobs flagged.</p>
                @endif
            </section>
        </div>
    @endif

    @if(!empty($brief['sbu_summary']))
        <section class="report-panel">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">BUSINESS UNIT / SBU PERFORMANCE ({{ count($brief['sbu_summary']) }} ACTIVE UNITS)</p>
                    <h2>SBU Cash Flow, Disbursements &amp; Profit Rollup</h2>
                    <p class="muted">Click any SBU below to filter the portfolio ledger to that Business Unit.</p>
                </div>
                @if($activeSbu !== '')
                    <a class="button secondary" href="{{ route('ceo.index', array_filter(['filter' => $activeFilter === 'all' ? null : $activeFilter, 'q' => request('q')])) }}">Show all SBUs</a>
                @endif
            </div>
            <div class="table-scroll">
                <table class="enterprise-table cf-ceo-table">
                    <thead>
                        <tr>
                            <th>SBU / Business Unit</th>
                            <th>Jobs (Active / Master)</th>
                            <th>Client Received</th>
                            <th>HO → Zone</th>
                            <th>Disbursed to Vendors</th>
                            <th>Profit / (Loss)</th>
                            <th>Bank Paid / BRS</th>
                            <th>Loss / Old Flags</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($brief['sbu_summary'] as $sbuRow)
                            <tr>
                                <td>
                                    <a class="text-link" href="{{ route('ceo.index', array_filter(['sbu' => $sbuRow['sbu'], 'filter' => $activeFilter === 'all' ? null : $activeFilter, 'q' => request('q')])) }}">
                                        <strong>{{ $sbuRow['sbu'] }}</strong>
                                    </a>
                                </td>
                                <td>{{ number_format($sbuRow['job_count']) }} / {{ number_format($sbuRow['mapped_jobs_count']) }}</td>
                                <td class="amount">₹{{ \App\Support\Money::format($sbuRow['collections']) }}</td>
                                <td class="amount">₹{{ \App\Support\Money::format($sbuRow['transfers']) }}</td>
                                <td class="amount">₹{{ \App\Support\Money::format($sbuRow['paid_vendors']) }}</td>
                                <td class="amount">
                                    <strong class="{{ (float)$sbuRow['effective_pnl'] >= 0 ? 'cf-pos' : 'cf-neg' }}">₹{{ \App\Support\Money::format($sbuRow['effective_pnl']) }}</strong>
                                </td>
                                <td class="amount">
                                    ₹{{ \App\Support\Money::format($sbuRow['bank_paid']) }}
                                    <small>BRS: ₹{{ \App\Support\Money::format($sbuRow['brs_cleared']) }}</small>
                                </td>
                                <td>
                                    @if($sbuRow['loss_count'] > 0)
                                        <span class="status-badge status-rejected">{{ $sbuRow['loss_count'] }} Loss</span>
                                    @endif
                                    @if($sbuRow['old_count'] > 0)
                                        <span class="status-badge status-review">{{ $sbuRow['old_count'] }} Old</span>
                                    @endif
                                    @if($sbuRow['loss_count'] === 0 && $sbuRow['old_count'] === 0)
                                        <span class="status-badge status-matched">On track</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <section class="report-panel">
        <div class="panel-heading">
            <div>
                <p class="eyebrow">COMPLETE PORTFOLIO LEDGER ({{ number_format($brief['filtered_count']) }} JOBS SHOWN)</p>
                <h2>Select Any Job to Inspect Date-Wise Client Receipts, Zonal Transfers &amp; Vendor Payouts</h2>
            </div>
            <div class="ceo-filter-bar">
                @foreach(['all'=>'All Jobs','profit'=>'Profitable','loss'=>'Loss / Overrun','old'=>'Old / Overdue','unbaselined'=>'Baseline Pending'] as $fKey => $fLabel)
                    <a class="button {{ $activeFilter === $fKey ? 'primary' : 'secondary' }}" href="{{ route('ceo.index', array_filter(['filter' => $fKey === 'all' ? null : $fKey, 'q' => request('q'), 'sbu' => $activeSbu ?: null])) }}">{{ $fLabel }}</a>
                @endforeach
            </div>
        </div>

        @if(count($brief['sbu_options']) > 1)
            <form method="GET" action="{{ route('ceo.index') }}" class="cf-inline ceo-sbu-filter">
                @if($activeFilter !== 'all')<input type="hidden" name="filter" value="{{ $activeFilter }}">@endif
                @if(request()->filled('q'))<input type="hidden" name="q" value="{{ request('q') }}">@endif
                <label for="ceo-sbu-select">Filter SBU</label>
                <select id="ceo-sbu-select" name="sbu">
                    <option value="">All SBUs</option>
                    @foreach($brief['sbu_options'] as $sbuOpt)
                        <option value="{{ $sbuOpt }}" @selected(strcasecmp($activeSbu, $sbuOpt) === 0)>{{ $sbuOpt }}</option>
                    @endforeach
                </select>
                <button class="button secondary" type="submit">Apply SBU</button>
            </form>
        @endif

        <div class="table-scroll">
            <table class="enterprise-table cf-ceo-table">
                <thead>
                    <tr>
                        <th>Job</th>
                        <th>Verdict</th>
                        <th>Received from Client</th>
                        <th>HO → Zone Transfer</th>
                        <th>Disbursed to Vendors</th>
                        <th>Profit / (Loss)</th>
                        <th>Bank Paid / BRS</th>
                        <th>Time Lapsed &amp; To Finish</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($brief['filtered_jobs'] as $job)
                        <tr>
                            <td>
                                <a class="text-link" href="{{ $job['ceo_job_url'] }}"><strong>{{ $job['job_code'] }}</strong></a>
                                <small>{{ $job['job_name'] }} · {{ $job['sbu'] }}</small>
                            </td>
                            <td>
                                <span class="status-badge status-{{ $job['verdict_tone'] }}">{{ $job['verdict'] }}</span>
                                @if(!$job['controls_verified'])<small class="cf-period-note">ERP totals need check</small>@endif
                            </td>
                            <td class="amount">₹{{ \App\Support\Money::format($job['collections']) }}</td>
                            <td class="amount">₹{{ \App\Support\Money::format($job['transfers']) }}</td>
                            <td class="amount">₹{{ \App\Support\Money::format($job['paid_vendors']) }}</td>
                            <td class="amount">
                                <strong class="{{ (float)$job['effective_pnl'] >= 0 ? 'cf-pos' : 'cf-neg' }}">₹{{ \App\Support\Money::format($job['effective_pnl']) }}</strong>
                                @if($job['margin_pct'] !== null)<small>{{ number_format($job['margin_pct'], 1) }}% margin</small>@endif
                            </td>
                            <td class="amount">
                                ₹{{ \App\Support\Money::format($job['bank_paid']) }}
                                <small>BRS: ₹{{ \App\Support\Money::format($job['brs_cleared']) }}</small>
                            </td>
                            <td>
                                <span>{{ number_format($job['time_lapsed_days']) }}d lapsed</span>
                                @if($job['remaining_cost_to_complete'] !== null)
                                    <small>Need ₹{{ \App\Support\Money::format($job['remaining_cost_to_complete']) }}@if($job['estimated_months_remaining'] !== null) (~{{ number_format($job['estimated_months_remaining'], 1) }}m)@endif</small>
                                @else
                                    <small>{{ $job['effective_forecast_date'] ?: 'Baseline pending' }}</small>
                                @endif
                                @if(!empty($job['freshness_label']))<small>Data: {{ $job['freshness_label'] }}</small>@endif
                            </td>
                            <td class="no-wrap"><a class="button secondary" href="{{ $job['ceo_job_url'] }}">Open brief →</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="empty-results">No jobs match this selection.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <script type="application/json" id="ceo-portfolio-payload">@json($brief)</script>
    @vite(['resources/js/ceo-dashboard.js'])
</div>
</x-app-layout>
