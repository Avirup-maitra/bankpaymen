<x-app-layout>

    <link rel="stylesheet" href="{{ asset('css/payment-dashboard.css') }}">

    @php

        $money = function ($value) {

            $parts = explode('.', number_format((float) $value, 2, '.', ''));

            $whole = $parts[0];

            if (strlen($whole) > 3) $whole = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', substr($whole, 0, -3)).','.substr($whole, -3);

            return '₹'.$whole.'.'.$parts[1];

        };

        $link = fn ($extra = []) => route('transactions.index', array_merge($filters, $extra));

        $basisLabels = ['payment' => 'Payment date · transaction date when unavailable', 'transaction' => 'Transaction date', 'uploaded' => 'Record import date'];

        $priorAmount = (float) $previous['paid']['amount'];

        $change = $priorAmount > 0 ? round(((float) $totals['paid']['amount'] - $priorAmount) / $priorAmount * 100, 1) : null;

        $chartData = compact('daily', 'banks', 'totals', 'vendors', 'reasons', 'filters', 'advancedCharts');

        $chartData['transactionUrl'] = auth()->user()->hasAccess('transactions.view') ? route('transactions.index') : null;

    @endphp

    <div class="payment-overview">

        <div class="overview-heading">

            <div><p class="eyebrow">PAYMENT INTELLIGENCE</p><h1>Payment overview</h1><p class="muted">Understand payment movement, spending patterns and bank utilisation.</p></div>

            <div class="heading-actions">
@can('transactions.view')
<a class="button secondary" href="{{ $link() }}">View transactions <span aria-hidden="true">↗</span></a>
@endcan

@can('transactions.export')
<a class="button primary" href="{{ route('transactions.export', $filters) }}">Export this view ↓</a>
@endcan
</div>

        </div>

        <nav class="overview-tabs" aria-label="Payment sections"><a href="{{ route('dashboard') }}" aria-current="page">Overview</a><a href="#bank-performance">Bank performance</a><a href="#exceptions">Exceptions</a>
@can('bank-files.view')
<a href="{{ route('bank-files.index') }}">Files & processing ↗</a>
@endcan
</nav>

        @if($errors->any())<div class="notice" role="alert">{{ $errors->first() }}</div>@endif

        @if($demoCount)<div class="notice">Synthetic preview data · This view includes {{ $demoCount }} demonstration records, not real bank payments.</div>@endif

        @include('operations.saved-views')

        <form class="filter-panel" method="GET" action="{{ route('dashboard') }}">

            <div class="quick-ranges"><span>Quick range</span>@foreach(['Yesterday'=>[now()->subDay(),now()->subDay()],'Last 7 days'=>[now()->subDays(7),now()->subDay()],'This month'=>[now()->startOfMonth(),now()],'Previous month'=>[now()->subMonthNoOverflow()->startOfMonth(),now()->subMonthNoOverflow()->endOfMonth()]] as $label=>$range)<a class="button secondary" href="{{ route('dashboard',array_merge($filters,['date_from'=>$range[0]->toDateString(),'date_to'=>$range[1]->toDateString()])) }}">{{ $label }}</a>@endforeach<button type="button" class="button secondary" onclick="window.print()">Print management report</button></div>

            <label>Response view<select name="record_scope"><option value="all" @selected(($filters['record_scope']??'all')==='all')>All response records</option><option value="latest" @selected(($filters['record_scope']??'all')==='latest')>Latest indexed response per payment</option></select></label><p class="muted">Latest uses conservative identity and ingestion order; records without an identity remain separate. Prior-period comparison uses the same scope.</p>

            <div class="filter-grid"><label>Data source<select name="data_source"><option value="actual" @selected(($filters['data_source']??'actual')==='actual')>Actual uploads</option><option value="demo" @selected(($filters['data_source']??'actual')==='demo')>Synthetic demo only</option></select></label>

                <label>From<input type="date" name="date_from" value="{{ old('date_from', $filters['date_from']) }}" required></label>

                <label>To<input type="date" name="date_to" value="{{ old('date_to', $filters['date_to']) }}" required></label>

                <label>Date basis<select name="date_basis"><option value="payment" @selected($filters['date_basis'] === 'payment')>Payment date</option><option value="transaction" @selected($filters['date_basis'] === 'transaction')>Transaction date</option><option value="uploaded" @selected($filters['date_basis'] === 'uploaded')>Import date</option></select></label>

                <label>Bank<select name="bank_type"><option value="">All banks</option>@foreach(['ICICI','SBI'] as $bank)<option @selected(($filters['bank_type'] ?? '') === $bank)>{{ $bank }}</option>@endforeach</select></label>

                <label>Debit account<select name="debit_account"><option value="">All accounts</option>@foreach($accounts as $account)<option value="{{ $account }}" @selected(($filters['debit_account'] ?? '') === $account)>•••• {{ substr($account, -4) }}</option>@endforeach</select></label>

                <label>Beneficiary<input type="search" name="vendor_name" placeholder="Search name…" value="{{ $filters['vendor_name'] ?? '' }}" maxlength="255"></label>

            </div>

            <div class="filter-footer"><span class="muted">{{ $basisLabels[$filters['date_basis']] }} · {{ config('app.timezone') }}</span><div><a href="{{ route('dashboard') }}" class="reset-link">Reset</a><button class="button primary" type="submit">Apply filters</button></div></div>

        </form>

        <div class="period-line"><span>{{ \Carbon\Carbon::parse($filters['date_from'])->format('d M Y') }} — {{ \Carbon\Carbon::parse($filters['date_to'])->format('d M Y') }}</span><span>Compared with {{ $previousFilters['date_from'] }} — {{ $previousFilters['date_to'] }}</span></div>

        <div class="kpi-grid">

            
