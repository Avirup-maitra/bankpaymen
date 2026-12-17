<x-app-layout>
<div class="payment-overview reconciliation-workspace">
    <div class="overview-heading">
        <div>
            <p class="eyebrow">BANK RECONCILIATION DASHBOARD</p>
            <h1>BRS Status by Bank Account</h1>
            <p class="muted">Track every bank account across all months — see which BRS runs are done, how much is matched, how much is left, and launch rechecks fast.</p>
        </div>
        <div class="template-links">
            @can('reconciliation.run')
                <a class="button primary" href="{{ route('brs.index') }}#brs-upload-card">Upload / Recheck Files</a>
            @endcan
        </div>
    </div>
    @include('operations.messages')
    <nav class="statement-tabs" aria-label="Reconciliation workflows">
        <a href="{{ route('brs.index') }}">Two-Book BRS (ERP ↔ Statement)</a>
        <a href="{{ route('reconciliation.index') }}">Bank Account Master &amp; H2H</a>
        <a href="{{ route('statements.index') }}">Bank statements &amp; invoices</a>
        <a class="active" aria-current="page" href="{{ route('brs.banks') }}">Bank Dashboard</a>
    </nav>

    <div class="kpi-grid statement-kpis reconciliation-summary brs-dash-kpis">
        <div class="metric">
            <span>Banks Tracked</span>
            <strong>{{ number_format($summary['banks_total']) }}</strong>
            <small>ICICI: {{ $summary['icici_count'] }} · SBI: {{ $summary['sbi_count'] }}</small>
        </div>
        <div class="metric">
            <span>BRS Periods Done</span>
            <strong>{{ number_format($summary['periods_done']) }}</strong>
            <small>{{ number_format($summary['periods_all_matched']) }} fully matched · {{ number_format($summary['periods_pending_run']) }} awaiting run</small>
        </div>
        <div class="metric">
            <span>Overall ERP Done</span>
            <strong>{{ number_format($summary['erp_pct'], 1) }}%</strong>
            <small>{{ number_format($summary['erp_matched']) }} of {{ number_format($summary['erp_total']) }} entries reconciled</small>
        </div>
        <div class="metric">
            <span>Left to Reconcile</span>
            <strong>{{ number_format($summary['erp_open']) }} ERP</strong>
            <small>{{ number_format($summary['bank_open']) }} operational bank line(s) open @if(($summary['stale_90_count'] ?? 0) > 0) · <strong>{{ number_format($summary['stale_90_count']) }} stale (90+d)</strong> @endif</small>
        </div>
    </div>

    <section class="report-panel">
        <div class="panel-heading" style="margin-bottom:6px">
            <div>
                <h2>All Bank Accounts</h2>
                <p class="muted" style="margin:0">Search by bank name, account number, or month. Click any bank row to expand its month-by-month BRS status.</p>
            </div>
            <span class="muted no-wrap">Showing {{ $banks->count() }} of {{ number_format($banks->total()) }}@if($banks->total() !== $totalBanksUnfiltered) (filtered from {{ number_format($totalBanksUnfiltered) }})@endif</span>
        </div>

        <form class="statement-filters" method="GET" action="{{ route('brs.banks') }}">
            <label>Search Bank / Account / Month
                <input type="search" name="q" value="{{ $q }}" placeholder="e.g. CC A/C-104, 000651000129, SBI, April 2026..." maxlength="100">
            </label>
            <label>Bank
                <select name="bank_type">
                    <option value="ALL" @selected($bankType === 'ALL')>All banks</option>
                    <option value="ICICI" @selected($bankType === 'ICICI')>ICICI</option>
                    <option value="SBI" @selected($bankType === 'SBI')>SBI</option>
                </select>
            </label>
            <label>Status
                <select name="status">
                    <option value="ALL" @selected($status === 'ALL')>All statuses</option>
                    <option value="warn" @selected($status === 'warn')>Action Pending</option>
                    <option value="pending" @selected($status === 'pending')>Statement Ready</option>
                    <option value="ok" @selected($status === 'ok')>Up to Date</option>
                    <option value="muted" @selected($status === 'muted')>No BRS Yet</option>
                    <option value="stale" @selected($status === 'stale')>Has Stale Items (90+d)</option>
                </select>
            </label>
            <button type="submit" class="button primary">Filter</button>
            @if($q !== '' || $bankType !== 'ALL' || $status !== 'ALL')
                <a class="text-link" href="{{ route('brs.banks') }}">Reset</a>
            @endif
        </form>

        @php $sc = $summary['status_counts'] ?? ['warn'=>0,'pending'=>0,'ok'=>0,'muted'=>0,'stale'=>0]; @endphp
        <div class="brs-chip-bar" role="group" aria-label="Quick status filters">
            <a class="brs-filter-chip{{ $status === 'ALL' ? ' is-active' : '' }}" href="{{ route('brs.banks', array_filter(['q'=>$q,'bank_type'=>$bankType !== 'ALL' ? $bankType : null])) }}">All ({{ $summary['banks_total'] }})</a>
            <a class="brs-filter-chip{{ $status === 'warn' ? ' is-active' : '' }}" href="{{ route('brs.banks', array_filter(['q'=>$q,'bank_type'=>$bankType !== 'ALL' ? $bankType : null,'status'=>'warn'])) }}">Action Pending ({{ $sc['warn'] ?? 0 }})</a>
            <a class="brs-filter-chip{{ $status === 'pending' ? ' is-active' : '' }}" href="{{ route('brs.banks', array_filter(['q'=>$q,'bank_type'=>$bankType !== 'ALL' ? $bankType : null,'status'=>'pending'])) }}">Statement Ready ({{ $sc['pending'] ?? 0 }})</a>
            <a class="brs-filter-chip{{ $status === 'ok' ? ' is-active' : '' }}" href="{{ route('brs.banks', array_filter(['q'=>$q,'bank_type'=>$bankType !== 'ALL' ? $bankType : null,'status'=>'ok'])) }}">Up to Date ({{ $sc['ok'] ?? 0 }})</a>
            <a class="brs-filter-chip{{ $status === 'stale' ? ' is-active' : '' }}" href="{{ route('brs.banks', array_filter(['q'=>$q,'bank_type'=>$bankType !== 'ALL' ? $bankType : null,'status'=>'stale'])) }}">Stale 90+d ({{ $sc['stale'] ?? 0 }})</a>
        </div>

        @if($banks->count() > 0)
        <div class="brs-bank-list">
            @foreach($banks as $bank)
            @php
                $badgeClass = match($bank['headline_tone']) {
                    'ok' => 'status-matched',
                    'warn' => 'brs-badge-warn',
                    'pending' => 'brs-badge-pending',
                    default => 'brs-badge-muted',
                };
            @endphp
            <details class="brs-bank-accordion" @if($autoExpand) open @endif>
                <summary>
                    <div class="brs-bank-sum-left">
                        <span class="brs-bank-type{{ $bank['bank_type'] === 'SBI' ? ' is-sbi' : '' }}">{{ $bank['bank_type'] }}</span>
                        <div class="brs-bank-sum-name">
                            <strong>{{ $bank['erp_bank_name'] }}</strong>
                            <span class="account-number">{{ $bank['account_number'] ?: 'Unmapped' }}</span>
                        </div>
                        <span class="status-badge {{ $badgeClass }}">{{ $bank['headline_status'] }}</span>
                        @if(($bank['stale_90_count'] ?? 0) > 0)
                            <span class="status-badge brs-badge-critical" title="Unreconciled ERP items older than 90 days">{{ $bank['stale_90_count'] }} stale 90+d</span>
                        @endif
                    </div>
                    <div class="brs-bank-sum-right">
                        <div class="brs-bank-sum-prog">
                            <span class="brs-bank-sum-pct">{{ $bank['erp_total'] > 0 ? number_format($bank['erp_pct'], 1).'%' : '—' }}</span>
                            <div class="brs-mini-bar" style="min-width:84px;margin:2px 0 0"><span style="width:{{ min(100, $bank['erp_pct']) }}%"></span></div>
                        </div>
                        <div class="brs-bank-sum-meta">
                            <strong>{{ $bank['periods_done'] }} done</strong>
                            @if($bank['periods_pending_run'] > 0)
                                <small>{{ $bank['periods_pending_run'] }} pending run</small>
                            @else
                                <small>{{ $bank['erp_open'] }} ERP · {{ $bank['bank_open'] }} bank left</small>
                            @endif
                        </div>
                        @if($bank['latest_session'])
                            <a class="button secondary brs-btn-sm brs-sum-link" href="{{ route('brs.show', $bank['latest_session']) }}">Open Latest</a>
                        @endif
                    </div>
                </summary>
                <div class="brs-bank-acc-body">
                    <div class="brs-bank-acc-top">
                        @if($bank['erp_total'] > 0)
                        <div class="brs-progress-wrap" style="margin:0;flex:1 1 320px">
                            <div class="brs-progress-meta">
                                <span><strong>{{ number_format($bank['erp_pct'], 2) }}% done</strong> ({{ number_format($bank['erp_matched']) }} / {{ number_format($bank['erp_total']) }} ERP entries)</span>
                                <span>Auto: {{ number_format($bank['erp_matched_auto']) }} · Manual: {{ number_format($bank['erp_matched_manual']) }}</span>
                            </div>
                            <div class="brs-progress-track">
                                <span class="brs-progress-auto" style="width: {{ min(100, $bank['erp_auto_pct']) }}%"></span>
                                <span class="brs-progress-manual" style="width: {{ min(max(0, 100 - $bank['erp_auto_pct']), $bank['erp_manual_pct']) }}%"></span>
                            </div>
                        </div>
                        @endif
                        @can('reconciliation.run')
                            <a class="button secondary brs-btn-sm" href="{{ route('brs.index', ['bank_type' => $bank['bank_type'], 'account_number' => $bank['account_number']]) }}#brs-upload-card">Upload / Replace Files</a>
                        @endcan
                    </div>

                    <div class="brs-bank-metrics">
                        <div class="brs-bank-stat"><span>ERP Matched</span><strong>{{ number_format($bank['erp_matched']) }}</strong><small>of {{ number_format($bank['erp_total']) }} in-period</small></div>
                        <div class="brs-bank-stat"><span>ERP Left</span><strong>{{ number_format($bank['erp_open']) }}</strong><small>pending match/action</small></div>
                        <div class="brs-bank-stat"><span>Bank Ops Left</span><strong>{{ number_format($bank['bank_open']) }}</strong><small>of {{ number_format($bank['bank_ops_total']) }} (SISO excl.)</small></div>
                        <div class="brs-bank-stat"><span>Periods Done / Pending</span><strong>{{ $bank['periods_done'] }} / {{ $bank['periods_pending_run'] }}</strong><small>{{ $bank['periods_all_matched'] }} fully tallied</small></div>
                    </div>

                    @if(!empty($bank['periods']))
                    <div class="table-scroll">
                        <table class="enterprise-table brs-period-table">
                            <thead>
                                <tr>
                                    <th>Period</th>
                                    <th>Done (%)</th>
                                    <th>Left to Match</th>
                                    <th>Status &amp; Proof</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($bank['periods'] as $per)
                                @php
                                    $pBadge = match($per['status_tone']) {
                                        'ok' => 'status-matched',
                                        'warn' => 'brs-badge-warn',
                                        'critical' => 'brs-badge-critical',
                                        default => 'brs-badge-pending',
                                    };
                                @endphp
                                <tr>
                                    <td>
                                        <strong>{{ $per['month_label'] }}</strong>
                                        @if($per['has_session'])
                                            @php
                                                $perActor = !empty($per['run_by_name'])
                                                    ? $per['run_by_name'].(!empty($per['run_by_id']) ? ' (#'.$per['run_by_id'].(!empty($per['run_by_emp']) ? ' · '.$per['run_by_emp'] : '').')' : '')
                                                    : null;
                                                $perTime = ($per['session']->completed_at ?? $per['session']->created_at)->timezone('Asia/Kolkata')->format('d M Y, H:i').' IST';
                                            @endphp
                                            <small>Run #{{ $per['session']->id }} ({{ $per['runs_count'] }} run{{ $per['runs_count'] === 1 ? '' : 's' }}) · {{ $per['close_status'] }}@if($perActor) · By {{ $perActor }}@endif · {{ $perTime }}</small>
                                        @else
                                            <small>Statement #{{ $per['statement']->id }} uploaded · ERP book needed</small>
                                        @endif
                                    </td>
                                    <td class="no-wrap" style="min-width:140px">
                                        @if($per['has_session'])
                                            <strong>{{ number_format($per['erp_pct'], 1) }}%</strong>
                                            <div class="brs-mini-bar"><span style="width:{{ min(100, $per['erp_pct']) }}%"></span></div>
                                            <small>{{ number_format($per['erp_matched']) }} / {{ number_format($per['erp_total']) }} ERP</small>
                                        @else
                                            <span class="muted">Not started</span>
                                            <small>{{ number_format($per['statement']->row_count) }} bank row(s)</small>
                                        @endif
                                    </td>
                                    <td class="no-wrap">
                                        @if($per['has_session'])
                                            <strong>{{ number_format($per['erp_open']) }} ERP</strong>
                                            <small>{{ number_format($per['bank_open']) }} Bank ops</small>
                                        @else
                                            <span class="muted">Awaiting ERP file</span>
                                        @endif
                                    </td>
                                    <td>
                                        <span class="status-badge {{ $pBadge }}">{{ $per['status_label'] }}</span>
                                        @if($per['has_session'])
                                            <small>
                                                @if($per['is_math_balanced'])₹0.00 adj diff @elseif($per['adj_diff'] !== null)Diff ₹{{ \App\Support\Money::format($per['adj_diff']) }} @else Check balances @endif
                                                @if($per['balance_breaks_count'] > 0) · {{ $per['balance_breaks_count'] }} break(s) @endif
                                            </small>
                                        @endif
                                    </td>
                                    <td>
                                        <div class="brs-row-actions">
                                            @if($per['has_session'])
                                                <a class="button primary brs-btn-sm" href="{{ route('brs.show', $per['session']) }}">Open</a>
                                                @can('reconciliation.export')
                                                    <a class="button secondary brs-btn-sm" target="_blank" rel="noopener" href="{{ route('brs.print', [$per['session'], 'tab' => 'sheet']) }}">BRS Sheet</a>
                                                    <a class="button secondary brs-btn-sm" target="_blank" rel="noopener" href="{{ route('brs.print', [$per['session'], 'tab' => 'pack']) }}">Final Pack</a>
                                                @endcan
                                                @can('reconciliation.run')
                                                    <form method="POST" action="{{ route('brs.run') }}" style="display:inline;margin:0">
                                                        @csrf
                                                        <input type="hidden" name="erp_cash_book_id" value="{{ $per['session']->erp_cash_book_id }}">
                                                        <input type="hidden" name="bank_statement_id" value="{{ $per['session']->bank_statement_id }}">
                                                        <input type="hidden" name="date_tolerance" value="{{ $per['session']->date_tolerance }}">
                                                        <input type="hidden" name="period_from" value="{{ $per['period_from'] }}">
                                                        <input type="hidden" name="period_to" value="{{ $per['period_to'] }}">
                                                        <button type="submit" class="button secondary brs-btn-sm">Recheck</button>
                                                    </form>
                                                @endcan
                                            @else
                                                @can('reconciliation.run')
                                                    <a class="button primary brs-btn-sm" href="{{ route('brs.index', ['bank_type' => $bank['bank_type'], 'account_number' => $bank['account_number'], 'period_from' => $per['period_from'], 'period_to' => $per['period_to']]) }}#brs-upload-card">Upload ERP &amp; Run</a>
                                                @endcan
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @else
                    <p class="muted" style="margin:0;">No BRS uploaded yet for this bank account. Upload the ERP Cash Book and Bank Statement in Two-Book BRS to start.</p>
                    @endif
                </div>
            </details>
            @endforeach
        </div>
        <div class="pagination-bar">{{ $banks->links() }}</div>
        @else
            <p class="empty-results">No bank accounts match your search or filter. <a class="text-link" style="display:inline;margin:0" href="{{ route('brs.banks') }}">Show all banks</a></p>
        @endif
    </section>
</div>
</x-app-layout>
