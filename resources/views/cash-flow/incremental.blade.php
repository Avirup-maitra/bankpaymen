<x-app-layout>
@push('styles')<link rel="stylesheet" href="{{ asset('css/job-cash-flow.css') }}?v={{ filemtime(public_path('css/job-cash-flow.css')) }}">@endpush
<div class="payment-overview cash-flow-workspace">
    <div class="overview-heading">
        <div>
            <p class="eyebrow">INCREMENTAL ERP SYNC</p>
            <h1>Incremental Job Cash Flow &amp; Priority Refresh</h1>
            <p class="muted">Apply idempotent 1–3 day ERP delta extracts without duplicating historical lines, prioritize daily sync across active or at-risk jobs, and trigger scheduled Oracle EBS R12.2 pulls.</p>
        </div>
        <div class="cf-actions">
            <a class="button secondary" href="{{ route('cash-flow.index') }}">← Job cash flow</a>
            <a class="button secondary" href="{{ route('cash-flow.sbu.index') }}">Job &amp; SBU Master</a>
            @can('cash-flow.import')
                <form method="POST" action="{{ route('cash-flow.incremental.recompute') }}">
                    @csrf
                    <button type="submit" class="button secondary">Recalculate priority tiers</button>
                </form>
                <form method="POST" action="{{ route('cash-flow.incremental.sync-now') }}">
                    @csrf
                    <button type="submit" class="button primary">{{ $oracleConfigured ? 'Pull Oracle REST deltas now' : 'Run incremental inbox & queue sync' }}</button>
                </form>
            @endcan
        </div>
    </div>

    @include('operations.messages')

    @if($errors->has('delta_file'))
        <div class="notice cf-warning" role="alert">
            <strong>Delta import could not be completed:</strong>
            {{ $errors->first('delta_file') }}
        </div>
    @endif

    <div class="cf-kpis">
        <div class="metric cf-metric cf-expense">
            <span>High priority · Daily sync</span>
            <strong>{{ number_format($tierCounts['high'] ?? 0) }}</strong>
            <small>Recent 14d bank activity, loss/overrun, or aging jobs</small>
        </div>
        <div class="metric cf-metric cf-collections">
            <span>Normal · Weekly refresh</span>
            <strong>{{ number_format($tierCounts['normal'] ?? 0) }}</strong>
            <small>Ongoing funded jobs refreshed every 7 days</small>
        </div>
        <div class="metric cf-metric cf-transfers">
            <span>Dormant · Closed / idle</span>
            <strong>{{ number_format($tierCounts['dormant'] ?? 0) }}</strong>
            <small>Completed or 120+ days inactive (skip daily dump)</small>
        </div>
        <div class="metric cf-metric cf-balance">
            <span>Daily extract workload reduction</span>
            <strong>{{ number_format($reductionPct, 1) }}%</strong>
            <small>{{ number_format(($tierCounts['normal'] ?? 0) + ($tierCounts['dormant'] ?? 0)) }} of {{ number_format($totalStates) }} jobs offloaded from daily ERP runs</small>
        </div>
        <div class="metric cf-metric cf-net">
            <span>Oracle R12.2 REST bridge</span>
            <strong>{{ $oracleConfigured ? 'Configured' : 'Inbox / Drop Mode' }}</strong>
            <small>{{ $oracleConfigured ? 'ORACLE_CASH_FLOW_ENDPOINT active (01:30 daily cron)' : 'Set ORACLE_CASH_FLOW_ENDPOINT or drop delta files in inbox' }}</small>
        </div>
    </div>

    <div class="cf-exec-grid">
        <section class="report-panel">
            <div class="panel-heading">
                <div>
                    <h2>1. Upload Incremental Delta CSV / XLSX</h2>
                    <p class="muted">Upload only new/modified cash flow lines from the last 1–3 days. Duplicate <code>erp_line_id</code> rows or overlapping fingerprint multisets are automatically skipped so totals never double-count.</p>
                </div>
            </div>

            <p class="muted cf-subnote">
                Required columns: <code>job_code, section, invoice_number, invoice_date, party_name, invoice_amount, cheque_number, zone_bank_code, cash_date, amount</code><br>
                Optional columns: <code>erp_line_id, job_name, sbu, opening_balance, watermark_cursor</code>
            </p>

            @can('cash-flow.import')
                <form method="POST" action="{{ route('cash-flow.incremental.delta') }}" enctype="multipart/form-data" class="cf-inline-form">
                    @csrf
                    <label class="cf-file-field">
                        Incremental delta file (.csv, .xlsx, .xls)
                        <input type="file" name="file" accept=".csv,.txt,.xlsx,.xls" required>
                    </label>
                    <button type="submit" class="button primary">Merge incremental deltas</button>
                </form>
            @else
                <p class="muted">You have read-only access to incremental sync telemetry.</p>
            @endcan

            <div class="template-links">
                <a href="{{ route('cash-flow.template', ['kind' => 'delta', 'format' => 'csv']) }}">Delta template (CSV) ↓</a>
                <a href="{{ route('cash-flow.template', ['kind' => 'delta', 'format' => 'xlsx']) }}">Delta template (XLSX) ↓</a>
            </div>
        </section>

        <section class="report-panel">
            <div class="panel-heading">
                <div>
                    <h2>2. Oracle EBS R12.2 Nightly Parameter Feed</h2>
                    <p class="muted">Export the exact <code>high</code> priority job codes for Oracle Concurrent Request scheduling, or pull deltas directly via REST / SFTP inbox.</p>
                </div>
            </div>
            <ul class="muted cf-list-compact">
                <li><strong>Daily at 01:30:</strong> Laravel scheduler runs <code>cash-flow:sync-incremental</code> to ingest delta CSVs and query <code>ORACLE_CASH_FLOW_ENDPOINT</code>.</li>
                <li><strong>Every 15 minutes:</strong> <code>cash-flow:process-inbox</code> scans <code>{{ config('bankfiles.cash_flow.inbox', 'app/cash_flow/inbox') }}</code> and auto-routes delta CSVs before full snapshots.</li>
                <li><strong>Cross-module propagation:</strong> Merged delta lines automatically trigger bank &amp; Auto-BRS cheque linking for affected jobs.</li>
            </ul>
            @can('cash-flow.export')
                <div class="cf-actions">
                    <a class="button secondary" href="{{ route('cash-flow.incremental.priorities', ['tier' => 'high']) }}">Export High-Priority Jobs CSV ↓</a>
                    <a class="button secondary" href="{{ route('cash-flow.incremental.priorities', ['tier' => 'all']) }}">Export All Sync Watermarks CSV ↓</a>
                </div>
            @endcan
        </section>
    </div>

    @if(!empty($pipelineHealth))
        <section class="report-panel">
            <div class="panel-heading">
                <div>
                    <h2>Unattended Inbox &amp; Quarantine Health</h2>
                    <p class="muted">Live folder check across automated SFTP / scheduled pipelines (<code>cash-flow:process-inbox</code>, <code>bank:process-files</code>, <code>statements:process-inbox</code>).</p>
                </div>
                <span class="status-badge {{ ($pipelineHealth['total_rejected'] ?? 0) > 0 ? 'status-danger' : 'status-success' }}">
                    {{ ($pipelineHealth['total_rejected'] ?? 0) > 0 ? ($pipelineHealth['total_rejected'].' Rejected File(s) Need Attention') : 'All Automated Inboxes Healthy' }}
                </span>
            </div>
            <div class="cf-exec-kpis cf-exec-kpis-6">
                @foreach($pipelineHealth['channels'] as $ch)
                    <div class="cf-exec-card">
                        <span>{{ $ch['label'] }}</span>
                        <strong>{{ number_format($ch['pending_count']) }} queued · <span class="{{ $ch['rejected_count'] > 0 ? 'cf-neg' : 'cf-pos' }}">{{ number_format($ch['rejected_count']) }} rejected</span></strong>
                        <small>{{ $ch['inbox_path'] }}</small>
                    </div>
                @endforeach
            </div>
            @if(!empty($pipelineHealth['recent_errors']))
                <div class="table-scroll">
                    <table class="enterprise-table">
                        <thead>
                            <tr>
                                <th>Pipeline</th>
                                <th>Rejected File</th>
                                <th>Quarantined At</th>
                                <th>Failure Reason (from .error.txt)</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($pipelineHealth['recent_errors'] as $err)
                                <tr>
                                    <td><strong>{{ $err['channel'] }}</strong></td>
                                    <td><code>{{ $err['filename'] }}</code></td>
                                    <td class="no-wrap">{{ $err['modified_at'] }}</td>
                                    <td>{{ $err['message'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @endif

    <section class="report-panel">
        <div class="panel-heading">
            <div>
                <h2>Job Sync Watermarks &amp; Priority Schedule</h2>
                <p class="muted">{{ number_format($totalStates) }} tracked jobs ranked for Oracle extract prioritization.</p>
            </div>
            <div class="cf-actions">
                <form method="GET" action="{{ route('cash-flow.incremental.index') }}" class="cf-inline">
                    @if($activeTier !== 'all')<input type="hidden" name="tier" value="{{ $activeTier }}">@endif
                    <label for="inc-job-q" class="sr-only">Search job code, SBU, location or reason</label>
                    <input id="inc-job-q" name="q" value="{{ $searchQ ?? '' }}" placeholder="Search job, SBU or reason…" maxlength="100">
                    <button class="button secondary" type="submit">Filter</button>
                </form>
                @foreach(['all' => 'All (' . $totalStates . ')', 'high' => 'High (' . ($tierCounts['high'] ?? 0) . ')', 'normal' => 'Normal (' . ($tierCounts['normal'] ?? 0) . ')', 'dormant' => 'Dormant (' . ($tierCounts['dormant'] ?? 0) . ')'] as $tierKey => $tierLabel)
                    <a class="button {{ $activeTier === $tierKey ? 'primary' : 'secondary' }}" href="{{ route('cash-flow.incremental.index', array_filter(['tier' => $tierKey, 'q' => ($searchQ ?? '') !== '' ? $searchQ : null])) }}">{{ $tierLabel }}</a>
                @endforeach
            </div>
        </div>

        <div class="table-scroll">
            <table class="enterprise-table">
                <thead>
                    <tr>
                        <th>Job Code</th>
                        <th>Job / SBU</th>
                        <th>Priority Tier</th>
                        <th>Priority Reason</th>
                        <th>Last Watermark Date</th>
                        <th>Last Synced</th>
                        <th>Delta Lines Applied</th>
                        <th>Sync Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($states as $state)
                        @php
                            $sbuEntry = $sbuMap[$state->job_code] ?? null;
                            $tierTone = match($state->priority_tier) {
                                'high' => 'status-danger',
                                'normal' => 'status-info',
                                default => 'status-muted',
                            };
                        @endphp
                        <tr>
                            <td>
                                <a class="text-link" href="{{ route('cash-flow.job', $state->job_code) }}"><strong>{{ $state->job_code }}</strong></a>
                            </td>
                            <td>
                                <div>{{ $sbuEntry?->job_name ?: 'Master job record' }}</div>
                                @if($sbuEntry?->sbu_name)
                                    <small class="muted">{{ $sbuEntry->sbu_name }} @if($sbuEntry->location) · {{ $sbuEntry->location }} @endif</small>
                                @endif
                            </td>
                            <td>
                                <span class="status-badge {{ $tierTone }}">{{ ucfirst($state->priority_tier) }}</span>
                            </td>
                            <td>{{ $state->priority_reason ?: 'Baseline schedule' }}</td>
                            <td>{{ $state->last_delta_date ? $state->last_delta_date->format('d M Y') : '—' }}</td>
                            <td>{{ $state->last_synced_at ? $state->last_synced_at->format('d M Y H:i') : 'Pending' }}</td>
                            <td class="num">{{ number_format($state->delta_lines_applied) }}</td>
                            <td>
                                <span class="status-badge {{ $state->sync_status === 'failed' ? 'status-danger' : 'status-success' }}">{{ ucfirst($state->sync_status) }}</span>
                                @if($state->last_error)
                                    <small>{{ \Illuminate\Support\Str::limit($state->last_error, 80) }}</small>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty-results">No job sync states indexed yet. Click <strong>Recalculate priority tiers</strong> or upload an incremental delta CSV.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($states->hasPages())
            <div class="pagination-bar">
                {{ $states->links() }}
            </div>
        @endif
    </section>

    <section class="report-panel">
        <div class="panel-heading">
            <div>
                <h2>Recent Incremental Sync Runs</h2>
                <p class="muted">Audit trail of merged delta lines, deduplicated overlaps, and Oracle REST / inbox batches.</p>
            </div>
        </div>
        <div class="table-scroll">
            <table class="enterprise-table">
                <thead>
                    <tr>
                        <th>Timestamp</th>
                        <th>Channel</th>
                        <th>Source</th>
                        <th class="num">Jobs Updated</th>
                        <th class="num">Lines Inserted</th>
                        <th class="num">Duplicates Skipped</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($logs as $log)
                        <tr>
                            <td>{{ ($log->finished_at ?: $log->created_at)?->format('d M Y H:i') }}</td>
                            <td><code>{{ $log->source_type }}</code></td>
                            <td>{{ $log->source_name ?: '—' }}</td>
                            <td class="num">{{ number_format($log->jobs_updated) }}</td>
                            <td class="num">{{ number_format($log->rows_inserted) }}</td>
                            <td class="num">{{ number_format($log->rows_skipped_duplicate) }}</td>
                            <td>
                                <span class="status-badge {{ $log->status === 'failed' ? 'status-danger' : 'status-success' }}">{{ ucfirst($log->status) }}</span>
                                @if($log->error_message)
                                    <small>{{ \Illuminate\Support\Str::limit($log->error_message, 90) }}</small>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty-results">No incremental delta batches logged yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
</x-app-layout>
