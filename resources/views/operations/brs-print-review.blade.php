@if($reviewPack['pending']->isNotEmpty())
    <h2 class="pack-break">Proposed matches · {{ $reviewPack['code'] }}</h2>
    <p>These entries remain open until confirmed. They are excluded from matched totals and also appear in the exceptions appendix.</p>
    <table>
        <thead><tr><th>Proposal</th><th>ERP entries</th><th>Bank lines</th><th>Preparer’s note</th></tr></thead>
        <tbody>
        @foreach($reviewPack['pending'] as $proposal)
            <tr>
                <td>#{{ $proposal->id }}</td>
                @foreach(['erp_entry_ids', 'bank_line_ids'] as $side)
                    <td>
                        @foreach($proposal->details[$side] as $line)
                            <strong>Row {{ $line->source_row }} · {{ $line->day }} · {{ $line->direction }} ₹{{ \App\Support\Money::format($line->amount) }}</strong>
                            <span class="sub">{{ $line->label }}</span>
                        @endforeach
                    </td>
                @endforeach
                <td>{{ $proposal->note }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
@endif
<h2 class="pack-break">Automatic matches · {{ $reviewPack['code'] }}</h2>
<table>
    <thead><tr><th>ERP row</th><th>Party and reference</th><th>ERP amount</th><th>Bank rows</th><th>Rule</th></tr></thead>
    <tbody>
    @forelse($matchedEntries as $entry)
        <tr>
            <td>{{ $entry->source_row }} · {{ $entry->entry_date->format('d M Y') }}</td>
            <td>{{ $entry->vendor_name }}<span class="sub">{{ $entry->invoice_num }} {{ $entry->reference }}</span></td>
            <td>{{ $entry->bank_direction }} ₹{{ \App\Support\Money::format($entry->amount) }}</td>
            <td>{{ implode(', ', $bankRows[$entry->id] ?? []) ?: '—' }}</td>
            <td>{{ str_replace('_', ' ', $entry->match_rule ?? '') }}</td>
        </tr>
    @empty
        <tr><td colspan="5">No automatic matches.</td></tr>
    @endforelse
    </tbody>
</table>
