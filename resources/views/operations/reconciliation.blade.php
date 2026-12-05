<x-app-layout>
<div class="payment-overview reconciliation-workspace">
    <div class="overview-heading"><div><p class="eyebrow">ERP & BANK RESPONSES</p><h1>Reconciliation workspace</h1><p class="muted">Validate bank-account mapping first, then reconcile references, amounts and dates.</p></div>
@can('bank-files.view')
<a class="button secondary" href="{{ route('bank-files.index') }}">Bank response files ↗</a>
@endcan
</div>
    @include('operations.messages')
    <nav class="statement-tabs" aria-label="Reconciliation workflows"><a href="{{ route('brs.index') }}">Two-Book BRS (ERP ↔ Statement)</a><a class="active" aria-current="page" href="{{ route('reconciliation.index') }}">ERP cash book (Responses)</a><a href="{{ route('statements.index') }}">Bank statements & invoices</a></nav>
    <div class="notice">Account numbers must match exactly. Name similarity can suggest a review candidate but never auto-reconciles a payment. Multiple candidates and previously allocated responses are held for review.</div>
    <div class="reconciliation-steps">
        <section class="report-panel"><p class="eyebrow">01 · ACCOUNT MASTER</p><h2>Map ERP bank accounts</h2><p class="muted">Upload ERP bank names, bank type (ICICI/SBI) and account numbers. Existing mappings cannot be silently replaced. Mappings belong to your account.</p>
        <div class="template-links">
@can('reconciliation.templates')
<a href="{{ route('reconciliation.sample',['kind'=>'mapping','format'=>'xlsx']) }}">Sample Excel ↓</a>
@endcan

@can('reconciliation.templates')
<a href="{{ route('reconciliation.sample',['kind'=>'mapping','format'=>'csv']) }}">Sample CSV ↓</a>
@endcan
</div>
        
@can('reconciliation.mapping')
<form method="POST" enctype="multipart/form-data" action="{{ route('reconciliation.import','mapping') }}">@csrf<label>Master files<input type="file" name="files[]" accept=".csv,.xlsx,.xls" multiple required></label><button class="button primary">Import account mappings</button></form>
@endcan
</section>
        <section class="report-panel"><p class="eyebrow">02 · ERP CASH BOOK</p><h2>Upload cash-book entries</h2><p class="muted">Use the flat template or an ERP Excel/HTML .xls cash/bank book report with Invoice Num, Invoice Date, Vendor Name, Check Number, Debit and Credit. The BANK NAME header must match the master.</p>
        <div class="template-links">
@can('reconciliation.templates')
<a href="{{ route('reconciliation.sample',['kind'=>'cashbook','format'=>'xlsx']) }}">Sample Excel ↓</a>
@endcan

@can('reconciliation.templates')
<a href="{{ route('reconciliation.sample',['kind'=>'cashbook','format'=>'csv']) }}">Sample CSV ↓</a>
@endcan
</div>
        
@can('reconciliation.import')
<form method="POST" enctype="multipart/form-data" action="{{ route('reconciliation.import','cashbook') }}">@csrf<label>Cash-book files<input type="file" name="files[]" accept=".csv,.xlsx,.xls" multiple required></label><label>Payment amount column in report<select name="amount_column"><option value="debit">Debit (as in the supplied report)</option><option value="credit">Credit</option></select></label><p class="muted">Only the selected ledger direction is imported; template rows use Amount. Invoice Date is used as the ERP date.</p><button class="button primary">Import cash books</button></form>
@endcan
</section>
        <section class="report-panel"><p class="eyebrow">03 · BANK RESPONSES & MATCHING</p><h2>Run reconciliation</h2><p class="muted">Upload and process bank response files first. Matching requires the mapped debit account and uses transaction ID, payment/customer reference, instrument number or exact UTR.</p>@can('bulk-upload-bank-files')
@can('uploads.view')
<a class="text-link" href="{{ route('bulk-upload.create') }}">Upload multiple bank response files ↗</a>
@endcan
@endcan
        
