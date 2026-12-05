<x-app-layout><div class="payment-overview"><p class="eyebrow">VALIDATE BEFORE IMPORT</p><h1>Bank file preview</h1><p class="muted">Inspect up to ten sample records. Preview does not save or import the file and is not a full-file validation. Use bulk upload after review.</p>@include('operations.messages')<section class="report-panel">
@can('preview.inspect')
<form method="POST" enctype="multipart/form-data" action="{{ route('upload-preview.inspect') }}">@csrf<label>Bank<select name="bank_type"><option>ICICI</option><option @selected(old('bank_type',request('bank_type'))==='SBI')>SBI</option></select></label><label>Response file<input type="file" name="file" required></label><button class="button primary">Inspect sample</button>
@can('uploads.view')
<a class="button secondary" href="{{ route('bulk-upload.create') }}">Continue to bulk upload ↗</a>
@endcan
</form>
@endcan
</section>@isset($format)<section class="report-panel"><h2>{{ $format }}</h2>@foreach($warnings as $warning)<p class="notice">{{ $warning }}</p>@endforeach<div class="table-scroll"><table><thead><tr>@foreach($headers as $header)<th>{{ $header }}</th>@endforeach</tr></thead><tbody>@foreach($rows as $row)<tr>@foreach($row as $value)<td>{{ \Illuminate\Support\Str::limit((string)$value,180) }}</td>@endforeach</tr>@endforeach</tbody></table></div></section>@endisset</div></x-app-layout>
