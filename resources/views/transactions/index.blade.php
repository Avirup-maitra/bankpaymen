<x-app-layout>
<script src="{{ asset('js/transaction-tools.js') }}?v={{ filemtime(public_path('js/transaction-tools.js')) }}" defer></script>
<div class="payment-overview transaction-workspace">
    <div class="overview-heading"><div><p class="eyebrow">PAYMENT OPERATIONS</p><h1>Transactions</h1><p class="muted">Explore bank responses, payment references and account movements.</p></div>
<a class="button primary" href="{{ route('transactions.supplier-history', array_filter(['supplier'=>request('beneficiary') ?: request('vendor_name') ?: request('search'), 'name_mode'=>request('beneficiary') ? 'exact' : 'contains', 'date_from'=>request('date_from'), 'date_to'=>request('date_to')], fn($v) => $v !== null && $v !== '')) }}">Supplier payment history →</a>
@can('reconciliation.view')
<a class="button secondary" href="{{ route('reconciliation.index') }}">Reconcile payments →</a>
@endcan
</div>
    @include('operations.messages')

@can('transactions.view')
<form class="filter-panel" method="GET" action="{{ route('transactions.index') }}">
        <div class="panel-heading"><h2>Find transactions</h2>
@can('transactions.view')
<a class="text-link" href="{{ route('transactions.index') }}">Reset filters</a>
@endcan
</div>
        <div class="transaction-filter-grid">
            <label class="filter-search">Search<input name="search" value="{{ request('search') }}" placeholder="Reference, UTR, beneficiary or invoice" maxlength="255"></label>
            <label>Bank<select name="bank_type"><option value="">All banks</option>@foreach(['ICICI','SBI'] as $bank)<option @selected(request('bank_type')===$bank)>{{ $bank }}</option>@endforeach</select></label>
            <label>Outcome<select name="outcome"><option value="">All outcomes</option>@foreach(\App\Services\PaymentReport::LABELS as $key=>$label)<option value="{{ $key }}" @selected(request('outcome')===$key)>{{ $label }}</option>@endforeach</select></label>
            <label>From<input type="date" name="date_from" value="{{ request('date_from') }}"></label>
            <label>To<input type="date" name="date_to" value="{{ request('date_to') }}"></label>
            <label>Date basis<select name="date_basis">@foreach(['transaction'=>'Transaction date','payment'=>'Payment date (fallback)','uploaded'=>'Import date'] as $key=>$label)<option value="{{ $key }}" @selected(request('date_basis','transaction')===$key)>{{ $label }}</option>@endforeach</select></label>
        </div>
        <details class="advanced-filters" @if(collect(['file_id','job_code','debit_account','account_no','vendor_name','transaction_id','amount_min','amount_max','beneficiary','rejection_reason','bank_status','import_status'])->contains(fn($key)=>request()->filled($key))) open @endif>
            <summary>More filters · accounts, amounts & source</summary>
            <div class="transaction-filter-grid">
                @if((auth()->user()->hasAccess('cash-flow.view') || auth()->user()->hasAccess('reconciliation.review')) && isset($jobs) && $jobs->isNotEmpty())
                    <label>Job Code<select name="job_code"><option value="">All jobs</option>@foreach($jobs as $j)<option value="{{ $j->job_code }}" @selected(request('job_code')===$j->job_code)>{{ $j->job_code }} · {{ \Illuminate\Support\Str::limit($j->job_name, 26) }}</option>@endforeach</select></label>
                @endif
                @foreach(['debit_account'=>'Exact debit account','account_no'=>'Account contains','vendor_name'=>'Beneficiary contains','transaction_id'=>'Transaction ID','beneficiary'=>'Exact beneficiary','rejection_reason'=>'Exact rejection reason','bank_status'=>'Original bank status'] as $name=>$label)<label>{{ $label }}<input name="{{ $name }}" value="{{ request($name) }}" maxlength="255"></label>@endforeach
                @foreach(['amount_min'=>'Minimum amount','amount_max'=>'Maximum amount'] as $name=>$label)<label>{{ $label }}<input type="number" step="0.01" name="{{ $name }}" value="{{ request($name) }}"></label>@endforeach
                <label>Import result<select name="import_status"><option value="">All</option>@foreach(['OK','REJECTED'] as $status)<option @selected(request('import_status')===$status)>{{ $status }}</option>@endforeach</select></label>
                @can('bank-files.view')<label>Source file<select name="file_id"><option value="">All files</option>@foreach($files as $file)<option value="{{ $file->id }}" @selected((string)request('file_id')===(string)$file->id)>{{ $file->original_filename }}</option>@endforeach</select></label>@endcan
                <label>Data source<select name="data_source"><option value="actual">Actual uploads</option><option value="demo" @selected(request('data_source')==='demo')>Synthetic demo only</option></select></label>
                <label>Response view<select name="record_scope"><option value="all">All response records</option><option value="latest" @selected(request('record_scope')==='latest')>Latest indexed response</option></select></label>
            </div>
        </details>
        <input type="hidden" name="sort" value="{{ request('sort','transaction_date') }}"><input type="hidden" name="direction" value="{{ request('direction','desc') }}">
        <div class="filter-footer"><span class="muted">Account numbers are preserved as text. Payment date falls back to transaction date.</span><div class="heading-actions">
@can('transactions.export')
<button class="button secondary" formaction="{{ route('transactions.export') }}">Export filtered CSV ↓</button>
@endcan
<button class="button primary">Apply filters</button></div></div>
    </form>
