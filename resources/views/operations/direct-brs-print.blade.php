<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>BRS #{{ $session->id }} — {{ $sectionTitle }}</title>
    <link rel="icon" type="image/png" href="{{ asset('images/logo.png') }}?v={{ file_exists(public_path('images/logo.png')) ? filemtime(public_path('images/logo.png')) : 1 }}">
    <style>
        *{box-sizing:border-box}
        @page{size:A4 landscape;margin:10mm}
        body{font-family:Inter,'Segoe UI',system-ui,-apple-system,Roboto,Helvetica,Arial,sans-serif;color:#182638;margin:0;padding:24px 16px;background:#eaf0f6;font-size:12.5px;line-height:1.45;-webkit-font-smoothing:antialiased}
        .print-toolbar{max-width:1160px;margin:0 auto 14px;display:flex;flex-wrap:wrap;gap:10px;justify-content:space-between;align-items:center;padding:12px 16px;background:#fff;border:1px solid #c9d6e4;border-radius:10px;box-shadow:0 2px 8px rgba(15,43,72,.05)}
        .report-sheet{max-width:1160px;margin:0 auto;background:#fff;border:1px solid #c2d1e0;border-top:5px solid #16385c;border-radius:10px;padding:26px 28px 28px;box-shadow:0 10px 30px rgba(15,43,72,.08)}
        .btn{display:inline-flex;align-items:center;gap:6px;padding:7px 14px;border-radius:7px;text-decoration:none;font-weight:600;cursor:pointer;border:1px solid #b8cbe0;background:#fff;color:#16385c;font-size:12.5px}
        .btn:hover{background:#eef4fb}
        .btn.primary{background:#1d5fa7;border-color:#1d5fa7;color:#fff}
        .btn.primary:hover{background:#164b85}
        .report-header{border-bottom:2px solid #16385c;padding-bottom:14px;margin-bottom:18px;display:flex;justify-content:space-between;align-items:flex-end;gap:18px}
        .report-header h1{margin:0 0 5px;font-size:21px;font-weight:800;letter-spacing:-.015em;color:#102a46}
        .eyebrow{margin:0 0 4px;font-size:10.5px;font-weight:700;letter-spacing:.09em;text-transform:uppercase;color:#1d5fa7}
        .meta{color:#334e68;font-size:12px;margin:3px 0}
        .kpi-row{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:18px}
        .kpi-box{border:1px solid #cbd7e3;border-top:3px solid #1d5fa7;border-radius:8px;padding:11px 13px;background:#f4f7fb}
        .kpi-box span{display:block;font-size:10.5px;text-transform:uppercase;letter-spacing:.04em;color:#486581;font-weight:700}
        .kpi-box strong{display:block;font-size:15.5px;margin-top:4px;color:#102a46;font-variant-numeric:tabular-nums}
        h2{font-size:15px;font-weight:800;margin:22px 0 9px;padding-bottom:5px;border-bottom:1.5px solid #cbd7e3;color:#102a46}
        table{width:100%;border-collapse:collapse;margin-bottom:18px;font-size:11.8px;border:1px solid #c2d1e0}
        th,td{border:1px solid #cbd7e3;padding:7px 10px;text-align:left;vertical-align:top}
        th{background:#edf3f9;font-weight:700;font-size:11px;letter-spacing:.025em;text-transform:uppercase;color:#16385c;border-bottom:2px solid #9eb5cc}
        tbody tr:nth-child(even) td{background:#fafcfe}
        td.num,th.num{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums;min-width:118px}
        .badge{display:inline-block;padding:2px 8px;border-radius:999px;background:#e6eef6;color:#16385c;font-size:10.5px;font-weight:700}
        .sub{display:block;color:#486581;font-size:10.5px;margin-top:2px;line-height:1.4}
        .signoff{display:grid;grid-template-columns:repeat(3,1fr);gap:28px;margin-top:36px;padding-top:18px;border-top:1px solid #cbd7e3}
        .sign-box{padding-top:30px;border-top:1px dashed #627d98;font-size:11.5px;font-weight:600;color:#334e68;text-align:center}
        .pack-toc{display:flex;flex-wrap:wrap;gap:6px 14px;padding:10px 14px;background:#f4f7fb;border:1px solid #cbd7e3;border-radius:8px;margin-bottom:16px;font-size:11.8px;color:#243b53}
        .pack-toc strong{color:#102a46}
        .pack-section-banner{margin:0 0 14px;padding:10px 14px;background:linear-gradient(90deg,#16385c 0%,#1f4f80 100%);color:#fff;border-radius:7px;display:flex;justify-content:space-between;align-items:center;gap:12px}
        .pack-section-banner h2{margin:0;padding:0;border:0;color:#fff;font-size:14.5px}
        .pack-section-banner span{font-size:11.5px;opacity:.92}
        .pack-stats-bar{display:flex;flex-wrap:wrap;gap:8px 20px;padding:9px 14px;border:1px solid #cbd7e3;border-radius:7px;background:#f4f7fb;font-size:12px;margin-bottom:14px}
        .pack-gov-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:16px 0 10px}
        .pack-gov-box{border:1px solid #cbd7e3;border-top:3px solid #16385c;border-radius:7px;padding:9px 12px;background:#f4f7fb;font-size:12px}
        .pack-gov-box span{display:block;font-size:10px;text-transform:uppercase;color:#486581;font-weight:700}
        .pack-gov-box strong{display:block;margin-top:3px;color:#102a46}
        .pack-break{margin-top:28px}
        @media print{
            body{background:#fff;padding:0;font-size:11px}
            .no-print{display:none!important}
            .report-sheet{border:0;border-top:4px solid #16385c;border-radius:0;box-shadow:none;padding:6px 0 0;max-width:none;margin:0}
            .pack-break{page-break-before:always;break-before:page;margin-top:0}
            .pack-section-banner,th,.kpi-box,.pack-gov-box,.pack-toc,.badge,tbody tr:nth-child(even) td{-webkit-print-color-adjust:exact;print-color-adjust:exact}
            table{page-break-inside:auto;font-size:10.5px}
            tr{page-break-inside:avoid;page-break-after:auto}
            thead{display:table-header-group}
        }
    </style>
</head>
<body>
    <div class="print-toolbar no-print">
        <div>
            <strong>Printable BRS Section Report</strong> — {{ $sectionTitle }}
            @if($q !== '') <span class="badge">Filter: "{{ $q }}"</span> @endif
        </div>
        <div style="display:flex;gap:8px">
            <a class="btn" href="{{ route('brs.show', in_array($tab, ['summary', 'pack'], true) ? $session : (['session'=>$session,'tab'=>$tab] + request()->except(['session','tab']))) }}">← Back to Session #{{ $session->id }}</a>
            @if(in_array($tab, ['summary', 'pack'], true))
                <a class="btn" href="{{ route('brs.print', [$session, 'tab' => 'sheet']) }}">1-Page BRS Sheet</a>
            @endif
        @if(auth()->user()->canUseAdvancedBrs())
            <a class="btn" href="{{ route('brs.export', in_array($tab, ['summary', 'pack'], true) ? $session : (['session'=>$session,'tab'=>$tab] + request()->except(['session','tab']))) }}">{{ in_array($tab, ['summary', 'pack'], true) ? 'Download Full CSV Pack ↓' : 'Download Section CSV ↓' }}</a>
        @endif
            <button type="button" class="btn primary" onclick="window.print()">Print / Save as PDF</button>
        </div>
    </div>

    <main class="report-sheet">
    @if($tab === 'pack')
        @php $approvedPack = \App\Services\BrsReviewPack::closed($session); @endphp
        @unless($approvedPack)
            <div aria-hidden="true" style="position:fixed;top:45%;left:10%;transform:rotate(-25deg);opacity:.10;font-size:32pt;font-weight:bold;pointer-events:none;z-index:2">DRAFT · {{ $reviewPack['code'] }}</div>
        @endunless
        <div class="pack-stats-bar">
            <strong>{{ $approvedPack ? 'APPROVED' : 'DRAFT · PENDING APPROVAL' }}</strong>
            <span>Report {{ $reviewPack['code'] }}</span>
            @if($approvedPack)
                <span>Approved by {{ $approvedName ?: '#'.$session->approved_by }}</span>
                @if($reviewedCode)<span>Reviewed draft {{ $reviewedCode }}</span>@endif
            @else
                <span>{{ $reviewPack['current'] ? 'Submitted for review' : 'Awaiting submission' }}</span>
                <span>{{ $reviewPack['pending']->count() }} saved proposals</span>
            @endif
        </div>
    @endif
    <header class="report-header">
        <div>
            <p class="eyebrow">TWO-BOOK BANK RECONCILIATION REPORT · SESSION #{{ $session->id }}</p>
            <h1>{{ $sectionTitle }}</h1>
            <p class="meta"><strong>Bank Account:</strong> {{ $session->cashBook->erp_bank_name }} ({{ $session->statement->bank_type }} · {{ $session->statement->account_number }})</p>
            <p class="meta"><strong>ERP Book:</strong> {{ $session->cashBook->original_filename }} ↔ <strong>Statement:</strong> {{ $session->statement->original_filename }}</p>
        </div>
        <div style="text-align:right">
            <p class="meta"><strong>Period:</strong> {{ $session->summary['period_from'] ?? $session->statement->date_from->toDateString() }} to {{ $session->summary['period_to'] ?? $session->statement->date_to->toDateString() }}</p>
            <p class="meta"><strong>Session Status:</strong> {{ str_replace('_', ' ', $session->status) }}</p>
            @if(!empty($makerUser))
            @php
                $makerLabel = $makerUser->name.' (ID #'.$makerUser->id.($makerUser->employee_no ? ' · Emp '.$makerUser->employee_no : '').')';
            @endphp
            <p class="meta"><strong>Run By:</strong> {{ $makerLabel }}@if($session->completed_at) · {{ $session->completed_at->timezone('Asia/Kolkata')->format('d M Y, H:i:s') }} IST @endif</p>
            @endif
            <p class="meta"><strong>Printed By:</strong> {{ $printedBy }} · {{ now()->timezone('Asia/Kolkata')->format('d M Y, H:i') }} IST</p>
        </div>
    </header>

    @if($tab === 'pack' && !empty($execSummary))
    <div class="pack-toc">
        <strong>Pack Contents:</strong>
        <span>Part 1 · Executive Summary &amp; Balance Proof</span>
        <span>·</span>
        <span>Part 2 · Manual Match Audit Register ({{ number_format($manualGroups->count()) }} group{{ $manualGroups->count() === 1 ? '' : 's' }})</span>
        <span>·</span>
        <span>Part 3 · Open Exceptions Appendix ({{ number_format($erpTotal) }} ERP · {{ number_format($stmtTotal) }} Bank)</span>
        @if(!empty($auditTrail['events']))
        <span>·</span>
        <span>Part 4 · Audit Trail ({{ number_format($auditTrail['total']) }} event{{ $auditTrail['total'] === 1 ? '' : 's' }})</span>
        @endif
        <span>·</span>
        <span>Governance &amp; Sign-Off</span>
    </div>
    @endif

    <div class="kpi-row">
        @if(in_array($tab, ['summary', 'pack'], true) && !empty($execSummary))
        @php
            $cov = $execSummary['coverage'];
            $bridge = $execSummary['balance_bridge'];
        @endphp
        <div class="kpi-box"><span>ERP Reconciled</span><strong>{{ number_format($cov['erp_match_pct'], 2) }}% ({{ number_format($cov['erp_matched_count']) }}/{{ number_format($cov['erp_total_count']) }})</strong><span class="sub">Auto: {{ number_format($cov['erp_matched_auto_count']) }} · Manual: {{ number_format($cov['erp_matched_manual_count']) }}</span></div>
        <div class="kpi-box"><span>Matched Amount</span><strong>₹{{ \App\Support\Money::format($cov['erp_matched_amount']) }}</strong><span class="sub">{{ number_format($cov['erp_value_pct'], 2) }}% of in-period ERP value</span></div>
        <div class="kpi-box"><span>Open ERP Items</span><strong>{{ number_format($cov['erp_open_count']) }} (₹{{ \App\Support\Money::format($cov['erp_open_amount']) }})</strong><span class="sub">DR ₹{{ \App\Support\Money::format($cov['erp_open_dr_amount']) }} · CR ₹{{ \App\Support\Money::format($cov['erp_open_cr_amount']) }}</span></div>
        <div class="kpi-box"><span>Adjusted Proof Diff</span><strong>{{ $bridge['adjusted_proof_diff'] !== null ? '₹'.\App\Support\Money::format($bridge['adjusted_proof_diff']) : 'N/A' }}</strong><span class="sub">SISO excluded: {{ number_format($cov['bank_siso_count']) }} txn(s)</span></div>
        @elseif($tab === 'date_diff' && !empty($dateDiffStats))
        <div class="kpi-box"><span>Date-Gap Groups</span><strong>{{ number_format($dateDiffStats['group_count']) }} group(s)</strong><span class="sub">Auto: {{ $dateDiffStats['auto_groups'] }} · Manual: {{ $dateDiffStats['manual_groups'] }}</span></div>
        <div class="kpi-box"><span>ERP / Bank Rows</span><strong>{{ number_format($dateDiffStats['erp_count']) }} / {{ number_format($dateDiffStats['bank_count']) }}</strong><span class="sub">Total ERP: ₹{{ \App\Support\Money::format($dateDiffStats['erp_amount']) }}</span></div>
        <div class="kpi-box"><span>Clearing Direction</span><strong>{{ $dateDiffStats['bank_later_groups'] }} Later · {{ $dateDiffStats['bank_earlier_groups'] }} Earlier</strong><span class="sub">Mixed: {{ $dateDiffStats['mixed_groups'] }}</span></div>
        <div class="kpi-box"><span>Max Date Gap</span><strong>{{ number_format($dateDiffStats['max_abs_lag']) }} day{{ $dateDiffStats['max_abs_lag'] === 1 ? '' : 's' }}</strong><span class="sub">Tolerance: ±{{ $session->date_tolerance }}d</span></div>
        @elseif($tab === 'manual_matched' && $manualStats)
        <div class="kpi-box"><span>Manual Match Groups</span><strong>{{ number_format($manualStats['group_count']) }} group(s)</strong><span class="sub">{{ $manualStats['exact_groups'] }} exact · {{ $manualStats['variance_groups'] }} authorized variance</span></div>
        <div class="kpi-box"><span>ERP Reconciled Manually</span><strong>{{ number_format($manualStats['erp_count']) }} rows</strong><span class="sub">Total: ₹{{ \App\Support\Money::format($manualStats['erp_amount']) }}</span></div>
        <div class="kpi-box"><span>Bank Reconciled Manually</span><strong>{{ number_format($manualStats['bank_count']) }} rows</strong><span class="sub">Total: ₹{{ \App\Support\Money::format($manualStats['bank_amount']) }}</span></div>
        <div class="kpi-box"><span>Authorized Variances</span><strong>₹{{ \App\Support\Money::format($manualStats['variance_total']) }}</strong><span class="sub">Adjusted Proof Diff: ₹{{ \App\Support\Money::format($session->summary['adjusted_proof_difference'] ?? $session->proof_difference ?? '0.00') }}</span></div>
        @else
        <div class="kpi-box"><span>Section ERP Rows</span><strong>{{ number_format($erpTotal) }} rows</strong><span class="sub">DR ₹{{ \App\Support\Money::format($erpDrTotal) }} · CR ₹{{ \App\Support\Money::format($erpCrTotal) }}</span></div>
        <div class="kpi-box"><span>Section Bank Rows</span><strong>{{ number_format($stmtTotal) }} rows</strong><span class="sub">DR ₹{{ \App\Support\Money::format($bankDrTotal) }} · CR ₹{{ \App\Support\Money::format($bankCrTotal) }}</span></div>
        <div class="kpi-box"><span>Session Reconciled</span><strong>{{ number_format($session->matched_count) }} ERP</strong><span class="sub">₹{{ \App\Support\Money::format($session->matched_amount) }}</span></div>
        <div class="kpi-box"><span>Adjusted Proof Diff</span><strong>₹{{ \App\Support\Money::format($session->summary['adjusted_proof_difference'] ?? $session->proof_difference ?? '0.00') }}</strong><span class="sub">SISO Sweeps Excluded: {{ $sisoSummary['count'] }}</span></div>
        @endif
    </div>

    <p><strong>Rounding adjustments:</strong> Automatic limit ₹{{ $session->summary['rounding_adjustments']['limit'] ?? '0.00' }} per allocation;
        {{ $session->summary['rounding_adjustments']['group_count'] ?? 0 }} adjusted allocation(s);
        signed automatic adjustment ₹{{ $session->summary['rounding_adjustments']['net'] ?? '0.00' }};
        signed manual adjustment ₹{{ $session->summary['manual_variance_net'] ?? '0.00' }}. Source amounts are unchanged.</p>
    @if(in_array($tab, ['summary', 'pack'], true) && !empty($execSummary))
    @php
        $cov = $execSummary['coverage'];
        $verdict = $execSummary['verdict'];
        $bridge = $execSummary['balance_bridge'];
        $verdictBg = $verdict['tone'] === 'ok' ? '#ecfdf5' : ($verdict['tone'] === 'warn' ? '#fffbeb' : '#fef2f2');
        $verdictBorder = $verdict['tone'] === 'ok' ? '#86efac' : ($verdict['tone'] === 'warn' ? '#fcd34d' : '#fca5a5');
    @endphp
    <div style="border:1px solid {{ $verdictBorder }};background:{{ $verdictBg }};border-radius:6px;padding:10px 14px;margin-bottom:14px">
        <strong>{{ $verdict['headline'] }}</strong>
        <span class="sub" style="color:#1e293b;margin-top:3px">{{ $verdict['detail'] }} Close status: <strong>{{ $session->close_status ?: 'OPEN' }}</strong>@if($session->oracle_batch_ref) · Oracle Ref: {{ $session->oracle_batch_ref }}@endif</span>
    </div>
    @if(!empty($execSummary['source_issues']['has_issues']))
    @php
        $printIssues = $execSummary['source_issues'];
    @endphp
    <div style="border:1px solid #f0d08a;border-left:3px solid #d97706;background:#fffaf0;color:#78350f;border-radius:6px;padding:8px 12px;margin-bottom:14px;font-size:11px">
        <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin-bottom:5px">
            <strong>File Checks Flagged ({{ $printIssues['count'] }}):</strong>
            @foreach($printIssues['items'] as $issue)
                <span class="badge" style="background:#fef3c7;border:1px solid #f5d27a;color:#92400e">{{ $issue['chip'] }}</span>
            @endforeach
        </div>
        <ul style="margin:0;padding-left:16px;line-height:1.45">
            @foreach($printIssues['items'] as $issue)
                <li><strong>{{ $issue['title'] }}:</strong> {{ $issue['detail'] }}@if(!empty($issue['metric'])) <span style="color:#92400e">({{ $issue['metric'] }})</span>@endif</li>
            @endforeach
        </ul>
    </div>
    @endif

    @if($tab === 'pack')
    <div class="pack-section-banner">
        <h2>Part 1 · Executive Summary &amp; Balance Proof</h2>
        <span>{{ number_format($cov['erp_match_pct'], 2) }}% ERP reconciled · {{ number_format($cov['erp_matched_auto_count']) }} auto · {{ number_format($cov['erp_matched_manual_count']) }} manual</span>
    </div>
    @endif
    <h2>1. Formal Closing Balance Reconciliation Proof</h2>
    <table>
        <thead><tr><th>BRS Line Item</th><th class="num">Amount (INR)</th><th>Explanation</th></tr></thead>
        <tbody>
            <tr><td>Closing Balance as per Bank Statement</td><td class="num">{{ $bridge['bank_closing'] !== null ? '₹'.\App\Support\Money::format($bridge['bank_closing']) : 'N/A' }}</td><td>Derived opening: {{ $bridge['bank_opening'] !== null ? '₹'.\App\Support\Money::format($bridge['bank_opening']) : '—' }}</td></tr>
            <tr><td>Less: Open ERP Debits ({{ number_format($cov['erp_open_dr_count']) }} items)</td><td class="num">-₹{{ \App\Support\Money::format($bridge['open_erp_dr']) }}</td><td>Unpresented payments / unresolved ERP debits</td></tr>
            <tr><td>Add: Open ERP Credits ({{ number_format($cov['erp_open_cr_count']) }} items)</td><td class="num">+₹{{ \App\Support\Money::format($bridge['open_erp_cr']) }}</td><td>Deposits / transfers in transit</td></tr>
            <tr><td>Add: Open Operational Bank Debits ({{ number_format($cov['bank_open_dr_count']) }} lines)</td><td class="num">+₹{{ \App\Support\Money::format($bridge['open_bank_dr']) }}</td><td>Unbooked charges, taxes, bounces &amp; payouts (SISO excluded)</td></tr>
            <tr><td>Less: Open Operational Bank Credits ({{ number_format($cov['bank_open_cr_count']) }} lines)</td><td class="num">-₹{{ \App\Support\Money::format($bridge['open_bank_cr']) }}</td><td>Unbooked collections / return credits (SISO excluded)</td></tr>
            <tr><td>Sweep-In / Sweep-Out Facility (SISO Memo, {{ number_format($cov['bank_siso_count']) }} txns)</td><td class="num">DR ₹{{ \App\Support\Money::format($bridge['siso_dr']) }} / CR -₹{{ \App\Support\Money::format($bridge['siso_cr']) }}</td><td>Isolated facility sweeps (Net CR−DR: ₹{{ \App\Support\Money::format($bridge['siso_net']) }})</td></tr>
            <tr><td>Authorized Rounding / Manual Variance Adjustments (Net)</td><td class="num">₹{{ \App\Support\Money::format($bridge['total_adj_net']) }}</td><td>Auto rounding: ₹{{ \App\Support\Money::format($bridge['rounding_adj_net']) }} · Manual: ₹{{ \App\Support\Money::format($bridge['manual_var_net']) }}</td></tr>
            <tr><td><strong>Derived Reconciled Book Balance</strong></td><td class="num"><strong>{{ $bridge['reconciled_from_bank'] !== null ? '₹'.\App\Support\Money::format($bridge['reconciled_from_bank']) : '—' }}</strong></td><td>Compared against ERP closing balance below</td></tr>
            <tr><td>ERP Cash Book Closing Balance at Cutoff</td><td class="num">{{ $bridge['erp_closing'] !== null ? '₹'.\App\Support\Money::format($bridge['erp_closing']) : 'N/A' }}</td><td>Raw proof difference: {{ $bridge['raw_proof_diff'] !== null ? '₹'.\App\Support\Money::format($bridge['raw_proof_diff']) : '—' }}</td></tr>
            <tr><td>Less: Prior-Period Opening Diff &amp; Statement Breaks (Signed)</td><td class="num">Opening: {{ $bridge['opening_diff'] !== null ? '₹'.\App\Support\Money::format($bridge['opening_diff']) : 'N/A' }} / Breaks: ₹{{ \App\Support\Money::format($bridge['breaks_total']) }}</td><td>{{ $bridge['breaks_count'] }} bank statement running-balance break(s)</td></tr>
            <tr style="background:#f1f5f9"><td><strong>Adjusted Allocation Proof Difference</strong></td><td class="num"><strong>{{ $bridge['adjusted_proof_diff'] !== null ? '₹'.\App\Support\Money::format($bridge['adjusted_proof_diff']) : 'N/A' }}</strong></td><td><strong>₹0.00 confirms exact allocation arithmetic</strong></td></tr>
        </tbody>
    </table>

    <h2>2. Reconciliation Coverage by Match Method ({{ number_format($cov['erp_matched_count']) }} ERP Entries)</h2>
    @if(!empty($execSummary['rule_breakdown']))
    <table>
        <thead><tr><th>Match Method</th><th>Mode</th><th class="num">ERP Entries</th><th class="num">% of Matched</th><th class="num">Amount (INR)</th></tr></thead>
        <tbody>
            @foreach($execSummary['rule_breakdown'] as $rb)
            <tr>
                <td><strong>{{ $rb['label'] }}</strong><span class="sub">{{ $rb['detail'] }}</span></td>
                <td><span class="badge">{{ $rb['source'] === 'manual' ? 'Manual' : 'Auto' }}</span></td>
                <td class="num">{{ number_format($rb['count']) }}</td>
                <td class="num">{{ number_format($rb['share_pct'], 2) }}%</td>
                <td class="num">₹{{ \App\Support\Money::format($rb['amount']) }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @else
        <p class="meta">No matched entries in this session.</p>
    @endif

    <h2>3. Open ERP Exceptions by Reason ({{ number_format($cov['erp_open_count']) }} Entries · ₹{{ \App\Support\Money::format($cov['erp_open_amount']) }})</h2>
    @if(!empty($execSummary['exception_breakdown']))
    <table>
        <thead><tr><th>Exception Reason</th><th class="num">DR (Count / INR)</th><th class="num">CR (Count / INR)</th><th class="num">Total (Count / INR)</th><th>Recommended Action</th></tr></thead>
        <tbody>
            @foreach($execSummary['exception_breakdown'] as $eb)
            <tr>
                <td><strong>{{ $eb['label'] }}</strong></td>
                <td class="num">{{ $eb['dr_count'] }} · ₹{{ \App\Support\Money::format($eb['dr_amount']) }}</td>
                <td class="num">{{ $eb['cr_count'] }} · ₹{{ \App\Support\Money::format($eb['cr_amount']) }}</td>
                <td class="num"><strong>{{ $eb['total_count'] }} · ₹{{ \App\Support\Money::format($eb['total_amount']) }}</strong></td>
                <td>{{ $eb['action'] }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @else
        <p class="meta">Zero open ERP entries — all in-period entries are reconciled.</p>
    @endif

    <h2>4. Open Operational Bank Lines by Nature ({{ number_format($cov['bank_open_count']) }} Lines · SISO Excluded)</h2>
    @if(!empty($execSummary['bank_open_breakdown']))
    <table>
        <thead><tr><th>Category</th><th class="num">Rows</th><th class="num">Debits (INR)</th><th class="num">Credits (INR)</th><th class="num">Total Volume (INR)</th></tr></thead>
        <tbody>
            @foreach($execSummary['bank_open_breakdown'] as $bb)
            <tr>
                <td><strong>{{ $bb['label'] }}</strong></td>
                <td class="num">{{ number_format($bb['count']) }}</td>
                <td class="num">₹{{ \App\Support\Money::format($bb['dr_amount']) }}</td>
                <td class="num">₹{{ \App\Support\Money::format($bb['cr_amount']) }}</td>
                <td class="num">₹{{ \App\Support\Money::format($bb['total_amount']) }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @else
        <p class="meta">Zero open operational bank lines.</p>
    @endif

    @if(!empty($ageing) && $ageing['total_count'] > 0)
    <h2>5. Open ERP Item Ageing (as of {{ $ageing['as_of'] }})</h2>
    <table>
        <thead><tr><th>Bucket (Days)</th><th class="num">Items</th><th class="num">Unpresented DR</th><th class="num">Uncredited CR</th><th class="num">Total (INR)</th></tr></thead>
        <tbody>
            @foreach($ageing['buckets'] as $bKey => $bData)
            <tr>
                <td>{{ str_replace('_', '–', $bKey) }}</td>
                <td class="num">{{ number_format($bData['count']) }}</td>
                <td class="num">₹{{ \App\Support\Money::format($bData['dr_amount']) }}</td>
                <td class="num">₹{{ \App\Support\Money::format($bData['cr_amount']) }}</td>
                <td class="num">₹{{ \App\Support\Money::format($bData['total_amount']) }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @endif

    @if(!empty($execSummary['next_actions']))
    <h2>6. Recommended Next Actions &amp; Period Notes</h2>
    <ul style="margin:0 0 14px;padding-left:20px;font-size:11px;line-height:1.6">
        @foreach($execSummary['next_actions'] as $act)
        <li>{{ $act['label'] }}</li>
        @endforeach
    </ul>
    @endif
    <p class="meta">Scope note: Out-of-period ERP rows excluded: {{ number_format($cov['erp_outside_count']) }} · Duplicate / out-of-period bank rows excluded: {{ number_format($cov['bank_excluded_count']) }} · SISO facility sweeps isolated: {{ number_format($cov['bank_siso_count']) }}@if(($session->summary['bank_order_basis'] ?? 'source_row') !== 'source_row') · Bank order restored via {{ str_replace('_', ' ', $session->summary['bank_order_basis']) }} (original row numbers kept)@endif.</p>
    @endif

    @if($tab === 'pack')
        @include('operations.brs-print-review')
    @endif
    @if(in_array($tab, ['manual_matched', 'pack'], true))
    @if($tab === 'pack')
    <div class="pack-break"></div>
    <div class="pack-section-banner">
        <h2>Part 2 · Manual Match Audit &amp; Criteria Register</h2>
        <span>{{ number_format($manualGroups->count()) }} group(s){{ $manualStats ? ' · '.$manualStats['exact_groups'].' exact · '.$manualStats['variance_groups'].' authorized variance' : '' }}</span>
    </div>
    @if($manualStats && $manualGroups->isNotEmpty())
    <div class="pack-stats-bar">
        <span><strong>Groups:</strong> {{ number_format($manualStats['group_count']) }}</span>
        <span><strong>ERP Rows:</strong> {{ number_format($manualStats['erp_count']) }} (₹{{ \App\Support\Money::format($manualStats['erp_amount']) }})</span>
        <span><strong>Bank Lines:</strong> {{ number_format($manualStats['bank_count']) }} (₹{{ \App\Support\Money::format($manualStats['bank_amount']) }})</span>
        <span><strong>Authorized Variance:</strong> ₹{{ \App\Support\Money::format($manualStats['variance_total']) }}</span>
    </div>
    @endif
    @else
    <h2>Side-by-Side Manually Reconciled Audit &amp; Criteria Register ({{ number_format($manualGroups->count()) }} group(s))</h2>
    @endif
    @if($manualGroups->isNotEmpty())
    <table>
        <thead>
            <tr>
                <th>Match &amp; Sign-Off</th>
                <th>ERP Cash Book Entry(s)</th>
                <th>Bank Statement Line(s)</th>
                <th>Criteria &amp; Variance</th>
                <th>Audit Reason / Justification</th>
                <th class="num">ERP / Bank Net (INR)</th>
            </tr>
        </thead>
        <tbody>
            @foreach($manualGroups as $grp)
            <tr>
                <td>
                    <span class="badge">{{ $grp['status'] === 'batch_matched' ? 'Batch Matched' : 'Manually Matched' }} ({{ $grp['cardinality'] }})</span>
                    <span class="sub"><strong>By:</strong> {{ $grp['matched_by'] }}</span>
                    <span class="sub"><strong>At:</strong> {{ $grp['matched_at'] }}</span>
                    <span class="sub">ID: {{ \Illuminate\Support\Str::limit($grp['group_id'], 13, '…') }}</span>
                </td>
                <td>
                    @foreach($grp['erp_rows'] as $erp)
                    <div style="margin-bottom:4px">
                        <strong>Row {{ $erp->source_row }}</strong> ({{ $erp->entry_date->format('d M Y') }}) — <strong>₹{{ \App\Support\Money::format($erp->amount) }} {{ $erp->bank_direction }}</strong>
                        <span class="sub">{{ $erp->vendor_name ?: '—' }} · {{ $erp->invoice_num ?: '—' }}{{ $erp->reference ? ' · Ref '.$erp->reference : '' }}</span>
                        @if($erp->description)<span class="sub">{{ $erp->description }}</span>@endif
                    </div>
                    @endforeach
                </td>
                <td>
                    @foreach($grp['bank_states'] as $bs)
                    @php $sl = $bs->statementLine; @endphp
                    @if($sl)
                    <div style="margin-bottom:4px">
                        <strong>Row {{ $sl->source_row }}</strong> ({{ $sl->value_date->format('d M Y') }}) — <strong>₹{{ \App\Support\Money::format($sl->amount) }} {{ $sl->direction }}</strong>
                        <span class="sub">{{ $sl->statement_transaction_id ?: 'No ID' }} · {{ $sl->narration }}</span>
                    </div>
                    @endif
                    @endforeach
                </td>
                <td>
                    <span class="badge" @if($grp['variance_authorized']) style="background:#fef3c7;color:#92400e;border:1px solid #fcd34d" @endif>{{ $grp['criteria_label'] }}</span>
                    <span class="sub">Variance (Bank−ERP): ₹{{ \App\Support\Money::format(\App\Services\BankStatementParser::decimal($grp['variance_paise'])) }}</span>
                </td>
                <td>{{ $grp['note'] ?: '—' }}</td>
                <td class="num">
                    ERP: ₹{{ \App\Support\Money::format(\App\Services\BankStatementParser::decimal($grp['erp_net_paise'])) }}
                    <span class="sub">Bank: ₹{{ \App\Support\Money::format(\App\Services\BankStatementParser::decimal($grp['bank_net_paise'])) }}</span>
                </td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @else
        <p class="meta" style="padding:16px 0">{{ $tab === 'pack' ? 'No manual side-by-side matches recorded in this session — all reconciled entries were matched automatically.' : 'Zero manually reconciled entries match this section and filter.' }}</p>
    @endif
    @endif

    @if(!in_array($tab, ['summary', 'manual_matched', 'date_diff'], true))
    @if($tab === 'pack')
    <div class="pack-break"></div>
    <div class="pack-section-banner">
        <h2>Part 3 · Open Exceptions Appendix (Action Required)</h2>
        <span>{{ number_format($erpTotal) }} ERP (DR ₹{{ \App\Support\Money::format($erpDrTotal) }} · CR ₹{{ \App\Support\Money::format($erpCrTotal) }}) · {{ number_format($stmtTotal) }} Bank Ops (DR ₹{{ \App\Support\Money::format($bankDrTotal) }} · CR ₹{{ \App\Support\Money::format($bankCrTotal) }})</span>
    </div>
    @endif
    @if($erpRows->isNotEmpty())
    <h2>ERP Cash Book Entries ({{ number_format($erpTotal) }}@if($tab !== 'pack' && $erpTotal > $erpRows->count()) · showing first {{ $erpRows->count() }}@endif)</h2>
    <table>
        <thead>
            <tr>
                <th>Date & Row</th>
                <th>Invoice / Reference</th>
                <th>Party & Description</th>
                <th>Status</th>
                <th class="num">Bank Dir</th>
                <th class="num">Amount (INR)</th>
                <th>Resolution / Audit Note</th>
            </tr>
        </thead>
        <tbody>
            @foreach($erpRows as $erp)
            <tr>
                <td><strong>{{ $erp->entry_date->format('d M Y') }}</strong><span class="sub">Row {{ $erp->source_row }}</span></td>
                <td><strong>{{ $erp->reference ?: '—' }}</strong><span class="sub">{{ $erp->invoice_num ?: 'No invoice' }}</span></td>
                <td>{{ $erp->vendor_name ?: '—' }}<span class="sub">{{ $erp->description }}</span></td>
                <td>
                    <span class="badge">{{ $isAutomatic && in_array($erp->brs_status, ['matched','batch_matched'], true) ? 'Auto-Reconciled' : ($erpStatuses[$erp->brs_status] ?? $erp->brs_status) }}</span>
                    <span class="sub">{{ $erp->match_evidence['explanation'] ?? $erp->discrepancy_type }}</span>
                </td>
                <td class="num">{{ $erp->bank_direction }}</td>
                <td class="num">₹{{ \App\Support\Money::format($erp->amount) }}</td>
                <td>{{ $resolutions[$erp->resolution_status] ?? $erp->resolution_status }}@if($erp->review_note)<span class="sub">{{ $erp->review_note }}</span>@endif</td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @endif

    @if($stmtRows->isNotEmpty())
    <h2>Bank Statement Entries ({{ number_format($stmtTotal) }}@if($tab !== 'pack' && $stmtTotal > $stmtRows->count()) · showing first {{ $stmtRows->count() }}@endif)</h2>
    <table>
        <thead>
            <tr>
                <th>Value Date & Row</th>
                <th>Statement ID & Narration</th>
                <th>Status</th>
                <th class="num">Dir</th>
                <th class="num">Amount (INR)</th>
                <th>Resolution / Audit Note</th>
            </tr>
        </thead>
        <tbody>
            @foreach($stmtRows as $st)
            @php $sl = $st->statementLine; @endphp
            @if($sl)
            <tr>
                <td><strong>{{ $sl->value_date->format('d M Y') }}</strong><span class="sub">Row {{ $sl->source_row }}</span></td>
                <td><span class="sub" style="margin:0 0 2px">{{ $sl->statement_transaction_id ?: 'No ID' }}</span>{{ $sl->narration }}</td>
                <td>
                    <span class="badge">{{ $isAutomatic && in_array($st->brs_status, ['matched','batch_matched'], true) ? 'Auto-Reconciled' : ($stmtStatuses[$st->brs_status] ?? $st->brs_status) }}</span>
                    <span class="sub">{{ $st->discrepancy_note }}</span>
                </td>
                <td class="num">{{ $sl->direction }}</td>
                <td class="num">₹{{ \App\Support\Money::format($sl->amount) }}</td>
                <td>{{ $resolutions[$st->resolution_status] ?? $st->resolution_status }}@if($st->review_note)<span class="sub">{{ $st->review_note }}</span>@endif</td>
            </tr>
            @endif
            @endforeach
        </tbody>
    </table>
    @endif

    @if($erpRows->isEmpty() && $stmtRows->isEmpty())
        <p class="meta" style="padding:20px 0">Zero entries match this section and filter.</p>
    @endif
    @endif

    @if($tab === 'pack')
    @if(!empty($auditTrail['events']))
    <div class="pack-break"></div>
    <div class="pack-section-banner">
        <h2>Part 4 · Reconciliation Audit Trail (Who Did What &amp; When)</h2>
        <span>{{ number_format($auditTrail['total']) }} event{{ $auditTrail['total'] === 1 ? '' : 's' }}@if(!empty($auditTrail['truncated'])) (latest {{ count($auditTrail['events']) }} shown)@endif</span>
    </div>
    <table>
        <thead>
            <tr>
                <th>Timestamp (IST)</th>
                <th>User &amp; ID / Emp #</th>
                <th>Action</th>
                <th>Details</th>
                <th>IP Address</th>
            </tr>
        </thead>
        <tbody>
            @foreach($auditTrail['events'] as $ev)
            <tr>
                <td style="white-space:nowrap"><strong>{{ $ev['timestamp'] }}</strong></td>
                <td>
                    <strong>{{ $ev['user_name'] }}</strong>
                    @php
                        $evMetaParts = [$ev['user_id'] ? 'ID #'.$ev['user_id'] : 'System'];
                        if ($ev['user_employee_no']) {
                            $evMetaParts[] = 'Emp '.$ev['user_employee_no'];
                        }
                        if ($ev['user_role']) {
                            $evMetaParts[] = str_replace('_', ' ', $ev['user_role']);
                        }
                    @endphp
                    <span class="sub">{{ implode(' · ', $evMetaParts) }}</span>
                </td>
                <td style="white-space:nowrap"><span class="badge">{{ $ev['action_label'] }}</span></td>
                <td>{{ $ev['detail'] }}</td>
                <td style="white-space:nowrap;font-family:ui-monospace,monospace">{{ $ev['ip_address'] }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @if(!empty($auditTrail['truncated']))
        <p class="meta">Showing latest {{ count($auditTrail['events']) }} of {{ number_format($auditTrail['total']) }} recorded audit event(s). Full history is retained in the system audit log.</p>
    @endif
    @endif
    @endif
    @if($tab === 'date_diff' || ($tab === 'pack' && !empty($dateDiffGroups) && $dateDiffGroups->isNotEmpty()))
    @if($tab === 'pack')
    <div class="pack-break"></div>
    <div class="pack-section-banner">
        <h2>Part 5 · Date Differences Appendix (ERP Date vs Bank Value Date)</h2>
        <span>{{ number_format($dateDiffGroups->count()) }} group(s) · Max lag {{ (int) ($dateDiffStats['max_abs_lag'] ?? 0) }}d</span>
    </div>
    @else
    <h2>Matched Transactions Where ERP Date &amp; Bank Value Date Differ ({{ number_format($dateDiffGroups->count()) }} group(s))</h2>
    @endif
    @if($dateDiffGroups->isNotEmpty())
    <table>
        <thead>
            <tr>
                <th>Date Gap (Bank − ERP)</th>
                <th>ERP Cash Book Entry(s)</th>
                <th>Bank Statement Line(s)</th>
                <th>Why It Was Matched</th>
                <th class="num">ERP / Bank (INR)</th>
            </tr>
        </thead>
        <tbody>
            @foreach($dateDiffGroups as $grp)
            <tr>
                <td>
                    <span class="badge">{{ $grp['lag_label'] }}</span>
                    <span class="sub"><strong>ERP:</strong> {{ $grp['erp_date_label'] }}</span>
                    <span class="sub"><strong>Bank:</strong> {{ $grp['bank_date_label'] }}</span>
                    <span class="sub">{{ $grp['cardinality'] }} · {{ $grp['is_manual'] ? 'Manual' : 'Auto' }}</span>
                </td>
                <td>
                    @foreach($grp['erp_rows'] as $erp)
                    <div style="margin-bottom:4px">
                        <strong>Row {{ $erp->source_row }}</strong> ({{ $erp->entry_date->format('d M Y') }}) — <strong>₹{{ \App\Support\Money::format($erp->amount) }} {{ $erp->bank_direction }}</strong>
                        <span class="sub">{{ $erp->vendor_name ?: '—' }} · {{ $erp->invoice_num ?: '—' }}{{ $erp->reference ? ' · Ref '.$erp->reference : '' }}</span>
                        @if($erp->description)<span class="sub">{{ $erp->description }}</span>@endif
                    </div>
                    @endforeach
                </td>
                <td>
                    @foreach($grp['bank_states'] as $bs)
                    @php $sl = $bs->statementLine; @endphp
                    @if($sl)
                    <div style="margin-bottom:4px">
                        <strong>Row {{ $sl->source_row }}</strong> ({{ $sl->value_date->format('d M Y') }}) — <strong>₹{{ \App\Support\Money::format($sl->amount) }} {{ $sl->direction }}</strong>
                        <span class="sub">{{ $sl->statement_transaction_id ?: 'No ID' }} · {{ $sl->narration }}</span>
                    </div>
                    @endif
                    @endforeach
                </td>
                <td>
                    <div>{{ $grp['why_matched'] }}</div>
                    <span class="sub">Rule: {{ $grp['match_rule'] ?: 'matched' }}</span>
                </td>
                <td class="num">
                    ERP: ₹{{ \App\Support\Money::format($grp['erp_amount']) }}
                    <span class="sub">Bank: ₹{{ \App\Support\Money::format($grp['bank_amount']) }}</span>
                </td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @else
        <p class="meta" style="padding:16px 0">No matched entries in this session have differing ERP and Bank payment dates for the selected filter.</p>
    @endif
    @endif

    @if($tab === 'pack')
    <div class="pack-gov-grid">
        <div class="pack-gov-box"><span>Period Close Status</span><strong>{{ $session->close_status ?: 'OPEN' }}</strong></div>
        <div class="pack-gov-box"><span>Oracle Batch / Req ID</span><strong>{{ $session->oracle_batch_ref ?: 'Not assigned' }}</strong></div>
        <div class="pack-gov-box"><span>Approved At</span><strong>{{ $session->approved_at ? $session->approved_at->format('d M Y, H:i') : 'Pending approval' }}</strong></div>
        <div class="pack-gov-box"><span>Posted At</span><strong>{{ $session->oracle_posted_at ? $session->oracle_posted_at->format('d M Y, H:i') : 'Pending posting' }}</strong></div>
    </div>
    @endif

    <footer class="signoff">
        <div class="sign-box">Prepared By (Accounts / BRS Operator)</div>
        <div class="sign-box">Verified By (Finance Reviewer)</div>
        <div class="sign-box">Approved By (Authorized Signatory)</div>
    </footer>
    </main>
</body>
</html>
