<x-app-layout>
<div class="payment-overview reconciliation-workspace">
    <div class="overview-heading">
        <div>
            <p class="eyebrow">TWO-BOOK BRS DISCREPANCY REPORT</p>
            <h1>{{ $session->cashBook->erp_bank_name }} <span class="account-number">{{ $session->statement->account_number }}</span></h1>
            <p class="muted">ERP Book: <strong>{{ $session->cashBook->original_filename }}</strong> ↔ Bank Statement: <strong>{{ $session->statement->original_filename }}</strong> (±{{ $session->date_tolerance }}d primary window @if($isAutomatic); uniquely supported delayed clearings up to 15d @endif)</p>
        </div>
        <div class="template-links">
            <a class="button secondary" href="{{ route('brs.index') }}">All BRS sessions</a>
            @can('reconciliation.export')
                <a class="button primary" href="{{ route('brs.export', $session) }}">Download Discrepancy CSV Pack ↓</a>
            @endcan
        </div>
    </div>
    @include('operations.messages')
    @php
        $canConfirm = !$isAutomatic && ($session->summary['engine_version'] ?? 0) >= 4
            && !empty($session->summary['maker_id']) && (int)$session->summary['maker_id'] !== (int)auth()->id();
        $reviewToken = $canConfirm ? app(\App\Services\BrsApprovalEvidence::class)->token($session) : null;
    @endphp
    @if($newerSession)
        <p class="notice">A newer reconciliation is available for these source files. <a class="text-link" href="{{ route('brs.show', $newerSession) }}">Open updated run #{{ $newerSession->id }}</a>. This historical run is preserved.</p>
    @endif
    @if($isAutomatic)
        <p class="notice"><strong>Automatic reconciliation complete.</strong> Qualifying transactions are finalized. Only unresolved source or transaction exceptions require action; no confirmation queue is used.</p>
    @elseif(($session->summary['engine_version'] ?? 0) < 4)
        <p class="notice">Historical results are preserved. Re-run this source pair to apply current matching and approval safety checks.</p>
    @elseif(!$canConfirm)
        <p class="notice">Maker–Checker: a different authorized Finance user must confirm this run.</p>
    @endif
    @if(empty($session->summary['erp_snapshots']))
        <p class="notice">Legacy run: ERP results were not stored separately for this session. Re-run the pair to produce a verifiable report. Historical ERP matches are not reconstructed from a later run.</p>
    @endif
    <section class="report-panel">
        <h2>Period and source validation</h2>
        <p><strong>{{ $session->summary['period_from'] ?? 'Legacy period' }} through {{ $session->summary['period_to'] ?? '—' }}</strong>
            · {{ $session->summary['erp_row_count'] ?? 0 }} ERP rows · {{ $session->summary['stmt_row_count'] ?? 0 }} bank rows</p>
        <p class="muted">Outside this period: {{ $session->summary['erp_outside_period'] ?? 0 }} ERP rows, {{ $session->summary['bank_outside_period'] ?? 0 }} bank rows. See All Rows for the complete source.</p>
        <p>Opening balance difference: <strong>{{ ($session->summary['opening_difference'] ?? null) !== null ? '₹'.\App\Support\Money::format($session->summary['opening_difference']) : 'Unavailable' }}</strong>. Prior-period outstanding items must be explained separately; they are not inferred from current-period matches.</p>
        @foreach($session->summary['source_checks'] ?? [] as $check)<p class="notice brs-source-warning" role="alert">{{ $check }}</p>@endforeach
        @if(!empty($session->summary['balance_breaks']))
            <details><summary>Bank balance differences by source row</summary>
                <ul>@foreach($session->summary['balance_breaks'] as $gap)<li>Row {{ $gap['row'] }}: ₹{{ \App\Support\Money::format($gap['difference']) }}</li>@endforeach</ul>
            </details>
        @endif
        <p class="muted">{{ $session->summary['payment_bridge']['response_records'] ?? 0 }} relevant payment responses found;
            {{ $session->summary['payment_bridge']['linked_erp_rows'] ?? 0 }} ERP rows have a unique eligible response link.
            Upload the corresponding historical responses when CMS/UTR links are missing. Review notes do not change financial matching or certify the report.</p>
    </section>
    @php
        $proofTotals = $session->summary['unresolved_totals'] ?? [
            'erp_dr' => $session->unpresented_erp_dr_amount, 'erp_cr' => $session->uncredited_erp_cr_amount,
            'bank_dr' => $session->unbooked_bank_dr_amount, 'bank_cr' => $session->unbooked_bank_cr_amount,
        ];
    @endphp
    <nav class="statement-tabs" aria-label="Reconciliation workflows">
        <a class="active" href="{{ route('brs.index') }}">Two-Book BRS (ERP ↔ Statement)</a>
        <a href="{{ route('reconciliation.index') }}">ERP cash book (Responses)</a>
        <a href="{{ route('statements.show', $session->statement) }}">Statement detail & GL</a>
    </nav>

    <div class="kpi-grid statement-kpis reconciliation-summary">
        <div class="metric"><span>BRS Status</span><strong>{{ str_replace('_', ' ', $session->status) }}</strong><small>{{ $session->summary['bounce_count'] ?? 0 }} return/bounce item(s)</small></div>
        <div class="metric"><span>{{ $isAutomatic ? ($manualMatchedCount > 0 ? 'Total Reconciled ERP' : 'Auto-Reconciled ERP') : 'Matched (ERP ↔ Bank)' }}</span><strong>{{ number_format($session->matched_count) }}</strong><small>₹{{ \App\Support\Money::format($session->matched_amount) }} @if($isAutomatic) · {{ number_format(100*$session->matched_count/max(1,$session->summary['erp_row_count']),2) }}%@if($manualMatchedCount > 0) ({{ number_format($session->matched_count - $manualMatchedCount) }} auto + {{ number_format($manualMatchedCount) }} manual)@endif @endif</small></div>
        <div class="metric"><span>{{ $isAutomatic ? 'Non-Reconciled ERP' : 'In ERP Only (Unpresented)' }}</span><strong>₹{{ \App\Support\Money::format($session->unpresented_erp_dr_amount) }}</strong><small>CR requiring action: ₹{{ \App\Support\Money::format($session->uncredited_erp_cr_amount) }}</small></div>
        <div class="metric"><span>{{ $isAutomatic ? 'Non-Reconciled Bank' : 'In Bank Only (Actual Ops)' }}</span><strong>₹{{ \App\Support\Money::format($isAutomatic ? $proofTotals['bank_dr'] : $sisoSummary['ops_unbooked_dr']) }} DR</strong><small>CR: ₹{{ \App\Support\Money::format($isAutomatic ? $proofTotals['bank_cr'] : $sisoSummary['ops_unbooked_cr']) }} · SISO excluded</small></div>
        <div class="metric"><span>Sweep In / Out (SISO)</span><strong>{{ number_format($sisoSummary['count']) }} txns</strong><small>In: ₹{{ \App\Support\Money::format($sisoSummary['cr']) }} · Out: ₹{{ \App\Support\Money::format($sisoSummary['dr']) }} (Excluded)</small></div>
    </div>

    @if(isset($session->summary['rounding_adjustments']) || isset($session->summary['manual_variance_net']))
    <section class="report-panel">
        <h2>Rounding adjustments</h2>
        <p>Finance-authorized automatic limit: <strong>₹{{ $session->summary['rounding_adjustments']['limit'] ?? '0.00' }}</strong> per complete allocation.
            <strong>{{ $session->summary['rounding_adjustments']['group_count'] ?? 0 }}</strong> allocation(s) used the tolerance.
            Signed adjustment: <strong>₹{{ \App\Support\Money::format($session->summary['rounding_adjustments']['net'] ?? '0.00') }}</strong>;
            total absolute difference: <strong>₹{{ \App\Support\Money::format($session->summary['rounding_adjustments']['absolute'] ?? '0.00') }}</strong>.</p>
        <p class="muted">Adjustment = signed bank amount minus signed ERP amount, with debits positive and credits negative. Original amounts remain unchanged; this report does not post an ERP journal. Filter Auto-Reconciled by “With rounding adjustment” to inspect affected rows.</p>
    </section>
    @endif
    @if(!empty($session->summary['overlap_warnings']))
        @php($ov = $session->summary['overlap_warnings'])
        <p class="notice brs-source-warning" role="alert">
            <strong>Cross-session overlap warning:</strong>
            @if(!empty($ov['overlapping_statements'])){{ count($ov['overlapping_statements']) }} overlapping bank statement period(s) detected. @endif
            @if(!empty($ov['double_cleared_bank_lines'])){{ count($ov['double_cleared_bank_lines']) }} bank line(s) also matched in another session. @endif
            @if(!empty($ov['double_cleared_erp_entries'])){{ count($ov['double_cleared_erp_entries']) }} ERP entry/entries also matched in another session. @endif
        </p>
    @endif
    <section class="report-panel">
        <div class="panel-heading">
            <div>
                <p class="eyebrow">PERIOD CLOSE &amp; ORACLE TRACKING</p>
                <h2>Close status: {{ $session->close_status ?: 'OPEN' }}@if($session->oracle_batch_ref) · Oracle Ref: <code>{{ $session->oracle_batch_ref }}</code>@endif</h2>
                <p class="muted">@if($session->approved_at)Approved {{ $session->approved_at->format('d M Y H:i') }}@endif @if($session->oracle_posted_at) · Posted {{ $session->oracle_posted_at->format('d M Y H:i') }}@endif</p>
            </div>
            @if(($session->summary['bounce_count'] ?? 0) > 0 && auth()->user()->hasAccess('reconciliation.review'))
                <form method="POST" action="{{ route('brs.raise-bounces', $session) }}">@csrf<button type="submit" class="button secondary">Raise bounce exceptions</button></form>
            @endif
        </div>
        @if(!empty($nextCloseStatuses) && auth()->user()->hasAccess('reconciliation.approve'))
            <form method="POST" action="{{ route('brs.close-status', $session) }}" class="transaction-filter-grid" style="margin-top:10px;align-items:end;">
                @csrf
                <label>Transition to<select name="close_status" required>@foreach($nextCloseStatuses as $st)<option value="{{ $st }}">{{ $st }}</option>@endforeach</select></label>
                <label>Oracle Batch / Request ID (required for POSTED)<input name="oracle_batch_ref" value="{{ $session->oracle_batch_ref }}" maxlength="120" placeholder="e.g. CE-REQ-202612-001"></label>
                <label>Note (optional)<input name="note" maxlength="1000" placeholder="Close / posting remarks"></label>
                <div><button type="submit" class="button primary">Update close status</button></div>
            </form>
        @endif
        @if(!empty($ageing) && $ageing['total_count'] > 0)
            <details style="margin-top:12px;">
                <summary>Open ERP item ageing (as of {{ $ageing['as_of'] }}) — {{ $ageing['total_count'] }} item(s), ₹{{ \App\Support\Money::format($ageing['total_amount']) }} · {{ $ageing['stale_90_plus_count'] }} stale (90+ days)</summary>
                <div class="table-scroll" style="margin-top:8px;">
                    <table class="enterprise-table">
                        <thead><tr><th>Bucket (days)</th><th>Items</th><th>Unpresented DR</th><th>Uncredited CR</th><th>Total</th></tr></thead>
                        <tbody>
                        @foreach($ageing['buckets'] as $bKey => $bData)
                            <tr><td>{{ str_replace('_', '–', $bKey) }}</td><td>{{ $bData['count'] }}</td><td class="amount no-wrap">₹{{ \App\Support\Money::format($bData['dr_amount']) }}</td><td class="amount no-wrap">₹{{ \App\Support\Money::format($bData['cr_amount']) }}</td><td class="amount no-wrap">₹{{ \App\Support\Money::format($bData['total_amount']) }}</td></tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </details>
        @endif
    </section>

    <section class="report-panel">
        <div class="panel-heading"><div><p class="eyebrow">ACCOUNTING PROOF BRIDGE</p><h2>Closing Balance Reconciliation Proof</h2></div></div>
        <div class="table-scroll">
            <table class="enterprise-table">
                <thead><tr><th>BRS Line Item</th><th>Amount (INR)</th><th>Interpretation</th></tr></thead>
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
                    <tr><td>Sweep-In / Sweep-Out Facility (SISO Non-ERP Memo: Out − In)</td><td class="amount no-wrap">DR ₹{{ \App\Support\Money::format($sisoSummary['dr']) }} / CR -₹{{ \App\Support\Money::format($sisoSummary['cr']) }}</td><td><small>{{ $sisoSummary['count'] }} REVERSAL OF SI &amp; TRANSFER FROM row(s) separated from actual reconciliation (Net CR−DR: ₹{{ \App\Support\Money::format($sisoSummary['net']) }})</small></td></tr>
                    <tr><td><strong>Reconciled Book Balance (Derived from Bank)</strong></td><td class="amount no-wrap"><strong>{{ ($session->summary['reconciled_from_bank'] ?? null) !== null ? '₹'.\App\Support\Money::format($session->summary['reconciled_from_bank']) : '—' }}</strong></td><td><small>Compared against ERP Closing below</small></td></tr>
                    <tr><td>ERP Balance Calculated at Selected Cutoff ({{ $session->cashBook->original_filename }})</td><td class="amount no-wrap">{{ $session->erp_closing_balance !== null ? '₹'.\App\Support\Money::format($session->erp_closing_balance) : 'Not printed in ERP file' }}</td><td><small>Raw Proof Diff: {{ $session->proof_difference !== null ? '₹'.\App\Support\Money::format($session->proof_difference) : '—' }} · Matching Variances: ₹{{ \App\Support\Money::format($session->variance_amount) }}</small></td></tr>
                    @if(!empty($session->summary['adjusted_proof_difference']) || ($session->summary['statement_breaks_total'] ?? '0.00') !== '0.00')
                    @php
                        $sourceGapPaise = \App\Services\BankStatementParser::paise(\App\Support\Money::parse((string) ($session->summary['opening_difference'] ?? '0')) ?? '0.00')
                            + \App\Services\BankStatementParser::paise(\App\Support\Money::parse((string) ($session->summary['statement_breaks_total'] ?? '0')) ?? '0.00');
                    @endphp
                    <tr><td>Source Opening &amp; Statement Integrity Breaks (Excluded from Matching Diff)</td><td class="amount no-wrap">-₹{{ \App\Support\Money::format(\App\Services\BankStatementParser::decimal($sourceGapPaise)) }}</td><td><small>Prior-period opening gap (₹{{ \App\Support\Money::format($session->summary['opening_difference'] ?? '0.00') }}) + {{ count($session->summary['balance_breaks'] ?? []) }} statement running-balance break(s) (₹{{ \App\Support\Money::format($session->summary['statement_breaks_total'] ?? '0.00') }})</small></td></tr>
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
        <details><summary>Operational Unbooked Bank Statement Breakdown (Excludes SISO Sweeps)</summary>
            <div class="table-scroll"><table class="enterprise-table"><thead><tr><th>Bank Nature / GL Category</th><th>Rows</th><th>Unbooked Debits</th><th>Unbooked Credits</th></tr></thead><tbody>
                @foreach($opsBuckets as $label => $bucket)
                <tr><td>{{ $label }}</td><td>{{ $bucket['count'] }}</td><td class="amount no-wrap">₹{{ \App\Support\Money::format($bucket['dr']) }}</td><td class="amount no-wrap">₹{{ \App\Support\Money::format($bucket['cr']) }}</td></tr>
                @endforeach
            </tbody></table></div>
        </details>
        @endif
        @endif
    </section>

    <section class="report-panel">
        <div class="panel-heading brs-explorer-head">
            <div><h2>Discrepancy & Match Explorer</h2></div>
            @can('reconciliation.export')
            <div class="brs-section-actions">
                <a class="button secondary" href="{{ route('brs.export', ['session'=>$session,'tab'=>$tab] + request()->except(['erp_page','stmt_page','page','session','tab'])) }}">Download Section CSV ↓</a>
                <a class="button primary" target="_blank" rel="noopener" href="{{ route('brs.print', ['session'=>$session,'tab'=>$tab] + request()->except(['erp_page','stmt_page','page','session','tab'])) }}">Print Section Report 🖨</a>
            </div>
            @endcan
        </div>
        @php
            $openErpCount = $isAutomatic ? ($erpCounts['manual_action'] ?? 0) : (($erpCounts['unpresented'] ?? 0) + ($erpCounts['review'] ?? 0) + ($erpCounts['ambiguous'] ?? 0) + ($erpCounts['amount_mismatch'] ?? 0) + ($erpCounts['direction_mismatch'] ?? 0) + ($erpCounts['date_mismatch'] ?? 0));
            $openBankCount = collect($stmtCounts)->except(['matched', 'batch_matched', 'duplicate', 'out_of_period', 'unbooked_sweep'])->sum();
        @endphp
        <nav class="statement-tabs" aria-label="Discrepancy buckets">
            @if($isAutomatic)
            <a class="@if($tab==='matched') active @endif" href="{{ route('brs.show', [$session, 'tab'=>'matched']) }}">Auto-Reconciled ({{ ($erpCounts['matched'] ?? 0) + ($erpCounts['batch_matched'] ?? 0) - $manualMatchedCount }} ERP)</a>
            <a class="@if($tab==='exceptions') active @endif" href="{{ route('brs.show', [$session, 'tab'=>'exceptions']) }}">Non-Reconciled — Manual Action Required ({{ $openErpCount }} ERP · {{ $openBankCount }} Bank)</a>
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
            <a class="@if($tab==='all') active @endif" href="{{ route('brs.show', [$session, 'tab'=>'all']) }}">All Rows</a>
            @endif
        </nav>
        @if($isAutomatic)
            <p class="muted">ERP and bank counts refer to separate ledgers; a single exception may appear on both sides. <a class="text-link" href="{{ route('brs.show', [$session, 'tab'=>'sweeps']) }}">{{ $sisoSummary['count'] }} facility movements excluded from operational matching</a> · <a class="text-link" href="{{ route('brs.show', [$session, 'tab'=>'all']) }}">Source audit: all rows, duplicates and cutoff exclusions</a></p>
            @if($tab === 'exceptions')
            <details><summary>Why ERP entries require manual action</summary>
                <ul>@foreach($session->summary['automatic_rules']['erp_exception_reasons'] ?? [] as $reason=>$count)
                    <li><strong>{{ $count }}</strong> — {{ \App\Services\IciciReconciliationRules::reasonLabel($reason) }}</li>
                @endforeach</ul>
            </details>
            @endif
        @endif

        @if($tab === 'manual_match')
            @if(!empty($batchSuggestions))
            <details class="report-panel" open id="brs-suggested-pairs-card">
                <summary style="cursor:pointer;font-weight:700">Suggested Exact Counterparts ({{ number_format(count($batchSuggestions)) }} Non-Overlapping Ready Pairs)</summary>
                <p class="muted" style="margin:6px 0 10px">System-identified unique 1:1 or 1:N signed-paise counterparts that omit counterparty narration on the bank side (e.g. Clearing-GL RTGS/NEFT). Verify advice and confirm selected items atomically, or click <strong>Load Pair</strong> to inspect side-by-side.</p>
                @can('reconciliation.approve')
                <form id="brs-suggested-batch-form" method="POST" action="{{ route('brs.manual-match-batch', $session) }}">@csrf
                    <input type="hidden" name="erp_q" value="{{ $erpQ }}">
                    <input type="hidden" name="bank_q" value="{{ $bankQ }}">
                    <input type="hidden" name="dir" value="{{ $dir }}">
                    <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:10px">
                        <label style="display:inline-flex;align-items:center;gap:6px"><input type="checkbox" id="brs-sug-select-all"> Select all ({{ count($batchSuggestions) }})</label>
                        <input type="text" name="manual_note" maxlength="2000" required value="{{ old('manual_note', 'Verified Clearing-GL / settlement advice matches') }}" placeholder="Audit reason for batch confirmation" style="flex:1 1 260px">
                        <button type="submit" class="button primary">Confirm Selected Suggested Matches</button>
                    </div>
                </form>
                @endcan
                <div class="table-scroll" style="max-height:280px">
                    <table class="enterprise-table" id="brs-suggested-pairs-table">
                        <thead><tr>@can('reconciliation.approve')<th class="brs-mm-check-col"></th>@endcan<th>ERP Entry</th><th>Suggested Bank Statement Line(s)</th><th class="num">Amount</th><th>Basis / Action</th></tr></thead>
                        <tbody>
                        @foreach($batchSuggestions as $sug)
                            <tr>
                                @can('reconciliation.approve')
                                <td class="brs-mm-check-col"><input type="checkbox" class="brs-sug-cb" form="brs-suggested-batch-form" name="selected_pairs[]" value="{{ $sug['erp_id'].'|'.implode(',', $sug['bank_ids']) }}"></td>
                                @endcan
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
                                    <button type="button" class="button secondary brs-load-pair-btn" style="margin-top:4px;padding:3px 8px;font-size:12px" data-pair='@json($sug)'>Load Pair</button>
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </details>
            @endif
            @can('reconciliation.approve')
            <form id="brs-manual-match-form" class="brs-match-bar" method="POST" action="{{ route('brs.manual-match', $session) }}">@csrf
                <input type="hidden" name="erp_q" value="{{ $erpQ }}">
                <input type="hidden" name="bank_q" value="{{ $bankQ }}">
                <input type="hidden" name="dir" value="{{ $dir }}">
                <div id="brs-manual-hidden-inputs"></div>
                <div class="brs-match-metrics">
                    <div><strong>ERP Selected:</strong> <span id="brs-mm-erp-count">0</span> (<span id="brs-mm-erp-amt">₹0.00</span>)</div>
                    <div><strong>Bank Selected:</strong> <span id="brs-mm-bank-count">0</span> (<span id="brs-mm-bank-amt">₹0.00</span>)</div>
                    <span id="brs-mm-diff" class="brs-diff-badge brs-diff-bad">Diff: ₹0.00</span>
                    <label id="brs-mm-variance-wrap" class="brs-variance-opt" style="display:none">
                        <input type="checkbox" name="allow_variance" id="brs-mm-allow-variance" value="1" @checked(old('allow_variance'))>
                        Authorize <span id="brs-mm-variance-amt">₹0.00</span> variance
                    </label>
                </div>
                <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;flex:1 1 360px;justify-content:flex-end">
                    <input type="text" name="manual_note" id="brs-mm-note" value="{{ old('manual_note') }}" maxlength="2000" placeholder="Audit reason (e.g. Verified employee spelling / ₹0.01 LC commission rounding)" style="flex:1 1 220px">
                    <button type="submit" id="brs-mm-submit" class="button primary">Link & Match Selected</button>
                    <button type="button" id="brs-mm-clear" class="button secondary">Clear</button>
                </div>
                <div id="brs-mm-client-error" class="notice" style="display:none;width:100%;margin:4px 0 0;padding:8px 12px" role="alert"></div>
            </form>
            @else
            <p class="notice">View-only mode: Reconciliation Approval permission is required to save manual matches.</p>
            @endcan

            <div class="brs-split-grid">
                <div class="brs-pane">
                    <h3>ERP Cash Book — Open ({{ number_format($erpRows->total()) }})</h3>
                    <form class="brs-pane-filters" method="GET" action="{{ route('brs.show', $session) }}">
                        <input type="hidden" name="tab" value="manual_match">
                        <input type="hidden" name="bank_q" value="{{ $bankQ }}">
                        <input type="hidden" name="stmt_page" value="{{ request('stmt_page') }}">
                        <select name="dir" style="min-width:85px">
                            <option value="ALL" @selected($dir==='ALL')>All Dir</option>
                            <option value="DR" @selected($dir==='DR')>DR Only</option>
                            <option value="CR" @selected($dir==='CR')>CR Only</option>
                        </select>
                        <input name="erp_q" value="{{ $erpQ }}" placeholder="Search ERP vendor, invoice, ref or amount..." maxlength="100">
                        <button class="button primary">Find ERP</button>
                        @if($erpQ !== '' || $dir !== 'ALL')
                            <a class="text-link" href="{{ route('brs.show', [$session, 'tab'=>'manual_match', 'bank_q'=>$bankQ]) }}">Reset</a>
                        @endif
                    </form>
                    <div class="table-scroll">
                        <table class="enterprise-table" id="brs-mm-erp-table">
                            <thead><tr><th class="brs-mm-check-col"></th><th>Date / Row</th><th>Party & Ref</th><th class="num">Dir / Amount</th></tr></thead>
                            <tbody>
                            @forelse($erpRows as $erp)
                                @php $erpPaise = \App\Services\BankStatementParser::paise((string)$erp->amount) * ($erp->bank_direction === 'DR' ? 1 : -1); @endphp
                                <tr data-mm-row="erp-{{ $erp->id }}">
                                    <td class="brs-mm-check-col"><input type="checkbox" class="brs-mm-cb" data-side="erp" data-id="{{ $erp->id }}" data-paise="{{ $erpPaise }}" data-label="Row {{ $erp->source_row }} ({{ \App\Support\Money::format($erp->amount) }})"></td>
                                    <td><strong>{{ $erp->entry_date->format('d M Y') }}</strong><small>Row {{ $erp->source_row }} · {{ $erpStatuses[$erp->brs_status] ?? $erp->brs_status }}</small></td>
                                    <td>
                                        <div><strong>{{ $erp->vendor_name ?: '—' }}</strong></div>
                                        <small>{{ $erp->invoice_num ?: '—' }} {{ $erp->reference ? '· Ref '.$erp->reference : '' }}</small>
                                        @if($erp->description)<small>{{ \Illuminate\Support\Str::limit($erp->description, 65) }}</small>@endif
                                        @if(isset($erpSuggestions[$erp->id]))
                                            @php $rowSug = $erpSuggestions[$erp->id]; @endphp
                                            <div style="margin-top:4px">
                                                <small><strong>Suggested:</strong> Bank {{ collect($rowSug['bank_lines'])->map(fn($b)=>'#'.$b['source_row'])->implode(', ') }} (₹{{ \App\Support\Money::format($rowSug['erp_amount']) }})</small>
                                                <button type="button" class="brs-quick-find brs-load-pair-btn" data-pair='@json($rowSug)'>Load Pair →</button>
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
                                <tr><td colspan="4" class="empty-results">No open ERP rows match this filter.</td></tr>
                            @endforelse
                            </tbody>
                        </table>
                    </div>
                    <div class="pagination-bar">{{ $erpRows->links() }}</div>
                </div>

                <div class="brs-pane">
                    <h3>Bank Statement — Open ({{ number_format($stmtRows->total()) }})</h3>
                    <form id="brs-mm-bank-filter-form" class="brs-pane-filters" method="GET" action="{{ route('brs.show', $session) }}">
                        <input type="hidden" name="tab" value="manual_match">
                        <input type="hidden" name="erp_q" value="{{ $erpQ }}">
                        <input type="hidden" name="dir" value="{{ $dir }}">
                        <input type="hidden" name="erp_page" value="{{ request('erp_page') }}">
                        <input id="brs-mm-bank-q-input" name="bank_q" value="{{ $bankQ }}" placeholder="Search narration, UTR or amount..." maxlength="100">
                        <button class="button primary">Find Bank</button>
                        @if($bankQ !== '')
                            <a class="text-link" href="{{ route('brs.show', [$session, 'tab'=>'manual_match', 'erp_q'=>$erpQ, 'dir'=>$dir]) }}">Reset</a>
                        @endif
                    </form>
                    <div class="table-scroll">
                        <table class="enterprise-table" id="brs-mm-bank-table">
                            <thead><tr><th class="brs-mm-check-col"></th><th>Date / Row</th><th>Narration & ID</th><th class="num">Dir / Amount</th></tr></thead>
                            <tbody>
                            @forelse($stmtRows as $stState)
                                @php
                                    $sl = $stState->statementLine;
                                    $bankPaise = $sl ? (\App\Services\BankStatementParser::paise((string)$sl->amount) * ($sl->direction === 'DR' ? 1 : -1)) : 0;
                                @endphp
                                @if($sl)
                                <tr data-mm-row="bank-{{ $sl->id }}">
                                    <td class="brs-mm-check-col"><input type="checkbox" class="brs-mm-cb" data-side="bank" data-id="{{ $sl->id }}" data-paise="{{ $bankPaise }}" data-label="Row {{ $sl->source_row }} ({{ \App\Support\Money::format($sl->amount) }})"></td>
                                    <td><strong>{{ $sl->value_date->format('d M Y') }}</strong><small>Row {{ $sl->source_row }}</small></td>
                                    <td>
                                        <small>{{ $sl->statement_transaction_id ?: 'No ID' }}</small>
                                        <div>{{ $sl->narration }}</div>
                                    </td>
                                    <td class="amount no-wrap">₹{{ \App\Support\Money::format($sl->amount) }}<small>{{ $sl->direction }}</small></td>
                                </tr>
                                @endif
                            @empty
                                <tr><td colspan="4" class="empty-results">No open Bank rows match this filter.</td></tr>
                            @endforelse
                            </tbody>
                        </table>
                    </div>
                    <div class="pagination-bar">{{ $stmtRows->links() }}</div>
                </div>
            </div>

            <script>
            (function () {
                const storageKey = 'brs_manual_sel_{{ $session->id }}';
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
                const maxAuthorizedVariance = {{ \App\Services\BrsAmountTolerance::limit() }};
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
                            varianceWrap.style.display = 'inline-flex';
                        } else {
                            varianceWrap.style.display = 'none';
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
                    document.querySelectorAll('input.brs-mm-cb').forEach((cb) => {
                        const side = cb.dataset.side, id = cb.dataset.id;
                        const checked = Boolean(state[side] && state[side][id]);
                        cb.checked = checked;
                        cb.closest('tr')?.classList.toggle('brs-row-selected', checked);
                    });
                };

                @if(session('success'))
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
                document.getElementById('brs-mm-clear')?.addEventListener('click', () => {
                    state = { erp: {}, bank: {} };
                    if (allowVarianceCb) allowVarianceCb.checked = false;
                    saveState();
                    render();
                });
                document.querySelectorAll('.brs-quick-find').forEach((btn) => {
                    btn.addEventListener('click', () => {
                        const input = document.getElementById('brs-mm-bank-q-input');
                        const form = document.getElementById('brs-mm-bank-filter-form');
                        if (input && form) {
                            input.value = btn.dataset.findAmt.replace(/\.00$/, '');
                            form.submit();
                        }
                    });
                });
                document.getElementById('brs-sug-select-all')?.addEventListener('change', function () {
                    document.querySelectorAll('input.brs-sug-cb').forEach((cb) => {
                        cb.checked = this.checked;
                    });
                });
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
                                noteInput.value = 'Verified suggested counterpart: ' + (sug.reason || 'Manual verification');
                            }
                            saveState();
                            render();
                            document.getElementById('brs-manual-match-form')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                        } catch (e) {}
                    });
                });
                render();
            })();
            </script>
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
                <span class="muted">Use <strong>Print Section Report 🖨</strong> above to print a signed audit sheet for management.</span>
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
                                @can('reconciliation.approve')
                                <form method="POST" action="{{ route('brs.unmatch', $session) }}">@csrf
                                    <input type="hidden" name="match_group_id" value="{{ $grp['group_id'] }}">
                                    <input type="hidden" name="unmatch_note" value="Unmatched from Manual Register">
                                    <button class="button secondary" type="submit">Unmatch</button>
                                </form>
                                @else
                                <span class="muted">View only</span>
                                @endcan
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
                <label>Sort by<select name="sort">@foreach(['source_row'=>'Source row','date'=>'Date','amount'=>'Amount','party'=>'Party / narration','rule'=>'Matching rule'] as $key=>$label)<option value="{{ $key }}" @selected(request('sort','source_row')===$key)>{{ $label }}</option>@endforeach</select></label>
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
                <thead><tr><th>Date & Row</th><th>Invoice / Ref</th><th>Party / Description</th><th>Bank Side & Amt</th><th>BRS Result & Counter-Line</th><th>Resolution</th></tr></thead>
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
                <thead><tr><th>Value Date & Row</th><th>Statement ID & Description</th><th>Dir & Amount</th><th>Discrepancy Status</th><th>Resolution</th></tr></thead>
                <tbody>
                @foreach($stmtRows as $stState)
                    @php $sl = $stState->statementLine; @endphp
                    <tr>
                        <td><strong>{{ $sl->value_date->format('d M Y') }}</strong><small>Row {{ $sl->source_row }}</small></td>
                        <td><small>{{ $sl->statement_transaction_id ?: 'No ID' }}</small><div>{{ $sl->narration }}</div></td>
                        <td class="amount no-wrap">₹{{ \App\Support\Money::format($sl->amount) }}<small>{{ $sl->direction }}</small></td>
                        <td>
                            <span class="status-badge">{{ $stmtStatuses[$stState->brs_status] ?? $stState->brs_status }}</span>
                            <small>{{ $stState->discrepancy_note }}</small>
                            @if($stState->variance_amount != 0)<small><strong>Variance: ₹{{ \App\Support\Money::format($stState->variance_amount) }}</strong></small>@endif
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
</div>
</x-app-layout>
