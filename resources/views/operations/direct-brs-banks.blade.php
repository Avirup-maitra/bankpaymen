<x-app-layout>
<div class="payment-overview reconciliation-workspace">
    @if(!auth()->user()->canUseAdvancedBrs() || request()->boolean('simple'))
        @include('operations.brs-staff-banks')
    @else
    @include('operations.brs-admin-styles')
    <div class="brs-admin">
    @include('operations.brs-admin-overview')
    <section id="accounts" class="report-panel">
        <div class="bd-title">
            <h2>Bank accounts <span class="bd-meta">({{ number_format($banks->total()) }})</span></h2>
            @if($summary['stale_90_count'] ?? 0)
                <a class="bd-link" href="{{ route('brs.banks', ['status'=>'stale']) }}#accounts">{{ number_format($summary['stale_90_count']) }} ERP entries open for 90+ days →</a>
            @endif
        </div>
        <form class="bd-tools" method="GET" action="{{ route('brs.banks') }}#accounts">
            <label>Search accounts
                <input type="search" name="q" value="{{ $q }}" placeholder="Bank name, account number or month" maxlength="100">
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
                    <option value="review" @selected($status === 'review')>Pending approval</option>
                    <option value="warn"  @selected($status === 'warn')>Action Pending</option>
                    <option value="pending" @selected($status === 'pending')>Statement Ready</option>
                    <option value="ok" @selected($status === 'ok')>Up to Date</option>
                    <option value="muted" @selected($status === 'muted')>No BRS Yet</option>
                    <option value="stale" @selected($status === 'stale')>Open for 90+ days</option>
                </select>
            </label>
            <button type="submit" class="button primary">Apply</button>
            @if($q !== '' || $bankType !== 'ALL' || $status !== 'ALL')
                <a class="bd-link" href="{{ route('brs.banks') }}#accounts">Reset</a>
            @endif
        </form>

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
            <details class="brs-bank-accordion" @if($status === 'review' || $banks->total() === 1) open @endif>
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
                            <strong>{{ $bank['periods_approved'] }} approved · {{ $bank['periods_review'] }} in review</strong>
                            @if($bank['periods_pending_run'] > 0)
                                <small>{{ $bank['periods_pending_run'] }} pending run</small>
                            @else
                                <small>{{ $bank['erp_open'] }} ERP · {{ $bank['bank_open'] }} bank left</small>
                            @endif
                        </div>
                        @if($bank['latest_session'])
                            <a class="button secondary brs-btn-sm brs-sum-link" href="{{ route('brs.show', $bank['latest_session']) }}">Open latest</a>
                        @endif
                    </div>
                </summary>
                <div class="brs-bank-acc-body">
                    <div class="brs-bank-acc-top">
                        @if($bank['erp_total'] > 0)
                        <div class="brs-progress-wrap" style="margin:0;flex:1 1 320px">
                            <div class="brs-progress-meta">
                                <span><strong>{{ number_format($bank['erp_pct'], 2) }}% ERP matched</strong> ({{ number_format($bank['erp_matched']) }} / {{ number_format($bank['erp_total']) }} ERP entries)</span>
                                <span>Auto: {{ number_format($bank['erp_matched_auto']) }} · Manual: {{ number_format($bank['erp_matched_manual']) }}</span>
                            </div>
                            <div class="brs-progress-track">
                                <span class="brs-progress-auto" style="width: {{ min(100, $bank['erp_auto_pct']) }}%"></span>
                                <span class="brs-progress-manual" style="width: {{ min(max(0, 100 - $bank['erp_auto_pct']), $bank['erp_manual_pct']) }}%"></span>
                            </div>
                        </div>
                        @endif
                        @can('reconciliation.run')
                            <a class="button secondary brs-btn-sm" href="{{ route('brs.index', ['bank_type' => $bank['bank_type'], 'account_number' => $bank['account_number']]) }}#brs-upload-card">Upload or replace files</a>
                        @endcan
                    </div>

                    <details style="margin-bottom:12px">
                        <summary>Account totals</summary>
                    <div class="brs-bank-metrics">
                        <div class="brs-bank-stat"><span>ERP Matched</span><strong>{{ number_format($bank['erp_matched']) }}</strong><small>of {{ number_format($bank['erp_total']) }} in-period</small></div>
                        <div class="brs-bank-stat"><span>ERP Left</span><strong>{{ number_format($bank['erp_open']) }}</strong><small>pending match/action</small></div>
                        <div class="brs-bank-stat"><span>Bank Ops Left</span><strong>{{ number_format($bank['bank_open']) }}</strong><small>of {{ number_format($bank['bank_ops_total']) }} (SISO excl.)</small></div>
                        <div class="brs-bank-stat"><span>Periods run / Not started</span><strong>{{ $bank['periods_done'] }} / {{ $bank['periods_pending_run'] }}</strong><small>{{ $bank['periods_all_matched'] }} fully tallied</small></div>
                    </div>

                    </details>
                    @if(!empty($bank['periods']))
                    <div class="table-scroll">
                        <table class="enterprise-table brs-period-table">
                            <thead>
                                <tr>
                                    <th>Period</th>
                                    <th>ERP matched</th>
                                    <th>Open entries</th>
                                    <th>Status &amp; balance</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($bank['periods'] as $per)
                                    @continue($status === 'review' && $per['close_status'] !== 'REVIEW')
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
                                            <details class="bd-period">
                                                <summary>Run #{{ $per['session']->id }} · {{ $per['run_by_name'] ?? 'System' }}</summary>
                                                <small>({{ $per['runs_count'] }} run{{ $per['runs_count'] === 1 ? '' : 's' }}) · {{ $per['close_status'] }}@if($perActor) · By {{ $perActor }}@endif · {{ $perTime }}</small>
                                            </details>
                                        @else
                                            <small>Statement #{{ $per['statement']->id }} uploaded · ERP book needed</small>
                                        @endif
                                    </td>
                                    <td data-title="ERP matched" class="no-wrap">
                                        @if($per['has_session'])
                                            <strong>{{ number_format($per['erp_pct'], 1) }}%</strong>
                                            <div class="brs-mini-bar"><span style="width:{{ min(100, $per['erp_pct']) }}%"></span></div>
                                            <small>{{ number_format($per['erp_matched']) }} / {{ number_format($per['erp_total']) }} ERP</small>
                                        @else
                                            <span class="muted">Not started</span>
                                            <small>{{ number_format($per['statement']->row_count) }} bank row(s)</small>
                                        @endif
                                    </td>
                                    <td data-title="Open entries" class="no-wrap">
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
                                                @if($per['is_math_balanced'])Balanced @elseif($per['adj_diff'] !== null)Diff ₹{{ \App\Support\Money::format($per['adj_diff']) }} @else Check balances @endif
                                                @if($per['balance_breaks_count'] > 0) · <span class="bd-break">{{ $per['balance_breaks_count'] }} balance break(s)</span> @endif
                                            </small>
                                        @endif
                                    </td>
                                    <td>
                                        <div class="brs-row-actions">
                                            @if($per['has_session'])
                                                <a class="button primary brs-btn-sm" href="{{ route('brs.show', $per['close_status'] === 'REVIEW' ? [$per['session'], 'tab' => 'manual_match'] : $per['session']) }}">{{ $per['close_status'] === 'REVIEW' ? 'Review' : 'Open' }}</a>
                                                <details class="bd-more">
                                                    <summary aria-label="More actions for {{ $per['month_label'] }} · {{ $bank['account_number'] }}">More</summary>
                                                    <a class="bd-link" href="{{ route('brs.show', [$per['session'], 'tab'=>'manual_match']) }}#brs-guide-start">Reconciliation guide</a>
                                                    @can('reconciliation.export')
                                                        <a class="bd-link" target="_blank" rel="noopener" href="{{ route('brs.print', [$per['session'], 'tab' => 'sheet']) }}">BRS Sheet</a>
                                                        <a class="bd-link" target="_blank" rel="noopener" href="{{ route('brs.print', [$per['session'], 'tab' => 'pack']) }}">{{ $per['is_complete'] ? 'Approved report' : 'Draft report' }}</a>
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
                                                </details>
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
    @endif
</div>
</x-app-layout>