@can('reconciliation.run')
<form method="POST" action="{{ route('reconciliation.run') }}">@csrf<label>Date tolerance<select name="date_tolerance">@foreach([0,1,2,3,5,7] as $days)<option value="{{ $days }}" @selected($days===3)>± {{ $days }} calendar days</option>@endforeach</select></label><p class="muted">Amount must match exactly. Larger runs are queued and processed in batches.</p><button class="button primary">Run reconciliation</button></form>
@endcan

        @if($lastRun)<p class="muted" role="status">Latest run: {{ str_replace('_',' ',$lastRun->action) }} · {{ $lastRun->created_at }}@if(isset($lastRun->metadata['checked'])) · {{ $lastRun->metadata['checked'] }} checked @endif</p>@endif</section>
    </div>
    <p class="muted">Up to 5 files per upload, 10 MB and 10,000 data rows each. Use one sheet per Excel workbook. Keep account numbers as Text. Templates contain illustrative rows: replace them before uploading. All files in one upload commit together or are rolled back.</p>
    <details class="report-panel"><summary>Your account master · {{ $mappings->total() }} mappings</summary><div class="table-scroll"><table class="enterprise-table"><thead><tr><th>ERP bank name</th><th>Bank</th><th>Bank account number</th></tr></thead><tbody>@forelse($mappings as $mapping)<tr><td>{{ $mapping->erp_bank_name }}</td><td>{{ $mapping->bank_type }}</td><td class="account-number">{{ $mapping->account_number }}</td></tr>@empty<tr><td colspan="3">No account master yet. Cash-book rows will show Missing mapping until one is uploaded.</td></tr>@endforelse</tbody></table></div>{{ $mappings->links() }}</details>
    <div class="kpi-grid reconciliation-summary">@foreach($summary as $item)
@can('reconciliation.view')
<a class="metric" href="{{ route('reconciliation.index',['status'=>$item->status]) }}"><span>{{ ucwords(str_replace('_',' ',$item->status)) }}</span><strong>{{ $item->count }}</strong><small>₹{{ \App\Support\Money::format($item->amount) }}</small></a>
@endcan
@endforeach</div>

    @if(isset($brsAnalytics))
    <section class="report-panel"><div class="panel-heading"><div><p class="eyebrow">3-WAY BRS BRIDGE & AGEING</p><h2>Formal Bank Reconciliation & Open ERP Ageing</h2><p class="muted">Cross-checks ERP instructions against Bank Responses AND imported Bank Statements using exact account, amount and ±3d window.</p></div>@can('reconciliation.export')<a class="button secondary" href="{{ route('reconciliation.export-brs', request()->only('status')) }}">Export BRS Ageing Pack ↓</a>@endcan</div>
        <div class="kpi-grid reconciliation-summary">
            <div class="metric"><span>Matched (Response verified)</span><strong>{{ number_format($brsAnalytics['matched_count']) }}</strong><small>₹{{ \App\Support\Money::format($brsAnalytics['matched_amount']) }}</small></div>
            <div class="metric"><span>Cleared in Statement only</span><strong>{{ number_format($brsAnalytics['cleared_stmt_only_count']) }}</strong><small>₹{{ \App\Support\Money::format($brsAnalytics['cleared_stmt_only_amount']) }} · Awaiting bank response</small></div>
            <div class="metric"><span>Unpresented in Bank</span><strong>{{ number_format($brsAnalytics['truly_unpresented_count']) }}</strong><small>₹{{ \App\Support\Money::format($brsAnalytics['truly_unpresented_amount']) }} · Open cheques / UTR</small></div>
            <div class="metric"><span>Imported bank A/cs</span><strong>{{ count($brsAnalytics['chains']) }}</strong><small><a class="text-link" href="{{ route('statements.index') }}">View statement chains ↗</a></small></div>
        </div>
        @if($brsAnalytics['open_count'] > 0)
        <div class="table-scroll"><table class="enterprise-table"><thead><tr><th>Open ERP ageing bucket</th><th>Instructions</th><th>Unreconciled amount</th></tr></thead><tbody>
            @foreach($brsAnalytics['ageing'] as $bucket)
            <tr><td>{{ $bucket['label'] }}</td><td>{{ number_format($bucket['count']) }}</td><td class="amount no-wrap">₹{{ \App\Support\Money::format($bucket['amount']) }}</td></tr>
            @endforeach
        </tbody></table></div>
        @endif
    </section>
    @endif

    <section class="report-panel"><div class="panel-heading"><div><h2>Instructions & match results</h2><p class="muted">Account validation, matching rule and source row remain visible for review.</p></div>
