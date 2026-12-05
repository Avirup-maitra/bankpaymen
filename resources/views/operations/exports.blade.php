<x-app-layout><div class="payment-overview"><p class="eyebrow">VERIFIED EXPORTS</p><h1>Export centre</h1>@include('operations.messages')<section class="report-panel"><p>ALL includes every visible global response. TODAY includes yesterday's payment date with transaction-date fallback, across all outcomes. Files are published only after row-count verification.</p><div class="heading-actions">@foreach(['all'=>'Export all responses','today'=>'Export yesterday’s responses'] as $type=>$label)
@can('exports.create')
<form method="POST" action="{{ route('export.'.$type) }}">@csrf<button class="button primary">{{ $label }}</button></form>
@endcan
@endforeach</div></section><section class="report-panel"><div class="table-scroll"><table><thead><tr><th>Created</th><th>Type</th><th>Rows</th><th>Status</th><th>File</th></tr></thead><tbody>@foreach($exports as $export)<tr><td>{{ $export->created_at }}</td><td>{{ $export->export_type }}</td><td>{{ $export->exported_rows }} / {{ $export->total_rows }}</td><td>{{ $export->status }}<small>{{ $export->message }}</small></td><td>@if($export->status==='SUCCESS' && str_ends_with($export->export_filename,'.xlsx'))
@can('exports.download')
<a href="{{ route('exports.download',$export) }}">Download XLSX ↓</a>
@endcan
@endif</td></tr>@endforeach</tbody></table></div>{{ $exports->links() }}</section></div></x-app-layout>
