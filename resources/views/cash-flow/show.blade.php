<x-app-layout>
@push('styles')<link rel="stylesheet" href="{{ asset('css/job-cash-flow.css') }}?v={{ filemtime(public_path('css/job-cash-flow.css')) }}">@endpush
<div class="payment-overview cash-flow-workspace" @if($jobContext) data-cash-flow-workspace data-updates-url="{{ route('cash-flow.job.updates',$report->job_code) }}" data-version="{{ $updatesVersion }}" data-refresh-url="{{ route('cash-flow.job',$report->job_code) }}" @endif>
    <div class="overview-heading"><div><p class="eyebrow">JOB CASH FLOW</p><h1>{{ $report->job_code }} · {{ $report->job_name }}</h1>@php $jobSbu = $report->sbuMapping; @endphp<p class="muted">{{ $jobSbu?->sbu_name ?: $report->sbu }}@if($jobSbu?->location) · {{ $jobSbu->location }}@endif @if($jobSbu?->client_name) · Client: {{ $jobSbu->client_name }}@endif<br>Declared report period: {{ $report->period_from->format('d M Y') }} – {{ $report->period_to->format('d M Y') }}</p></div><div class="cf-actions"><a class="button secondary" href="{{ route('cash-flow.index') }}">All jobs</a>@if($jobContext) @can('cash-flow.import')<a class="button primary" href="#job-upload">Upload update</a>@endcan <a class="button secondary" href="#job-history">Upload history</a>@endif @can('cash-flow.download')<a class="button secondary" href="{{ route('cash-flow.download',$report) }}">Original workbook ↓</a>@endcan</div></div>
    @include('operations.messages')
    <p class="cf-source">{{ $report->original_filename }} · Sheet {{ $report->sheet_name }} · {{ number_format($report->line_count) }} detail entries</p>

    @include('cash-flow.job-search', ['compactSearch' => true])

    @include('cash-flow.job-context')
    @if($related)<div class="notice">There {{ $related===1?'is':'are' }} {{ $related }} {{ $related===1?'other report snapshot':'other report snapshots' }} for this job and declared period. This dashboard uses only the selected report.</div>@endif
    @if(count(array_filter($report->controls,fn($c)=>!$c['passed'])))<div class="notice cf-warning" role="alert"><strong>Source totals need review.</strong> Some reported totals differ from the detail. Charts use the imported detail. Inspect the control comparisons below before relying on the report closing balance.</div>@endif
    <section class="report-panel cf-period"><div><h2>Cash activity window</h2><p class="muted">Collections and transfers use invoice dates. Site expenses use cheque dates. Available cash activity: {{ $report->activity_from->format('d M Y') }} – {{ $report->activity_to->format('d M Y') }}.</p></div>
        <form method="GET" action="{{ $dashboardUrl }}" class="cf-date-filter">
            <label>From<input type="date" name="date_from" value="{{ $dates['from'] }}" min="{{ $dates['min'] }}" max="{{ $dates['max'] }}" required></label><label>To<input type="date" name="date_to" value="{{ $dates['to'] }}" min="{{ $dates['min'] }}" max="{{ $dates['max'] }}" required></label><button class="button primary">Update charts</button><a class="text-link" href="{{ $dashboardUrl }}">Full report</a>
        </form>
    </section>
    <div class="cf-kpis">
        @foreach([
            ['Corporate collections',$data['totals']['collections'],'Amounts received from HO / corporate','collections'],
            ['HO to zone transfers',$data['totals']['transfers'],'Transfer detail in this window','transfers'],
            ['Positive site expenses',$data['totals']['positive_expenses'],'Positive cheque amounts only','expense'],
            ['Negative adjustments',$data['totals']['negative_expenses'],'Signed negative cheque amounts','adjustments'],
            ['Net site expenses',$data['totals']['expenses'],'Positive amounts plus signed adjustments','net'],
            ['Closing report balance',$data['closing'],'Calculated from the report formula','balance']
        ] as [$label,$amount,$note,$tone])<div class="metric cf-metric cf-{{ $tone }}"><span>{{ $label }}</span><strong data-money="{{ $amount }}">₹{{ \App\Support\Money::format($amount) }}</strong><small>{{ $note }}</small></div>@endforeach
    </div>
    <div class="cf-context"><span><b>{{ number_format($data['counts']['expense']) }}</b> expense entries</span><span><b>{{ number_format($data['invoice_groups']) }}</b> expense invoice groups</span><span><b>{{ number_format($data['outside_period']) }}</b> entries outside the declared period</span><span><b>{{ count(array_filter($report->controls,fn($c)=>$c['passed'])) }}/{{ count($report->controls) }}</b> source totals agree</span></div>
    <p class="muted cf-basis">Report balance = opening + corporate collections − HO-to-zone transfers − signed site expenses. This is an ERP report measure, not a verified bank balance. Negative expense entries retain their source signs; their accounting purpose needs source-document review.</p>

    @include('cash-flow.receiving-payables')

    @include('cash-flow.executive-summary')

    @include('cash-flow.cross-module-panel')

    <noscript><div class="notice">Enable JavaScript for charts. The monthly analysis and entry tables below contain the underlying figures.</div></noscript>
    <div id="cf-chart-error" class="notice" hidden>Charts could not be displayed. The monthly analysis table below remains available.</div>
    <div class="cf-chart-grid">
        @foreach([
            ['cf-rp-status','Receiving vs payables status','Compare collections, HO transfers, invoiced payables, cheque payouts and closing balance.'],
            ['cf-monthly','Monthly funding and expenses','Compare corporate collections, HO transfers and signed site expenses.'],
            ['cf-balance','Report balance over time','Balances at each monthly cutoff, up to the selected end date. The opening includes earlier activity.'],
            ['cf-expenses','Expense composition','Positive payments and negative adjustments are shown separately.'],
            ['cf-bridge','Opening-to-closing bridge','See how each component contributes to the report closing balance.'],
            ['cf-vendors','Largest vendors by positive payments','Top 10 vendor names by positive cheque value. Negative adjustments are excluded from ranking.'],
            ['cf-lag','Cheque date lag','Positive expense entries grouped by calendar days from invoice date to cheque date.']
        ] as [$id,$title,$note])<section class="report-panel cf-chart-panel"><div class="panel-heading"><div><h2>{{ $title }}</h2><p class="muted">{{ $note }}</p></div></div><div class="cf-chart"><canvas id="{{ $id }}" role="img" aria-label="{{ $title }}"></canvas></div></section>@endforeach
    </div>
    <section class="report-panel"><div class="panel-heading"><div><h2>Monthly analysis</h2><p class="muted">INR, within {{ $dates['from'] }} – {{ $dates['to'] }}. Months with no entries show zero activity in this report. Partial months reflect the selected dates.</p></div></div>
        <div class="table-scroll"><table class="enterprise-table cf-month-table"><thead><tr><th>Month</th><th>Collections</th><th>HO transfers</th><th>Invoiced payables</th><th>Positive expenses</th><th>Negative adjustments</th><th>Net site expenses</th><th>Report balance</th><th>Entries</th></tr></thead><tbody>
            @foreach($data['months'] as $month)<tr><td>{{ \Carbon\Carbon::parse($month['month'].'-01')->format('M Y') }}@if($month['partial'])<small>{{ \Carbon\Carbon::parse($month['from'])->format('d M Y') }} – {{ \Carbon\Carbon::parse($month['to'])->format('d M Y') }}</small>@endif</td>@foreach(['collections','transfers','invoiced_payables','positive_expenses','negative_expenses','expenses','closing'] as $field)<td class="amount">{{ \App\Support\Money::format($month[$field]) }}</td>@endforeach<td>{{ $month['entries'] }}</td></tr>@endforeach
        </tbody></table></div>
    </section>
    @if(!empty($data['payables']['settlement']['variances']))
    <section class="report-panel">
        <div class="panel-heading"><div><h2>Invoice vs cheque variances (top {{ count($data['payables']['settlement']['variances']) }})</h2><p class="muted">Groups where the ERP invoice amount differs from the sum of linked cheques (for example multi-job statutory cheques or credit reversals).</p></div></div>
        <div class="table-scroll"><table class="enterprise-table"><thead><tr><th>Invoice / date</th><th>Vendor / party</th><th>Classification</th><th>Invoice amount</th><th>Cheques total</th><th>Variance</th><th>Cheques</th></tr></thead><tbody>
            @foreach($data['payables']['settlement']['variances'] as $var)
                <tr>
                    <td>{{ $var['invoice_number'] }}<small>{{ \Carbon\Carbon::parse($var['invoice_date'])->format('d M Y') }}</small></td>
                    <td>{{ $var['party_name'] }}</td>
                    <td><span class="status-badge">{{ $var['label'] }}</span></td>
                    <td class="amount">{{ \App\Support\Money::format($var['invoice_amount']) }}</td>
                    <td class="amount">{{ \App\Support\Money::format($var['cheque_sum']) }}</td>
                    <td class="amount">{{ \App\Support\Money::format($var['difference']) }}</td>
                    <td>{{ $var['cheque_count'] }}</td>
                </tr>
            @endforeach
        </tbody></table></div>
    </section>
    @endif
    <section class="report-panel"><div class="panel-heading"><div><h2>Source controls and report notes</h2><p class="muted">Full-file validation, independent of the selected cash activity window.</p></div><span class="status-badge status-{{ $report->status==='validated'?'matched':'review' }}">{{ $report->status==='validated'?'Totals validated':'Review report notes' }}</span></div>
        @foreach($report->warnings as $warning)<div class="cf-source-note"><strong>{{ $warning['message'] }}</strong><details><summary>Source rows</summary><p>{{ implode(', ',$warning['rows']) }}</p></details></div>@endforeach
        <p class="muted">Reported closing: ₹{{ \App\Support\Money::format($report->reported_closing) }}. Invoice amounts are counted once per merged invoice group. Invoice-versus-cheque differences are not treated as unpaid liabilities.</p>
        <details><summary>Compare all {{ count($report->controls) }} source totals</summary><div class="table-scroll"><table class="enterprise-table"><thead><tr><th>Control</th><th>Source row</th><th>Reported</th><th>Calculated</th><th>Difference</th><th>Result</th></tr></thead><tbody>
            @foreach($report->controls as $control)<tr><td>{{ $control['label'] }}</td><td>{{ $control['source_row'] ?? 'Closing header' }}</td><td class="amount">{{ $control['reported']===null?'Missing':\App\Support\Money::format($control['reported']) }}</td><td class="amount">{{ \App\Support\Money::format($control['calculated']) }}</td><td class="amount">{{ $control['difference']===null?'Unavailable':\App\Support\Money::format($control['difference']) }}</td><td>{{ $control['passed']?'Agrees':'Review' }}</td></tr>@endforeach
        </tbody></table></div></details>
    </section>
    <section class="report-panel" id="cash-flow-entries"><div class="panel-heading"><div><h2>Source entries</h2><p class="muted">{{ number_format($entries->total()) }} entries match these table filters. Charts follow the cash activity window above.</p></div>@can('cash-flow.export')<a class="button secondary" href="{{ route('cash-flow.export',array_merge(['report'=>$report],request()->only('date_from','date_to','kind','q','sign','sort','direction'))) }}">Export entries ↓</a>@endcan</div>
        <form method="GET" action="{{ $dashboardUrl }}#cash-flow-entries" class="cf-entry-filters">
            <input type="hidden" name="date_from" value="{{ $dates['from'] }}"><input type="hidden" name="date_to" value="{{ $dates['to'] }}">
            <label>Search entries<input name="q" value="{{ request('q') }}" maxlength="100" placeholder="Invoice, vendor or cheque"></label>
            <label>Section<select name="kind"><option value="">All sections</option>@foreach($kinds as $key=>$label)<option value="{{ $key }}" @selected(request('kind')===$key)>{{ $label }}</option>@endforeach</select></label>
            <label>Amount sign<select name="sign"><option value="">All amounts</option>@foreach(['positive'=>'Positive','negative'=>'Negative','zero'=>'Zero'] as $key=>$label)<option value="{{ $key }}" @selected(request('sign')===$key)>{{ $label }}</option>@endforeach</select></label>
            <label>Sort<select name="sort">@foreach(['source_row'=>'Source row','flow_date'=>'Cash date','amount'=>'Amount','party_name'=>'Customer / vendor'] as $key=>$label)<option value="{{ $key }}" @selected(request('sort','source_row')===$key)>{{ $label }}</option>@endforeach</select></label>
            <label>Order<select name="direction"><option value="asc" @selected(request('direction','asc')==='asc')>Ascending</option><option value="desc" @selected(request('direction')==='desc')>Descending</option></select></label><button class="button primary">Filter entries</button>
        </form>
        <div class="table-scroll"><table class="enterprise-table cf-entry-table"><thead><tr><th>Section / source</th><th>Invoice / date</th><th>Customer / vendor</th><th>Invoice amount</th><th>Cheque / zone</th><th>Cash date</th><th>Signed amount</th><th>Bank &amp; BRS</th></tr></thead><tbody>
            @forelse($entries as $line)<tr><td><span class="status-badge">{{ $kinds[$line->kind] }}</span><small>Row {{ $line->source_row }}</small></td>
            <td>{{ $line->invoice_number }}<small>{{ $line->invoice_date->format('d M Y') }}</small>@if($line->invoice_source_row!==$line->source_row)<small>Continued from row {{ $line->invoice_source_row }}</small>@endif</td>
            <td>{{ $line->party_name }}</td><td class="amount">{{ $line->invoice_amount!==null?\App\Support\Money::format($line->invoice_amount):'—' }}</td>
            <td>{{ $line->cheque_number!==null?ltrim($line->cheque_number,chr(96)):'—' }}@if($line->zone_bank_code!==null)<small>Zone bank code: {{ $line->zone_bank_code }}</small>@endif</td>
            <td>{{ $line->flow_date->format('d M Y') }}@if($line->flow_date<$report->period_from || $line->flow_date>$report->period_to)<small class="cf-period-note">Outside declared period</small>@endif</td><td class="amount">{{ \App\Support\Money::format($line->amount) }}</td>
            <td>
                @if($line->kind === 'collection')
                    <span class="muted">Client receipt</span>
                @elseif($line->link_status && $line->link_status !== 'unlinked')
                    <span class="status-badge status-{{ in_array($line->link_status, ['brs_cleared', 'bank_paid'], true) ? 'matched' : ($line->link_status === 'bank_rejected' ? 'rejected' : 'review') }}">{{ \App\Modules\JobCashFlow\Models\CashFlowLine::LINK_STATUSES[$line->link_status] ?? $line->link_status }}</span>
                    @if($line->bankTransaction)
                        @can('transactions.view')<small><a class="text-link" href="{{ route('transactions.show', $line->bankTransaction) }}">Bank #{{ $line->bank_transaction_id }} ↗</a></small>@endcan
                    @endif
                    @if($line->statementLine)
                        @can('reconciliation.view')<small><a class="text-link" href="{{ route('statements.show', $line->statementLine->bank_statement_id) }}">BRS Row {{ $line->statementLine->source_row }} ↗</a></small>@endcan
                    @endif
                @else
                    <span class="muted">ERP only</span>
                @endif
            </td></tr>
            @empty<tr><td colspan="8" class="empty-results">No entries match these filters.</td></tr>@endforelse
        </tbody></table></div><div class="pagination-bar">{{ $entries->links() }}</div>
    </section>
    @include('cash-flow.job-history')
    @vite(['resources/js/job-cash-flow-workspace.js', 'resources/js/job-cash-flow.js'])
    <script type="application/json" id="job-cash-flow-data">@json($data)</script>
</div>
</x-app-layout>
