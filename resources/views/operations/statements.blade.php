<x-app-layout>
<div class="payment-overview reconciliation-workspace">
    <div class="overview-heading"><div><p class="eyebrow">BANK RECONCILIATION</p><h1>Bank statements & invoices</h1><p class="muted">Trace statement payments to bank responses and their invoice IDs.</p></div></div>
    @include('operations.messages')
    <nav class="statement-tabs" aria-label="Reconciliation workflows"><a href="{{ route('brs.index') }}">Two-Book BRS (ERP ↔ Statement)</a><a href="{{ route('reconciliation.index') }}">ERP cash book (Responses)</a><a class="active" aria-current="page" href="{{ route('statements.index') }}">Bank statements & invoices</a></nav>
    <div class="statement-intro">
        <section class="report-panel"><p class="eyebrow">IMPORT STATEMENT</p><h2>Upload detailed bank statements</h2>
            <p class="muted">Supports the supplied detailed statement with Value Date, Description, Cr/Dr, Transaction Amount(INR) and Available Balance(INR). Upload up to 5 files, each with one sheet, 10,000 entries and a maximum size of 10 MB.</p>
            @can('reconciliation.statements')
            <form class="statement-upload" method="POST" enctype="multipart/form-data" action="{{ route('statements.store') }}">@csrf
                @if($replacement)<div class="notice">Replacing {{ $replacement->original_filename }}. Upload one corrected file for the same bank account and full date period. The original file and its previous results remain in history.<input type="hidden" name="replace_statement_id" value="{{ $replacement->id }}"></div>@endif
                <label>Bank<select name="bank_type" required><option value="ICICI" @selected(old('bank_type', $replacement?->bank_type)==='ICICI')>ICICI</option><option value="SBI" @selected(old('bank_type', $replacement?->bank_type)==='SBI')>SBI (same column structure)</option></select></label>
                <label>Account number, if absent from the file<input name="account_number" type="text" inputmode="numeric" maxlength="50" pattern="['_ ]*[0-9]{5,50}" value="{{ old('account_number', $replacement?->account_number) }}" placeholder="Keep leading zeros (_ optional)"></label>
                <p class="muted">The account in the statement header takes precedence. An entered account must agree with it. For a CSV without an account header, enter the complete account number.</p>
                <label>Statement files<input type="file" name="files[]" accept=".xlsx,.xls,.csv" multiple required></label>
                <button class="button primary">Upload statements</button>
            </form>
            @endcan
            @can('reconciliation.templates')<p class="template-links"><a href="{{ route('statements.sample') }}">Download sample CSV ↓</a></p>@endcan
        </section>
        <section class="report-panel"><p class="eyebrow">MATCHING RULES</p><h2>From narration to invoice</h2>
            <ol class="statement-guide"><li>Extract CMS, UTR, INFT, GIB and BIL references from the description.</li><li>Find responses for the same bank account and statement owner.</li><li>Require an exact amount, a successful payment status and a settlement date within the selected tolerance.</li><li>Show the linked invoice ID, beneficiary and matching evidence. CMS padding or untyped references require Finance review before allocation.</li></ol>
            <p class="notice">Import the payment response files for the statement period first. Uploading a statement does not add to your payment dashboard totals.</p>
            <p class="muted">Charges, credits, NTS/SFMS service entries, returns, repeated entries and uncertain allocations remain visible separately. Balance differences flag the affected entries and statement completeness. No fuzzy reference matching or automatic batch splitting is used.</p>
            @can('bank-files.view')<a class="text-link" href="{{ route('bank-files.index') }}">Check payment response files ↗</a>@endcan
        </section>
    </div>
    <section class="report-panel"><div class="panel-heading"><h2>Imported statements</h2><span class="muted">{{ $statements->total() }} files</span></div>
        <div class="table-scroll"><table class="enterprise-table"><thead><tr><th>Statement</th><th>Account & period</th><th>Entries</th><th>Debits</th><th>Credits</th><th>Closing / status</th></tr></thead><tbody>
        @forelse($statements as $statement)
        @php
            $dupCount = count($statement->controls['in_file_duplicate_rows'] ?? []);
            $closingBal = $statement->controls['closing_balance'] ?? null;
        @endphp
        <tr>
            <td><a class="text-link" href="{{ route('statements.show', $statement) }}">{{ $statement->original_filename }}</a><small>Imported {{ $statement->created_at->format('d M Y H:i') }}</small>@if($dupCount)<small>Caught {{ $dupCount }} in-file duplicate row(s)</small>@endif</td>
            <td>{{ $statement->bank_type }} <span class="account-number">{{ $statement->account_number }}</span><small>{{ $statement->date_from->format('d M Y') }} – {{ $statement->date_to->format('d M Y') }}</small></td>
            <td>{{ number_format($statement->row_count) }}</td>
            <td class="amount no-wrap">₹{{ \App\Support\Money::format($statement->controls['unique_debit_total'] ?? $statement->debit_total) }}@if($dupCount)<small>Raw: ₹{{ \App\Support\Money::format($statement->debit_total) }}</small>@endif</td>
            <td class="amount no-wrap">₹{{ \App\Support\Money::format($statement->controls['unique_credit_total'] ?? $statement->credit_total) }}</td>
            <td>@if($closingBal !== null)<strong>₹{{ \App\Support\Money::format($closingBal) }}</strong>@endif<small><span class="status-badge">{{ ucfirst($statement->status) }}</span> {{ $statement->matched_at ? '· Matched '.$statement->matched_at->format('d M H:i') : '' }}</small></td>
        </tr>@empty<tr><td colspan="6" class="empty-results">No statements imported. Upload the bank statement to extract its CMS / UTR references.</td></tr>@endforelse
        </tbody></table></div><div class="pagination-bar">{{ $statements->links() }}</div>
    </section>

    @if(!empty($chains))
    <section class="report-panel"><div class="panel-heading"><div><p class="eyebrow">FINANCE CONTINUITY CONTROL</p><h2>Multi-month balance & overlap chain</h2></div><span class="muted">{{ count($chains) }} bank account(s)</span></div>
        <p class="muted">Verifies Closing Balance of each statement equals the derived Opening Balance of the next chronological statement (in exact paise) and highlights cross-month overlap or duplicate postings.</p>
        @foreach($chains as $chain)
        <details open><summary>{{ $chain['bank_type'] }} <span class="account-number">{{ $chain['account_number'] }}</span> · {{ $chain['statement_count'] }} statement(s) · Latest closing ({{ $chain['latest_date'] }}): <strong>₹{{ $chain['latest_closing'] !== null ? \App\Support\Money::format($chain['latest_closing']) : 'N/A' }}</strong></summary>
            <div class="table-scroll"><table class="enterprise-table"><thead><tr><th>Statement</th><th>Period</th><th>Derived Opening</th><th>Closing Balance</th><th>Continuity vs Prior</th><th>Quality Checks</th></tr></thead><tbody>
                @foreach($chain['nodes'] as $node)
                @php $st = $node['statement']; $link = $node['prev_link']; @endphp
                <tr>
                    <td><a class="text-link" href="{{ route('statements.show', $st) }}">{{ $st->original_filename }}</a></td>
                    <td class="no-wrap">{{ $st->date_from->format('d M Y') }} – {{ $st->date_to->format('d M Y') }}</td>
                    <td class="amount no-wrap">{{ $node['opening'] !== null ? '₹'.\App\Support\Money::format($node['opening']) : '—' }}</td>
                    <td class="amount no-wrap">{{ $node['closing'] !== null ? '₹'.\App\Support\Money::format($node['closing']) : '—' }}</td>
                    <td>@if(!$link)<span class="muted">Baseline period</span>@elseif($link['status']==='exact')<span class="status-badge status-matched">Exact match (₹0.00 diff)</span>@elseif($link['status']==='gap')<span class="status-badge status-review">Gap: ₹{{ \App\Support\Money::format($link['difference']) }}</span>@else<span class="muted">Insufficient balances</span>@endif @if($link && $link['overlap_days'] > 0)<small>Date overlap: {{ $link['overlap_days'] }} day(s) with prior</small>@endif</td>
                    <td>@if($node['in_file_dups'])<small>{{ $node['in_file_dups'] }} in-file duplicate(s)</small>@endif @if($node['unexplained_breaks'])<small>{{ $node['unexplained_breaks'] }} omitted-row break(s)</small>@endif @if(!$node['in_file_dups'] && !$node['unexplained_breaks'])<small>Clean chain</small>@endif</td>
                </tr>
                @endforeach
            </tbody></table></div>
        </details>
        @endforeach
    </section>
    @endif
</div>
</x-app-layout>
