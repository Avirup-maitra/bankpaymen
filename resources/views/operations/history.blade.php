<x-app-layout><div class="payment-overview"><p class="eyebrow">PAYMENT HISTORY</p><h1>Response timeline</h1><p class="muted">{{ $bankTransaction->transaction_id ?: 'Record #'.$bankTransaction->id }} · ₹{{ number_format($bankTransaction->amount,2) }} · {{ $bankTransaction->beneficiary_name }}</p><div class="notice">@if($identity)Linked by bank, transaction ID, both accounts, transaction date and amount. Latest means most recently ingested response; all evidence is preserved.@else This record lacks a complete identity. It is not automatically grouped with other payments.@endif</div><section class="report-panel"><div class="table-scroll"><table><thead><tr><th>Received</th><th>Bank status</th><th>Import result</th><th>Payment date</th><th>File / row</th><th>Details</th></tr></thead><tbody>@foreach($history as $t)<tr><td>{{ $t->created_at }} @if($loop->first)<span class="panel-tag">Latest</span>@endif</td><td>{{ $t->bank_status }}</td><td>{{ $t->import_status }}<small>{{ $t->reject_reason }}</small></td><td>{{ $t->liquidation_date?->format('d M Y') ?? '—' }}</td><td>
@can('bank-files.view')
<a href="{{ route('bank-files.show',$t->file) }}">{{ $t->file->original_filename }}</a>
@endcan
 · {{ $t->row_number }}</td><td>
@can('transactions.view')
<a href="{{ route('transactions.show',$t) }}">Full details ↗</a>
@endcan
</td></tr>@endforeach</tbody></table></div></section><section class="report-panel"><h2>Investigation audit trail</h2>@forelse($notes as $note)<p>{{ $note->created_at }} · User #{{ $note->user_id }} · {{ $note->metadata['status'] ?? '' }} — {{ $note->metadata['note'] ?? '' }}</p>@empty<p>No case notes yet.</p>@endforelse</section></div></x-app-layout>