@endcan

    <section class="report-panel transaction-results">
        <div class="panel-heading"><div><h2>{{ number_format($transactions->total()) }} response records</h2><p class="muted">{{ $transactions->firstItem() ?? 0 }}–{{ $transactions->lastItem() ?? 0 }} shown · amounts in INR</p></div><details class="column-picker"><summary>Columns</summary><div id="transaction-columns" data-user="{{ auth()->id() }}" data-version="2"></div></details></div>
        <div class="table-scroll"><table id="transaction-table" class="enterprise-table">
            <thead><tr>
            @foreach(['transaction_date'=>'Date','amount'=>'Amount','beneficiary_name'=>'Beneficiary'] as $key=>$label)
                <th aria-sort="{{ request('sort','transaction_date')===$key ? (request('direction','desc')==='asc'?'ascending':'descending') : 'none' }}"><a href="{{ request()->fullUrlWithQuery(['sort'=>$key,'direction'=>request('sort','transaction_date')===$key && request('direction','desc')==='asc'?'desc':'asc','page'=>1]) }}">{{ $label }} {{ request('sort','transaction_date')===$key ? (request('direction','desc')==='asc'?'↑':'↓') : '↕' }}</a></th>
            @endforeach
            <th>Bank / debit account</th><th>References</th><th>Job &amp; BRS link</th><th><a href="{{ request()->fullUrlWithQuery(['sort'=>'bank_status','direction'=>request('direction')==='asc'?'desc':'asc','page'=>1]) }}">Status ↕</a></th><th>Actions</th></tr></thead>
            <tbody>@forelse($transactions as $txn)
                <tr><td class="no-wrap">{{ $txn->transaction_date?->format('d M Y') ?? '—' }}</td><td class="amount no-wrap">₹{{ \App\Support\Money::format($txn->amount) }}</td>
                <td><a class="text-link" href="{{ route('transactions.supplier-history', array_filter(['supplier'=>$txn->beneficiary_name,'name_mode'=>'exact','date_from'=>request('date_from'),'date_to'=>request('date_to')], fn($v) => $v !== null && $v !== '')) }}"><strong>{{ $txn->beneficiary_name ?: 'Unnamed beneficiary' }}</strong></a><small>{{ $txn->beneficiary_account_no ?: 'No beneficiary account' }}</small><small>{{ $txn->ifsc }}</small></td>
                <td><span class="bank-label">{{ $txn->file?->bank_type }}</span><small class="account-number">{{ $txn->debit_account_no ?: 'Not provided' }}</small></td>
                <td><span>{{ $txn->payment_ref_no ?: $txn->transaction_id ?: '—' }}</span>@if($txn->utr_bank_remarks)<small title="{{ $txn->utr_bank_remarks }}" class="reference-detail">{{ $txn->utr_bank_remarks }}</small>@endif</td>
                <td>
                    @if($txn->job_code)
                        @can('cash-flow.view')<a class="text-link" href="{{ route('cash-flow.job', $txn->job_code) }}"><strong>Job {{ $txn->job_code }} ↗</strong></a>@else<strong>Job {{ $txn->job_code }}</strong>@endcan
                    @else
                        <span class="muted">No job tag</span>
                    @endif
                    @php $activeStmt = $txn->statementLines->first(fn($sl) => $sl->statement && $sl->statement->status !== 'superseded'); @endphp
                    @if($activeStmt)
                        @can('reconciliation.view')<small><a class="text-link" href="{{ route('statements.show', $activeStmt->bank_statement_id) }}">BRS: {{ $activeStmt->status === 'matched' || $activeStmt->approved_at ? 'Cleared' : 'Review' }} (Row {{ $activeStmt->source_row }}) ↗</a></small>@else<small>BRS: {{ $activeStmt->status }}</small>@endcan
                    @elseif($txn->expectedPayments->isNotEmpty())
                        <small>ERP Reg: {{ $txn->expectedPayments->first()->reference }}</small>
                    @endif
                </td>
                <td><span class="status-badge status-{{ $txn->reported_outcome }}">{{ \App\Services\PaymentReport::LABELS[$txn->reported_outcome] ?? 'Unknown status' }}</span><small>Bank: {{ $txn->bank_status ?: '—' }} · Import: {{ $txn->import_status }}</small></td>
                <td class="no-wrap">
@can('transactions.view')
<a class="text-link" data-transaction-drawer href="{{ route('transactions.show',$txn) }}">Details ↗</a>
@endcan
@can('delete-transactions')<details class="row-actions"><summary>More</summary><form method="POST" action="{{ route('transactions.destroy',$txn) }}" onsubmit="return confirm('Delete this response record?');">@csrf @method('DELETE')<button class="text-red-600 dark:text-red-400">Delete record</button></form></details>@endcan</td></tr>
            @empty<tr><td colspan="8" class="empty-results"><strong>No matching transactions</strong><p>Adjust the date range, account or search filters.</p></td></tr>@endforelse</tbody>
        </table></div>
        <div class="pagination-bar">{{ $transactions->links() }}</div>
    </section>
</div>
<dialog id="transaction-drawer"><div class="drawer-toolbar"><strong>Transaction detail</strong><button type="button" id="close-transaction-drawer">Close ✕</button></div><iframe title="Transaction information" id="transaction-detail-frame"></iframe></dialog>
</x-app-layout>