@can('transactions.view')
<a class="metric featured" href="{{ $link(['outcome'=>'paid']) }}"><span class="metric-label">Successful payment value ↗</span><strong>{{ $money($totals['paid']['amount']) }}</strong><span class="metric-note">@if($change !== null){{ $change > 0 ? '+' : '' }}{{ $change }}% vs previous period @else No prior paid value for comparison @endif</span></a>
@endcan


            
@can('transactions.view')
<a class="metric" href="{{ $link(['outcome'=>'paid']) }}"><span class="metric-label"><i class="dot paid"></i>Successful payments</span><strong>{{ number_format($totals['paid']['count']) }}</strong><span class="metric-note">of {{ number_format($count) }} response records</span></a>
@endcan


            <div class="metric"><span class="metric-label">Average payment value</span><strong>{{ $totals['paid']['count'] ? $money($totals['paid']['amount'] / $totals['paid']['count']) : '—' }}</strong><span class="metric-note">Successful value / successful records</span></div>

            <div class="metric"><span class="metric-label">Average daily paid value</span><strong>{{ $money($totals['paid']['amount'] / max(1, count($daily))) }}</strong><span class="metric-note">Across all calendar days in this range</span></div>

            <div class="metric"><span class="metric-label">Success rate</span><strong>{{ $rate === null ? '—' : $rate.'%' }}</strong><span class="metric-note">Successful / all filtered records</span></div>

        </div>

        @if(!$count)<div class="empty-state"><strong>No payment responses in this view</strong><p>Try another period or bank, or upload a bank response file. Charts will populate when matching records are available.</p>
@can('bank-files.view')
<a href="{{ route('bank-files.index') }}">View bank files ↗</a>
@endcan
</div>@endif

        <div class="analytics-grid">

            <section class="report-panel wide"><div class="panel-heading"><div><p class="eyebrow">CASH MOVEMENT</p><h2>Successful payment trend</h2><p class="muted">Paid value by day · INR</p></div><span class="panel-tag">Daily</span></div><div class="chart-box"><canvas id="paymentTrend" role="img" aria-label="Daily successful payment amount. Values in the daily data table below."></canvas></div></section>

            <section class="report-panel"><h2>Bank share of paid value</h2><p class="muted">Successful payment value routed through each bank</p><div class="chart-box donut"><canvas id="bankShare" role="img" aria-label="Bank share of successful value. Exact totals in bank performance below."></canvas></div></section>

            <section class="report-panel wide"><div class="panel-heading"><div><p class="eyebrow">PAYMENT ACTIVITY</p><h2>Daily successful payment volume</h2><p class="muted">Response record count · select a bar to investigate</p></div></div><div class="chart-box"><canvas id="paymentVolume" role="img" aria-label="Daily successful payment volume. Values in the daily data table below."></canvas></div></section>

            <section class="report-panel" id="bank-performance"><div class="panel-heading"><div><p class="eyebrow">BANK PERFORMANCE</p><h2>ICICI & SBI</h2><p class="muted">Successful value · INR</p></div></div><div class="chart-box small"><canvas id="bankComparison" role="img" aria-label="Successful value by bank. Bank totals follow."></canvas></div><div class="table-scroll"><table><caption class="sr-only">Bank performance</caption><thead><tr><th>Bank</th><th>Paid / total</th><th>Success</th></tr></thead><tbody>@foreach($banks as $bank)<tr><td>
