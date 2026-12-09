<x-app-layout>
<div class="payment-overview transaction-workspace">
    <div class="overview-heading">
        <div><p class="eyebrow">TRANSACTIONS · SUPPLIER REPORT</p><h1>Supplier payment history</h1><p class="muted">Successful payments across all uploaded years, for the supplier and period you select.</p></div>
        <a class="button secondary" href="{{ route('transactions.index') }}">All transactions</a>
    </div>
    @include('operations.messages')
    <form class="filter-panel" method="GET">
        <div class="transaction-filter-grid">
            <label>Supplier / beneficiary name<input name="supplier" value="{{ $filters['supplier'] }}" maxlength="255" placeholder="Enter the name shown in Transactions"></label>
            <label>Name matching<select name="name_mode"><option value="exact" @selected(($filters['name_mode']??'exact')==='exact')>Exact name</option><option value="contains" @selected(($filters['name_mode']??'')==='contains')>Name contains</option></select></label>
            <label>Exact beneficiary account<input name="supplier_account" value="{{ $filters['supplier_account'] }}" maxlength="50" placeholder="Optional; preserves leading zeros"></label>
            <label>From payment date<input type="date" name="date_from" value="{{ $filters['date_from']??'' }}"></label>
            <label>To payment date<input type="date" name="date_to" value="{{ $filters['date_to']??'' }}"></label>
            <label>Bank<select name="bank_type"><option value="">All banks</option>@foreach(['ICICI','SBI'] as $bank)<option value="{{ $bank }}" @selected(($filters['bank_type']??'')===$bank)>{{ $bank }}</option>@endforeach</select></label>
            <label>Sort payments<select name="sort">@foreach(['date'=>'Payment date','amount'=>'Amount','name'=>'Supplier name'] as $key=>$label)<option value="{{ $key }}" @selected(($filters['sort']??'date')===$key)>{{ $label }}</option>@endforeach</select></label>
            <label>Order<select name="order"><option value="desc" @selected(($filters['order']??'desc')==='desc')>Descending</option><option value="asc" @selected(($filters['order']??'')==='asc')>Ascending</option></select></label>
        </div>
        <div class="filter-footer"><span class="muted">Choose a supplier name or beneficiary account. Leave dates empty for all available history.</span><div class="heading-actions"><a class="text-link" href="{{ route('transactions.supplier-history') }}">Reset</a><button class="button primary">Show payments</button>
            @can('transactions.export')<button class="button secondary" formaction="{{ route('transactions.supplier-history.export') }}">Download report CSV ↓</button>@endcan
        </div></div>
    </form>
    @if($filters['supplier'] !== '' || $filters['supplier_account'] !== '')
    <div class="kpi-grid statement-kpis">
        <div class="metric"><span>Successful payments</span><strong>₹{{ \App\Support\Money::format($summary['total']) }}</strong><small>{{ number_format($summary['count']) }} payment record(s)</small></div>
        <div class="metric"><span>Calendar years</span><strong>{{ count($summary['years']) }}</strong><small>Only within the selected payment dates</small></div>
        <div class="metric"><span>Supplier names / accounts</span><strong>{{ count($summary['suppliers']) }}</strong><small>Shown separately below</small></div>
        <div class="metric"><span>Not successful</span><strong>{{ array_sum($summary['excluded']) }}</strong><small>Rejected, pending and unknown outcomes excluded from paid total</small></div>
    </div>
    <p class="notice">Totals use the latest available response for each indexed payment. Returned or rejected payments and demo uploads are excluded. Payment date uses the bank liquidation date, falling back to transaction date for {{ $summary['fallback_dates'] }} record(s). Results cover uploaded history only.</p>
    @if($summary['unindexed'])<p class="notice" role="alert">{{ $summary['unindexed'] }} successful response(s) lack a complete payment identity and are included as separate records. Their duplication cannot be ruled out; check source coverage before certifying this total.</p>@endif
    <section class="report-panel">
        <div class="panel-heading"><h2>Payments by calendar year</h2></div>
        <div class="table-scroll"><table class="enterprise-table"><thead><tr><th>Year</th><th>Payments</th><th>Successful amount</th></tr></thead><tbody>
        @forelse($summary['years'] as $year)<tr><td><strong>{{ $year['year'] }}</strong></td><td>{{ number_format($year['count']) }}</td><td class="amount">₹{{ \App\Support\Money::format($year['amount']) }}</td></tr>
        @empty<tr><td colspan="3">No successful payments match these filters.</td></tr>@endforelse
        </tbody></table></div>
    </section>
    <section class="report-panel">
        <div class="panel-heading"><h2>Supplier / account breakdown</h2><p class="muted">Name variants are not merged automatically. Select a row to narrow the report.</p></div>
        <div class="table-scroll"><table class="enterprise-table"><thead><tr><th>Supplier</th><th>Beneficiary account</th><th>Payments</th><th>Successful amount</th></tr></thead><tbody>
        @foreach($summary['suppliers'] as $row)<tr><td><a class="text-link" href="{{ route('transactions.supplier-history', array_merge($filters,['supplier'=>$row['name'],'supplier_account'=>$row['account'],'name_mode'=>'exact'])) }}">{{ $row['name'] ?: 'Unnamed supplier' }}</a></td><td class="account-number">{{ $row['account'] ?: 'Not provided' }}</td><td>{{ number_format($row['count']) }}</td><td class="amount">₹{{ \App\Support\Money::format($row['amount']) }}</td></tr>@endforeach
        </tbody></table></div>
    </section>
    <section class="report-panel">
        <div class="panel-heading"><h2>Successful payment details</h2><p class="muted">{{ number_format($transactions->total()) }} records · invoice and bank reference evidence</p></div>
        <div class="table-scroll"><table class="enterprise-table"><thead><tr><th>Payment date</th><th>Supplier / account</th><th>Amount</th><th>Invoice</th><th>Payment reference / UTR</th><th>Source</th></tr></thead><tbody>
        @foreach($transactions as $t)<tr>
            <td class="no-wrap">{{ ($t->liquidation_date??$t->transaction_date)?->format('d M Y') ?? 'Unknown' }}@if(!$t->liquidation_date)<small>Transaction date fallback</small>@endif</td>
            <td>{{ $t->beneficiary_name }}<small class="account-number">{{ $t->beneficiary_account_no }}</small></td>
            <td class="amount no-wrap">₹{{ \App\Support\Money::format($t->amount) }}</td><td>{{ $t->invoice_id ?: 'Not provided' }}</td>
            <td>{{ $t->payment_ref_no ?: $t->transaction_id }}<small>{{ $t->utr_bank_remarks }}</small></td>
            <td><a class="text-link" href="{{ route('transactions.show',$t) }}">{{ $t->file->bank_type }} · Details ↗</a><small>{{ $t->file->original_filename }}</small></td>
        </tr>@endforeach
        </tbody></table></div><div class="pagination-bar">{{ $transactions->links() }}</div>
    </section>
    @else
        <p class="notice">Enter a supplier name or account above. You can also open this report from a supplier name in the Transactions list.</p>
    @endif
</div>
</x-app-layout>
