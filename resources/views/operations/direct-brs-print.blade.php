<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>BRS #{{ $session->id }} — {{ $sectionTitle }}</title>
    <style>
        *{box-sizing:border-box}
        body{font-family:system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif;color:#111827;margin:0;padding:24px;background:#fff;font-size:12px;line-height:1.4}
        .print-toolbar{display:flex;justify-content:space-between;align-items:center;padding:12px 16px;background:#f8fafc;border:1px solid #cbd5e1;border-radius:8px;margin-bottom:18px}
        .btn{display:inline-flex;align-items:center;gap:6px;padding:8px 14px;border-radius:6px;text-decoration:none;font-weight:600;cursor:pointer;border:1px solid #cbd5e1;background:#fff;color:#0f172a;font-size:13px}
        .btn.primary{background:#0f766e;border-color:#0f766e;color:#fff}
        .report-header{border-bottom:2px solid #0f172a;padding-bottom:12px;margin-bottom:16px;display:flex;justify-content:space-between;align-items:flex-end;gap:16px}
        .report-header h1{margin:0 0 4px;font-size:18px;letter-spacing:-0.01em}
        .eyebrow{margin:0 0 4px;font-size:10px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;color:#475569}
        .meta{color:#475569;font-size:11px;margin:2px 0}
        .kpi-row{display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin-bottom:16px}
        .kpi-box{border:1px solid #cbd5e1;border-radius:6px;padding:8px 10px;background:#f8fafc}
        .kpi-box span{display:block;font-size:10px;text-transform:uppercase;color:#64748b;font-weight:600}
        .kpi-box strong{display:block;font-size:14px;margin-top:2px;color:#0f172a}
        h2{font-size:14px;margin:18px 0 8px;padding-bottom:4px;border-bottom:1px solid #cbd5e1}
        table{width:100%;border-collapse:collapse;margin-bottom:16px;font-size:11px}
        th,td{border:1px solid #cbd5e1;padding:6px 8px;text-align:left;vertical-align:top}
        th{background:#f1f5f9;font-weight:700;color:#1e293b}
        td.num,th.num{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}
        .badge{display:inline-block;padding:2px 6px;border-radius:4px;background:#e2e8f0;font-size:10px;font-weight:600}
        .sub{display:block;color:#475569;font-size:10px;margin-top:2px}
        .signoff{display:grid;grid-template-columns:repeat(3,1fr);gap:24px;margin-top:32px;padding-top:16px;border-top:1px solid #cbd5e1}
        .sign-box{padding-top:28px;border-top:1px dashed #94a3b8;font-size:11px;color:#475569}
        @media print{
            body{padding:8px}
            .no-print{display:none!important}
            table{page-break-inside:auto}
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
            <a class="btn" href="{{ route('brs.show', ['session'=>$session,'tab'=>$tab] + request()->except(['session','tab'])) }}">← Back to Session #{{ $session->id }}</a>
            <a class="btn" href="{{ route('brs.export', ['session'=>$session,'tab'=>$tab] + request()->except(['session','tab'])) }}">Download Section CSV ↓</a>
            <button type="button" class="btn primary" onclick="window.print()">Print / Save as PDF 🖨</button>
        </div>
    </div>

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
            <p class="meta"><strong>Printed By:</strong> {{ $printedBy }} · {{ now()->format('d M Y, H:i') }}</p>
        </div>
    </header>

    <div class="kpi-row">
        @if($tab === 'manual_matched' && $manualStats)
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
    @if($tab === 'manual_matched')
    <h2>Side-by-Side Manually Reconciled Audit &amp; Criteria Register ({{ number_format($manualGroups->count()) }} group(s))</h2>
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
        <p class="meta" style="padding:20px 0">Zero manually reconciled entries match this section and filter.</p>
    @endif
    @else
    @if($erpRows->isNotEmpty())
    <h2>ERP Cash Book Entries ({{ number_format($erpTotal) }}@if($erpTotal > $erpRows->count()) · showing first {{ $erpRows->count() }}@endif)</h2>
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
    <h2>Bank Statement Entries ({{ number_format($stmtTotal) }}@if($stmtTotal > $stmtRows->count()) · showing first {{ $stmtRows->count() }}@endif)</h2>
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

    <footer class="signoff">
        <div class="sign-box">Prepared By (Accounts / BRS Operator)</div>
        <div class="sign-box">Verified By (Finance Reviewer)</div>
        <div class="sign-box">Approved By (Authorized Signatory)</div>
    </footer>
</body>
</html>