@can('transactions.view')
<a href="{{ $link(['bank_type'=>$bank['bank']]) }}">{{ $bank['bank'] }} ↗</a>
@endcan
<small>{{ $money($bank['amount']) }}</small></td><td>{{ $bank['paid'] }} / {{ $bank['count'] }}</td><td>{{ $bank['rate'] === null ? '—' : $bank['rate'].'%' }}</td></tr>@endforeach</tbody></table></div></section>

            <section class="report-panel wide"><div class="panel-heading"><div><p class="eyebrow">BENEFICIARIES</p><h2>Where payments are going</h2><p class="muted">Top six beneficiaries by successful value · INR</p></div></div>@if($vendors->isEmpty())<div class="chart-empty">No successful payments in this view.</div>@else<div class="chart-box"><canvas id="vendorPayments" role="img" aria-label="Top beneficiaries by successful value. Exact values follow."></canvas></div><details><summary>View beneficiary totals</summary><div class="table-scroll"><table><thead><tr><th>Beneficiary</th><th>Payments</th><th>Paid value</th></tr></thead><tbody>@foreach($vendors as $vendor)<tr><td>{{ $vendor->name }}</td><td>{{ $vendor->count }}</td><td>{{ $money($vendor->amount) }}</td></tr>@endforeach</tbody></table></div></details>@endif</section>

        </div>

        @include('operations.advanced-charts')

            <section class="report-panel" id="exceptions"><div class="panel-heading"><div><p class="eyebrow">EXCEPTIONS</p><h2>Leading rejection reasons</h2><p class="muted">{{ $totals['rejected']['count'] }} rejected / returned out of {{ $count }} responses · {{ $count ? round(100 * $totals['rejected']['count'] / $count, 1) : 0 }}% · top six reasons</p></div></div>@if($reasons->isEmpty())<div class="chart-empty">No bank rejections in this view.</div>@else<div class="chart-box"><canvas id="rejectionReasons" role="img" aria-label="Leading rejection reasons. Exact labels and counts follow."></canvas></div><details><summary>View reasons and amounts</summary><div class="table-scroll"><table><thead><tr><th>Reason</th><th>Records</th><th>Amount</th></tr></thead><tbody>@foreach($reasons as $reason)<tr><td>{{ $reason->reason }}</td><td>{{ $reason->count }}</td><td>{{ $money($reason->amount) }}</td></tr>@endforeach</tbody></table></div></details>@endif
@can('transactions.view')
<a class="text-link" href="{{ $link(['outcome'=>'rejected']) }}">Review rejected responses ↗</a>
@endcan
</section>

<div class="outcome-legend">@foreach($totals as $key => $total)
@can('transactions.view')
<a href="{{ $link(['outcome'=>$key]) }}"><span><i class="dot {{ $key }}"></i>{{ $total['label'] }}</span><b>{{ number_format($total['count']) }}</b></a>
@endcan
@endforeach</div>

        <section class="report-panel quality-panel"><div><p class="eyebrow">DATA QUALITY</p><h2>Keep exceptions visible</h2><p class="muted">Import problems and unrecognised responses are separate from bank payment failures.</p></div><div class="quality-stats">
@can('transactions.view')
<a href="{{ $link(['outcome'=>'invalid']) }}"><b>{{ $totals['invalid']['count'] }}</b> Import issues ↗</a>
@endcan

