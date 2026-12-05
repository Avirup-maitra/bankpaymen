<x-app-layout><div class="payment-overview"><p class="eyebrow">PAYMENT OPERATIONS</p><h1>Exception centre</h1><p class="muted">Investigate responses, source errors and failed imports. Resolving a case does not change bank payment status.</p>@include('operations.messages')
<form class="filter-panel filter-grid"><label>Category<select name="category">@foreach(['all'=>'All exceptions','rejected'=>'Bank rejections','invalid'=>'Import issues','unknown'=>'Unknown status','missing_ref'=>'Missing payment reference','duplicates'=>'Repeated payment identity'] as $value=>$label)<option value="{{ $value }}" @selected($category===$value)>{{ $label }}</option>@endforeach</select></label><label>Case status<select name="case_status">@foreach(['open','in_review','resolved','all'] as $value)<option @selected($state===$value)>{{ $value }}</option>@endforeach</select></label><label>Bank<select name="bank_type"><option value="">All</option>@foreach(['ICICI','SBI'] as $bank)<option @selected(request('bank_type')===$bank)>{{ $bank }}</option>@endforeach</select></label><button class="button primary">Filter responses</button></form>
<section class="report-panel"><h2>Response exceptions</h2><div class="table-scroll"><table><thead><tr><th>Payment / source</th><th>Bank response</th><th>Amount</th><th>Case</th></tr></thead><tbody>@forelse($transactions as $t)<tr><td>
@can('transactions.history')
<a href="{{ route('transactions.history',$t) }}">{{ $t->transaction_id ?: 'Record #'.$t->id }} ↗</a>
@endcan
<small>{{ $t->file->original_filename }} · row {{ $t->row_number }}</small></td><td>{{ $t->bank_status }}<small>{{ $t->reject_reason }}</small></td><td>₹{{ number_format($t->amount,2) }}</td><td>@include('operations.case-form',['type'=>'transaction','id'=>$t->id])</td></tr>@empty<tr><td colspan="4">No matching response exceptions.</td></tr>@endforelse</tbody></table></div>{{ $transactions->links() }}</section>
<section class="report-panel"><h2>Failed / rejected files</h2><p class="muted">All visible files; response filters above do not hide technical failures.</p><div class="table-scroll"><table><thead><tr><th>File</th><th>Issue</th><th>Case / retry</th></tr></thead><tbody>@foreach($files as $file)<tr><td>
@can('bank-files.view')
<a href="{{ route('bank-files.show',$file) }}">{{ $file->original_filename }}</a>
@endcan
</td><td>{{ $file->status }}<small>{{ $file->error_summary }}</small></td><td>@include('operations.case-form',['type'=>'file','id'=>$file->id])@can('reprocess-file')@if($file->status==='FAILED')<form method="POST" action="{{ route('bank-files.retry',$file) }}">@csrf<label>Retry reason<input name="note" required maxlength="1000"></label><button class="button secondary">Queue safe retry</button></form>@endif
@endcan</td></tr>@endforeach</tbody></table></div>{{ $files->links() }}</section>
<section class="report-panel"><h2>Parser errors</h2><p class="muted">All visible source errors, including rows that could not become transactions.</p><div class="table-scroll"><table><thead><tr><th>Source</th><th>Validation error</th><th>Case</th></tr></thead><tbody>@foreach($parserErrors as $error)<tr><td>
@can('bank-files.view')
<a href="{{ route('bank-files.show',$error->bank_file_id) }}">{{ $error->file->original_filename }}</a>
@endcan
 · row {{ $error->row_number }}</td><td>{{ $error->error_code }}<small>{{ $error->error_message }}</small></td><td>@include('operations.case-form',['type'=>'error','id'=>$error->id])</td></tr>@endforeach</tbody></table></div>{{ $parserErrors->links() }}</section>
</div></x-app-layout>
