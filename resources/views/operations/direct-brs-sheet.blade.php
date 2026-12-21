<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>BRS #{{ $session->id }} — 1-Page Statement ({{ \Carbon\Carbon::parse($sheet['period_to'])->format('d.m.Y') }})</title>
    <link rel="icon" type="image/png" href="{{ asset('images/logo.png') }}?v={{ file_exists(public_path('images/logo.png')) ? filemtime(public_path('images/logo.png')) : 1 }}">
    <style>
        *{box-sizing:border-box}
        @page{size:A4 portrait;margin:9mm}
        body{font-family:Inter,'Segoe UI',system-ui,-apple-system,Roboto,Helvetica,Arial,sans-serif;color:#182638;margin:0;padding:24px 16px;background:#eaf0f6;font-size:12px;line-height:1.45;-webkit-font-smoothing:antialiased}
        .toolbar{max-width:980px;margin:0 auto 14px;display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px;padding:12px 16px;background:#fff;border:1px solid #c9d6e4;border-radius:10px;box-shadow:0 2px 8px rgba(15,43,72,.05)}
        .toolbar-actions{display:flex;flex-wrap:wrap;gap:8px}
        .btn{display:inline-flex;align-items:center;gap:6px;padding:7px 14px;border-radius:7px;text-decoration:none;font-weight:600;font-size:12.5px;border:1px solid #b8cbe0;background:#fff;color:#16385c;cursor:pointer}
        .btn:hover{background:#eef4fb}
        .btn.primary{background:#1d5fa7;border-color:#1d5fa7;color:#fff}
        .btn.primary:hover{background:#164b85}
        .sheet{max-width:980px;margin:0 auto;background:#fff;border:1px solid #c2d1e0;border-top:5px solid #16385c;border-radius:10px;padding:26px 28px 22px;box-shadow:0 10px 30px rgba(15,43,72,.08)}
        .company-head{display:grid;grid-template-columns:130px 1fr 170px;align-items:center;gap:14px;padding-bottom:14px;border-bottom:2px solid #16385c;margin-bottom:12px}
        .company-head img{max-height:56px;max-width:120px;object-fit:contain;display:block}
        .company-title{text-align:center}
        .company-title h1{margin:0;font-size:19px;letter-spacing:.03em;font-weight:800;color:#102a46}
        .company-title p{margin:4px 0 0;font-size:13px;font-weight:700;color:#1d5fa7}
        .head-right{text-align:right;font-size:11.5px;color:#334e68;line-height:1.55}
        .head-right strong{color:#102a46}
        .meta-row{display:grid;grid-template-columns:1fr 1fr;gap:10px 20px;margin:0 0 14px;padding:10px 14px;background:#f4f7fb;border:1px solid #d5e0ec;border-radius:7px;font-size:12px;color:#243b53}
        .meta-row strong{color:#102a46;font-weight:700}
        .brs-banner{text-align:center;font-weight:800;font-size:13.5px;letter-spacing:.05em;padding:9px 12px;background:#16385c;color:#fff;border-radius:6px 6px 0 0;text-transform:uppercase}
        table.brs-grid{width:100%;border-collapse:collapse;font-size:11.8px;table-layout:fixed;border:1px solid #b8c9dc}
        table.brs-grid th,table.brs-grid td{border:1px solid #cbd7e3;padding:7px 9px;vertical-align:top;overflow-wrap:break-word}
        table.brs-grid th{background:#edf3f9;font-weight:700;font-size:11px;letter-spacing:.03em;text-align:left;text-transform:uppercase;color:#16385c;border-bottom:2px solid #9eb5cc}
        table.brs-grid .num{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums;font-weight:500}
        table.brs-grid .ctr{text-align:center}
        table.brs-grid .op{text-align:center;font-weight:800;font-size:10.5px;letter-spacing:.03em;vertical-align:middle}
        .op-pill{display:inline-block;min-width:40px;padding:2px 6px;border-radius:4px;font-size:10px;font-weight:800;letter-spacing:.03em}
        .op-add{background:#dcfce7;color:#14532d;border:1px solid #86efac}
        .op-less{background:#fee2e2;color:#7f1d1d;border:1px solid #fca5a5}
        .op-eq{background:#e2e8f0;color:#1e293b}
        table.brs-grid .sec-head td{background:#f1f6fc;font-weight:800;font-size:11.5px;color:#102a46;padding:8px 9px}
        table.brs-grid .sec-total td{background:#f8fafc;font-weight:700;color:#102a46;border-top:1.5px solid #9eb5cc}
        table.brs-grid .subtotal-row td{background:#e8f0f9;font-weight:800;font-size:12.5px;color:#102a46;border-top:1.5px solid #7f9bb8;border-bottom:1.5px solid #7f9bb8}
        table.brs-grid .final-row td{background:#dce8f6;font-weight:800;font-size:13px;color:#0b2540;border-top:2px solid #16385c;border-bottom:2.5px double #16385c;padding:9px 9px}
        .sub-note{display:block;font-weight:400;font-size:10.5px;color:#486581;margin-top:2px;line-height:1.4}
        .check-pill{display:inline-block;padding:2px 8px;border-radius:999px;font-size:10px;font-weight:700;margin-left:8px;vertical-align:middle}
        .check-ok{background:#dcfce7;color:#14532d;border:1px solid #86efac}
        .check-warn{background:#fef3c7;color:#92400e;border:1px solid #fcd34d}
        .memo-bar{margin-top:12px;border:1px solid #cbd7e3;border-radius:6px;background:#f4f7fb;padding:8px 12px;font-size:11px;color:#243b53;display:flex;flex-wrap:wrap;justify-content:space-between;gap:4px 16px}
        .memo-bar strong{color:#102a46}
        .flag-note{margin-top:8px;border:1px solid #f0d08a;border-left:3.5px solid #d97706;border-radius:6px;background:#fffaf0;color:#78350f;padding:7px 12px;font-size:11px}
        .signoff{display:grid;grid-template-columns:repeat(3,1fr);gap:28px;margin-top:34px;font-size:11.5px;font-weight:600;color:#334e68}
        .sign-box{padding-top:28px;border-top:1px dashed #627d98;text-align:center}
        .foot-meta{margin-top:14px;padding-top:8px;border-top:1px solid #e2e8f0;display:flex;flex-wrap:wrap;justify-content:space-between;gap:6px;font-size:10px;color:#627d98}
        .muted-cell{color:#627d98;font-size:10.5px;font-style:italic}
        @media print{
            body{background:#fff;padding:0;font-size:10.5px}
            .no-print{display:none!important}
            .sheet{border:0;border-top:4px solid #16385c;border-radius:0;box-shadow:none;padding:6px 0 0;max-width:none;margin:0}
            .company-title h1{font-size:16px}
            .company-title p{font-size:11.5px}
            .brs-banner{font-size:11.5px;padding:6px 10px}
            table.brs-grid{font-size:10px}
            table.brs-grid th,table.brs-grid td{padding:4.5px 6px}
            table.brs-grid .subtotal-row td{font-size:10.5px}
            table.brs-grid .final-row td{font-size:11px;padding:6px 6px}
            table.brs-grid tr{page-break-inside:avoid;break-inside:avoid}
            thead{display:table-header-group}
            .signoff{margin-top:22px}
            .brs-banner,.op-pill,table.brs-grid th,table.brs-grid .sec-head td,table.brs-grid .subtotal-row td,table.brs-grid .final-row td,.memo-bar,.check-pill,.flag-note,.meta-row{-webkit-print-color-adjust:exact;print-color-adjust:exact}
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
        @if(auth()->user()->canUseAdvancedBrs())
        <a class="btn" href="{{ route('brs.export-sheet', [$session, 'full' => $sheet['full'] ? 1 : null]) }}">Download Excel (.xlsx)</a>
        @endif
        @if(auth()->user()->canUseAdvancedBrs())
        <a class="btn" href="{{ route('brs.export', $session) }}">Download CSV ↓</a>
        @endif
        <button type="button" class="btn primary" onclick="window.print()">Print / Save as PDF</button>
    </div>
</div>

<main class="sheet">
    <header class="company-head">
        <div>
            <img src="{{ asset('images/logo.png') }}?v={{ file_exists(public_path('images/logo.png')) ? filemtime(public_path('images/logo.png')) : 1 }}" alt="Bridge & Roof">
        </div>
        <div class="company-title">
            <h1>BRIDGE &amp; ROOF CO. (I) LTD.</h1>
            <p>{{ $session->cashBook->erp_bank_name }}</p>
        </div>
        <div class="head-right">
            <div><strong>Date:</strong> {{ now()->timezone('Asia/Kolkata')->format('d.m.Y') }}</div>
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
            <col style="width:54px">
            <col style="width:auto">
            <col style="width:128px">
            <col style="width:76px">
            <col style="width:136px">
            <col style="width:148px">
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
                <td class="op"><span class="op-pill {{ $sec['op'] === 'LESS' ? 'op-less' : 'op-add' }}">{{ $sec['op'] }}</span></td>
                <td colspan="5">
                    {{ $sec['code'] }} {{ strtoupper($sec['title']) }}
                    <span class="sub-note" style="display:inline;margin-left:6px">({{ $sec['item_count'] }} item{{ $sec['item_count'] === 1 ? '' : 's' }}@if($sec['collapsed']) · category summary @endif)</span>
                </td>
            </tr>
            @forelse($sec['rows'] as $i => $row)
            <tr>
                <td class="ctr">{{ $i + 1 }}</td>
                <td>{{ $row['party'] }}</td>
                @if($sec['collapsed'] && !$sheet['full'])
                    <td class="muted-cell">Category total</td>
                @else
                    <td style="font-size:10.5px;color:#334e68">{{ $row['ref'] }}</td>
                @endif
                <td class="ctr" style="white-space:nowrap;font-size:10.5px">{{ $row['date'] }}</td>
                <td class="num">{{ $fmt($row['amount']) }}</td>
                <td class="num" style="color:#94a3b8">—</td>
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
        <span>{{ $makerFoot }}Generated by {{ $printedBy }} on {{ now()->timezone('Asia/Kolkata')->format('d M Y, H:i') }} IST · Exact integer paise</span>
        <span>@if($session->oracle_batch_ref)Oracle Ref: {{ $session->oracle_batch_ref }}@else Session #{{ $session->id }} ({{ $session->status }})@endif</span>
    </div>
</main>
</body>
</html>