@can('reconciliation.view')
<a href="{{ route('reconciliation.index') }}" class="text-link">All statuses</a>
@endcan
</div>
    <div class="table-scroll"><table class="enterprise-table"><thead><tr><th>ERP instruction</th><th>Mapped bank account</th><th>Amount</th><th>Match result</th><th>Bank response & statement</th><th>Review</th></tr></thead><tbody>@forelse($payments as $payment)<tr>
    <td><strong>{{ $payment->reference }}</strong><small>{{ $payment->beneficiary_name }}</small><small>{{ $payment->expected_date->format('d M Y') }} · {{ $payment->source_filename }} @if($payment->source_row) row {{ $payment->source_row }} @endif</small></td>
    <td>{{ $payment->erp_bank_name ?: $payment->bank_type }}<small class="account-number">{{ $payment->debit_account_no ?: 'Mapping required' }}</small></td>
    <td class="amount no-wrap">₹{{ \App\Support\Money::format($payment->amount) }}</td>
    <td><span class="status-badge status-{{ $payment->status }}">{{ ucwords(str_replace('_',' ',$payment->status)) }}</span><small>{{ $payment->match_explanation }}</small><small>{{ $payment->match_rule }} · {{ $payment->checked_at ?? 'Not checked' }}</small></td>
    <td>@if($payment->transaction)
@can('transactions.history')
<a class="text-link" href="{{ route('transactions.history',$payment->transaction) }}">Inspect response ↗</a>
@endcan
<small>Debit: {{ $payment->transaction->debit_account_no }}</small>@elseif(isset($brsAnalytics['statement_hints'][$payment->id]))
@php $hint = $brsAnalytics['statement_hints'][$payment->id]; @endphp
<a class="text-link" href="{{ route('statements.show', [$hint['statement_id'], 'q' => $payment->reference]) }}">Cleared in Statement (Row {{ $hint['source_row'] }}) ↗</a>
<small>{{ $hint['value_date'] }} · {{ $hint['statement_file'] }}</small>@else — @endif</td>
    <td>{{ $payment->review_note }}@can('reconciliation.review')<details><summary>Add note</summary>
@can('reconciliation.review')
<form method="POST" action="{{ route('reconciliation.review',$payment) }}">@csrf<textarea name="review_note" required maxlength="4000">{{ $payment->review_note }}</textarea><button class="button secondary">Save note</button></form>
@endcan
</details>@endcan</td></tr>@empty<tr><td colspan="6" class="empty-results">No instructions found. Upload your ERP account master and cash book to begin.</td></tr>@endforelse</tbody></table></div><div class="pagination-bar">{{ $payments->links() }}</div></section>
    @can('reconciliation.import')<details class="report-panel"><summary>Legacy direct-account register</summary><p class="muted">For existing integrations with explicit debit and beneficiary accounts. ERP bank-name mapping is required for the cash-book workflow above.</p>
@can('reconciliation.templates')
<a href="{{ route('reconciliation.template') }}">Download legacy CSV columns ↓</a>
@endcan

@can('reconciliation.import')
<form method="POST" enctype="multipart/form-data" action="{{ route('reconciliation.upload') }}">@csrf<input type="file" name="register" accept=".csv" required><button class="button secondary">Import legacy register</button></form>
@endcan
</details>@endcan
</div>
</x-app-layout>
