<x-app-layout>
@push('styles')
<link rel="stylesheet" href="{{ asset('css/job-cash-flow.css') }}?v={{ filemtime(public_path('css/job-cash-flow.css')) }}">
@endpush
@php
    $data = $brief['data'];
    $exec = $brief['executive'];
    $xm = $brief['cross_module'];
    $dec = $brief['decision'];
@endphp
<div class="payment-overview cash-flow-workspace ceo-workspace">
    <div class="overview-heading">
        <div>
            <p class="eyebrow">MANAGEMENT DASHBOARD · JOB {{ $report->job_code }}</p>
            <h1>{{ $report->job_code }} · {{ $report->job_name }}</h1>
            @php $sbuMeta = $brief['sbu_mapping'] ?? null; @endphp
            <p class="muted">{{ $sbuMeta['sbu_name'] ?? $report->sbu }}@if(!empty($sbuMeta['client_name'])) · Client: {{ $sbuMeta['client_name'] }}@endif @if(!empty($sbuMeta['location'])) · {{ $sbuMeta['location'] }}@endif · Declared Period: {{ $report->period_from->format('d M Y') }} – {{ $report->period_to->format('d M Y') }} · Activity: {{ $report->activity_from->format('d M Y') }} – {{ $report->activity_to->format('d M Y') }} · Data Synced: {{ $report->created_at->format('d M Y H:i') }}</p>
        </div>
        <div class="cf-actions">
            <a class="button secondary" href="{{ route('ceo.index') }}">← All Jobs Portfolio</a>
            @can('cash-flow.view')
                <a class="button secondary" href="{{ route('cash-flow.job', $report->job_code) }}">Open Cash Flow Ledger ↗</a>
            @endcan
            <button type="button" class="button secondary" onclick="window.print()">Print brief</button>
            @can('ceo.export')
                <a class="button primary" href="{{ route('ceo.export', array_merge(['job' => $report->job_code], request()->only('date_from', 'date_to'))) }}">Export Management Brief CSV ↓</a>
            @endcan
        </div>
    </div>

    @include('ceo.search-bar', ['searchValue' => $report->job_code, 'showBackLink' => false])

    <section class="report-panel ceo-verdict-banner ceo-tone-{{ $dec['verdict_tone'] }}">
        <div class="panel-heading">
            <div>
                <p class="eyebrow">MANAGEMENT VERDICT &amp; DECISION GUIDANCE</p>
                <h2>{{ $dec['headline_verdict'] }}</h2>
                <p>{{ $dec['recommendation'] }}</p>
            </div>
            <div class="cf-actions">
                <span class="status-badge status-{{ $dec['data_verified'] ? 'matched' : 'review' }}">
                    {{ $dec['data_verified'] ? 'ERP Totals Verified ('.$dec['controls_passed'].'/'.$dec['controls_total'].')' : 'Check with Finance ('.$dec['controls_passed'].'/'.$dec['controls_total'].' controls)' }}
                </span>
            </div>
        </div>
        <form method="GET" action="{{ route('ceo.job', $report->job_code) }}" class="cf-date-filter">
            <label>From<input type="date" name="date_from" value="{{ $dates['from'] }}" min="{{ $dates['min'] }}" max="{{ $dates['max'] }}" required></label>
            <label>To<input type="date" name="date_to" value="{{ $dates['to'] }}" min="{{ $dates['min'] }}" max="{{ $dates['max'] }}" required></label>
            <button class="button secondary">Update period</button>
            <a class="text-link" href="{{ route('ceo.job', $report->job_code) }}">Full period</a>
        </form>
    </section>

    <div class="cf-waterfall-strip ceo-waterfall" aria-label="Client Receipts to Zonal Transfers to Vendor Disbursements">
        <div class="cf-wf-step">
            <span>1. Received from Client</span>
            <strong>₹{{ \App\Support\Money::format($data['totals']['collections']) }}</strong>
            <small>{{ number_format($data['counts']['collection']) }} receipts · Latest {{ !empty($data['receiving']['latest_collection_date']) ? \Carbon\Carbon::parse($data['receiving']['latest_collection_date'])->format('d M Y') : '—' }}</small>
        </div>
        <span class="cf-wf-arrow" aria-hidden="true">→</span>
        <div class="cf-wf-step">
            <span>2. Transferred HO → Zonal Office</span>
            <strong>₹{{ \App\Support\Money::format($data['totals']['transfers']) }}</strong>
            <small>Retained at HO: ₹{{ \App\Support\Money::format($data['receiving']['retained_at_ho']) }}</small>
        </div>
        <span class="cf-wf-arrow" aria-hidden="true">→</span>
        <div class="cf-wf-step">
            <span>3. Disbursed to Vendors / Suppliers</span>
            <strong>₹{{ \App\Support\Money::format($data['totals']['positive_expenses']) }}</strong>
            <small>Net w/ adj: ₹{{ \App\Support\Money::format($data['totals']['expenses']) }} · Bank Paid: ₹{{ \App\Support\Money::format($xm['bank_paid']) }}</small>
        </div>
        <span class="cf-wf-arrow" aria-hidden="true">=</span>
        <div class="cf-wf-step">
            <span>4. {{ $exec['projected_pnl'] !== null ? 'Projected Contract Profit / (Loss)' : 'Operating Cash Surplus / (Deficit)' }}</span>
            @php $mainJobPnl = $exec['projected_pnl'] ?? $exec['cash_margin']; @endphp
            <strong class="{{ (float)$mainJobPnl >= 0 ? 'cf-pos' : 'cf-neg' }}">₹{{ \App\Support\Money::format($mainJobPnl) }}</strong>
            <small>{{ $exec['projected_pnl'] !== null ? 'EAC vs Contract Value' : 'Collections minus net payouts' }}</small>
        </div>
    </div>

    @if(!empty($brief['utilization']))
        <section class="report-panel cf-util-panel">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">JOB UTILIZATION &amp; BANK VERIFICATION GAUGES</p>
                    <h2>Funding Release, Site Spend Ratio &amp; Reconciliation Coverage</h2>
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

    <div class="cf-exec-kpis cf-exec-kpis-6 ceo-job-kpis">
        <div class="cf-exec-card">
            <span>Profit / Loss Scenarios</span>
            @if($dec['pnl_without_claims'] !== null)
                <strong class="{{ (float)$dec['pnl_without_claims'] >= 0 ? 'cf-pos' : 'cf-neg' }}">₹{{ \App\Support\Money::format($dec['pnl_without_claims']) }}</strong>
                <small>
                    Without claims ({{ number_format($exec['projected_margin_pct'] ?? 0, 1) }}%)
                    @if($dec['pnl_with_claims'] !== $dec['pnl_without_claims']) · With ₹{{ \App\Support\Money::format($exec['recoverable_claims']) }} claims: ₹{{ \App\Support\Money::format($dec['pnl_with_claims']) }}@endif
                </small>
            @else
                <strong class="{{ (float)$exec['cash_margin'] >= 0 ? 'cf-pos' : 'cf-neg' }}">₹{{ \App\Support\Money::format($exec['cash_margin']) }}</strong>
                <small>Cash operating margin. Contract Value &amp; Budget baseline not yet entered.</small>
            @endif
        </div>
        <div class="cf-exec-card">
            <span>Completion &amp; Time Lapsed</span>
            <strong>{{ number_format($exec['time_lapsed_days']) }} days lapsed</strong>
            <small>
                {{ $exec['schedule_status'] }}
                @if($exec['effective_forecast_date']) · Est. end {{ \Carbon\Carbon::parse($exec['effective_forecast_date'])->format('d M Y') }}@endif
                @if($exec['progress_percent'] !== null) · {{ number_format($exec['progress_percent'], 1) }}% done @endif
            </small>
        </div>
        <div class="cf-exec-card">
            <span>Cost &amp; Time Left to Finish</span>
            @if($exec['remaining_cost_to_complete'] !== null)
                <strong>₹{{ \App\Support\Money::format($exec['remaining_cost_to_complete']) }}</strong>
                <small>
                    Remaining cost (EAC ₹{{ \App\Support\Money::format($exec['eac']) }})
                    @if($exec['estimated_months_remaining'] !== null) · ~{{ number_format($exec['estimated_months_remaining'], 1) }} mo at burn pace @endif
                    @if($exec['net_cash_needed_to_finish'] !== null) · Cash gap: ₹{{ \App\Support\Money::format($exec['net_cash_needed_to_finish']) }} @endif
                </small>
            @else
                <strong>Baseline Pending</strong>
                <small>Current burn: ₹{{ \App\Support\Money::format($dec['monthly_burn_rate']) }}/mo · Invoiced cost: ₹{{ \App\Support\Money::format($exec['actual_cost']) }}</small>
            @endif
        </div>
        <div class="cf-exec-card">
            <span>Monthly Cash Velocity &amp; Runway</span>
            <strong class="{{ (float)$dec['monthly_net_pace'] >= 0 ? 'cf-pos' : 'cf-neg' }}">₹{{ \App\Support\Money::format($dec['monthly_net_pace']) }}/mo</strong>
            <small>
                Receipts ₹{{ \App\Support\Money::format($dec['monthly_collection_rate']) }}/mo vs Burn ₹{{ \App\Support\Money::format($dec['monthly_burn_rate']) }}/mo
                @if($dec['runway_months'] !== null) · Buffer runway: {{ number_format($dec['runway_months'], 1) }} mo @endif
            </small>
        </div>
        <div class="cf-exec-card">
            <span>Recoverable &amp; Future Net Cash</span>
            <strong>₹{{ \App\Support\Money::format($exec['total_recoverable']) }}</strong>
            <small>
                @if($exec['remaining_receivable'] !== null)Contract bal ₹{{ \App\Support\Money::format($exec['remaining_receivable']) }} + @endif
                Claims ₹{{ \App\Support\Money::format($exec['recoverable_claims']) }}
                @if($dec['future_cash_outcome'] !== null) · Net after completion cost: ₹{{ \App\Support\Money::format($dec['future_cash_outcome']) }}@endif
            </small>
        </div>
        <div class="cf-exec-card cf-collections">
            <span>Bank &amp; Auto-BRS Reality</span>
            <strong>₹{{ \App\Support\Money::format($xm['brs_cleared']) }} BRS Cleared</strong>
            <small>
                Bank Paid: ₹{{ \App\Support\Money::format($xm['bank_paid']) }} · Rejected: ₹{{ \App\Support\Money::format($xm['bank_rejected']) }} · Float/ERP-only: ₹{{ \App\Support\Money::format($xm['brs_float']) }}
            </small>
        </div>
    </div>

    @if(!empty($exec['loss_drivers']))
        <div class="notice cf-warning"><strong>Risk &amp; Loss Drivers:</strong> {{ implode(' · ', $exec['loss_drivers']) }}</div>
    @endif

    <div id="ceo-chart-error" class="notice" hidden>Charts could not render. Detailed date ledgers follow below.</div>
    <div class="cf-chart-grid">
        <section class="report-panel cf-chart-panel">
            <div class="panel-heading"><div><h2>Month-by-Month Receipts, Zonal Transfers &amp; Vendor Payouts</h2><p class="muted">Track monthly inflows from client against HO transfers and supplier spend.</p></div></div>
            <div class="cf-chart"><canvas id="ceo-job-monthly" role="img" aria-label="Monthly receipts, transfers and payouts"></canvas></div>
        </section>
        <section class="report-panel cf-chart-panel">
            <div class="panel-heading"><div><h2>Cumulative Cash Flow Trajectory</h2><p class="muted">Running cumulative Client Receipts vs Cumulative Transfers and Expenses over time.</p></div></div>
            <div class="cf-chart"><canvas id="ceo-job-cumulative" role="img" aria-label="Cumulative cash trajectory"></canvas></div>
        </section>
        <section class="report-panel cf-chart-panel">
            <div class="panel-heading"><div><h2>Budget, Actual Spend, EAC &amp; Recoverables</h2><p class="muted">Financial finish line: total forecast cost compared against contract value and recoverables.</p></div></div>
            <div class="cf-chart"><canvas id="ceo-job-outlook" role="img" aria-label="Contract vs EAC vs Recoverables"></canvas></div>
        </section>
        <section class="report-panel cf-chart-panel">
            <div class="panel-heading"><div><h2>Top Vendors Paid</h2><p class="muted">Largest suppliers/contractors receiving payouts on this job.</p></div></div>
            <div class="cf-chart"><canvas id="ceo-job-vendors" role="img" aria-label="Top vendors paid"></canvas></div>
        </section>
    </div>

    <section class="report-panel">
        <div class="panel-heading">
            <div>
                <p class="eyebrow">MONTH-WISE RECEIPTS, TRANSFERS &amp; DISBURSEMENTS</p>
                <h2>Month-by-Month Cash Flow Breakdown ({{ count($data['months']) }} Months)</h2>
            </div>
        </div>
        <div class="table-scroll ceo-ledger-scroll">
            <table class="enterprise-table cf-ceo-table">
                <thead>
                    <tr>
                        <th>Month</th>
                        <th>Received from Client</th>
                        <th>HO → Zonal Transfer</th>
                        <th>Paid to Vendors (Pos)</th>
                        <th>Adjustments</th>
                        <th>Net Monthly Cash Change</th>
                        <th>Closing Balance</th>
                        <th>Entries</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($data['months'] as $m)
                        <tr>
                            <td class="no-wrap"><strong>{{ \Carbon\Carbon::parse($m['month'].'-01')->format('M Y') }}</strong>@if($m['partial'])<small>{{ \Carbon\Carbon::parse($m['from'])->format('d M Y') }} – {{ \Carbon\Carbon::parse($m['to'])->format('d M Y') }}</small>@endif</td>
                            <td class="amount">₹{{ \App\Support\Money::format($m['collections']) }}</td>
                            <td class="amount">₹{{ \App\Support\Money::format($m['transfers']) }}</td>
                            <td class="amount">₹{{ \App\Support\Money::format($m['positive_expenses']) }}</td>
                            <td class="amount">₹{{ \App\Support\Money::format($m['negative_expenses']) }}</td>
                            <td class="amount"><strong class="{{ (float)$m['change'] >= 0 ? 'cf-pos' : 'cf-neg' }}">₹{{ \App\Support\Money::format($m['change']) }}</strong></td>
                            <td class="amount"><strong>₹{{ \App\Support\Money::format($m['closing']) }}</strong></td>
                            <td>{{ $m['entries'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <div class="cf-rp-grid">
        <section class="report-panel">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">DATE-WISE CLIENT RECEIPTS</p>
                    <h2>How Much Received on Which Date</h2>
                </div>
                <span class="status-badge status-matched">{{ count($brief['client_receipts']) }} entries</span>
            </div>
            <div class="table-scroll ceo-ledger-scroll">
                <table class="enterprise-table">
                    <thead><tr><th>Date Received</th><th>Customer / Source</th><th>Invoice</th><th>Amount (INR)</th></tr></thead>
                    <tbody>
                        @forelse($brief['client_receipts'] as $cr)
                            <tr>
                                <td class="no-wrap">{{ \Carbon\Carbon::parse($cr['date'])->format('d M Y') }}</td>
                                <td>{{ $cr['customer'] }}</td>
                                <td>{{ $cr['invoice_number'] }}</td>
                                <td class="amount">₹{{ \App\Support\Money::format($cr['amount']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="empty-results">No client receipts recorded in this window.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="report-panel">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">HO TO ZONAL OFFICE TRANSFERS</p>
                    <h2>Date-Wise Zone Bank Funding</h2>
                </div>
                <span class="status-badge">{{ count($brief['ho_transfers']) }} transfers</span>
            </div>
            <div class="table-scroll ceo-ledger-scroll">
                <table class="enterprise-table">
                    <thead><tr><th>Transfer Date</th><th>Zone Bank</th><th>Reference / Party</th><th>Amount (INR)</th></tr></thead>
                    <tbody>
                        @forelse($brief['ho_transfers'] as $tr)
                            <tr>
                                <td class="no-wrap">{{ \Carbon\Carbon::parse($tr['date'])->format('d M Y') }}</td>
                                <td><strong>Zone {{ $tr['zone_bank_code'] }}</strong></td>
                                <td>{{ $tr['invoice_number'] }}<small>{{ $tr['party_name'] }}</small></td>
                                <td class="amount">₹{{ \App\Support\Money::format($tr['amount']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="empty-results">No HO-to-zonal transfers recorded in this window.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <section class="report-panel">
        <div class="panel-heading">
            <div>
                <p class="eyebrow">VENDOR / SUPPLIER PAYOUT SUMMARY</p>
                <h2>Disbursements by Supplier &amp; Bank Verification</h2>
            </div>
            <span class="status-badge">{{ count($brief['vendor_leaderboard']) }} vendors</span>
        </div>
        <div class="table-scroll">
            <table class="enterprise-table">
                <thead><tr><th>Vendor / Supplier</th><th>Entries</th><th>Invoiced Amount</th><th>Positive Paid</th><th>Adjustments</th><th>Net Paid</th><th>Bank Paid / BRS</th><th>Last Payment Date</th></tr></thead>
                <tbody>
                    @forelse($brief['vendor_leaderboard'] as $vl)
                        <tr>
                            <td><strong>{{ $vl['name'] }}</strong></td>
                            <td>{{ $vl['entries'] }}</td>
                            <td class="amount">₹{{ \App\Support\Money::format($vl['invoiced']) }}</td>
                            <td class="amount">₹{{ \App\Support\Money::format($vl['paid_positive']) }}</td>
                            <td class="amount">₹{{ \App\Support\Money::format($vl['adjustments']) }}</td>
                            <td class="amount"><strong>₹{{ \App\Support\Money::format($vl['net_paid']) }}</strong></td>
                            <td class="amount">₹{{ \App\Support\Money::format($vl['bank_paid']) }}<small>BRS: ₹{{ \App\Support\Money::format($vl['brs_cleared']) }}</small></td>
                            <td class="no-wrap">{{ \Carbon\Carbon::parse($vl['last_date'])->format('d M Y') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="empty-results">No vendor disbursements recorded in this window.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <details class="report-panel">
        <summary>Chronological Vendor Payment Register ({{ count($brief['vendor_disbursements']) }} cheque/payout rows)</summary>
        <div class="table-scroll ceo-ledger-scroll" style="margin-top:14px">
            <table class="enterprise-table">
                <thead><tr><th>Cheque Date</th><th>Vendor</th><th>Invoice / Cheque</th><th>Signed Payout</th><th>Bank / BRS Status</th></tr></thead>
                <tbody>
                    @forelse($brief['vendor_disbursements'] as $vd)
                        <tr>
                            <td class="no-wrap">{{ \Carbon\Carbon::parse($vd['date'])->format('d M Y') }}</td>
                            <td>{{ $vd['vendor'] }}</td>
                            <td>{{ $vd['cheque_number'] ?: '—' }}<small>Inv {{ $vd['invoice_number'] }} ({{ \Carbon\Carbon::parse($vd['invoice_date'])->format('d M Y') }})</small></td>
                            <td class="amount">₹{{ \App\Support\Money::format($vd['amount']) }}</td>
                            <td><span class="status-badge status-{{ in_array($vd['link_status'], ['brs_cleared', 'bank_paid'], true) ? 'matched' : ($vd['link_status'] === 'bank_rejected' ? 'rejected' : 'pending') }}">{{ $vd['link_status_label'] }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="empty-results">No vendor rows in this window.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </details>

    <script type="application/json" id="ceo-job-payload">@json($brief)</script>
    @vite(['resources/js/ceo-dashboard.js'])
</div>
</x-app-layout>
