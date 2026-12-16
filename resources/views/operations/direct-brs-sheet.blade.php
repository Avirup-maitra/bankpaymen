<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>BRS #{{ $session->id }} — 1-Page Statement ({{ \Carbon\Carbon::parse($sheet['period_to'])->format('d.m.Y') }})</title>
    <style>
        *{box-sizing:border-box}
        @page{size:A4 portrait;margin:9mm}
        body{font-family:Arial,Helvetica,sans-serif;color:#111827;margin:0;padding:18px;background:#f8fafc;font-size:11px;line-height:1.32}
        .toolbar{max-width:210mm;margin:0 auto 14px;display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:8px;padding:10px 14px;background:#fff;border:1px solid #cbd5e1;border-radius:8px;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif}
        .toolbar-actions{display:flex;flex-wrap:wrap;gap:6px}
        .btn{display:inline-flex;align-items:center;gap:5px;padding:6px 12px;border-radius:6px;text-decoration:none;font-weight:600;font-size:12px;border:1px solid #cbd5e1;background:#fff;color:#0f172a;cursor:pointer}
        .btn.primary{background:#0f766e;border-color:#0f766e;color:#fff}
        .sheet{max-width:210mm;margin:0 auto;background:#fff;border:1px solid #94a3b8;padding:14px 16px;box-shadow:0 4px 16px rgba(15,23,42,.06)}
        .company-head{display:grid;grid-template-columns:120px 1fr 120px;align-items:center;gap:10px;border-bottom:2px solid #111827;padding-bottom:8px;margin-bottom:6px}
        .company-head img{max-height:38px;max-width:115px;object-fit:contain}
        .company-title{text-align:center}
        .company-title h1{margin:0;font-size:14.5px;letter-spacing:.04em;font-weight:800}
        .company-title p{margin:2px 0 0;font-size:11px;font-weight:700;color:#1f2937}
        .head-right{text-align:right;font-size:9.5px;color:#334155;line-height:1.4}
        .meta-row{display:flex;justify-content:space-between;align-items:flex-end;gap:12px;margin:6px 0 8px;font-size:10.5px}
        .meta-row strong{font-weight:700}
        .brs-banner{text-align:center;font-weight:800;font-size:12px;letter-spacing:.03em;padding:5px 8px;background:#f1f5f9;border:1px solid #111827;border-bottom:0;text-transform:uppercase}
        table.brs-grid{width:100%;border-collapse:collapse;font-size:10px;table-layout:fixed}
        table.brs-grid th,table.brs-grid td{border:1px solid #111827;padding:4px 6px;vertical-align:top;overflow-wrap:anywhere}
        table.brs-grid th{background:#f1f5f9;font-weight:800;font-size:9.5px;text-align:left;text-transform:uppercase}
        table.brs-grid .num{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}
        table.brs-grid .ctr{text-align:center}
        table.brs-grid .op{text-align:center;font-weight:800;width:44px;font-size:9.5px}
        table.brs-grid .sec-head td{background:#f8fafc;font-weight:800;font-size:10px}
        table.brs-grid .sec-total td{background:#f8fafc;font-weight:700}
        table.brs-grid .subtotal-row td{background:#eef2f7;font-weight:800;font-size:10.5px}
        table.brs-grid .final-row td{background:#e2e8f0;font-weight:800;font-size:11px;border-top:2px solid #111827;border-bottom:2px solid #111827}
        .sub-note{display:block;font-weight:400;font-size:8.8px;color:#475569;margin-top:1px}
        .check-pill{display:inline-block;padding:1px 6px;border-radius:999px;font-size:8.8px;font-weight:700;margin-left:6px;vertical-align:middle}
        .check-ok{background:#dcfce7;color:#166534;border:1px solid #86efac}
        .check-warn{background:#fef3c7;color:#92400e;border:1px solid #fcd34d}
        .memo-bar{margin-top:8px;border:1px solid #94a3b8;background:#f8fafc;padding:6px 9px;font-size:9.3px;color:#334155;display:flex;flex-wrap:wrap;justify-content:space-between;gap:4px 14px}
        .memo-bar strong{color:#0f172a}
        .flag-note{margin-top:6px;border:1px solid #f0d08a;border-left:3px solid #d97706;background:#fffaf0;color:#78350f;padding:5px 8px;font-size:9px}
        .signoff{display:grid;grid-template-columns:repeat(3,1fr);gap:22px;margin-top:24px;font-size:9.5px;color:#334155}
        .sign-box{padding-top:24px;border-top:1px dashed #64748b;text-align:center}
        .foot-meta{margin-top:10px;display:flex;justify-content:space-between;font-size:8.5px;color:#64748b}
        @media print{
            body{background:#fff;padding:0}
            .no-print{display:none!important}
            .sheet{border:0;box-shadow:none;padding:0;max-width:none;margin:0}
            table.brs-grid tr{page-break-inside:avoid;break-inside:avoid}
            thead{display:table-header-group}
            .brs-banner,table.brs-grid th,table.brs-grid .sec-head td,table.brs-grid .subtotal-row td,table.brs-grid .final-row td,.memo-bar,.check-pill,.flag-note{-webkit-print-color-adjust:exact;print-color-adjust:exact}
        }
    </style>
</head>
<body>
@php
    $asOn = \Carbon\Carbon::parse($sheet['period_to'])->format('d.m.Y');
    $periodFrom = \Carbon\Carbon::parse($sheet['period_from'])->format('d.m.Y');
    $t = $sheet['totals'];
    $tp = $sheet['totals_paise'];
    $dec = static fn (int $p): string => \App\Services\BankStatementParser::decimal($p);
    $fmt = static fn (?string $v): string => $v !== null ? '₹'.\App\Support\Money::format($v) : 'N/A';
    $fmtSigned = static function (?int $p) use ($dec): string {
        if ($p === null) {
            return 'N/A';
        }
        return ($p < 0 ? '-₹' : '₹').\App\Support\Money::format($dec(abs($p)));
    };
    $isExact = $tp['check_diff'] === 0;
@endphp

<div class="toolbar no-print">
    <div>
        <strong>1-Page Traditional BRS Statement</strong>
        @if($sheet['has_collapsed_sections'] && !$sheet['full'])
            <span style="color:#475569;font-size:11px;margin-left:6px">Compact view (large sections grouped by category with exact totals)</span>
        @elseif($sheet['full'])
            <span style="color:#475569;font-size:11px;margin-left:6px">Full itemized view</span>
        @endif
    </div>
    <div class="toolbar-actions">
        <a class="btn" href="{{ route('brs.show', $session) }}">← Back to Session #{{ $session->id }}</a>
        @if($sheet['full'])
            <a class="btn" href="{{ route('brs.print', [$session, 'tab' => 'sheet']) }}">Compact 1-Page View</a>
        @elseif($sheet['has_collapsed_sections'])
            <a class="btn" href="{{ route('brs.print', [$session, 'tab' => 'sheet', 'full' => 1]) }}">Show Full Itemized Rows</a>
        @endif
        <a class="btn" href="{{ route('brs.print', [$session, 'tab' => 'pack']) }}">Final Pack PDF</a>
        <a class="btn" href="{{ route('brs.export', $session) }}">Download CSV ↓</a>
        <button type="button" class="btn primary" onclick="window.print()">Print / Save as PDF</button>
    </div>
</div>

<main class="sheet">
    <header class="company-head">
        <div>
            <img src="{{ asset('images/logo.png') }}" alt="Bridge & Roof">
        </div>
        <div class="company-title">
            <h1>BRIDGE &amp; ROOF CO. (I) LTD.</h1>
            <p>{{ $session->cashBook->erp_bank_name }}</p>
        </div>
        <div class="head-right">
            <div><strong>Date:</strong> {{ now()->format('d.m.Y') }}</div>
            <div><strong>Session:</strong> #{{ $session->id }}</div>
            <div><strong>Status:</strong> {{ $session->close_status ?: 'OPEN' }}</div>
        </div>
    </header>

    <div class="meta-row">
        <div>
            <div><strong>ACCOUNT NO.:</strong> <span style="font-family:ui-monospace,monospace">{{ $session->statement->account_number }}</span> ({{ $session->statement->bank_type }})</div>
            <div><strong>PERIOD:</strong> {{ $periodFrom }} to {{ $asOn }}</div>
        </div>
        <div style="text-align:right">
            <div><strong>ERP Book:</strong> {{ \Illuminate\Support\Str::limit($session->cashBook->original_filename, 44) }}</div>
            <div><strong>Bank Statement:</strong> {{ \Illuminate\Support\Str::limit($session->statement->original_filename, 44) }}</div>
        </div>
    </div>

    <div class="brs-banner">BANK RECONCILIATION STATEMENT AS ON {{ $asOn }}</div>

    <table class="brs-grid">
        <colgroup>
            <col style="width:44px">
            <col style="width:auto">
            <col style="width:128px">
            <col style="width:66px">
            <col style="width:94px">
            <col style="width:106px">
        </colgroup>
        <thead>
            <tr>
                <th class="ctr">OP</th>
                <th>Description / Name of the Party</th>
                <th>Cheque / Ref / Row</th>
                <th class="ctr">Date</th>
                <th class="num">Amount (Rs.)</th>
                <th class="num">Total (Rs.)</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td class="op">—</td>
                <td colspan="4"><strong>BANK Balance as per the Bank Pass Book as on {{ $asOn }}</strong></td>
                <td class="num"><strong>{{ $fmtSigned($tp['bank_closing']) }}</strong></td>
            </tr>

            <tr>
                <td class="op">{{ $tp['siso_net'] >= 0 ? 'LESS' : 'ADD' }}</td>
                <td colspan="4">
                    <strong>POOLING OF FUND / SISO SWEEPS (Current Period Net {{ $tp['siso_net'] >= 0 ? 'CR − DR' : 'DR − CR' }})</strong>
                    <span class="sub-note">{{ number_format($sheet['siso_count']) }} sweep row(s) · In (CR): {{ $fmt($sheet['siso_cr']) }} · Out (DR): {{ $fmt($sheet['siso_dr']) }}</span>
                </td>
                <td class="num">{{ $fmt($dec(abs($tp['siso_net']))) }}</td>
            </tr>

            @if($tp['opening_diff'] !== null && $tp['opening_diff'] !== 0)
            <tr>
                <td class="op">{{ $tp['opening_diff'] > 0 ? 'LESS' : 'ADD' }}</td>
                <td colspan="4">
                    <strong>Prior-Period Opening Difference / Pooling Carry-Forward</strong>
                    <span class="sub-note">Bank Opening {{ $fmt($sheet['bank_opening']) }} vs ERP Opening {{ $fmt($sheet['erp_opening']) }} · Combined (Opening + Period SISO): {{ $fmtSigned($tp['pooling_combined']) }}</span>
                </td>
                <td class="num">{{ $fmt($dec(abs($tp['opening_diff']))) }}</td>
            </tr>
            @endif

            @if($tp['breaks_total'] !== 0)
            <tr>
                <td class="op">{{ $tp['breaks_total'] > 0 ? 'LESS' : 'ADD' }}</td>
                <td colspan="4">
                    <strong>Bank Statement Running-Balance Breaks (Source File Gap)</strong>
                    <span class="sub-note">{{ $sheet['breaks_count'] }} break(s) — verify/re-run statement in chronological order</span>
                </td>
                <td class="num">{{ $fmt($dec(abs($tp['breaks_total']))) }}</td>
            </tr>
            @endif

            <tr class="subtotal-row">
                <td class="op">=</td>
                <td colspan="4">Adjusted Operational Bank Balance as on {{ $asOn }}</td>
                <td class="num">{{ $fmtSigned($tp['adjusted_bank_balance']) }}</td>
            </tr>

            @foreach(['A', 'B', 'C', 'D'] as $key)
            @php $sec = $sheet['sections'][$key]; @endphp
            <tr class="sec-head">
                <td class="op">{{ $sec['op'] }}</td>
                <td colspan="5">
                    {{ $sec['code'] }} {{ strtoupper($sec['title']) }}
                    <span class="sub-note" style="display:inline;margin-left:4px">({{ $sec['item_count'] }} item{{ $sec['item_count'] === 1 ? '' : 's' }}@if($sec['collapsed']) · grouped summary @endif)</span>
                </td>
            </tr>
            @forelse($sec['rows'] as $i => $row)
            <tr>
                <td class="ctr">{{ $i + 1 }}</td>
                <td>{{ $row['party'] }}</td>
                <td style="font-size:9px;color:#334155">{{ $row['ref'] }}</td>
                <td class="ctr" style="white-space:nowrap;font-size:9px">{{ $row['date'] }}</td>
                <td class="num">{{ $fmt($row['amount']) }}</td>
                <td class="num" style="color:#64748b">—</td>
            </tr>
            @empty
            <tr>
                <td class="ctr">—</td>
                <td colspan="3" style="color:#64748b;font-style:italic">Nil</td>
                <td class="num">₹0.00</td>
                <td class="num" style="color:#64748b">—</td>
            </tr>
            @endforelse
            <tr class="sec-total">
                <td class="op">{{ $sec['op'] }}</td>
                <td colspan="3" style="text-align:right">TOTAL {{ $sec['code'] }}</td>
                <td class="num">{{ $fmt($sec['total']) }}</td>
                <td class="num">{{ $sec['op'] === 'LESS' ? '-' : '+' }}{{ $fmt($sec['total']) }}</td>
            </tr>
            @endforeach

            @if($tp['total_adj_net'] !== 0)
            <tr>
                <td class="op">{{ $tp['total_adj_net'] >= 0 ? 'ADD' : 'LESS' }}</td>
                <td colspan="4">
                    Authorized Rounding / Manual Variance Adjustments (Net)
                    <span class="sub-note">Auto rounding: {{ $fmt($sheet['rounding_adj_net']) }} · Manual variance: {{ $fmt($sheet['manual_var_net']) }}</span>
                </td>
                <td class="num">{{ $tp['total_adj_net'] >= 0 ? '+' : '-' }}{{ $fmt($dec(abs($tp['total_adj_net']))) }}</td>
            </tr>
            @endif

            <tr class="final-row">
                <td class="op">=</td>
                <td colspan="4">
                    BANK BALANCE AS PER ERP BANK BOOK AS ON {{ $asOn }}
                    @if($tp['check_diff'] !== null)
                        <span class="check-pill {{ $isExact ? 'check-ok' : 'check-warn' }}">
                            {{ $isExact ? 'EXACT · ₹0.00 DIFF' : 'DIFF '.$fmtSigned($tp['check_diff']) }}
                        </span>
                    @endif
                    <span class="sub-note">ERP Book Closing Balance: {{ $fmtSigned($tp['erp_closing']) }}</span>
                </td>
                <td class="num">{{ $fmtSigned($tp['computed_book_balance']) }}</td>
            </tr>
        </tbody>
    </table>

    <div class="memo-bar">
        <span><strong>Opening Memo ({{ $periodFrom }}):</strong> Bank {{ $fmtSigned($sheet['bank_opening'] !== null ? \App\Services\BankStatementParser::paise($sheet['bank_opening']) : null) }} · ERP {{ $fmtSigned($sheet['erp_opening'] !== null ? \App\Services\BankStatementParser::paise($sheet['erp_opening']) : null) }} · Diff {{ $fmtSigned($tp['opening_diff']) }}</span>
        <span><strong>Pooling + Carry-Forward:</strong> {{ $fmtSigned($tp['pooling_combined']) }}</span>
        @if($sheet['order_basis'] !== 'source_row')
            <span><strong>Bank Order:</strong> {{ str_replace('_', ' ', $sheet['order_basis']) }} (source rows kept)</span>
        @endif
    </div>

    @if(!empty($sheet['source_issues']['has_issues']))
    <div class="flag-note">
        <strong>Source File Notes ({{ $sheet['source_issues']['count'] }}):</strong>
        @foreach($sheet['source_issues']['items'] as $idx => $issue)
            {{ $idx > 0 ? ' · ' : '' }}{{ $issue['chip'] }}@if(!empty($issue['metric'])) ({{ $issue['metric'] }})@endif
        @endforeach
    </div>
    @endif

    <footer class="signoff">
        <div class="sign-box">Prepared By (Accounts / BRS Operator)</div>
        <div class="sign-box">Verified By (Finance Reviewer)</div>
        <div class="sign-box">Approved By (Authorized Signatory)</div>
    </footer>

    <div class="foot-meta">
        @php
            $makerFoot = !empty($makerUser)
                ? 'Run by: '.$makerUser->name.' (ID #'.$makerUser->id.($makerUser->employee_no ? ' · Emp '.$makerUser->employee_no : '').') · '
                : '';
        @endphp
        <span>{{ $makerFoot }}Generated by {{ $printedBy }} on {{ now()->format('d M Y, H:i') }} · Exact integer paise</span>
        <span>@if($session->oracle_batch_ref)Oracle Ref: {{ $session->oracle_batch_ref }}@else Session #{{ $session->id }} ({{ $session->status }})@endif</span>
    </div>
</main>
</body>
</html>