@can('transactions.view')
<a href="{{ $link(['outcome'=>'unknown']) }}"><b>{{ $totals['unknown']['count'] }}</b> Unknown statuses ↗</a>
@endcan
<span><b>{{ $undatedCount }}</b> Undated records outside this range*</span></div></section>

        @if(!empty($ceoOverview['portfolio']))
            @php $cp = $ceoOverview['portfolio']['totals']; @endphp
            @can('cash-flow.view')
                <section class="report-panel">
                    <div class="panel-heading">
                        <div>
                            <p class="eyebrow">MANAGEMENT CROSS-MODULE INTELLIGENCE</p>
                            <h2>Job Cash Flow, Vendor Payouts &amp; Auto-BRS Connection</h2>
                            <p class="muted">Connects client receipts, HO-to-zone transfers, vendor payments, Auto-BRS bank statement clearance, and old/loss job risk across {{ $ceoOverview['portfolio']['job_count'] }} jobs.</p>
                        </div>
                        <a class="button primary" href="{{ route('cash-flow.index') }}">Open Management Portfolio &amp; Job Cash Flow ↗</a>
                    </div>
                    <div class="kpi-grid">
                        <a class="metric" href="{{ route('cash-flow.index') }}">
                            <span class="metric-label">Client Receipts (All Jobs)</span>
                            <strong>{{ $money($cp['collections']) }}</strong>
                            <span class="metric-note">Zone transfers: {{ $money($cp['transfers']) }} · Vendors paid: {{ $money($cp['paid_vendors']) }}</span>
                        </a>
                        <a class="metric" href="{{ route('cash-flow.index') }}">
                            <span class="metric-label">Portfolio P&amp;L / Cash Margin</span>
                            @php $ovPnl = (int)$cp['baselined_count'] > 0 ? $cp['projected_pnl'] : $cp['cash_margin']; @endphp
                            <strong>{{ $money($ovPnl) }}</strong>
                            <span class="metric-note">{{ $cp['profit_jobs_count'] }} profit · {{ $cp['loss_jobs_count'] }} loss · {{ $cp['old_jobs_count'] }} old/delayed</span>
                        </a>
                        <a class="metric" href="{{ route('cash-flow.index') }}">
                            <span class="metric-label">Bank Verified vs Job Paid</span>
                            <strong>{{ $money($cp['bank_paid']) }}</strong>
                            <span class="metric-note">Remaining completion cost: {{ $money($cp['remaining_cost_to_complete']) }}</span>
                        </a>
                        @can('reconciliation.view')
                            <a class="metric" href="{{ route('statements.index') }}">
                                <span class="metric-label">Auto-BRS Statement Cleared ↗</span>
                                <strong>{{ $money($ceoOverview['brs_matched_amount']) }}</strong>
                                <span class="metric-note">{{ number_format($ceoOverview['brs_matched_count']) }} matched entries across {{ $ceoOverview['statement_count'] }} active statements</span>
                            </a>
                        @endcan
                    </div>
                </section>
            @endcan
        @endif

        <section class="report-panel"><div class="panel-heading"><div><p class="eyebrow">PAYMENT DETAIL</p><h2>Largest successful payments</h2></div>
@can('transactions.view')
<a class="text-link" href="{{ $link(['outcome'=>'paid']) }}">All successful payments ↗</a>
@endcan
</div><div class="table-scroll"><table><thead><tr><th>Beneficiary</th><th>Bank</th><th>Payment reference</th><th>Paid value</th><th>Details</th></tr></thead><tbody>@forelse($largest as $transaction)<tr><td>{{ $transaction->beneficiary_name ?: 'Unnamed beneficiary' }}</td><td>{{ $transaction->file?->bank_type }}</td><td>{{ $transaction->payment_ref_no ?: '—' }}</td><td class="amount">{{ $money($transaction->amount) }}</td><td>
@can('transactions.view')
<a href="{{ route('transactions.show', $transaction) }}">View ↗</a>
@endcan
</td></tr>@empty<tr><td colspan="5">No successful payments match the selected filters.</td></tr>@endforelse</tbody></table></div></section>

        <details class="report-panel daily-table"><summary>Daily chart data · accessible table and transaction links</summary><div class="table-scroll"><table><thead><tr><th>Date</th><th>Paid value</th>@foreach($totals as $total)<th>{{ $total['label'] }}</th>@endforeach</tr></thead><tbody>@foreach($daily as $day)<tr><td>{{ $day['date'] }}</td><td>{{ $money($day['amount']) }}</td>@foreach($totals as $key => $total)<td>
@can('transactions.view')
<a href="{{ $link(['date_from'=>$day['date'], 'date_to'=>$day['date'], 'outcome'=>$key]) }}">{{ $day[$key] }}</a>
@endcan
</td>@endforeach</tr>@endforeach</tbody></table></div></details>

        <footer class="report-notes"><p>Based on stored response records, not unique payment instructions. Pending responses are not a reconciled outstanding balance. Success requires Paid / SUCCESS and a valid import. Original bank values are preserved.</p><p>* Undated records match bank, account and beneficiary filters across all dates. Parser errors with no stored transaction are available under Bank Files. Refreshed {{ now()->format('d M Y, H:i') }} {{ config('app.timezone') }}.</p><p id="chart-fallback" hidden>Charts could not load. All figures remain available in the tables and transaction links.</p></footer>

    </div>

    <script type="application/json" id="payment-report-data">@json($chartData)</script>

    @vite('resources/js/payment-dashboard.js')

</x-app-layout>
