<x-app-layout>
<div class="payment-overview reconciliation-workspace{{ $tab === 'manual_match' ? ' brs-manual-wide' : '' }}">
    @include('operations.messages')
    @php
        $isManualMaker = config('bankfiles.brs_require_maker_checker', false)
            && (int) ($session->summary['maker_id'] ?? $session->user_id) === (int) auth()->id();
        $canEditManual = !$isManualMaker && auth()->user()->can('reconciliation.approve');
        $canConfirm = !$isAutomatic && ($session->summary['engine_version'] ?? 0) >= 4
            && !empty($session->summary['maker_id']) && (int)$session->summary['maker_id'] !== (int)auth()->id();
        $canSelectManual = !$approvalSourceStale && empty($guide['blocked']) && ($canEditManual || ($isManualMaker && auth()->user()->can('reconciliation.run')))
            && in_array($session->close_status ?: 'OPEN', ['OPEN', 'REVIEW'], true);
        $reviewToken = $canConfirm ? app(\App\Services\BrsApprovalEvidence::class)->token($session) : null;
        $proofTotals = $session->summary['unresolved_totals'] ?? [
            'erp_dr' => $session->unpresented_erp_dr_amount, 'erp_cr' => $session->uncredited_erp_cr_amount,
            'bank_dr' => $session->unbooked_bank_dr_amount, 'bank_cr' => $session->unbooked_bank_cr_amount,
        ];
        $sourceIssues = $execSummary['source_issues'] ?? \App\Services\BrsSessionSummaryService::buildSourceIssues($session->summary ?? []);
        $hasCriticalIssue = collect($sourceIssues['items'])->contains(fn ($item) => ($item['severity'] ?? 'warn') === 'critical');
        $metaNotes = [];
        if ($newerSession) {
            $metaNotes[] = 'newer';
        }
        if (!$isAutomatic && ($session->summary['engine_version'] ?? 0) < 4) {
            $metaNotes[] = 'legacy_engine';
        } elseif (!$isAutomatic && !$canConfirm) {
            $metaNotes[] = 'maker_checker';
        }
        $ovData = is_array($session->summary['overlap_warnings'] ?? null) ? $session->summary['overlap_warnings'] : [];
        $ovStmts = is_array($ovData['overlapping_statements'] ?? null) ? $ovData['overlapping_statements'] : [];
        $breaksList = is_array($session->summary['balance_breaks'] ?? null) ? $session->summary['balance_breaks'] : [];
        $bounceCount = (int) ($session->summary['bounce_count'] ?? 0);
        $closeStatus = $session->close_status ?: 'OPEN';
        $openClosePanel = $bounceCount > 0 || $closeStatus !== 'OPEN';
        $finished = \App\Services\BrsReviewPack::closed($session);
        $retryBatch = !old('staff_pair') && old('manual_form') === 'batch';
        $showPair = !$retryBatch && old('manual_form') !== 'single' && !$advanced && !$approvalSourceStale && $isManualMaker && $canSelectManual
            && !$reviewPack['current'] && count($batchSuggestions) && !session('restored_selections')
            && !request()->hasAny(['erp_q','bank_q','dir','erp_page','stmt_page','include_saved']);
    @endphp
    @if($tab === 'manual_match')
        @if(session('refresh_counts'))
            <div class="notice" style="background:#fffbef;color:#683807" role="status">
                Matched ERP entries before refresh <strong>{{ session('refresh_counts.before') }}</strong> · After refresh <strong>{{ session('refresh_counts.after') }}</strong>
                @if(session('refresh_skipped'))
                    <p>These ERP rows were left unticked after the new checks.</p>
                    <ul>
                        @foreach(session('refresh_skipped') as $skipped)
                            <li>Row {{ $skipped['row'] }} · {{ $skipped['reason'] }}</li>
                        @endforeach
                    </ul>
                @endif
            </div>
        @endif
        @include($advanced ? 'operations.brs-work-summary' : 'operations.brs-staff-summary')
        @if($approvalSourceStale)
            @include('operations.brs-refresh-work')
        @elseif($advanced || $finished || $reviewPack['current'])
            @include('operations.brs-review-actions')
        @endif
        @if($advanced)
            <details class="report-panel" style="padding:12px 16px">
                <summary style="cursor:pointer;font-weight:600">Advanced details, files and exports</summary>
        @endif
    @endif
    @if($advanced)
    <div class="overview-heading">
        <div>
            <div class="brs-eyebrow-row">
                <p class="eyebrow">TWO-BOOK BRS DISCREPANCY REPORT</p>
                @if($isAutomatic)
                    <span class="brs-status-pill" title="Qualifying transactions are finalized automatically; only exceptions require action.">Auto-BRS Complete</span>
                @endif
            </div>
            <h1>{{ $session->cashBook->erp_bank_name }} <span class="account-number">{{ $session->statement->account_number }}</span></h1>
            <p class="muted">ERP Book: <strong>{{ $session->cashBook->original_filename }}</strong> ↔ Bank Statement: <strong>{{ $session->statement->original_filename }}</strong> (±{{ $session->date_tolerance }}d primary window @if($isAutomatic); uniquely supported delayed clearings up to 15d @endif)</p>
            @if(!empty($makerUser))
                @php
                    $makerLabel = $makerUser->name.' (ID #'.$makerUser->id.($makerUser->employee_no ? ' · Emp '.$makerUser->employee_no : '').')';
                @endphp
                <p class="muted" style="margin-top:4px;font-size:12px">Run by: <strong>{{ $makerLabel }}</strong>@if($session->completed_at) on <strong>{{ $session->completed_at->timezone('Asia/Kolkata')->format('d M Y, H:i:s') }} IST</strong>@endif @if(auth()->user()?->isAdmin()) · <a class="text-link" style="display:inline;margin:0" href="#brs-audit-trail" data-open-panel="brs-audit-trail">View Audit Trail ({{ number_format($auditTrail['total'] ?? 0) }}) ↓</a>@endif</p>
            @endif
            @if(!empty($runDiff))
                @php
                    $md = $runDiff['matched_delta'];
                    $mdStr = $md > 0 ? '+'.number_format($md) : number_format($md);
                @endphp
                <p class="muted" style="margin-top:3px;font-size:12px">
                    Compared to <a class="text-link" style="display:inline;margin:0" href="{{ route('brs.show', $runDiff['prev_id']) }}">Run #{{ $runDiff['prev_id'] }}</a>:
                    Matched <strong>{{ number_format($runDiff['prev_matched']) }} → {{ number_format($runDiff['cur_matched']) }}</strong> ({{ $mdStr }})
                    · Balance breaks <strong>{{ $runDiff['prev_breaks'] }} → {{ $runDiff['cur_breaks'] }}</strong>
                </p>
            @endif
        </div>
        <div class="template-links">
            <a class="button secondary" href="{{ route('brs.index') }}">All BRS sessions</a>
            @if($tab !== 'manual_match')
                <a class="button primary" href="{{ route('brs.show', [$session, 'tab'=>'manual_match']) }}#brs-guide-start">Reconciliation guide</a>
                <a class="button secondary" href="{{ route('brs.show', [$session, 'tab'=>'manual_match']) }}#review-pack">Review &amp; approval</a>
            @endif
            <a class="button secondary" href="{{ route('brs.show', [$session, 'tab' => 'date_diff']) }}">Date Differences ({{ $dateDiffCount }})</a>
            @can('reconciliation.export')
                <a class="button secondary" target="_blank" rel="noopener" href="{{ route('brs.print', [$session, 'tab' => 'sheet']) }}">BRS Sheet (1-Page)</a>
                <a class="button secondary" target="_blank" rel="noopener" href="{{ route('brs.print', [$session, 'tab' => 'summary']) }}">Print Summary</a>
                <a class="button secondary" target="_blank" rel="noopener" href="{{ route('brs.print', [$session, 'tab' => 'pack']) }}">
                    <svg class="brs-btn-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M5 7V3h10v4M5 14H3V8h14v6h-2M5 11h10v6H5v-6z"/></svg>
                    <span>{{ \App\Services\BrsReviewPack::closed($session) ? 'Approved report PDF' : 'Draft report PDF' }}</span>
                </a>
                <a class="button primary" href="{{ route('brs.export', $session) }}">Download Discrepancy CSV Pack ↓</a>
            @endcan
        </div>
    </div>
    @if($tab === 'manual_match')
        </details>
    @endif
    @if(!empty($carryForwardPreview))
        <div class="notice" id="brs-carry-forward-bar" style="margin:0 0 14px;border-left:4px solid #1d5fa7;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px">
            <div>
                <strong>{{ $carryForwardPreview['eligible_groups'] }} manual match group(s) available from Run #{{ $carryForwardPreview['source_session_id'] }}</strong>
                <span style="display:block;font-size:12.5px;margin-top:2px">Re-verify and carry forward open side-by-side pairs without re-selecting them manually. @if($carryForwardPreview['skipped_groups'] > 0) {{ $carryForwardPreview['skipped_groups'] }} already auto-matched or changed group(s) will be skipped safely. @endif</span>
            </div>
            <form method="POST" action="{{ route('brs.carry-forward', $session) }}" style="margin:0" onsubmit="return confirm('Carry forward {{ $carryForwardPreview['eligible_groups'] }} verified manual match group(s) from Run #{{ $carryForwardPreview['source_session_id'] }} into Run #{{ $session->id }}?');">
                @csrf
                <input type="hidden" name="source_session_id" value="{{ $carryForwardPreview['source_session_id'] }}">
                <button type="submit" class="button primary">Carry Forward from Run #{{ $carryForwardPreview['source_session_id'] }}</button>
            </form>
        </div>
    @endif
    @if(!empty($metaNotes))
        <div class="brs-meta-strip" role="status">
            @if($newerSession)
                <span>Newer run available for these files: <a href="{{ route('brs.show', $newerSession) }}">Open run #{{ $newerSession->id }} →</a></span>
            @endif
            @if($newerSession && count($metaNotes) > 1)<span class="brs-meta-sep" aria-hidden="true">·</span>@endif
            @if(!$isAutomatic && ($session->summary['engine_version'] ?? 0) < 4)
                <span>Historical run preserved — re-run this pair to apply current safety checks.</span>
            @elseif(!$isAutomatic && !$canConfirm)
                <span>Maker–Checker: a different authorized Finance user must confirm this run.</span>
            @endif
        </div>
    @endif
    @endif
    @if($sourceIssues['has_issues'])
        <details class="brs-issues-bar{{ $hasCriticalIssue ? ' brs-issues-critical' : '' }}" id="brs-issues-bar">
            <summary>
                <span class="brs-issues-lead">
                    <svg class="brs-issues-icon" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                        <path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.516 2.625H3.72c-1.347 0-2.189-1.458-1.515-2.625L8.485 2.495zM10 6a.75.75 0 01.75.75v3.5a.75.75 0 01-1.5 0v-3.5A.75.75 0 0110 6zm0 9a1 1 0 100-2 1 1 0 000 2z" clip-rule="evenodd"/>
                    </svg>
                    <strong>{{ $sourceIssues['count'] }} {{ $sourceIssues['count'] === 1 ? 'file check' : 'file checks' }} flagged</strong>
                    <span class="brs-issues-chips">
                        @foreach($sourceIssues['items'] as $issue)
                            <span class="brs-issue-chip{{ ($issue['severity'] ?? 'warn') === 'critical' ? ' is-critical' : '' }}">{{ $issue['chip'] }}</span>
                        @endforeach
                    </span>
                </span>
                <span class="brs-issues-toggle">
                    <span class="label-closed">Details ▾</span>
                    <span class="label-open">Hide ▴</span>
                </span>
            </summary>
            <div class="brs-issues-body">
                <ul class="brs-issues-list">
                    @foreach($sourceIssues['items'] as $issue)
                        <li>
                            <div class="brs-issue-copy">
                                <strong>{{ $issue['title'] }}</strong>
                                <span>{{ $issue['detail'] }}</span>
                            </div>
                            @if(!empty($issue['metric']))
                                <div class="brs-issue-side">
                                    <span class="brs-issue-metric">{{ $issue['metric'] }}</span>
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ul>
                @if($advanced)
                <div class="brs-issues-foot">
                    <span>Source files are never altered. Matching math remains verified below.</span>
                    <a href="#brs-source-validation" data-open-panel="brs-source-validation">Inspect row breakdown ↓</a>
                </div>
                @endif
            </div>
        </details>
    @endif

    @if($advanced)
    @if($tab === 'manual_match')
        <details class="report-panel" style="padding:12px 16px">
            <summary style="cursor:pointer;font-weight:600">Balance proof, matching rules and other reports</summary>
    @endif
    <nav class="statement-tabs" aria-label="Reconciliation workflows">
        <a class="active" href="{{ route('brs.index') }}">Two-Book BRS (ERP ↔ Statement)</a>
        <a href="{{ route('reconciliation.index') }}">Bank Account Master &amp; H2H</a>
        <a href="{{ route('statements.show', $session->statement) }}">Statement detail &amp; GL</a>
        <a href="{{ route('brs.banks') }}">Bank Dashboard</a>
    </nav>

    @php
        $cov = $execSummary['coverage'];
        $verdict = $execSummary['verdict'];
        $topRules = array_slice($execSummary['rule_breakdown'], 0, 5);
        $extraRules = array_slice($execSummary['rule_breakdown'], 5);
        $openSummaryPanel = $tab !== 'manual_match';
        $simpleStatus = $session->status === 'TALLIED'
            ? 'All Matched'
            : ($verdict['adjusted_balanced'] ? 'Balanced — Pending' : 'Needs Check');
    @endphp
    <div class="kpi-grid statement-kpis reconciliation-summary brs-detail-kpis">
        <div class="metric"><span>Result</span><strong>{{ $simpleStatus }}</strong><small>Math diff: {{ $execSummary['balance_bridge']['adjusted_proof_diff'] !== null ? '₹'.\App\Support\Money::format($execSummary['balance_bridge']['adjusted_proof_diff']) : '—' }} · {{ $bounceCount }} bounced · {{ $closeStatus }}</small></div>
        <div class="metric"><span>{{ $isAutomatic ? ($manualMatchedCount > 0 ? 'Matched Payments' : 'Auto-Matched') : 'Matched (ERP ↔ Bank)' }}</span><strong>{{ number_format($session->matched_count) }}</strong><small>₹{{ \App\Support\Money::format($session->matched_amount) }} @if($isAutomatic) · {{ number_format(100*$session->matched_count/max(1,(int)($session->summary['erp_row_count'] ?? 0)),2) }}%@if($manualMatchedCount > 0) ({{ number_format($session->matched_count - $manualMatchedCount) }} auto + {{ number_format($manualMatchedCount) }} manual)@endif @endif</small></div>
        <div class="metric"><span>Pending in Bank (ERP Only)</span><strong>₹{{ \App\Support\Money::format($session->unpresented_erp_dr_amount) }}</strong><small>Received in transit: ₹{{ \App\Support\Money::format($session->uncredited_erp_cr_amount) }}</small></div>
        <div class="metric"><span>Missing in ERP (Bank Only)</span><strong>₹{{ \App\Support\Money::format($isAutomatic ? $proofTotals['bank_dr'] : $sisoSummary['ops_unbooked_dr']) }}</strong><small>Received: ₹{{ \App\Support\Money::format($isAutomatic ? $proofTotals['bank_cr'] : $sisoSummary['ops_unbooked_cr']) }} · Auto-sweeps excluded</small></div>
    </div>
    <div class="brs-siso-strip">
        <span><strong>Sweep In / Out (SISO):</strong> {{ number_format($sisoSummary['count']) }} txn(s) excluded from operational totals · In: ₹{{ \App\Support\Money::format($sisoSummary['cr']) }} · Out: ₹{{ \App\Support\Money::format($sisoSummary['dr']) }}</span>
        <a class="text-link" style="margin-top:0" href="{{ route('brs.show', [$session, 'tab'=>'sweeps']) }}">View SISO rows →</a>
    </div>

    <details class="report-panel brs-exec-panel" @if($openSummaryPanel) open @endif>
        <summary>
            <span class="brs-accordion-head">Reconciliation Summary Report</span>
            <span class="brs-accordion-meta">
                <strong>{{ number_format($cov['erp_match_pct'], 2) }}%</strong> ERP reconciled ({{ number_format($cov['erp_matched_count']) }}/{{ number_format($cov['erp_total_count']) }})
                · Auto: {{ number_format($cov['erp_matched_auto_count']) }} · Manual: {{ number_format($cov['erp_matched_manual_count']) }}
                · Open: {{ number_format($cov['erp_open_count']) }} ERP / {{ number_format($cov['bank_open_count']) }} Bank
            </span>
        </summary>
        <div class="brs-verdict brs-verdict-{{ $verdict['tone'] }}">
            <div>
                <strong>{{ $verdict['headline'] }}</strong>
                <p>{{ $verdict['detail'] }}</p>
            </div>
            @can('reconciliation.export')
                <a class="button secondary brs-btn-sm" target="_blank" rel="noopener" href="{{ route('brs.print', [$session, 'tab' => 'summary']) }}">
                    <svg class="brs-btn-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M5 7V3h10v4M5 14H3V8h14v6h-2M5 11h10v6H5v-6z"/></svg>
                    <span>Open Printable Report</span>
                </a>
            @endcan
        </div>
        <div class="brs-progress-wrap">
            <div class="brs-progress-meta">
                <span><strong>ERP Reconciliation Coverage:</strong> {{ number_format($cov['erp_matched_count']) }} of {{ number_format($cov['erp_total_count']) }} entries (<strong>{{ number_format($cov['erp_match_pct'], 2) }}%</strong> by count · <strong>{{ number_format($cov['erp_value_pct'], 2) }}%</strong> by value)</span>
                <span>Auto: {{ number_format($cov['erp_matched_auto_count']) }} ({{ number_format($cov['erp_auto_pct'], 2) }}%) · Manual: {{ number_format($cov['erp_matched_manual_count']) }} ({{ number_format($cov['erp_manual_pct'], 2) }}%)</span>
            </div>
            <div class="brs-progress-track" role="img" aria-label="ERP match progress {{ $cov['erp_match_pct'] }} percent">
                <span class="brs-progress-auto" style="width: {{ min(100, $cov['erp_auto_pct']) }}%"></span>
                <span class="brs-progress-manual" style="width: {{ min(max(0, 100 - $cov['erp_auto_pct']), $cov['erp_manual_pct']) }}%"></span>
            </div>
        </div>
        <div class="brs-summary-grid">
            <div class="brs-summary-box">
                <h3>
                    <span>How Entries Matched</span>
                    <a class="text-link" style="margin:0;font-size:11px" href="{{ route('brs.show', [$session, 'tab' => 'matched']) }}">View →</a>
                </h3>
                @if(!empty($topRules))
                <ul class="brs-summary-list">
                    @foreach($topRules as $rb)
                    <li>
                        <span><strong>{{ $rb['label'] }}</strong><small>{{ number_format($rb['share_pct'], 1) }}% of matches · {{ $rb['source'] === 'manual' ? 'Manual' : 'Auto' }}</small></span>
                        <span class="no-wrap" style="text-align:right"><strong>{{ number_format($rb['count']) }}</strong><small>₹{{ \App\Support\Money::format($rb['amount']) }}</small></span>
                    </li>
                    @endforeach
                </ul>
                @if(!empty($extraRules))
                <details style="margin-top:8px">
                    <summary style="font-size:11.5px;padding-top:4px">Show {{ count($extraRules) }} more rule(s)</summary>
                    <ul class="brs-summary-list" style="margin-top:6px">
                        @foreach($extraRules as $rb)
                        <li>
                            <span>{{ $rb['label'] }}<small>{{ $rb['source'] === 'manual' ? 'Manual' : 'Auto' }}</small></span>
                            <span class="no-wrap" style="text-align:right"><strong>{{ number_format($rb['count']) }}</strong><small>₹{{ \App\Support\Money::format($rb['amount']) }}</small></span>
                        </li>
                        @endforeach
                    </ul>
                </details>
                @endif
                @else
                <p class="muted" style="margin:0">No matched entries in this session yet.</p>
                @endif
            </div>

            <div class="brs-summary-box">
                <h3>
                    <span>Why ERP Items Are Open ({{ number_format($cov['erp_open_count']) }})</span>
                    <a class="text-link" style="margin:0;font-size:11px" href="{{ route('brs.show', [$session, 'tab' => 'exceptions']) }}">Review →</a>
                </h3>
                @if(!empty($execSummary['exception_breakdown']))
                <ul class="brs-summary-list">
                    @foreach($execSummary['exception_breakdown'] as $eb)
                    <li>
                        <span>
                            <strong>{{ $eb['label'] }}</strong>
                            <small>@if($eb['dr_count'] > 0){{ $eb['dr_count'] }} DR (₹{{ \App\Support\Money::format($eb['dr_amount']) }})@endif @if($eb['dr_count'] > 0 && $eb['cr_count'] > 0) · @endif @if($eb['cr_count'] > 0){{ $eb['cr_count'] }} CR (₹{{ \App\Support\Money::format($eb['cr_amount']) }})@endif</small>
                        </span>
                        <span class="no-wrap" style="text-align:right"><strong>{{ number_format($eb['total_count']) }}</strong><small>₹{{ \App\Support\Money::format($eb['total_amount']) }}</small></span>
                    </li>
                    @endforeach
                </ul>
                @else
                <p class="muted" style="margin:0">All in-period ERP entries are reconciled.</p>
                @endif
            </div>

            <div class="brs-summary-box">
                <h3>
                    <span>Open Bank Ops ({{ number_format($cov['bank_open_count']) }})</span>
                    <a class="text-link" style="margin:0;font-size:11px" href="{{ route('brs.show', [$session, 'tab' => 'exceptions']) }}">Inspect →</a>
                </h3>
                @if(!empty($execSummary['bank_open_breakdown']))
                <ul class="brs-summary-list">
                    @foreach($execSummary['bank_open_breakdown'] as $bb)
                    <li>
                        <span><strong>{{ $bb['label'] }}</strong><small>{{ $bb['count'] }} row(s) @if($bb['dr_paise'] > 0 && $bb['cr_paise'] > 0)· DR + CR @elseif($bb['dr_paise'] > 0)· DR @else · CR @endif</small></span>
                        <span class="no-wrap" style="text-align:right"><strong>₹{{ \App\Support\Money::format($bb['total_amount']) }}</strong></span>
                    </li>
                    @endforeach
                </ul>
                @else
                <p class="muted" style="margin:0">All operational bank statement lines are reconciled.</p>
                @endif
                @if(!empty($execSummary['next_actions']))
                <ul class="brs-action-list">
                    @foreach(array_slice($execSummary['next_actions'], 0, 3) as $act)
                    <li>{{ $act['label'] }} @if($act['tab'])<a href="{{ route('brs.show', [$session, 'tab' => $act['tab']]) }}">Open →</a>@endif</li>
                    @endforeach
                </ul>
                @endif
            </div>
        </div>
    </details>

    @if($tab === 'manual_match')
        </details>
    @endif
    @endif
    @if($advanced || (!$approvalSourceStale && !$finished))
    <section class="report-panel">
        @if($advanced)
        @if($tab === 'manual_match')
            <details style="margin-bottom:10px">
                <summary style="cursor:pointer">All reconciliation tabs and section downloads</summary>
        @endif
        <div class="panel-heading brs-explorer-head">
            <div><h2>Discrepancy & Match Explorer</h2></div>
            @can('reconciliation.export')
            <div class="brs-section-actions">
                <a class="button secondary" href="{{ route('brs.export', ['session'=>$session,'tab'=>$tab] + request()->except(['erp_page','stmt_page','page','session','tab'])) }}">Download Section CSV ↓</a>
                <a class="button primary" target="_blank" rel="noopener" href="{{ route('brs.print', ['session'=>$session,'tab'=>$tab] + request()->except(['erp_page','stmt_page','page','session','tab'])) }}">
                    <svg class="brs-btn-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M5 7V3h10v4M5 14H3V8h14v6h-2M5 11h10v6H5v-6z"/></svg>
                    <span>Print Section Report</span>
                </a>
            </div>
            @endcan
        </div>
        @php
            $openErpCount = $isAutomatic ? ($erpCounts['manual_action'] ?? 0) : (($erpCounts['unpresented'] ?? 0) + ($erpCounts['review'] ?? 0) + ($erpCounts['ambiguous'] ?? 0) + ($erpCounts['amount_mismatch'] ?? 0) + ($erpCounts['direction_mismatch'] ?? 0) + ($erpCounts['date_mismatch'] ?? 0));
            $openBankCount = collect($stmtCounts)->except(['matched', 'batch_matched', 'duplicate', 'out_of_period', 'unbooked_sweep'])->sum();
        @endphp
        <nav class="statement-tabs" aria-label="Discrepancy buckets">
            @if($isAutomatic)
            <a class="@if($tab==='matched') active @endif" href="{{ route('brs.show', [$session, 'tab'=>'matched']) }}">Auto-Reconciled ({{ ($erpCounts['matched'] ?? 0) + ($erpCounts['batch_matched'] ?? 0) - $manualMatchedCount }})</a>
            <a class="@if($tab==='date_diff') active @endif" href="{{ route('brs.show', [$session, 'tab'=>'date_diff']) }}">Date Differences ({{ $dateDiffCount }})</a>
            <a class="@if($tab==='exceptions') active @endif" href="{{ route('brs.show', [$session, 'tab'=>'exceptions']) }}">Non-Reconciled ({{ $openErpCount }} ERP · {{ $openBankCount }} Bank)</a>
            <a class="@if($tab==='manual_match') active @endif" href="{{ route('brs.show', [$session, 'tab'=>'manual_match']) }}">Side-by-Side Manual Match ({{ $openErpCount }} ↔ {{ $openBankCount }})</a>
            <a class="@if($tab==='manual_matched') active @endif" href="{{ route('brs.show', [$session, 'tab'=>'manual_matched']) }}">Manually Reconciled ({{ $manualMatchedCount }} ERP{{ $manualMatchedBankCount > 0 ? ' · '.$manualMatchedBankCount.' Bank' : '' }})</a>
            @else
            <a class="@if($tab==='unpresented') active @endif" href="{{ route('brs.show', [$session, 'tab'=>'unpresented']) }}">Unpresented ERP ({{ $erpCounts['unpresented'] ?? 0 }})</a>
            <a class="@if($tab==='unbooked') active @endif" href="{{ route('brs.show', [$session, 'tab'=>'unbooked']) }}">Unbooked in ERP (Ops) ({{ ($stmtCounts['unbooked_bounce'] ?? 0) + ($stmtCounts['unbooked_charge_gst'] ?? 0) + ($stmtCounts['unbooked_tax'] ?? 0) + ($stmtCounts['unbooked_debit'] ?? 0) + ($stmtCounts['unbooked_credit'] ?? 0) }})</a>
            <a class="@if($tab==='sweeps') active @endif" href="{{ route('brs.show', [$session, 'tab'=>'sweeps']) }}">Sweep In / Out (SISO) ({{ $stmtCounts['unbooked_sweep'] ?? 0 }})</a>
            <a class="@if($tab==='bounces') active @endif" href="{{ route('brs.show', [$session, 'tab'=>'bounces']) }}">Bounces & Returns ({{ $stmtCounts['unbooked_bounce'] ?? 0 }})</a>
            <a class="@if($tab==='ready') active @endif" href="{{ route('brs.show', [$session, 'tab'=>'ready']) }}">Ready to Confirm ({{ $erpCounts['review'] ?? 0 }})</a>
            <a class="@if($tab==='variances') active @endif" href="{{ route('brs.show', [$session, 'tab'=>'variances']) }}">Variances & Conflicts ({{ ($erpCounts['amount_mismatch'] ?? 0) + ($erpCounts['direction_mismatch'] ?? 0) + ($erpCounts['date_mismatch'] ?? 0) + ($erpCounts['ambiguous'] ?? 0) }})</a>
            <a class="@if($tab==='manual_match') active @endif" href="{{ route('brs.show', [$session, 'tab'=>'manual_match']) }}">Side-by-Side Manual Match</a>
            <a class="@if($tab==='manual_matched') active @endif" href="{{ route('brs.show', [$session, 'tab'=>'manual_matched']) }}">Manually Reconciled ({{ $manualMatchedCount }})</a>
            <a class="@if($tab==='matched') active @endif" href="{{ route('brs.show', [$session, 'tab'=>'matched']) }}">Matched ({{ ($erpCounts['matched'] ?? 0) + ($erpCounts['batch_matched'] ?? 0) }})</a>
            <a class="@if($tab==='date_diff') active @endif" href="{{ route('brs.show', [$session, 'tab'=>'date_diff']) }}">Date Differences ({{ $dateDiffCount }})</a>
            <a class="@if($tab==='all') active @endif" href="{{ route('brs.show', [$session, 'tab'=>'all']) }}">All Rows</a>
            @endif
        </nav>
        @if($isAutomatic)
            <p class="muted">ERP and bank counts refer to separate ledgers; a single exception may appear on both sides. <a class="text-link" href="{{ route('brs.show', [$session, 'tab'=>'sweeps']) }}">{{ $sisoSummary['count'] }} facility movements excluded from operational matching</a> · <a class="text-link" href="{{ route('brs.show', [$session, 'tab'=>'all']) }}">Source audit: all rows, duplicates and cutoff exclusions</a></p>
            @if($tab === 'exceptions')
            <details><summary>Why ERP entries require manual action</summary>
                <ul>@foreach($session->summary['automatic_rules']['erp_exception_reasons'] ?? [] as $reason=>$count)
                    <li><strong>{{ $count }}</strong> — {{ \App\Services\BrsSessionSummaryService::exceptionMeta($reason)['label'] }}</li>
                @endforeach</ul>
            </details>
            @endif
        @endif

        @if($tab === 'manual_match')
            </details>
        @endif
        @if($isManualMaker && $canSelectManual && in_array($tab, ['manual_match', 'manual_matched'], true))
            <div class="notice" role="status">
                Select rows and save proposals for review. A different authorized Finance checker must confirm or undo manual matches.
            </div>
        @endif
        @endif

        @if($tab === 'manual_match')
            @php
                $mmInlineErrors = array_values(array_unique(array_merge(
                    $errors->get('manual_match'),
                    $errors->get('approval'),
                    $errors->get('selected_pairs'),
                    $errors->get('proposal_ids'),
                    $errors->get('manual_note'),
                    $errors->get('erp_entry_ids'),
                    $errors->get('bank_line_ids')
                )));
            @endphp
            @if($advanced && !$approvalSourceStale && !empty($mmInlineErrors))
            <div class="notice" id="brs-mm-inline-error" role="alert" style="margin:0 0 12px;border-left:4px solid #dc2626;background:#fef2f2;color:#7f1d1d">
                <strong>Could not save match:</strong>
                @if(count($mmInlineErrors) === 1)
                    {{ $mmInlineErrors[0] }}
                @else
                    <ul style="margin:6px 0 0;padding-left:18px">@foreach($mmInlineErrors as $err)<li>{{ $err }}</li>@endforeach</ul>
                @endif
            </div>
            @endif
            @include('operations.brs-match-proposals')
            @if($showPair)
                @include('operations.brs-staff-pair')
            @endif
            @if(!$approvalSourceStale && !empty($batchSuggestions))
            <details class="report-panel" @if(($advanced && !$reviewPack['current']) || session('restored_selections') || (!$advanced && !$isManualMaker && !$reviewPack['current'] && $canSelectManual) || $retryBatch) open @endif id="brs-suggested-pairs-card" >
            @if($advanced)
                <summary style="cursor:pointer;font-weight:700">Suggested Exact Counterparts ({{ number_format(count($batchSuggestions)) }} Non-Overlapping Ready Pairs)</summary>
                <p class="muted" style="margin:6px 0 10px">Amounts and direction agree. Check the payment advice before selecting a pair, or use <strong>Load Pair</strong> to inspect side-by-side.</p>
            @else
                <summary style="cursor:pointer;font-weight:700">Review multiple suggestions ({{ count($batchSuggestions) }})</summary>
                <p>Check the payment advice before selecting entries.</p>
            @endif
                @if($canSelectManual)
                <form id="brs-suggested-batch-form" data-draft-key="brs-ticks-{{ auth()->id() }}-{{ $session->id }}-{{ $reviewPack['version'] }}" method="POST" action="{{ route($isManualMaker ? 'brs.propose' : 'brs.manual-match-batch', $session) }}">@csrf
                    <input type="hidden" name="manual_form" value="batch">
                    <input type="hidden" name="erp_q" value="{{ $erpQ }}">
                    <input type="hidden" name="bank_q" value="{{ $bankQ }}">
                    <input type="hidden" name="dir" value="{{ $dir }}">
                    @foreach($mmFilters ?? [] as $fk => $fv)<input type="hidden" name="{{ $fk }}" value="{{ $fv }}">@endforeach
                    <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:8px">
                        <label style="display:inline-flex;align-items:center;gap:6px"><input type="checkbox" id="brs-sug-select-all"> Select visible pairs</label>
                        <input type="text" id="brs-sug-note" name="manual_note" maxlength="2000" required value="{{ $retryBatch ? old('manual_note') : '' }}" placeholder="One reason for all selected pairs" style="flex:1 1 260px">
                        <button type="submit" class="button primary">{{ $isManualMaker ? 'Save selected proposals' : 'Confirm Selected Suggested Matches' }}</button>
                        @if($isManualMaker && !$approvalSourceStale)
                            <input type="hidden" name="version" value="{{ $reviewPack['version'] }}">
                            <button class="button secondary" type="submit" name="submit_report" value="1">Save and submit full report</button>
                        @endif
                    </div>
                    <div class="brs-reason-chips" style="margin-bottom:10px">
                        <span>Quick reason</span>
                        <button type="button" class="brs-reason-chip" data-fill-target="brs-sug-note" data-reason="Verified Clearing-GL / settlement advice matches">Clearing-GL advice</button>
                        <button type="button" class="brs-reason-chip" data-fill-target="brs-sug-note" data-reason="Verified UTR and amount on bank portal">Verified UTR / portal</button>
                        <button type="button" class="brs-reason-chip" data-fill-target="brs-sug-note" data-reason="Verified exact RTGS/NEFT tranche split">Exact tranche split</button>
                    </div>
                </form>
                @endif
                <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin:8px 0">
                    <input type="search" id="brs-pair-search" aria-label="Search suggestions" placeholder="Search party, reference, date or amount" style="flex:1;min-width:200px">
                    @if($priorMatches)
                        <label><input type="checkbox" id="brs-prior-only"> Previously confirmed pairs only ({{ count($priorMatches) }})</label>
                    @endif
                    <span class="muted" id="brs-pair-count" role="status"></span>
                    @if($canSelectManual)
                        <button type="button" class="button secondary" id="brs-chosen-only" aria-pressed="false">Show selected</button>
                        <button type="button" class="button secondary" id="brs-clear-pairs">Clear selection</button>
                    @endif
                </div>
                <div class="table-scroll" style="max-height:280px">
                    <table class="enterprise-table" id="brs-suggested-pairs-table">
                        <thead><tr>@if($canSelectManual)<th class="brs-mm-check-col"></th>@endif<th>ERP Entry</th><th>Suggested Bank Statement Line(s)</th><th class="num">Amount</th><th>Basis / Action</th></tr></thead>
                        <tbody>
                        @foreach($batchSuggestions as $sug)
                            <tr data-prior="{{ isset($priorMatches[$sug['erp_id']]) ? '1' : '0' }}">
                                @if($canSelectManual)
                                <td class="brs-mm-check-col"><input type="checkbox" class="brs-sug-cb" aria-label="Select ERP row {{ $sug['erp_row'] }}" form="brs-suggested-batch-form" name="selected_pairs[]" @checked($retryBatch && in_array($sug['erp_id'].'|'.implode(',', $sug['bank_ids']), (array) old('selected_pairs', []), true)) value="{{ $sug['erp_id'].'|'.implode(',', $sug['bank_ids']) }}"></td>
                                @endif
                                <td>
                                    <strong>Row {{ $sug['erp_row'] }}</strong> · {{ $sug['erp_date'] }}
                                    <div><strong>{{ $sug['erp_vendor'] }}</strong></div>
                                    <small>{{ $sug['erp_invoice'] }}{{ $sug['erp_ref'] ? ' · Ref '.$sug['erp_ref'] : '' }}</small>
                                </td>
                                <td>
                                    @foreach($sug['bank_lines'] as $bl)
                                    <div><strong>Row {{ $bl['source_row'] }}</strong> · {{ $bl['date'] }} · <span class="no-wrap">₹{{ \App\Support\Money::format($bl['amount']) }}</span> <small>{{ \Illuminate\Support\Str::limit($bl['narration'], 75) }}</small></div>
                                    @endforeach
                                </td>
                                <td class="amount no-wrap">₹{{ \App\Support\Money::format($sug['erp_amount']) }}<small>{{ $sug['erp_dir'] }}</small></td>
                                <td>
                                    <small>{{ \Illuminate\Support\Str::limit($sug['reason'], 85) }}</small>
                                    @if(isset($priorMatches[$sug['erp_id']]))
                                        <div><strong>Confirmed in run #{{ $priorMatches[$sug['erp_id']] }}</strong> · Verify again for this run</div>
                                    @endif
                                    @if($advanced)
                                    <a class="button secondary brs-btn-sm" href="{{ route('brs.show', [$session, 'tab'=>'manual_match', 'guide_erp'=>$sug['erp_id'], 'include_saved'=>1]) }}#brs-mm-workbench" aria-label="Guide me through suggestion for ERP row {{ $sug['erp_row'] }}">Guide me</a>
                                    @endif
                                    <button type="button" class="button secondary brs-load-pair-btn"  style="margin-top:4px;padding:3px 8px;font-size:12px" data-pair='@json($sug)'>Load Pair</button>
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </details>
            @endif
            @unless($advanced)
            <details id="brs-staff-manual" style="scroll-margin-top:80px;margin:14px 0"
                @if((!count($batchSuggestions) && !$reviewPack['current'] && ($remainingErp || $remainingBank)) || request()->hasAny(['erp_q','bank_q','dir','erp_page','stmt_page','include_saved']) || old('manual_form') === 'single') open @endif>
                <summary style="cursor:pointer;font-weight:700">Find and match entries side by side</summary>
            @endunless
            @if(!$guide && $pendingProposals->isNotEmpty())
                <p class="muted">{{ $includeSaved ? 'Showing all open rows.' : 'Saved proposals are listed separately above.' }}
                    <a href="{{ route('brs.show', ['session'=>$session, 'tab'=>'manual_match', 'include_saved'=>(int)!$includeSaved] + request()->except(['erp_page','stmt_page'])) }}#brs-mm-workbench">{{ $includeSaved ? 'Hide saved rows' : 'Show saved rows' }}</a>
                </p>
            @endif
            <div id="brs-mm-workbench" class="brs-mm-workbench" style="scroll-margin-top:72px">
            @if($guide)
                @include('operations.brs-exception-guide')
            @endif
            @if($advanced && (request('erp_reason') || request()->boolean('reopened')))
                <div class="notice" style="padding:10px 14px;margin-bottom:10px">
                    <strong>ERP filter · {{ request()->boolean('reopened') ? 'Reopened rows' : 'Open rows' }}</strong>
                    @if(request('erp_reason'))
                        @php
                            $focusReason = \App\Services\BrsSessionSummaryService::exceptionMeta(request('erp_reason'));
                        @endphp
                        · {{ $focusReason['label'] }} · {{ $focusReason['action'] }}
                    @endif
                    <a class="text-link" href="{{ route('brs.show', [$session, 'tab'=>'manual_match']) }}#brs-mm-workbench">Clear filters</a>
                </div>
            @endif
            @if($canSelectManual)
            <form id="brs-manual-match-form" class="brs-match-bar" method="POST" action="{{ route($isManualMaker ? 'brs.propose' : 'brs.manual-match', $session) }}">@csrf
                <input type="hidden" name="manual_form" value="single">
                <input type="hidden" name="erp_q" value="{{ $erpQ }}">
                <input type="hidden" name="bank_q" value="{{ $bankQ }}">
                <input type="hidden" name="dir" value="{{ $dir }}">
                @foreach($mmFilters ?? [] as $fk => $fv)<input type="hidden" name="{{ $fk }}" value="{{ $fv }}">@endforeach
                <div id="brs-manual-hidden-inputs"></div>
                <div class="brs-match-metrics">
                    <div><strong>ERP Selected:</strong> <span id="brs-mm-erp-count">0</span> (<span id="brs-mm-erp-amt">₹0.00</span>)</div>
                    <div><strong>Bank Selected:</strong> <span id="brs-mm-bank-count">0</span> (<span id="brs-mm-bank-amt">₹0.00</span>)</div>
                    <span id="brs-mm-diff" class="brs-diff-badge brs-diff-bad">Diff: ₹0.00</span>
                    @unless($isManualMaker)
                    <label id="brs-mm-variance-wrap" class="brs-variance-opt" style="display:none!important">
                        <input type="checkbox" name="allow_variance" id="brs-mm-allow-variance" value="1" @checked(old('allow_variance'))>
                        Authorize <span id="brs-mm-variance-amt">₹0.00</span> variance
                    </label>
                    @endunless
                </div>
                <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;flex:1 1 360px;justify-content:flex-end">
                    <input type="text" name="manual_note" id="brs-mm-note" value="{{ old('manual_form') === 'single' ? old('manual_note') : '' }}" maxlength="2000" placeholder="Audit reason (or pick a quick chip below)" style="flex:1 1 220px">
                    <button type="submit" id="brs-mm-submit" class="button primary">@if($isManualMaker)Save proposed match @else Link &amp; Match Selected @endif</button>
                    <button type="button" id="brs-mm-clear" class="button secondary">Clear</button>
                    <button type="button" id="brs-mm-expand-btn" class="button secondary brs-mm-expand-btn" aria-pressed="false" title="Expand side-by-side workspace to full screen (Esc to exit)">
                        <svg class="brs-btn-icon brs-icon-expand" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M3 8V3h5M12 3h5v5M17 12v5h-5M8 17H3v-5"/></svg>
                        <svg class="brs-btn-icon brs-icon-collapse" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M8 3v5H3M17 8h-5V3M12 17v-5h5M3 12h5v5"/></svg>
                        <span class="brs-expand-label">Expand</span>
                    </button>
                </div>
                <div class="brs-reason-chips">
                    <span>Quick reason:</span>
                    <button type="button" class="brs-reason-chip" data-fill-target="brs-mm-note" data-reason="Verified UTR / bank advice">Verified UTR / advice</button>
                    <button type="button" class="brs-reason-chip" data-fill-target="brs-mm-note" data-reason="Salary + TA clubbed payment">Salary + TA clubbed</button>
                    <button type="button" class="brs-reason-chip" data-fill-target="brs-mm-note" data-reason="GST / statutory tax challan verified">GST / tax challan</button>
                    <button type="button" class="brs-reason-chip" data-fill-target="brs-mm-note" data-reason="Bank charges + GST verified">Bank charges + GST</button>
                    <button type="button" class="brs-reason-chip" data-fill-target="brs-mm-note" data-reason="Party name / spelling variant verified">Name / spelling variant</button>
                    <button type="button" class="brs-reason-chip" data-fill-target="brs-mm-note" data-reason="Authorized rounding / commission difference">Rounding / commission</button>
                </div>
                <div id="brs-mm-sel-preview" class="brs-sel-preview" style="display:none"></div>
                <div id="brs-mm-client-error" class="notice" style="display:none;width:100%;margin:4px 0 0;padding:8px 12px" role="alert"></div>
            </form>
            @else
            <div class="brs-mm-view-bar">
                <p class="notice" style="margin:0;padding:8px 12px;flex:1">@if(!empty($guide['blocked'])) Resolve the source issue before matching. @elseif($approvalSourceStale) Read-only until refreshed. @elseif($isManualMaker) Review the suggested matches with your checker. @else View-only mode: Reconciliation Approval permission is required to save manual matches. @endif</p>
                <button type="button" id="brs-mm-expand-btn" class="button secondary brs-mm-expand-btn" aria-pressed="false" title="Expand side-by-side workspace to full screen (Esc to exit)">
                    <svg class="brs-btn-icon brs-icon-expand" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M3 8V3h5M12 3h5v5M17 12v5h-5M8 17H3v-5"/></svg>
                    <svg class="brs-btn-icon brs-icon-collapse" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M8 3v5H3M17 8h-5V3M12 17v-5h5M3 12h5v5"/></svg>
                    <span class="brs-expand-label">Expand</span>
                </button>
            </div>
            @endif

            @php
                $mmf = $mmFilters ?? ['erp_from'=>'','erp_to'=>'','erp_min'=>'','erp_max'=>'','bank_from'=>'','bank_to'=>'','bank_min'=>'','bank_max'=>''];
                $hasErpRange = $mmf['erp_from'] !== '' || $mmf['erp_to'] !== '' || $mmf['erp_min'] !== '' || $mmf['erp_max'] !== '';
                $hasBankRange = $mmf['bank_from'] !== '' || $mmf['bank_to'] !== '' || $mmf['bank_min'] !== '' || $mmf['bank_max'] !== '';
                $keepBankParams = array_filter(['bank_q' => $bankQ, 'bank_from' => $mmf['bank_from'], 'bank_to' => $mmf['bank_to'], 'bank_min' => $mmf['bank_min'], 'bank_max' => $mmf['bank_max']], fn ($v) => $v !== '');
                $keepErpParams = array_filter(['erp_q' => $erpQ, 'dir' => $dir !== 'ALL' ? $dir : '', 'erp_from' => $mmf['erp_from'], 'erp_to' => $mmf['erp_to'], 'erp_min' => $mmf['erp_min'], 'erp_max' => $mmf['erp_max']], fn ($v) => $v !== '');
            @endphp
            <div class="brs-split-grid">
                <div class="brs-pane">
                    <h3>ERP Cash Book — Open ({{ number_format($erpRows->total()) }})</h3>
                    <form id="brs-mm-erp-filter-form" method="GET" action="{{ route('brs.show', $session) }}" style="margin-top:0;gap:8px">
                        <input type="hidden" name="tab" value="manual_match">
                        @if(request('erp_reason'))<input type="hidden" name="erp_reason" value="{{ request('erp_reason') }}">@endif
                        @if(request()->boolean('reopened'))<input type="hidden" name="reopened" value="1">@endif
                        @if($includeSaved)<input type="hidden" name="include_saved" value="1">@endif
                        @foreach($keepBankParams as $pk => $pv)<input type="hidden" name="{{ $pk }}" value="{{ $pv }}">@endforeach
                        <div class="brs-pane-filters" style="display:flex;margin-bottom:0">
                            <select name="dir" style="min-width:85px">
                                <option value="ALL" @selected($dir==='ALL')>All Dir</option>
                                <option value="DR" @selected($dir==='DR')>DR Only</option>
                                <option value="CR" @selected($dir==='CR')>CR Only</option>
                            </select>
                            <input id="brs-mm-erp-q-input" name="erp_q" value="{{ $erpQ }}" placeholder="Search vendor, invoice, ref or ₹..." maxlength="100">
                            <button class="button primary">Find ERP</button>
                            @if($erpQ !== '' || $dir !== 'ALL' || $hasErpRange)
                                <a class="text-link" href="{{ route('brs.show', array_merge([$session, 'tab'=>'manual_match'], $keepBankParams)) }}">Reset</a>
                            @endif
                        </div>
                        <details class="brs-pane-range" @if($hasErpRange) open @endif>
                            <summary>Date &amp; amount range @if($hasErpRange)(active)@endif</summary>
                            <div class="brs-pane-range-grid">
                                <label>From<input type="date" name="erp_from" value="{{ $mmf['erp_from'] }}"></label>
                                <label>To<input type="date" name="erp_to" value="{{ $mmf['erp_to'] }}"></label>
                                <label>Min ₹<input type="number" step="0.01" min="0" name="erp_min" value="{{ $mmf['erp_min'] }}" placeholder="0.00"></label>
                                <label>Max ₹<input type="number" step="0.01" min="0" name="erp_max" value="{{ $mmf['erp_max'] }}" placeholder="Any"></label>
                            </div>
                        </details>
                    </form>
                    <div id="brs-mm-erp-days" class="brs-mm-day-strip" aria-label="Filter ERP by visible date"></div>
                    <div class="table-scroll">
                        <table class="enterprise-table" id="brs-mm-erp-table">
                            <thead><tr>@if($canSelectManual)<th class="brs-mm-check-col"></th>@endif<th>Date / Row</th><th>Party & Ref</th><th class="num">Dir / Amount</th></tr></thead>
                            <tbody>
                            @forelse($erpRows as $erp)
                                @php $erpPaise = \App\Services\BankStatementParser::paise((string)$erp->amount) * ($erp->bank_direction === 'DR' ? 1 : -1); @endphp
                                <tr data-mm-row="erp-{{ $erp->id }}" data-mm-date="{{ $erp->entry_date->format('Y-m-d') }}" data-mm-date-label="{{ $erp->entry_date->format('d M') }}" class="brs-mm-clickable-row">
                                    @if($canSelectManual)<td class="brs-mm-check-col">@if($proposedErp->has($erp->id))<small>Proposed</small>@else<input type="checkbox" class="brs-mm-cb" data-side="erp" data-id="{{ $erp->id }}" data-paise="{{ $erpPaise }}" data-label="Row {{ $erp->source_row }} ({{ \App\Support\Money::format($erp->amount) }})">@endif</td>@endif
                                    <td><strong>{{ $erp->entry_date->format('d M Y') }}</strong><small>Row {{ $erp->source_row }} · {{ $erpStatuses[$erp->brs_status] ?? $erp->brs_status }}</small></td>
                                    <td>
                                        <div><strong>{{ $erp->vendor_name ?: '—' }}</strong></div>
                                        <small>{{ $erp->invoice_num ?: '—' }} {{ $erp->reference ? '· Ref '.$erp->reference : '' }}</small>
                                        @if($erp->description)<small>{{ \Illuminate\Support\Str::limit($erp->description, 65) }}</small>@endif
                                        @if($advanced && !$approvalSourceStale && !$guide)
                                            <a class="brs-quick-find" style="font-size:13px;font-weight:700" href="{{ route('brs.show', [$session, 'tab'=>'manual_match','guide_erp'=>$erp->id, 'include_saved'=>1]) }}#brs-mm-workbench" aria-label="Guide me through ERP row {{ $erp->source_row }}">Guide me →</a>
                                        @endif
                                        @if($erp->discrepancy_type)
                                            <small>{{ \App\Services\BrsSessionSummaryService::exceptionMeta($erp->discrepancy_type)['label'] }}</small>
                                        @endif
                                        @if(isset($erpSuggestions[$erp->id]))
                                            @php $rowSug = $erpSuggestions[$erp->id]; @endphp
                                            <div style="margin-top:4px">
                                                <small><strong>Suggested:</strong> Bank {{ collect($rowSug['bank_lines'])->map(fn($b)=>'#'.$b['source_row'])->implode(', ') }} (₹{{ \App\Support\Money::format($rowSug['erp_amount']) }})</small>
                                                @if($canSelectManual)
                                                <button type="button" class="brs-quick-find brs-load-pair-btn" data-pair='@json($rowSug)'>Load Pair →</button>
                                                @endif
                                            </div>
                                        @endif
                                    </td>
                                    <td class="amount no-wrap">
                                        ₹{{ \App\Support\Money::format($erp->amount) }}
                                        <small>{{ $erp->bank_direction }}</small>
                                        <button type="button" class="brs-quick-find" data-find-amt="{{ number_format((float)$erp->amount, 2, '.', '') }}">Find ₹ on Bank →</button>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="@if($canSelectManual) 4 @else 3 @endif" class="empty-results">No open ERP rows match this filter.</td></tr>
                            @endforelse
                            </tbody>
                        </table>
                    </div>
                    <div class="pagination-bar">{{ $erpRows->links() }}</div>
                </div>

                <div class="brs-pane">
                    <h3>Bank Statement — Open ({{ number_format($stmtRows->total()) }})</h3>
                    <form id="brs-mm-bank-filter-form" method="GET" action="{{ route('brs.show', $session) }}" style="margin-top:0;gap:8px">
                        <input type="hidden" name="tab" value="manual_match">
                        @if(request('erp_reason'))<input type="hidden" name="erp_reason" value="{{ request('erp_reason') }}">@endif
                        @if(request()->boolean('reopened'))<input type="hidden" name="reopened" value="1">@endif
                        @if($includeSaved)<input type="hidden" name="include_saved" value="1">@endif
                        @foreach($keepErpParams as $pk => $pv)<input type="hidden" name="{{ $pk }}" value="{{ $pv }}">@endforeach
                        <div class="brs-pane-filters" style="display:flex;margin-bottom:0">
                            <input id="brs-mm-bank-q-input" name="bank_q" value="{{ $bankQ }}" placeholder="Search narration, UTR or ₹..." maxlength="100">
                            <button class="button primary">Find Bank</button>
                            @if($bankQ !== '' || $hasBankRange)
                                <a class="text-link" href="{{ route('brs.show', array_merge([$session, 'tab'=>'manual_match'], $keepErpParams)) }}">Reset</a>
                            @endif
                        </div>
                        <details class="brs-pane-range" @if($hasBankRange) open @endif>
                            <summary>Date &amp; amount range @if($hasBankRange)(active)@endif</summary>
                            <div class="brs-pane-range-grid">
                                <label>From<input type="date" name="bank_from" value="{{ $mmf['bank_from'] }}"></label>
                                <label>To<input type="date" name="bank_to" value="{{ $mmf['bank_to'] }}"></label>
                                <label>Min ₹<input type="number" step="0.01" min="0" name="bank_min" value="{{ $mmf['bank_min'] }}" placeholder="0.00"></label>
                                <label>Max ₹<input type="number" step="0.01" min="0" name="bank_max" value="{{ $mmf['bank_max'] }}" placeholder="Any"></label>
                            </div>
                        </details>
                    </form>
                    <div id="brs-mm-bank-days" class="brs-mm-day-strip" aria-label="Filter Bank by visible date"></div>
                    <div class="table-scroll">
                        <table class="enterprise-table" id="brs-mm-bank-table">
                            <thead><tr>@if($canSelectManual)<th class="brs-mm-check-col"></th>@endif<th>Date / Row</th><th>Narration & ID</th><th class="num">Dir / Amount</th></tr></thead>
                            <tbody>
                            @forelse($stmtRows as $stState)
                                @php
                                    $sl = $stState->statementLine;
                                    $bankPaise = $sl ? (\App\Services\BankStatementParser::paise((string)$sl->amount) * ($sl->direction === 'DR' ? 1 : -1)) : 0;
                                @endphp
                                @if($sl)
                                <tr data-mm-row="bank-{{ $sl->id }}" data-mm-date="{{ $sl->value_date->format('Y-m-d') }}" data-mm-date-label="{{ $sl->value_date->format('d M') }}" class="brs-mm-clickable-row">
                                    @if($canSelectManual)<td class="brs-mm-check-col">@if($proposedBank->has($sl->id))<small>Proposed</small>@else<input type="checkbox" class="brs-mm-cb" data-side="bank" data-id="{{ $sl->id }}" data-paise="{{ $bankPaise }}" data-label="Row {{ $sl->source_row }} ({{ \App\Support\Money::format($sl->amount) }})">@endif</td>@endif
                                    <td><strong>{{ $sl->value_date->format('d M Y') }}</strong><small>Row {{ $sl->source_row }}</small></td>
                                    <td>
                                        <small>{{ $sl->statement_transaction_id ?: 'No ID' }}</small>
                                        <div>{{ $sl->narration }}</div>
                                        @if($advanced && !$approvalSourceStale && !$guide)
                                            <a class="brs-quick-find" style="font-size:13px;font-weight:700" href="{{ route('brs.show', [$session, 'tab'=>'manual_match','guide_bank'=>$sl->id, 'include_saved'=>1]) }}#brs-mm-workbench" aria-label="Guide me through bank row {{ $sl->source_row }}">Guide me →</a>
                                        @endif
                                    </td>
                                    <td class="amount no-wrap">
                                        ₹{{ \App\Support\Money::format($sl->amount) }}
                                        <small>{{ $sl->direction }}</small>
                                        <button type="button" class="brs-quick-find" data-find-erp-amt="{{ number_format((float)$sl->amount, 2, '.', '') }}">← Find ₹ on ERP</button>
                                    </td>
                                </tr>
                                @endif
                            @empty
                                <tr><td colspan="@if($canSelectManual) 4 @else 3 @endif" class="empty-results">No open Bank rows match this filter.</td></tr>
                            @endforelse
                            </tbody>
                        </table>
                    </div>
                    <div class="pagination-bar">{{ $stmtRows->links() }}</div>
                </div>
            </div>
            </div>

            @unless($advanced)
            </details>
            @endunless
            @if(!$advanced && !$reviewPack['current'])
                @include('operations.brs-review-actions')
            @endif
            <script>
            (function () {
                const storageKey = 'brs_manual_sel_{{ $session->id }}_{{ auth()->id() }}';
                @if(session('proposal_saved'))
                    try { sessionStorage.removeItem(storageKey); } catch (e) {}
                @endif
                const loadState = () => {
                    try {
                        const raw = sessionStorage.getItem(storageKey);
                        const parsed = raw ? JSON.parse(raw) : null;
                        if (parsed && typeof parsed === 'object') return parsed;
                    } catch (e) {}
                    return { erp: {}, bank: {} };
                };
                let state = loadState();
                const saveState = () => {
                    try { sessionStorage.setItem(storageKey, JSON.stringify(state)); } catch (e) {}
                };
                const fmtMoney = (paise) => {
                    const neg = paise < 0;
                    const abs = Math.abs(paise);
                    const whole = Math.floor(abs / 100).toString();
                    const dec = (abs % 100).toString().padStart(2, '0');
                    const inr = whole.length > 3
                        ? whole.slice(0, -3).replace(/\B(?=(\d{2})+(?!\d))/g, ',') + ',' + whole.slice(-3)
                        : whole;
                    return (neg ? '-₹' : '₹') + inr + '.' + dec;
                };
                const maxAuthorizedVariance = {{ $isManualMaker ? 0 : \App\Services\BrsAmountTolerance::limit() }};
                const matchForm = document.getElementById('brs-manual-match-form');
                const varianceWrap = document.getElementById('brs-mm-variance-wrap');
                const varianceAmt = document.getElementById('brs-mm-variance-amt');
                const allowVarianceCb = document.getElementById('brs-mm-allow-variance');
                const noteInput = document.getElementById('brs-mm-note');
                const errBox = document.getElementById('brs-mm-client-error');
                const hideError = () => {
                    if (errBox) {
                        errBox.style.display = 'none';
                        errBox.textContent = '';
                    }
                };
                const showError = (msg) => {
                    if (errBox) {
                        errBox.textContent = msg;
                        errBox.style.display = 'block';
                    }
                };
                const computeTotals = () => {
                    const erpIds = Object.keys(state.erp);
                    const bankIds = Object.keys(state.bank);
                    let erpSum = 0, bankSum = 0;
                    erpIds.forEach((id) => { erpSum += Number(state.erp[id].paise || 0); });
                    bankIds.forEach((id) => { bankSum += Number(state.bank[id].paise || 0); });
                    return { erpIds, bankIds, erpSum, bankSum, diff: erpSum - bankSum };
                };
                const render = () => {
                    if (!matchForm) return;
                    hideError();
                    const { erpIds, bankIds, erpSum, bankSum, diff } = computeTotals();
                    const absDiff = Math.abs(diff);

                    document.getElementById('brs-mm-erp-count').textContent = erpIds.length;
                    document.getElementById('brs-mm-erp-amt').textContent = fmtMoney(erpSum);
                    document.getElementById('brs-mm-bank-count').textContent = bankIds.length;
                    document.getElementById('brs-mm-bank-amt').textContent = fmtMoney(bankSum);

                    const canAuthorizeVariance = erpIds.length > 0 && bankIds.length > 0 && erpSum !== 0 && bankSum !== 0 && Math.sign(erpSum) === Math.sign(bankSum) && diff !== 0 && absDiff <= maxAuthorizedVariance;
                    if (varianceWrap && varianceAmt && allowVarianceCb) {
                        if (canAuthorizeVariance) {
                            varianceAmt.textContent = fmtMoney(absDiff);
                            varianceWrap.style.setProperty('display', 'inline-flex', 'important');
                        } else {
                            varianceWrap.style.setProperty('display', 'none', 'important');
                            if (diff === 0 || absDiff > maxAuthorizedVariance) {
                                allowVarianceCb.checked = false;
                            }
                        }
                    }

                    const varianceOk = canAuthorizeVariance && Boolean(allowVarianceCb?.checked);
                    const diffBadge = document.getElementById('brs-mm-diff');
                    const exactOk = erpIds.length > 0 && bankIds.length > 0 && diff === 0 && erpSum !== 0;
                    const ok = exactOk || varianceOk;
                    if (exactOk) {
                        diffBadge.textContent = 'Balanced: ₹0.00 (Ready to Match)';
                    } else if (varianceOk) {
                        diffBadge.textContent = 'Authorized Variance: ' + fmtMoney(diff) + ' (Ready to Match)';
                    } else {
                        diffBadge.textContent = 'Diff: ' + fmtMoney(diff);
                    }
                    diffBadge.className = 'brs-diff-badge ' + (ok ? 'brs-diff-ok' : 'brs-diff-bad');

                    const hidden = document.getElementById('brs-manual-hidden-inputs');
                    if (hidden) {
                        hidden.innerHTML = '';
                        erpIds.forEach((id) => {
                            const i = document.createElement('input');
                            i.type = 'hidden'; i.name = 'erp_entry_ids[]'; i.value = id;
                            hidden.appendChild(i);
                        });
                        bankIds.forEach((id) => {
                            const i = document.createElement('input');
                            i.type = 'hidden'; i.name = 'bank_line_ids[]'; i.value = id;
                            hidden.appendChild(i);
                        });
                    }
                    const preview = document.getElementById('brs-mm-sel-preview');
                    if (preview) {
                        if (erpIds.length > 0 || bankIds.length > 0) {
                            const eLabels = erpIds.slice(0, 5).map((id) => state.erp[id].label || ('#' + id));
                            const bLabels = bankIds.slice(0, 5).map((id) => state.bank[id].label || ('#' + id));
                            if (erpIds.length > 5) eLabels.push('+' + (erpIds.length - 5) + ' more');
                            if (bankIds.length > 5) bLabels.push('+' + (bankIds.length - 5) + ' more');
                            preview.textContent = 'Selected — ERP: ' + (eLabels.join(', ') || 'none') + '  ↔  Bank: ' + (bLabels.join(', ') || 'none');
                            preview.style.display = 'block';
                        } else {
                            preview.style.display = 'none';
                            preview.textContent = '';
                        }
                    }

                    document.querySelectorAll('input.brs-mm-cb').forEach((cb) => {
                        const side = cb.dataset.side, id = cb.dataset.id;
                        const checked = Boolean(state[side] && state[side][id]);
                        cb.checked = checked;
                        cb.closest('tr')?.classList.toggle('brs-row-selected', checked);
                    });
                };

                @if(session('brs_clear_manual_selection'))
                    state = { erp: {}, bank: {} };
                    saveState();
                @endif

                allowVarianceCb?.addEventListener('change', render);
                noteInput?.addEventListener('input', hideError);
                matchForm?.addEventListener('submit', (e) => {
                    const { erpIds, bankIds, erpSum, bankSum, diff } = computeTotals();
                    const absDiff = Math.abs(diff);
                    if (erpIds.length === 0 || bankIds.length === 0) {
                        e.preventDefault();
                        showError('Select at least 1 ERP Cash Book row and 1 Bank Statement row before clicking Link & Match Selected.');
                        return;
                    }
                    if (erpSum === 0 || bankSum === 0) {
                        e.preventDefault();
                        showError('Selected net total must not be ₹0.00 on either side.');
                        return;
                    }
                    if (diff !== 0) {
                        if (absDiff > maxAuthorizedVariance) {
                            e.preventDefault();
                            showError('Difference is ' + fmtMoney(diff) + '. The whole-group difference must not exceed ' + fmtMoney(maxAuthorizedVariance) + '; check the rows or split selection.');
                            return;
                        }
                        if (!allowVarianceCb?.checked) {
                            e.preventDefault();
                            showError('Difference is ' + fmtMoney(diff) + '. Tick "Authorize ' + fmtMoney(absDiff) + ' variance" above if this is an intentional rounding/commission difference, then click Link & Match Selected.');
                            allowVarianceCb?.focus();
                            return;
                        }
                    }
                    if (!noteInput || !noteInput.value.trim()) {
                        e.preventDefault();
                        showError('Please enter an Audit reason before linking (e.g. Verified LC commission ₹0.01 rounding).');
                        noteInput?.focus();
                    }
                });

                document.querySelectorAll('input.brs-mm-cb').forEach((cb) => {
                    cb.addEventListener('change', () => {
                        const side = cb.dataset.side, id = cb.dataset.id;
                        if (cb.checked) {
                            state[side][id] = { paise: Number(cb.dataset.paise), label: cb.dataset.label };
                        } else {
                            delete state[side][id];
                        }
                        saveState();
                        render();
                    });
                });
                document.querySelectorAll('tr.brs-mm-clickable-row').forEach((row) => {
                    row.addEventListener('click', (e) => {
                        if (e.target.closest('a,button,input,select,textarea,label,summary')) return;
                        if (window.getSelection && String(window.getSelection()).trim().length > 0) return;
                        const cb = row.querySelector('input.brs-mm-cb');
                        if (!cb) return;
                        cb.checked = !cb.checked;
                        cb.dispatchEvent(new Event('change'));
                    });
                });
                const renderDayStrip = (tableId, stripId, fromName, toName, formId) => {
                    const strip = document.getElementById(stripId);
                    const form = document.getElementById(formId);
                    const table = document.getElementById(tableId);
                    if (!strip || !form || !table) return;
                    const counts = new Map();
                    table.querySelectorAll('tr[data-mm-date]').forEach((tr) => {
                        const d = tr.dataset.mmDate;
                        const lbl = tr.dataset.mmDateLabel || d;
                        const prev = counts.get(d);
                        counts.set(d, { label: lbl, count: (prev ? prev.count : 0) + 1 });
                    });
                    if (counts.size <= 1) { strip.innerHTML = ''; return; }
                    strip.innerHTML = '<span class="brs-mm-day-lbl">Day:</span>';
                    Array.from(counts.entries()).slice(0, 7).forEach(([iso, info]) => {
                        const btn = document.createElement('button');
                        btn.type = 'button';
                        btn.className = 'brs-mm-day-chip';
                        btn.textContent = info.label + ' (' + info.count + ')';
                        btn.title = 'Filter to ' + iso;
                        btn.addEventListener('click', () => {
                            const fIn = form.querySelector('input[name="' + fromName + '"]');
                            const tIn = form.querySelector('input[name="' + toName + '"]');
                            if (fIn && tIn) {
                                fIn.value = iso;
                                tIn.value = iso;
                                form.submit();
                            }
                        });
                        strip.appendChild(btn);
                    });
                };
                renderDayStrip('brs-mm-erp-table', 'brs-mm-erp-days', 'erp_from', 'erp_to', 'brs-mm-erp-filter-form');
                renderDayStrip('brs-mm-bank-table', 'brs-mm-bank-days', 'bank_from', 'bank_to', 'brs-mm-bank-filter-form');
                document.getElementById('brs-mm-clear')?.addEventListener('click', () => {
                    state = { erp: {}, bank: {} };
                    if (allowVarianceCb) allowVarianceCb.checked = false;
                    saveState();
                    render();
                });
                document.querySelectorAll('button[data-find-amt]').forEach((btn) => {
                    btn.addEventListener('click', () => {
                        const input = document.getElementById('brs-mm-bank-q-input');
                        const form = document.getElementById('brs-mm-bank-filter-form');
                        if (input && form && btn.dataset.findAmt) {
                            input.value = btn.dataset.findAmt.replace(/\.00$/, '');
                            form.submit();
                        }
                    });
                });
                document.querySelectorAll('button[data-find-erp-amt]').forEach((btn) => {
                    btn.addEventListener('click', () => {
                        const input = document.getElementById('brs-mm-erp-q-input');
                        const form = document.getElementById('brs-mm-erp-filter-form');
                        if (input && form && btn.dataset.findErpAmt) {
                            input.value = btn.dataset.findErpAmt.replace(/\.00$/, '');
                            form.submit();
                        }
                    });
                });
                document.querySelectorAll('.brs-reason-chip').forEach((btn) => {
                    btn.addEventListener('click', () => {
                        const target = document.getElementById(btn.dataset.fillTarget || 'brs-mm-note');
                        if (target && btn.dataset.reason) {
                            target.value = btn.dataset.reason;
                            hideError();
                            target.focus();
                            try { target.setSelectionRange(target.value.length, target.value.length); } catch (e) {}
                        }
                    });
                });
                @include('operations.brs-suggestion-search')
                document.querySelectorAll('.brs-load-pair-btn').forEach((btn) => {
                    btn.addEventListener('click', () => {
                        try {
                            const sug = JSON.parse(btn.dataset.pair || '{}');
                            if (!sug.erp_id || !Array.isArray(sug.bank_lines) || sug.bank_lines.length === 0) return;
                            state = { erp: {}, bank: {} };
                            state.erp[String(sug.erp_id)] = { paise: Number(sug.erp_paise), label: sug.erp_label };
                            sug.bank_lines.forEach((bl) => {
                                state.bank[String(bl.id)] = { paise: Number(bl.paise), label: bl.label };
                            });
                            if (allowVarianceCb) allowVarianceCb.checked = false;
                            if (noteInput && !noteInput.value.trim()) {
                                noteInput.placeholder = 'Choose a reason after checking the advice';
                            }
                            const manual = document.getElementById('brs-staff-manual');
                            if (manual) manual.open = true;
                            saveState();
                            render();
                            if (!workbench?.classList.contains('is-expanded')) {
                                document.getElementById('brs-manual-match-form')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                            }
                        } catch (e) {}
                    });
                });
                const workbench = document.getElementById('brs-mm-workbench');
                const expandBtn = document.getElementById('brs-mm-expand-btn');
                const expandKey = 'brs_mm_expanded_{{ $session->id }}';
                const setExpanded = (on) => {
                    if (!workbench || !expandBtn) return;
                    workbench.classList.toggle('is-expanded', on);
                    document.body.style.overflow = on ? 'hidden' : '';
                    expandBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
                    const lbl = expandBtn.querySelector('.brs-expand-label');
                    if (lbl) lbl.textContent = on ? 'Exit Full Screen' : 'Expand';
                    try {
                        if (on) sessionStorage.setItem(expandKey, '1');
                        else sessionStorage.removeItem(expandKey);
                    } catch (e) {}
                };
                expandBtn?.addEventListener('click', () => setExpanded(!workbench?.classList.contains('is-expanded')));
                document.addEventListener('keydown', (e) => {
                    if (e.key === 'Escape' && workbench?.classList.contains('is-expanded')) {
                        setExpanded(false);
                    }
                });
                const inlineErr = document.getElementById('brs-mm-inline-error');
                if (inlineErr) {
                    setExpanded(false);
                } else {
                    try {
                        if (sessionStorage.getItem(expandKey) === '1' && (document.getElementById('brs-staff-manual')?.open ?? true)) setExpanded(true);
                    } catch (e) {}
                }
                render();
                if (inlineErr) {
                    inlineErr.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
            })();
            </script>
        @elseif($tab === 'date_diff')
            <form class="statement-filters" method="GET" action="{{ route('brs.show', $session) }}">
                <input type="hidden" name="tab" value="date_diff">
                <label>Date Gap
                    <select name="date_lag">
                        @foreach(\App\Services\BrsDateDifferenceReportService::LAG_FILTERS as $key => $label)
                            <option value="{{ $key }}" @selected(($dateDiffLag ?? 'all') === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Match Type
                    <select name="match_source">
                        @foreach(\App\Services\BrsDateDifferenceReportService::SOURCE_FILTERS as $key => $label)
                            <option value="{{ $key }}" @selected(($dateDiffSource ?? 'all') === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Search Ref / Party / Narration / Reason
                    <input name="q" value="{{ $q }}" placeholder="Cheque no, UTR, CESC, rule or approver..." maxlength="100">
                </label>
                <button class="button primary">Filter</button>
                @if($q !== '' || ($dateDiffLag ?? 'all') !== 'all' || ($dateDiffSource ?? 'all') !== 'all')
                    <a class="text-link" href="{{ route('brs.show', [$session, 'tab' => 'date_diff']) }}">Reset</a>
                @endif
            </form>

            @if($dateDiffStats)
            <div class="brs-manual-summary">
                <span><strong>Matched Groups with Date Gap:</strong> {{ number_format($dateDiffStats['group_count']) }}</span>
                <span><strong>ERP / Bank Rows:</strong> {{ number_format($dateDiffStats['erp_count']) }} / {{ number_format($dateDiffStats['bank_count']) }}</span>
                <span><strong>Total Value (ERP):</strong> ₹{{ \App\Support\Money::format($dateDiffStats['erp_amount']) }}</span>
                <span><strong>Bank Later:</strong> {{ number_format($dateDiffStats['bank_later_groups']) }} · <strong>Bank Earlier:</strong> {{ number_format($dateDiffStats['bank_earlier_groups']) }} @if($dateDiffStats['mixed_groups'] > 0) · <strong>Mixed:</strong> {{ number_format($dateDiffStats['mixed_groups']) }} @endif</span>
                <span><strong>Auto / Manual:</strong> {{ number_format($dateDiffStats['auto_groups']) }} / {{ number_format($dateDiffStats['manual_groups']) }}</span>
                <span><strong>Max Gap:</strong> {{ number_format($dateDiffStats['max_abs_lag']) }} day{{ $dateDiffStats['max_abs_lag'] === 1 ? '' : 's' }}</span>
            </div>
            @endif

            @if($dateDiffGroups && $dateDiffGroups->total() > 0)
            <div class="table-scroll">
                <table class="enterprise-table" id="brs-date-diff-table">
                    <thead>
                        <tr>
                            <th>Date Gap (Bank − ERP)</th>
                            <th>ERP Cash Book Side</th>
                            <th>Bank Statement Side</th>
                            <th>Why It Was Matched</th>
                        </tr>
                    </thead>
                    <tbody>
                    @foreach($dateDiffGroups as $grp)
                        @php
                            $lagClass = $grp['lag_kind'] === 'bank_later' ? 'brs-lag-later' : ($grp['lag_kind'] === 'bank_earlier' ? 'brs-lag-earlier' : 'brs-lag-mixed');
                        @endphp
                        <tr>
                            <td>
                                <span class="brs-lag-badge {{ $lagClass }}">{{ $grp['lag_label'] }}</span>
                                <small><strong>ERP:</strong> {{ $grp['erp_date_label'] }}</small>
                                <small><strong>Bank:</strong> {{ $grp['bank_date_label'] }}</small>
                                <small class="muted">{{ $grp['cardinality'] }} match · {{ $grp['is_manual'] ? 'Manual' : 'Auto' }}</small>
                            </td>
                            <td>
                                <div class="brs-paired-list">
                                @foreach($grp['erp_rows'] as $erp)
                                    <div class="brs-paired-item">
                                        <div><strong>Row {{ $erp->source_row }}</strong> · {{ $erp->entry_date->format('d M Y') }} · <strong class="no-wrap">₹{{ \App\Support\Money::format($erp->amount) }} {{ $erp->bank_direction }}</strong></div>
                                        <small><strong>{{ $erp->vendor_name ?: '—' }}</strong></small>
                                        <small>{{ $erp->invoice_num ?: '—' }}{{ $erp->reference ? ' · Ref '.$erp->reference : '' }}</small>
                                        @if($erp->description)<small>{{ \Illuminate\Support\Str::limit($erp->description, 90) }}</small>@endif
                                    </div>
                                @endforeach
                                </div>
                            </td>
                            <td>
                                <div class="brs-paired-list">
                                @foreach($grp['bank_states'] as $bs)
                                    @php $sl = $bs->statementLine; @endphp
                                    @if($sl)
                                    <div class="brs-paired-item">
                                        <div><strong>Row {{ $sl->source_row }}</strong> · {{ $sl->value_date->format('d M Y') }} · <strong class="no-wrap">₹{{ \App\Support\Money::format($sl->amount) }} {{ $sl->direction }}</strong></div>
                                        <small>{{ $sl->statement_transaction_id ?: 'No ID' }}</small>
                                        <small>{{ $sl->narration }}</small>
                                    </div>
                                    @endif
                                @endforeach
                                </div>
                            </td>
                            <td>
                                <span class="status-badge">{{ $grp['is_manual'] ? 'Manually Reconciled' : 'Auto-Reconciled' }}</span>
                                <div style="margin-top:4px">{{ $grp['why_matched'] }}</div>
                                <small class="brs-why-meta">Rule: <code>{{ $grp['match_rule'] ?: 'matched' }}</code> @if($grp['variance_paise'] !== 0) · Variance: ₹{{ \App\Support\Money::format(\App\Services\BankStatementParser::decimal($grp['variance_paise'])) }} @else · Exact ₹0.00 diff @endif</small>
                                @if($grp['is_manual'] && $grp['matched_at'])
                                    <small class="muted">Paired on {{ $grp['matched_at'] }}</small>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            <div class="pagination-bar">{{ $dateDiffGroups->links() }}</div>
            @else
            <p class="empty-results">No matched transactions have an ERP vs Bank date difference matching these filters.</p>
            @endif
        @elseif($tab === 'manual_matched')
            <form class="statement-filters" method="GET" action="{{ route('brs.show', $session) }}">
                <input type="hidden" name="tab" value="manual_matched">
                <label>Search Manual Matches & Audit Criteria<input name="q" value="{{ $q }}" placeholder="Party, invoice, bank narration, approver or reason..." maxlength="100"></label>
                <button class="button primary">Filter</button>
                @if($q !== '')
                    <a class="text-link" href="{{ route('brs.show', [$session, 'tab' => 'manual_matched']) }}">Reset</a>
                @endif
            </form>

            @if($manualStats)
            <div class="brs-manual-summary">
                <span><strong>Matched Groups:</strong> {{ number_format($manualStats['group_count']) }}</span>
                <span><strong>ERP Reconciled:</strong> {{ number_format($manualStats['erp_count']) }} (₹{{ \App\Support\Money::format($manualStats['erp_amount']) }})</span>
                <span><strong>Bank Reconciled:</strong> {{ number_format($manualStats['bank_count']) }} (₹{{ \App\Support\Money::format($manualStats['bank_amount']) }})</span>
                <span><strong>Exact Matches:</strong> {{ number_format($manualStats['exact_groups']) }}</span>
                <span><strong>Authorized Variances:</strong> {{ number_format($manualStats['variance_groups']) }} (₹{{ \App\Support\Money::format($manualStats['variance_total']) }})</span>
                <span class="muted">Use <strong>Print Section Report</strong> above to print a signed audit sheet for management.</span>
            </div>
            @endif

            @if($manualGroups && $manualGroups->total() > 0)
            <div class="table-scroll">
                <table class="enterprise-table" id="brs-manual-audit-table">
                    <thead>
                        <tr>
                            <th>Match & Sign-Off</th>
                            <th>ERP Cash Book Side</th>
                            <th>Bank Statement Side</th>
                            <th>Criteria, Variance & Audit Reason</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                    @foreach($manualGroups as $grp)
                        <tr>
                            <td>
                                <span class="status-badge">{{ $grp['status'] === 'batch_matched' ? 'Batch Matched' : 'Manually Matched' }} ({{ $grp['cardinality'] }})</span>
                                <small><strong>By:</strong> {{ $grp['matched_by'] }}</small>
                                <small><strong>On:</strong> {{ $grp['matched_at'] }}</small>
                                <small class="muted">Group: {{ \Illuminate\Support\Str::limit($grp['group_id'], 13, '…') }}</small>
                            </td>
                            <td>
                                <div class="brs-paired-list">
                                @foreach($grp['erp_rows'] as $erp)
                                    <div class="brs-paired-item">
                                        <div><strong>Row {{ $erp->source_row }}</strong> · {{ $erp->entry_date->format('d M Y') }} · <strong class="no-wrap">₹{{ \App\Support\Money::format($erp->amount) }} {{ $erp->bank_direction }}</strong></div>
                                        <small><strong>{{ $erp->vendor_name ?: '—' }}</strong></small>
                                        <small>{{ $erp->invoice_num ?: '—' }}{{ $erp->reference ? ' · Ref '.$erp->reference : '' }}</small>
                                        @if($erp->description)<small>{{ \Illuminate\Support\Str::limit($erp->description, 75) }}</small>@endif
                                    </div>
                                @endforeach
                                </div>
                            </td>
                            <td>
                                <div class="brs-paired-list">
                                @foreach($grp['bank_states'] as $bs)
                                    @php $sl = $bs->statementLine; @endphp
                                    @if($sl)
                                    <div class="brs-paired-item">
                                        <div><strong>Row {{ $sl->source_row }}</strong> · {{ $sl->value_date->format('d M Y') }} · <strong class="no-wrap">₹{{ \App\Support\Money::format($sl->amount) }} {{ $sl->direction }}</strong></div>
                                        <small>{{ $sl->statement_transaction_id ?: 'No ID' }}</small>
                                        <small>{{ $sl->narration }}</small>
                                    </div>
                                    @endif
                                @endforeach
                                </div>
                            </td>
                            <td>
                                <span class="status-badge {{ $grp['variance_authorized'] ? 'brs-criteria-var' : '' }}">{{ $grp['criteria_label'] }}</span>
                                <small>ERP Net: ₹{{ \App\Support\Money::format(\App\Services\BankStatementParser::decimal($grp['erp_net_paise'])) }} · Bank Net: ₹{{ \App\Support\Money::format(\App\Services\BankStatementParser::decimal($grp['bank_net_paise'])) }}</small>
                                <div><strong>Audit Reason:</strong> {{ $grp['note'] ?: '—' }}</div>
                            </td>
                            <td>
                                @if($canEditManual)
                                <form method="POST" action="{{ route('brs.unmatch', $session) }}" onsubmit="return confirm('Unmatch this manual pair and return rows to open exceptions?');">@csrf
                                    <input type="hidden" name="match_group_id" value="{{ $grp['group_id'] }}">
                                    <input type="hidden" name="unmatch_note" value="Unmatched from Manual Register">
                                    <button class="button secondary" type="submit">Unmatch</button>
                                </form>
                                @else
                                <span class="muted">View only</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            <div class="pagination-bar">{{ $manualGroups->links() }}</div>
            @else
            <p class="empty-results">No transactions have been manually reconciled in this session yet. Pair open rows in the <strong>Side-by-Side Manual Match</strong> tab to record them here.</p>
            @endif
        @else
        <form class="statement-filters" method="GET" action="{{ route('brs.show', $session) }}">
            <input type="hidden" name="tab" value="{{ $tab }}">
            @if($tab === 'matched')
                <label>Matching method<select name="method">@foreach(\App\Services\DirectBrsFilters::METHODS as $key=>$label)<option value="{{ $key }}" @selected(request('method','all')===$key)>{{ $label }}</option>@endforeach</select></label>
                <label>From<input type="date" name="from" value="{{ request('from') }}"></label>
                <label>To<input type="date" name="to" value="{{ request('to') }}"></label>
                <label>Direction<select name="dir">@foreach(['ALL'=>'Both directions','DR'=>'Bank debit','CR'=>'Bank credit'] as $key=>$label)<option value="{{ $key }}" @selected(request('dir','ALL')===$key)>{{ $label }}</option>@endforeach</select></label>
                <label>Minimum amount<input type="number" step="0.01" min="0" name="amount_min" value="{{ request('amount_min') }}"></label>
                <label>Maximum amount<input type="number" step="0.01" min="0" name="amount_max" value="{{ request('amount_max') }}"></label>
                <label>Sort by<select name="sort">@foreach(['date'=>'Date','source_row'=>'Source row','amount'=>'Amount','party'=>'Party / narration','rule'=>'Matching rule'] as $key=>$label)<option value="{{ $key }}" @selected(request('sort','date')===$key)>{{ $label }}</option>@endforeach</select></label>
                <label>Order<select name="order"><option value="asc" @selected(request('order','asc')==='asc')>Ascending</option><option value="desc" @selected(request('order')==='desc')>Descending</option></select></label>
            @endif
            @if($tab === 'ready' || $tab === 'variances')
            <label>Filter Bucket<select name="rule">
                <option value="all" @selected(($rule ?? 'all') === 'all')>{{ $tab === 'ready' ? 'All Verified Pairs' : 'All Variances & Conflicts' }}</option>
                <option value="payment_response_review" @selected(($rule ?? 'all') === 'payment_response_review')>H2H Response Links Only</option>
                <option value="amount_date_vendor_review" @selected(($rule ?? 'all') === 'amount_date_vendor_review')>Amount + Date + Party Review</option>
                <option value="vendor_batch_sum_review" @selected(($rule ?? 'all') === 'vendor_batch_sum_review')>N:1 Consolidated Payroll / Vendor Batches</option>
                <option value="delayed_clearing_review" @selected(($rule ?? 'all') === 'delayed_clearing_review')>Delayed Clearings (4–15d)</option>
                <option value="split_bank_tranche_review" @selected(($rule ?? 'all') === 'split_bank_tranche_review')>1:N Split Bank Tranches</option>
                <option value="equal_amount_party_review" @selected(($rule ?? 'all') === 'equal_amount_party_review')>Equal-Amount Duplicate Party Pairs</option>
                <option value="mismatch" @selected(($rule ?? 'all') === 'mismatch')>Amount / Date / Ambiguous Only</option>
            </select></label>
            @endif
            <label>Search Ref / Party / Narration<input name="q" value="{{ request('q') }}" placeholder="Check no, UTR, vendor or invoice" maxlength="100"></label>
            <button class="button primary">Filter</button>
            <a class="text-link" href="{{ route('brs.show', [$session, 'tab'=>$tab]) }}">Reset</a>
        </form>

        @if($erpRows->total() > 0)
        @can('reconciliation.approve')
            @if($canConfirm && in_array($tab, ['ready', 'variances'], true) && $erpRows->getCollection()->contains('brs_status', 'review'))
            @if($tab === 'ready' && !request('q'))
            <form id="brs-approve-all" class="statement-approval" method="POST" action="{{ route('brs.approve-all', $session) }}">@csrf
                <input type="hidden" name="review_token" value="{{ $reviewToken }}">
                <input type="hidden" name="rule" value="{{ $rule ?? 'all' }}">
                <div>
                    <h3>Confirm {{ number_format($erpRows->total()) }} reviewed ERP rows</h3>
                    <p class="muted">Confirms every page in this rule bucket. Groups are indivisible. Verify the source evidence before confirming; this does not resolve source balance errors.</p>
                </div>
                <label for="brs-approve-all-note">Finance verification and approval reason<textarea id="brs-approve-all-note" name="approval_note" maxlength="2000" required>{{ old('approval_note') }}</textarea></label>
                <button class="button primary">Confirm all {{ number_format($erpRows->total()) }} reviewed rows</button>
            </form>
            @else
                <p class="muted">Bulk confirmation is available in Ready to Confirm with no text search. Selected groups can be confirmed below.</p>
            @endif
            <form id="brs-approve-review" class="statement-approval" method="POST" action="{{ route('brs.approve-review', $session) }}">@csrf
                <input type="hidden" name="review_token" value="{{ $reviewToken }}">
                <div>
                    <h3>Or confirm selected pairs on this page</h3>
                    <p class="muted">Select up to 50 individual pairs or batches below.</p>
                    <label class="statement-select"><input type="checkbox" id="brs-select-all-review"> Select all review pairs on this page</label>
                </div>
                <label for="brs-approval-note">Page approval reason<textarea id="brs-approval-note" name="approval_note" maxlength="2000" required placeholder="e.g. Verified supplier name, amount and clearing date on bank portal">{{ old('approval_note') }}</textarea></label>
                <button class="button secondary">Approve selected review pairs</button>
            </form>
            <script>
                document.getElementById('brs-select-all-review')?.addEventListener('change', function () {
                    document.querySelectorAll('#brs-approve-review-table input.brs-review-cb').forEach((cb) => {
                        cb.checked = this.checked;
                    });
                });
            </script>
            @endif
        @endcan
        <h3>ERP Cash Book Entries ({{ $erpRows->total() }})</h3>
        <div class="table-scroll" id="brs-approve-review-table">
            <table class="enterprise-table">
                <thead><tr><th>Date &amp; Row</th><th>Invoice / Ref</th><th>Party / Description</th><th class="amount">Bank Side &amp; Amt</th><th>BRS Result &amp; Counter-Line</th><th>Resolution</th></tr></thead>
                <tbody>
                @foreach($erpRows as $erp)
                    <tr>
                        <td><strong>{{ $erp->entry_date->format('d M Y') }}</strong><small>Row {{ $erp->source_row }}</small></td>
                        <td><strong>{{ $erp->reference ?: '—' }}</strong><small>{{ $erp->invoice_num ?: 'No invoice' }}</small></td>
                        <td>{{ $erp->vendor_name ?: '—' }}<small>{{ $erp->description }}</small></td>
                        <td class="amount no-wrap">₹{{ \App\Support\Money::format($erp->amount) }}<small>{{ $erp->bank_direction }} (ERP {{ $erp->erp_direction }})</small></td>
                        <td>
                            <span class="status-badge">{{ $erpStatuses[$erp->brs_status] ?? $erp->brs_status }}</span>
                            <small>{{ $erp->match_evidence['explanation'] ?? $erp->discrepancy_type }}</small>
                            @if(!empty($erp->match_evidence['payment_bridge']))
                                @php $bridgeProof = $erp->match_evidence['payment_bridge']; @endphp
                                <small><strong>H2H Bridge:</strong> Payment #{{ $bridgeProof['payment_id'] }} · Inv {{ $bridgeProof['invoice_id'] ?: 'N/A' }} ({{ $bridgeProof['link'] }})</small>
                                @if(isset($bridgeProof['source_row']))<small>Response file #{{ $bridgeProof['bank_file_id'] }}, row {{ $bridgeProof['source_row'] }} · {{ $bridgeProof['outcome'] }}</small>@endif
                            @endif
                            @if(($erp->match_evidence['individual_allocation_known'] ?? true) === false)
                                <details><summary>Whole-group allocation evidence</summary>
                                    <small>ERP source rows: {{ collect($erp->match_evidence['erp_entry_ids'] ?? [])->map(fn($id) => $groupErpRows[$id] ?? $id)->implode(', ') }}</small>
                                    <small>Bank source rows: {{ collect($erp->match_evidence['group_statement_line_ids'] ?? [])->map(fn($id) => $groupBankRows[$id] ?? $id)->implode(', ') }}</small>
                                    <small>The group total reconciles. Individual invoice-to-tranche allocation is not inferred.</small>
                                </details>
                            @elseif($erp->statementLine)
                                <small>Bank Row {{ $erp->statementLine->source_row }} ({{ $erp->statementLine->value_date->format('d M Y') }})</small>
                            @endif
                            @can('reconciliation.approve')
                                @if($canConfirm && in_array($tab, ['ready', 'variances'], true) && $erp->brs_status === 'review' && $erp->matched_statement_line_id)
                                    <label class="statement-select"><input type="checkbox" class="brs-review-cb" form="brs-approve-review" name="erp_entry_ids[]" value="{{ $erp->id }}"> Confirm pair #{{ $erp->source_row }}</label>
                                @endif
                            @endcan
                        </td>
                        <td>
                            @php $erpFinal = $isAutomatic && in_array($erp->brs_status, ['matched','batch_matched'], true) && $erp->match_rule !== 'manual_side_by_side'; @endphp
                            <span class="muted">{{ $erpFinal ? 'Finalized automatically' : ($erp->match_rule === 'manual_side_by_side' ? 'Manually Paired' : ($resolutions[$erp->resolution_status] ?? $erp->resolution_status)) }}</span>
                            @if($erp->review_note)<small>{{ $erp->review_note }}</small>@endif
                            @can('reconciliation.approve')
                                @if($erp->match_rule === 'manual_side_by_side' && $erp->match_group_id && in_array($erp->brs_status, ['matched','batch_matched'], true))
                                <form method="POST" action="{{ route('brs.unmatch', $session) }}" style="margin-top:6px">@csrf
                                    <input type="hidden" name="match_group_id" value="{{ $erp->match_group_id }}">
                                    <input type="hidden" name="unmatch_note" value="Unmatched via portal">
                                    <button class="button secondary" type="submit">Unmatch</button>
                                </form>
                                @endif
                            @endcan
                            @can('reconciliation.review')
                            @if(!$erpFinal && $erp->match_rule !== 'manual_side_by_side')
                            <details><summary>Tag / Note</summary>
                                <form method="POST" action="{{ route('brs.resolve', $session) }}">@csrf
                                    <input type="hidden" name="side" value="erp">
                                    <input type="hidden" name="target_id" value="{{ $erp->id }}">
                                    <select name="resolution_status">@foreach($resolutions as $rk=>$rv)<option value="{{ $rk }}" @selected($erp->resolution_status===$rk)>{{ $rv }}</option>@endforeach</select>
                                    <textarea name="review_note" maxlength="2000" required placeholder="Note discrepancy action">{{ $erp->review_note }}</textarea>
                                    <button class="button secondary">Save</button>
                                </form>
                            </details>
                            @endif
                            @endcan
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <div class="pagination-bar">{{ $erpRows->links() }}</div>
        @endif

        @if($stmtRows->total() > 0)
        <h3>Bank Statement Entries ({{ $stmtRows->total() }})</h3>
        <div class="table-scroll">
            <table class="enterprise-table">
                <thead><tr><th>Value Date &amp; Row</th><th>Statement ID &amp; Description</th><th class="amount">Dir &amp; Amount</th><th>Discrepancy Status</th><th>Resolution</th></tr></thead>
                <tbody>
                @foreach($stmtRows as $stState)
                    @php $sl = $stState->statementLine; @endphp
                    @if($sl)
                    <tr>
                        <td><strong>{{ $sl->value_date->format('d M Y') }}</strong><small>Row {{ $sl->source_row }}</small></td>
                        <td><small>{{ $sl->statement_transaction_id ?: 'No ID' }}</small><div>{{ $sl->narration }}</div></td>
                        <td class="amount no-wrap">₹{{ \App\Support\Money::format($sl->amount) }}<small>{{ $sl->direction }}</small></td>
                        <td>
                            <span class="status-badge">{{ $stmtStatuses[$stState->brs_status] ?? $stState->brs_status }}</span>
                            <small>{{ $stState->discrepancy_note }}</small>
                            @if((string) $stState->variance_amount !== '0.00' && (string) $stState->variance_amount !== '0')<small><strong>Variance: ₹{{ \App\Support\Money::format($stState->variance_amount) }}</strong></small>@endif
                            @if($stState->erpEntry)<small>ERP Row {{ $stState->erpEntry->source_row }} ({{ $stState->erpEntry->reference ?: $stState->erpEntry->invoice_num }})</small>@endif
                        </td>
                        <td>
                            @php $bankFinal = $isAutomatic && in_array($stState->brs_status, ['matched','batch_matched'], true); @endphp
                            <span class="muted">{{ $bankFinal ? 'Finalized automatically' : ($resolutions[$stState->resolution_status] ?? $stState->resolution_status) }}</span>
                            @if($stState->review_note)<small>{{ $stState->review_note }}</small>@endif
                            @can('reconciliation.review')
                            @if(!$bankFinal)
                            <details><summary>Tag / Note</summary>
                                <form method="POST" action="{{ route('brs.resolve', $session) }}">@csrf
                                    <input type="hidden" name="side" value="statement">
                                    <input type="hidden" name="target_id" value="{{ $stState->id }}">
                                    <select name="resolution_status">@foreach($resolutions as $rk=>$rv)<option value="{{ $rk }}" @selected($stState->resolution_status===$rk)>{{ $rv }}</option>@endforeach</select>
                                    <textarea name="review_note" maxlength="2000" required placeholder="e.g. Post Bank Charge JV / Escalate to Branch">{{ $stState->review_note }}</textarea>
                                    <button class="button secondary">Save</button>
                                </form>
                            </details>
                            @endif
                            @endcan
                        </td>
                    </tr>
                    @endif
                @endforeach
                </tbody>
            </table>
        </div>
        <div class="pagination-bar">{{ $stmtRows->links() }}</div>
        @endif

        @if($erpRows->total() === 0 && $stmtRows->total() === 0)
            <p class="empty-results">Zero entries in this discrepancy bucket.</p>
        @endif
        @endif
    </section>
    @endif
    @if($advanced)

    <details class="report-panel brs-accordion" id="brs-source-validation">
        <summary>
            <span class="brs-accordion-head">
                Period &amp; source validation
                @if($sourceIssues['has_issues'])
                    <span class="brs-issue-chip{{ $hasCriticalIssue ? ' is-critical' : '' }}">{{ $sourceIssues['count'] }} flagged</span>
                @endif
            </span>
            <span class="brs-accordion-meta">{{ $session->summary['period_from'] ?? 'Legacy' }} – {{ $session->summary['period_to'] ?? '—' }} · {{ $session->summary['erp_row_count'] ?? 0 }} ERP / {{ $session->summary['stmt_row_count'] ?? 0 }} bank · Opening diff: {{ ($session->summary['opening_difference'] ?? null) !== null ? '₹'.\App\Support\Money::format($session->summary['opening_difference']) : 'Unavailable' }} · {{ count($breaksList) }} break(s)</span>
        </summary>
        <div class="brs-accordion-body">
            <div class="brs-validation-grid">
                <div class="brs-validation-stat">
                    <span>Selected Period</span>
                    <strong>{{ $session->summary['period_from'] ?? 'Legacy' }} → {{ $session->summary['period_to'] ?? '—' }}</strong>
                    <small>Outside: {{ $session->summary['erp_outside_period'] ?? 0 }} ERP · {{ $session->summary['bank_outside_period'] ?? 0 }} bank</small>
                </div>
                <div class="brs-validation-stat">
                    <span>In-Period Rows</span>
                    <strong>{{ number_format($session->summary['erp_row_count'] ?? 0) }} ERP · {{ number_format($session->summary['stmt_row_count'] ?? 0) }} bank</strong>
                    <small>@if(($session->summary['bank_order_basis'] ?? 'source_row') !== 'source_row')Ordered by {{ str_replace('_', ' ', $session->summary['bank_order_basis']) }} (source rows kept)@else See All Rows tab for complete source @endif</small>
                </div>
                <div class="brs-validation-stat">
                    <span>Opening Difference</span>
                    <strong>{{ ($session->summary['opening_difference'] ?? null) !== null ? '₹'.\App\Support\Money::format($session->summary['opening_difference']) : 'Unavailable' }}</strong>
                    <small>Prior-period items tracked separately</small>
                </div>
                <div class="brs-validation-stat">
                    <span>Running-Balance Breaks</span>
                    <strong>{{ count($breaksList) }} break(s)</strong>
                    <small>{{ !empty($breaksList) && isset($session->summary['statement_breaks_total']) ? 'Net ₹'.\App\Support\Money::format($session->summary['statement_breaks_total']) : 'Continuous running balance' }}</small>
                </div>
            </div>
            @if($sourceIssues['has_issues'])
                <div class="brs-issues-bar{{ $hasCriticalIssue ? ' brs-issues-critical' : '' }}" style="margin-bottom:12px">
                    <div class="brs-issues-body" style="border-top:0;padding-top:10px">
                        <ul class="brs-issues-list">
                            @foreach($sourceIssues['items'] as $issue)
                                <li>
                                    <div class="brs-issue-copy">
                                        <strong>{{ $issue['title'] }}</strong>
                                        <span>{{ $issue['detail'] }}</span>
                                    </div>
                                    @if(!empty($issue['metric']))
                                        <div class="brs-issue-side">
                                            <span class="brs-issue-metric">{{ $issue['metric'] }}</span>
                                        </div>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </div>
                </div>
            @endif
            @if(!empty($breaksList))
                <details open>
                    <summary>Bank running-balance differences by source row ({{ count($breaksList) }})</summary>
                    <div class="brs-breaks-scroll">
                        <table class="enterprise-table">
                            <thead><tr><th>Source Row</th><th class="amount">Unexplained Difference (INR)</th></tr></thead>
                            <tbody>
                                @foreach($breaksList as $gap)
                                    <tr><td>Row {{ $gap['row'] }}</td><td class="amount no-wrap">₹{{ \App\Support\Money::format($gap['difference']) }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </details>
            @endif
            @if(!empty($ovStmts))
                <details style="margin-top:10px">
                    <summary>Overlapping bank statements ({{ count($ovStmts) }})</summary>
                    <div class="brs-breaks-scroll">
                        <table class="enterprise-table">
                            <thead><tr><th>Statement</th><th>Account</th><th>Period</th></tr></thead>
                            <tbody>
                                @foreach($ovStmts as $ovStmt)
                                    <tr>
                                        <td>Statement #{{ $ovStmt['statement_id'] ?? '—' }}</td>
                                        <td class="account-number">{{ $ovStmt['account_number'] ?? '—' }}</td>
                                        <td>{{ $ovStmt['date_from'] ?? '—' }} to {{ $ovStmt['date_to'] ?? '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </details>
            @endif
            <p class="muted" style="margin:12px 0 0">{{ $session->summary['payment_bridge']['response_records'] ?? 0 }} relevant payment responses found;
                {{ $session->summary['payment_bridge']['linked_erp_rows'] ?? 0 }} ERP rows have a unique eligible response link.
                Upload corresponding historical responses when CMS/UTR links are missing. Review notes do not alter financial matching or certify the report.</p>
        </div>
    </details>
    @endif
    <script>
        document.querySelectorAll('a[data-open-panel]').forEach(function (link) {
            link.addEventListener('click', function () {
                var target = document.getElementById(link.getAttribute('data-open-panel'));
                if (target && target.tagName === 'DETAILS') {
                    target.open = true;
                }
            });
        });
    </script>

    @if($advanced)
    <details class="report-panel brs-accordion">
        <summary>
            <span class="brs-accordion-head">Closing Balance Proof &amp; Unbooked Breakdown</span>
            <span class="brs-accordion-meta">
                @if(isset($session->summary['adjusted_proof_difference']))
                    Adjusted Proof Diff: <strong>₹{{ \App\Support\Money::format($session->summary['adjusted_proof_difference']) }}</strong>
                @else
                    Raw Proof Diff: <strong>{{ $session->proof_difference !== null ? '₹'.\App\Support\Money::format($session->proof_difference) : '—' }}</strong>
                @endif
                · Bank Closing: {{ $session->bank_closing_balance !== null ? '₹'.\App\Support\Money::format($session->bank_closing_balance) : 'N/A' }}
            </span>
        </summary>
        <div class="brs-accordion-body">
            <div class="table-scroll">
                <table class="enterprise-table">
                    <thead><tr><th>BRS Line Item</th><th class="amount">Amount (INR)</th><th>Interpretation</th></tr></thead>
                    <tbody>
                        @if(isset($session->summary['rounding_adjustments']) || isset($session->summary['manual_variance_net']))
                        <tr><td>Memo: Automatic rounding adjustment included in derived balance</td><td class="amount">₹{{ \App\Support\Money::format($session->summary['rounding_adjustments']['net'] ?? '0.00') }}</td><td>Signed bank minus ERP difference; counted once per allocation.</td></tr>
                        <tr><td>Memo: Manually authorized adjustment included in derived balance</td><td class="amount">₹{{ \App\Support\Money::format($session->summary['manual_variance_net'] ?? '0.00') }}</td><td>Recorded separately from automatic tolerance.</td></tr>
                        <tr><td>Proof difference before authorized adjustments</td><td class="amount">₹{{ \App\Support\Money::format($session->summary['unadjusted_proof_difference'] ?? $session->proof_difference) }}</td><td>Add the signed adjustments above, then subtract opening difference and statement breaks to obtain adjusted allocation proof.</td></tr>
                        @endif
                        <tr><td>Closing Balance as per Bank Statement ({{ $session->statement->original_filename }})</td><td class="amount no-wrap">{{ $session->bank_closing_balance !== null ? '₹'.\App\Support\Money::format($session->bank_closing_balance) : 'N/A' }}</td><td><small>Derived opening: {{ ($session->summary['bank_opening'] ?? null) !== null ? '₹'.\App\Support\Money::format($session->summary['bank_opening']) : '—' }}</small></td></tr>
                        <tr><td>Less: All Unresolved ERP Debits</td><td class="amount no-wrap">-₹{{ \App\Support\Money::format($proofTotals['erp_dr']) }}</td><td><small>@if($isAutomatic){{ $erpCounts['manual_action'] ?? 0 }} ERP exceptions across both directions @else {{ $erpCounts['unpresented'] ?? 0 }} unpresented + {{ ($erpCounts['review'] ?? 0) + ($erpCounts['ambiguous'] ?? 0) }} review/ambiguous @endif</small></td></tr>
                        <tr><td>Add: All Unresolved ERP Credits</td><td class="amount no-wrap">+₹{{ \App\Support\Money::format($proofTotals['erp_cr']) }}</td><td><small>Deposits / transfers in transit</small></td></tr>
                        <tr><td>Add: Unresolved Operational Bank Debits (SISO excluded)</td><td class="amount no-wrap">+₹{{ \App\Support\Money::format($sisoSummary['ops_unresolved_dr']) }}</td><td><small>Charges, GST ITC, Statutory Taxes, Operational Payouts</small></td></tr>
                        <tr><td>Less: Unresolved Operational Bank Credits (SISO excluded)</td><td class="amount no-wrap">-₹{{ \App\Support\Money::format($sisoSummary['ops_unresolved_cr']) }}</td><td><small>Customer Collections, Returns / Bounces CR</small></td></tr>
                        <tr><td>Sweep-In / Sweep-Out Facility (SISO Non-ERP Memo: In − Out)</td><td class="amount no-wrap">DR ₹{{ \App\Support\Money::format($sisoSummary['dr']) }} / CR -₹{{ \App\Support\Money::format($sisoSummary['cr']) }}</td><td><small>{{ $sisoSummary['count'] }} REVERSAL OF SI &amp; TRANSFER FROM row(s) separated from actual reconciliation (Net CR−DR: ₹{{ \App\Support\Money::format($sisoSummary['net']) }})</small></td></tr>
                        <tr><td><strong>Reconciled Book Balance (Derived from Bank)</strong></td><td class="amount no-wrap"><strong>{{ ($session->summary['reconciled_from_bank'] ?? null) !== null ? '₹'.\App\Support\Money::format($session->summary['reconciled_from_bank']) : '—' }}</strong></td><td><small>Compared against ERP Closing below</small></td></tr>
                        <tr><td>ERP Balance Calculated at Selected Cutoff ({{ $session->cashBook->original_filename }})</td><td class="amount no-wrap">{{ $session->erp_closing_balance !== null ? '₹'.\App\Support\Money::format($session->erp_closing_balance) : 'Not printed in ERP file' }}</td><td><small>Raw Proof Diff: {{ $session->proof_difference !== null ? '₹'.\App\Support\Money::format($session->proof_difference) : '—' }} · Matching Variances: ₹{{ \App\Support\Money::format($session->variance_amount) }}</small></td></tr>
                        @if(!empty($session->summary['adjusted_proof_difference']) || ($session->summary['statement_breaks_total'] ?? '0.00') !== '0.00')
                        @php
                            $sourceGapPaise = \App\Services\BankStatementParser::paise(\App\Support\Money::parse((string) ($session->summary['opening_difference'] ?? '0')) ?? '0.00')
                                + \App\Services\BankStatementParser::paise(\App\Support\Money::parse((string) ($session->summary['statement_breaks_total'] ?? '0')) ?? '0.00');
                        @endphp
                        <tr><td>Source Opening &amp; Statement Integrity Breaks (Excluded from Matching Diff)</td><td class="amount no-wrap">{{ $sourceGapPaise > 0 ? '-₹' : ($sourceGapPaise < 0 ? '+₹' : '₹') }}{{ \App\Support\Money::format(\App\Services\BankStatementParser::decimal(abs($sourceGapPaise))) }}</td><td><small>Prior-period opening gap (₹{{ \App\Support\Money::format($session->summary['opening_difference'] ?? '0.00') }}) + {{ count($session->summary['balance_breaks'] ?? []) }} statement running-balance break(s) (₹{{ \App\Support\Money::format($session->summary['statement_breaks_total'] ?? '0.00') }})</small></td></tr>
                        <tr><td><strong>Adjusted Allocation Proof Difference</strong></td><td class="amount no-wrap"><strong>{{ isset($session->summary['adjusted_proof_difference']) ? '₹'.\App\Support\Money::format($session->summary['adjusted_proof_difference']) : 'Unavailable' }}</strong></td><td><small>Raw proof − opening difference − statement breaks. Zero verifies allocation arithmetic; unresolved transactions and source errors still require resolution.</small></td></tr>
                        @endif
                    </tbody>
                </table>
            </div>
            @if(!empty($session->summary['unbooked_buckets']))
            @php
                $opsBuckets = collect($session->summary['unbooked_buckets'])->except(['EOD Sweep (REVERSAL OF SI)', 'Zonal Pool Credits (TRANSFER FROM)']);
            @endphp
            @if($opsBuckets->isNotEmpty())
            <details style="margin-top:12px"><summary>Operational Unbooked Bank Statement Breakdown (Excludes SISO Sweeps)</summary>
                <div class="table-scroll" style="margin-top:8px"><table class="enterprise-table"><thead><tr><th>Bank Nature / GL Category</th><th>Rows</th><th class="amount">Unbooked Debits</th><th class="amount">Unbooked Credits</th></tr></thead><tbody>
                    @foreach($opsBuckets as $label => $bucket)
                    <tr><td>{{ $label }}</td><td>{{ $bucket['count'] }}</td><td class="amount no-wrap">₹{{ \App\Support\Money::format($bucket['dr']) }}</td><td class="amount no-wrap">₹{{ \App\Support\Money::format($bucket['cr']) }}</td></tr>
                    @endforeach
                </tbody></table></div>
            </details>
            @endif
            @endif
        </div>
    </details>

    @if(isset($session->summary['rounding_adjustments']) || isset($session->summary['manual_variance_net']))
    <details class="report-panel brs-accordion">
        <summary>
            <span class="brs-accordion-head">Rounding adjustments</span>
            <span class="brs-accordion-meta">{{ $session->summary['rounding_adjustments']['group_count'] ?? 0 }} allocation(s) · Net ₹{{ \App\Support\Money::format($session->summary['rounding_adjustments']['net'] ?? '0.00') }} · Limit ₹{{ $session->summary['rounding_adjustments']['limit'] ?? '0.00' }}</span>
        </summary>
        <div class="brs-accordion-body">
            <p>Finance-authorized automatic limit: <strong>₹{{ $session->summary['rounding_adjustments']['limit'] ?? '0.00' }}</strong> per complete allocation.
                <strong>{{ $session->summary['rounding_adjustments']['group_count'] ?? 0 }}</strong> allocation(s) used the tolerance.
                Signed adjustment: <strong>₹{{ \App\Support\Money::format($session->summary['rounding_adjustments']['net'] ?? '0.00') }}</strong>;
                total absolute difference: <strong>₹{{ \App\Support\Money::format($session->summary['rounding_adjustments']['absolute'] ?? '0.00') }}</strong>.</p>
            <p class="muted">Adjustment = signed bank amount minus signed ERP amount, with debits positive and credits negative. Original amounts remain unchanged; this report does not post an ERP journal. Filter Auto-Reconciled by “With rounding adjustment” to inspect affected rows.</p>
        </div>
    </details>
    @endif

    <details class="report-panel brs-accordion" @if($openClosePanel) open @endif>
        <summary>
            <span class="brs-accordion-head">Period Close, Oracle Tracking &amp; Open Item Ageing</span>
            <span class="brs-accordion-meta">Status: <strong>{{ $closeStatus }}</strong>@if($session->oracle_batch_ref) · Ref: {{ $session->oracle_batch_ref }}@endif · {{ $bounceCount }} bounce(s)@if(!empty($ageing) && $ageing['total_count'] > 0) · {{ $ageing['total_count'] }} open (₹{{ \App\Support\Money::format($ageing['total_amount']) }})@endif</span>
        </summary>
        <div class="brs-accordion-body">
            <div class="panel-heading" style="margin-bottom:10px">
                <div>
                    <p class="muted" style="margin:0">
                        Close status: <strong>{{ $closeStatus }}</strong>
                        @if($session->oracle_batch_ref) · Oracle Ref: <code>{{ $session->oracle_batch_ref }}</code>@endif
                        @if($session->approved_at) · Approved {{ $session->approved_at->format('d M Y H:i') }}@endif
                        @if($session->oracle_posted_at) · Posted {{ $session->oracle_posted_at->format('d M Y H:i') }}@endif
                    </p>
                </div>
                @can('reconciliation.review')
                @if($bounceCount > 0)
                    <form method="POST" action="{{ route('brs.raise-bounces', $session) }}" style="margin:0">@csrf<button type="submit" class="button secondary">Raise bounce exceptions</button></form>
                @endif
                @endcan
            </div>
            @can('reconciliation.approve')
            @if(!empty($nextCloseStatuses))
                <form method="POST" action="{{ route('brs.close-status', $session) }}" class="transaction-filter-grid" style="margin-top:10px;align-items:end;">
                    @csrf
                    <label>Transition to<select name="close_status" required>@foreach($nextCloseStatuses as $st)<option value="{{ $st }}">{{ $st }}</option>@endforeach</select></label>
                    <label>Oracle Batch / Request ID (required for POSTED)<input name="oracle_batch_ref" value="{{ $session->oracle_batch_ref }}" maxlength="120" placeholder="e.g. CE-REQ-202612-001"></label>
                    <label>Note (optional)<input name="note" maxlength="1000" placeholder="Close / posting remarks"></label>
                    <div><button type="submit" class="button primary">Update close status</button></div>
                </form>
            @endif
            @endcan
            @if(!empty($ageing) && $ageing['total_count'] > 0)
                <details style="margin-top:12px;">
                    <summary>Open ERP item ageing (as of {{ $ageing['as_of'] }}) — {{ $ageing['total_count'] }} item(s), ₹{{ \App\Support\Money::format($ageing['total_amount']) }} · {{ $ageing['stale_90_plus_count'] }} stale (90+ days)</summary>
                    <div class="table-scroll" style="margin-top:8px;">
                        <table class="enterprise-table">
                            <thead><tr><th>Bucket (days)</th><th>Items</th><th class="amount">Unpresented DR</th><th class="amount">Uncredited CR</th><th class="amount">Total</th></tr></thead>
                            <tbody>
                            @foreach($ageing['buckets'] as $bKey => $bData)
                                <tr><td>{{ str_replace('_', '–', $bKey) }}</td><td>{{ $bData['count'] }}</td><td class="amount no-wrap">₹{{ \App\Support\Money::format($bData['dr_amount']) }}</td><td class="amount no-wrap">₹{{ \App\Support\Money::format($bData['cr_amount']) }}</td><td class="amount no-wrap">₹{{ \App\Support\Money::format($bData['total_amount']) }}</td></tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                </details>
            @endif
        </div>
    </details>

    @if(auth()->user()?->isAdmin())
    <details class="report-panel brs-accordion" id="brs-audit-trail">
        <summary>
            <span class="brs-accordion-head">Audit Trail (Who Did What &amp; When)</span>
            <span class="brs-accordion-meta">
                {{ number_format($auditTrail['total'] ?? 0) }} event(s)
                @if(!empty($auditTrail['latest']))
                    · Latest: {{ $auditTrail['latest']['action_label'] }} by <strong>{{ $auditTrail['latest']['user_name'] }}</strong>@if($auditTrail['latest']['user_id']) (#{{ $auditTrail['latest']['user_id'] }})@endif · {{ $auditTrail['latest']['timestamp'] }}
                @endif
            </span>
        </summary>
        <div class="brs-accordion-body">
            @if(!empty($auditTrail['events']))
                <p class="muted" style="margin:0 0 10px">Immutable log of uploads, BRS runs, manual matches/undos, exception notes, close-status changes, CSV exports, and report views tied to this session.</p>
                <div class="table-scroll" style="max-height:420px">
                    <table class="enterprise-table">
                        <thead>
                            <tr>
                                <th>Timestamp (IST)</th>
                                <th>User (ID / Emp # / Role)</th>
                                <th>Action</th>
                                <th>Details</th>
                                <th>IP Address</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($auditTrail['events'] as $ev)
                                @php
                                    $evBadge = match($ev['tone'] ?? 'info') {
                                        'ok' => 'status-matched',
                                        'warn' => 'brs-badge-warn',
                                        default => 'brs-badge-pending',
                                    };
                                @endphp
                                <tr>
                                    <td class="no-wrap"><strong>{{ $ev['timestamp'] }}</strong></td>
                                    <td>
                                        <strong>{{ $ev['user_name'] }}</strong>
                                        <small>
                                            @if($ev['user_id']) ID #{{ $ev['user_id'] }} @else System @endif
                                            @if($ev['user_employee_no']) · Emp {{ $ev['user_employee_no'] }} @endif
                                            @if($ev['user_role']) · {{ str_replace('_', ' ', $ev['user_role']) }} @endif
                                        </small>
                                    </td>
                                    <td class="no-wrap"><span class="status-badge {{ $evBadge }}">{{ $ev['action_label'] }}</span></td>
                                    <td>{{ $ev['detail'] }}</td>
                                    <td class="no-wrap"><span class="account-number">{{ $ev['ip_address'] }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if(!empty($auditTrail['truncated']))
                    <p class="muted" style="margin:8px 0 0">Showing latest {{ count($auditTrail['events']) }} of {{ number_format($auditTrail['total']) }} recorded audit event(s).</p>
                @endif
            @else
                <p class="muted" style="margin:0">No audit trail events recorded for this session yet.</p>
            @endif
        </div>
    </details>
    @endif
    @endif
</div>
</x-app-layout>
