<x-app-layout>
@push('styles')<link rel="stylesheet" href="{{ asset('css/job-cash-flow.css') }}?v={{ filemtime(public_path('css/job-cash-flow.css')) }}">@endpush
<div class="payment-overview cash-flow-workspace" data-cash-flow-workspace data-updates-url="{{ route('cash-flow.updates') }}" data-version="{{ $updatesVersion }}" data-refresh-url="{{ route('cash-flow.index') }}">
    <div class="overview-heading">
        <div>
            <p class="eyebrow">PROJECT FINANCE</p>
            <h1>Job cash flow</h1>
            <p class="muted">Track receiving, HO-to-zone transfers, site payables and cash flow graphs for any job.</p>
        </div>
        <div class="cf-actions">
            @can('ceo.view')<a class="button secondary" href="{{ route('ceo.index') }}">Management Dashboard ↗</a>@endcan
            <a class="button secondary" href="{{ route('cash-flow.incremental.index') }}">Incremental Sync ↗</a>
            <a class="button secondary" href="{{ route('cash-flow.sbu.index') }}">Job &amp; SBU Master ↗</a>
            <a class="button primary" href="#new-job-upload">Upload a job report</a>
        </div>
    </div>
    @include('operations.messages')
    <div class="notice cf-update-notice" data-cash-flow-update hidden role="status">A new upload is available. <a class="text-link" href="{{ route('cash-flow.index') }}">Refresh job figures</a></div>

    @include('cash-flow.job-search')

    @if($selectedReport && $selectedData)
        <section class="report-panel cf-spotlight-header">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">REFLECTED JOB · {{ $selectedReport->job_code }}</p>
                    <h2>{{ $selectedReport->job_code }} · {{ $selectedReport->job_name }}</h2>
                    @php $selSbu = isset($sbuMap) ? ($sbuMap[$selectedReport->job_code] ?? null) : $selectedReport->sbuMapping; @endphp
                    <p class="muted">{{ $selSbu?->sbu_name ?: $selectedReport->sbu }}@if($selSbu?->location) · {{ $selSbu->location }}@endif · Declared period: {{ $selectedReport->period_from->format('d M Y') }} – {{ $selectedReport->period_to->format('d M Y') }} · Activity: {{ $selectedReport->activity_from->format('d M Y') }} – {{ $selectedReport->activity_to->format('d M Y') }}</p>
                </div>
                <div class="cf-actions">
                    <span class="status-badge status-{{ $selectedReport->status==='validated'?'matched':'review' }}">{{ $selectedReport->status==='validated'?'Totals validated':'Review notes' }}</span>
                    <a class="button primary" href="{{ route('cash-flow.job', $selectedReport->job_code) }}">Open full entries &amp; controls</a>
                </div>
            </div>
            <form method="GET" action="{{ route('cash-flow.index') }}" class="cf-date-filter cf-spotlight-dates">
                @if(request()->filled('job'))<input type="hidden" name="job" value="{{ request('job') }}">@endif
                @if(request()->filled('q'))<input type="hidden" name="q" value="{{ request('q') }}">@endif
                <label>From<input type="date" name="date_from" value="{{ $selectedDates['from'] }}" min="{{ $selectedDates['min'] }}" max="{{ $selectedDates['max'] }}" required></label>
                <label>To<input type="date" name="date_to" value="{{ $selectedDates['to'] }}" min="{{ $selectedDates['min'] }}" max="{{ $selectedDates['max'] }}" required></label>
                <button class="button secondary">Update graphs</button>
                <a class="text-link" href="{{ route('cash-flow.index', ['job' => $selectedReport->job_code]) }}">Reset window</a>
            </form>
        </section>

        <div class="cf-kpis">
            @foreach([
                ['Corporate collections',$selectedData['totals']['collections'],'Receiving from customer / HO','collections'],
                ['HO to zone transfers',$selectedData['totals']['transfers'],'Fund transferred to site zone','transfers'],
                ['Invoiced payables (net)',$selectedData['payables']['invoiced_net'],'Gross ₹'.\App\Support\Money::format($selectedData['payables']['invoiced_gross']),'expense'],
                ['Positive cheque payouts',$selectedData['totals']['positive_expenses'],'Positive site expense cheques','expense'],
                ['Net site expenses',$selectedData['totals']['expenses'],'Signed cheques incl. adjustments','net'],
                ['Closing report balance',$selectedData['closing'],'Calculated job cash balance','balance']
            ] as [$label,$amount,$note,$tone])
                <div class="metric cf-metric cf-{{ $tone }}"><span>{{ $label }}</span><strong data-money="{{ $amount }}">₹{{ \App\Support\Money::format($amount) }}</strong><small>{{ $note }}</small></div>
            @endforeach
        </div>

        @include('cash-flow.receiving-payables', ['data' => $selectedData])

        @include('cash-flow.executive-summary', ['data' => $selectedData, 'report' => $selectedReport, 'profile' => $selectedProfile])

        @include('cash-flow.cross-module-panel', ['data' => $selectedData, 'report' => $selectedReport])

        <div id="cf-chart-error" class="notice" hidden>Charts could not be displayed. The job figures above remain available.</div>
        <div class="cf-chart-grid">
            @foreach([
                ['cf-rp-status','Receiving vs payables status','Compare collections, HO transfers, invoiced payables, cheque payouts and closing balance.'],
                ['cf-monthly','Monthly receiving, transfers & payables','Track monthly fund inflows against HO transfers and net site expenses.'],
                ['cf-balance','Report balance over time','Cumulative calculated cash balance at each monthly cutoff.'],
                ['cf-expenses','Payables cheque composition','Positive vendor payouts and signed negative adjustments shown separately.'],
                ['cf-bridge','Opening-to-closing cash bridge','How receiving, transfers and payables drive the closing balance.'],
                ['cf-vendors','Top 10 vendors by cheque payouts','Largest site payables vendors ranked by positive cheque payouts.']
            ] as [$id,$title,$note])
                <section class="report-panel cf-chart-panel"><div class="panel-heading"><div><h2>{{ $title }}</h2><p class="muted">{{ $note }}</p></div></div><div class="cf-chart"><canvas id="{{ $id }}" role="img" aria-label="{{ $title }}"></canvas></div></section>
            @endforeach
        </div>

        <script type="application/json" id="job-cash-flow-data">@json($selectedData)</script>
    @elseif($portfolioData)
        <section class="report-panel cf-portfolio-summary">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">PORTFOLIO OVERVIEW · ALL {{ number_format($portfolioData['job_count']) }} MATCHING JOBS</p>
                    <h2>Receiving &amp; payables across jobs</h2>
                    <p class="muted">Select or search any job above to isolate its full monthly cash flow, customer receipts, vendor payables and settlement breakdown.</p>
                </div>
            </div>
            <div class="cf-kpis cf-kpis-portfolio">
                @foreach([
                    ['Total receiving (collections)',$portfolioData['totals']['collections'],'Corporate collections across listed jobs','collections'],
                    ['Total HO to zone transfers',$portfolioData['totals']['transfers'],'Zone funding transferred across jobs','transfers'],
                    ['Net invoiced payables',$portfolioData['totals']['invoiced_net'],'Gross ₹'.\App\Support\Money::format($portfolioData['totals']['invoiced_gross']),'expense'],
                    ['Total positive payouts',$portfolioData['totals']['positive_expenses'],'Positive site expense cheques paid','expense'],
                    ['Total net site expenses',$portfolioData['totals']['expenses'],'Signed cheque outflow across jobs','net'],
                    ['Combined closing balance',$portfolioData['totals']['closing'],'Net calculated cash balance','balance']
                ] as [$label,$amount,$note,$tone])
                    <div class="metric cf-metric cf-{{ $tone }}"><span>{{ $label }}</span><strong data-money="{{ $amount }}">₹{{ \App\Support\Money::format($amount) }}</strong><small>{{ $note }}</small></div>
                @endforeach
            </div>
        </section>
        <div id="cf-chart-error" class="notice" hidden>Charts could not be displayed. The job cards below remain available.</div>
        <div class="cf-chart-grid">
            <section class="report-panel cf-chart-panel">
                <div class="panel-heading"><div><h2>Receiving vs payables by job</h2><p class="muted">Compare corporate collections, HO transfers and positive site payouts across jobs.</p></div></div>
                <div class="cf-chart"><canvas id="cf-portfolio-rp" role="img" aria-label="Receiving vs payables by job"></canvas></div>
            </section>
            <section class="report-panel cf-chart-panel">
                <div class="panel-heading"><div><h2>Closing report balance by job</h2><p class="muted">Calculated report balance per job from the latest uploaded period.</p></div></div>
                <div class="cf-chart"><canvas id="cf-portfolio-balance" role="img" aria-label="Closing report balance by job"></canvas></div>
            </section>
            @if(!empty($ceoPortfolio))
                <section class="report-panel cf-chart-panel cf-chart-wide">
                    <div class="panel-heading"><div><h2>Management Profit / (Loss) vs Bank-Confirmed Paid by job</h2><p class="muted">Compare each job's effective Profit / Loss against actual bank-confirmed payouts across ICICI &amp; SBI.</p></div></div>
                    <div class="cf-chart"><canvas id="cf-portfolio-pnl" role="img" aria-label="Profit or loss vs bank confirmed payouts by job"></canvas></div>
                </section>
            @endif
        </div>
        @include('cash-flow.ceo-portfolio')
        <script type="application/json" id="job-cash-flow-portfolio-data">@json($portfolioData)</script>
        @if(!empty($ceoPortfolio))<script type="application/json" id="job-cash-flow-ceo-data">@json($ceoPortfolio)</script>@endif
    @endif

    <section class="report-panel cf-job-heading">
        <div class="panel-heading">
            <div>
                <h2>Your jobs ({{ number_format($jobs->total()) }})</h2>
                <p class="muted">Newest reporting period for each job. Revisions automatically become the active snapshot.</p>
            </div>
        </div>
    </section>

    <div class="cf-job-grid">
        @forelse($jobs as $job)
            @php
                $summary = $jobSummaries[$job->id] ?? null;
                $cardProfile = isset($profilesByOwnerJob) ? $profilesByOwnerJob->get($job->user_id.':'.$job->job_code) : null;
            @endphp
            <section class="report-panel cf-job-card" data-job-code="{{ $job->job_code }}" data-report-id="{{ $job->id }}">
                <div class="cf-job-card-heading">
                    <span class="eyebrow">JOB {{ $job->job_code }}</span>
                    <span class="status-badge status-{{ $job->status==='validated'?'matched':'review' }}">{{ $job->status==='validated'?'Totals validated':'Review notes' }}</span>
                </div>
                <h2><a href="{{ route('cash-flow.job',$job->job_code) }}">{{ $job->job_name }}</a></h2>
                @php $mappedSbu = isset($sbuMap) ? ($sbuMap[$job->job_code] ?? null) : null; @endphp
                <p class="muted">{{ $mappedSbu?->sbu_name ?: $job->sbu }}@if($mappedSbu?->location) · {{ $mappedSbu->location }}@endif</p>
                <div class="cf-job-balance">
                    <span>Closing report balance</span>
                    <strong data-money="{{ $job->calculated_closing }}">{{ $job->calculated_closing===null?'Unavailable':'₹'.\App\Support\Money::format($job->calculated_closing) }}</strong>
                </div>
                @if($summary)
                    <div class="cf-job-rp-mini">
                        <div>
                            <span>Receiving</span>
                            <strong>₹{{ \App\Support\Money::format($summary['collections']) }}</strong>
                            <small class="status-badge status-{{ $summary['receiving_tone'] }}">{{ $summary['receiving_status'] }}</small>
                        </div>
                        <div>
                            <span>HO Transfers</span>
                            <strong>₹{{ \App\Support\Money::format($summary['transfers']) }}</strong>
                            <small>Retained ₹{{ \App\Support\Money::format($summary['retained_at_ho']) }}</small>
                        </div>
                        <div>
                            <span>Payables (Paid)</span>
                            <strong>₹{{ \App\Support\Money::format($summary['positive_expenses']) }}</strong>
                            <small class="status-badge status-{{ $summary['payables_tone'] }}">{{ $summary['payables_status'] }}</small>
                        </div>
                    </div>
                @endif
                <dl class="cf-job-dates">
                    <div><dt>Report period</dt><dd>{{ $job->period_from->format('d M Y') }} – {{ $job->period_to->format('d M Y') }}</dd></div>
                    <div><dt>Last cash activity</dt><dd>{{ $job->activity_to->format('d M Y') }}</dd></div>
                    @if($cardProfile && $cardProfile->planned_end_date)
                        <div><dt>Planned completion</dt><dd>{{ $cardProfile->planned_end_date->format('d M Y') }}@if($cardProfile->progress_percent !== null) ({{ number_format($cardProfile->progress_percent, 0) }}%)@endif</dd></div>
                    @endif
                    <div><dt>Source uploaded</dt><dd>{{ $job->created_at->format('d M Y H:i') }} {{ config('app.timezone') }}</dd></div>
                </dl>
                <div class="cf-actions">
                    <a class="button primary" href="{{ route('cash-flow.job',$job->job_code) }}">Open job dashboard</a>
                    <a class="button secondary" href="{{ route('cash-flow.index', ['job' => $job->job_code]) }}">Reflect in search</a>
                    @can('cash-flow.import')<a class="button secondary" href="{{ route('cash-flow.job',$job->job_code) }}#job-upload">Upload update</a>@endcan
                </div>
            </section>
        @empty
            <div class="report-panel empty-results cf-job-empty">{{ request()->filled('q') || request()->filled('job')?'No jobs match this search.':'Upload the first report for a job to create its dashboard.' }}</div>
        @endforelse
    </div>
    <div class="pagination-bar">{{ $jobs->links() }}</div>

    <div class="cf-intro" id="new-job-upload">
        <section class="report-panel">
            <p class="eyebrow">SINGLE OR 120+ JOBS AT ONCE</p>
            <h2>Upload Job Cash Flow (Single / Multi-File / ZIP Batch)</h2>
            <p class="muted">Upload one BNR report, multi-select up to 200 job workbooks together, or drop a single <code>.zip</code> containing all active jobs.</p>
            @can('cash-flow.import')
                <form class="cf-upload" method="POST" action="{{ route('cash-flow.store') }}" enctype="multipart/form-data">
                    @csrf
                    <label for="cash-flow-file">Single job workbook (.xlsx / .xls)
                        <input id="cash-flow-file" name="file" type="file" accept=".xlsx,.xls" required>
                    </label>
                    @error('file')<small class="cf-neg">{{ $message }}</small>@enderror
                    <button class="button primary">Import single workbook</button>
                </form>

                <hr class="cf-hr">

                <form class="cf-upload" method="POST" action="{{ route('cash-flow.batch') }}" enctype="multipart/form-data">
                    @csrf
                    <label for="cash-flow-batch-files">Bulk multi-job upload (.zip archive or multi-select .xlsx / .xls, up to 200 jobs)
                        <input id="cash-flow-batch-files" name="files[]" type="file" accept=".xlsx,.xls,.zip" multiple required>
                    </label>
                    @error('batch_files')<small class="cf-neg">{{ $message }}</small>@enderror
                    @error('files')<small class="cf-neg">{{ $message }}</small>@enderror
                    @error('files.*')<small class="cf-neg">{{ $message }}</small>@enderror
                    <small>Identical unchanged workbooks are automatically deduplicated by SHA-256 and cross-module Bank/BRS links refresh once at the end.</small>
                    <button class="button secondary">Run batch import (ZIP / multi-file)</button>
                </form>
            @else
                <p class="notice">An administrator can grant cash-flow import access.</p>
            @endcan
        </section>

        <section class="report-panel">
            <p class="eyebrow">ORACLE EBS R12.2 BULK FEEDS</p>
            <h2>Consolidated All-Jobs Feed &amp; Master Baselines</h2>
            <p class="muted">Eliminate running 120 individual job reports: import one flat Oracle export across all jobs, and update all Contract/Budget/Schedule baselines together.</p>

            @can('cash-flow.import')
                <form class="cf-upload" method="POST" action="{{ route('cash-flow.consolidated') }}" enctype="multipart/form-data">
                    @csrf
                    <label for="cash-flow-consolidated-file">1. Consolidated all-jobs cash flow (.csv / .xlsx / .xls)
                        <input id="cash-flow-consolidated-file" name="file" type="file" accept=".csv,.xlsx,.xls" required>
                    </label>
                    @error('consolidated_file')<small class="cf-neg">{{ $message }}</small>@enderror
                    <div class="template-links">
                        <a href="{{ route('cash-flow.template', ['kind' => 'consolidated', 'format' => 'csv']) }}">Sample CSV ↓</a>
                        <a href="{{ route('cash-flow.template', ['kind' => 'consolidated', 'format' => 'xlsx']) }}">Sample Excel ↓</a>
                    </div>
                    <button class="button primary">Import consolidated feed</button>
                </form>

                <hr class="cf-hr">

                <form class="cf-upload" method="POST" action="{{ route('cash-flow.baselines') }}" enctype="multipart/form-data">
                    @csrf
                    <label for="cash-flow-baseline-file">2. Master project baselines (.csv / .xlsx — Contracts, Budgets, Dates, % Progress, Claims)
                        <input id="cash-flow-baseline-file" name="file" type="file" accept=".csv,.xlsx,.xls" required>
                    </label>
                    @error('baseline_file')<small class="cf-neg">{{ $message }}</small>@enderror
                    <div class="template-links">
                        <a href="{{ route('cash-flow.template', ['kind' => 'baseline', 'format' => 'csv']) }}">Baseline CSV template ↓</a>
                        <a href="{{ route('cash-flow.template', ['kind' => 'baseline', 'format' => 'xlsx']) }}">Baseline Excel template ↓</a>
                    </div>
                    <button class="button secondary">Update all job baselines</button>
                </form>
            @endcan

            <p class="muted" style="margin-top:16px"><strong>Automated SFTP / Scheduler:</strong> Drop Oracle exports into <code>{{ config('bankfiles.cash_flow.inbox') }}</code> — <code>cash-flow:process-inbox</code> scans every 15 minutes automatically.</p>
        </section>
    </div>
    @vite(['resources/js/job-cash-flow-workspace.js', 'resources/js/job-cash-flow.js'])
</div>
</x-app-layout>
