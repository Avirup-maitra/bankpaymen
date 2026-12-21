@php
    $count = count($batchSuggestions);
    $position = min(max(0, request()->integer('pair')), $count - 1);
    $pair = $batchSuggestions[$position];
    $key = $pair['erp_id'].'|'.implode(',', $pair['bank_ids']);
@endphp
<section id="brs-check-pair" style="padding:16px;border:1px solid #bad2e8;border-radius:10px;margin-bottom:14px;scroll-margin-top:80px">
    <p class="eyebrow">Suggestion {{ $position + 1 }} of {{ $count }} remaining</p>
    <h2>Do these entries belong together?</h2>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(260px,100%),1fr));gap:12px;margin:14px 0;overflow-wrap:anywhere">
        <div style="padding:14px;background:#f0f6fb;border-radius:8px">
            <strong>Cash book · Row {{ $pair['erp_row'] }}</strong>
            <p>{{ $pair['erp_date'] }} · ₹{{ \App\Support\Money::format($pair['erp_amount']) }} {{ $pair['erp_dir'] }}</p>
            <strong>{{ $pair['erp_vendor'] }}</strong>
            <div>{{ $pair['erp_invoice'] }} {{ $pair['erp_ref'] }}</div>
        </div>
        <div style="padding:14px;background:#f0f6fb;border-radius:8px">
            @foreach($pair['bank_lines'] as $line)
                <strong>Bank statement · Row {{ $line['source_row'] }}</strong>
                <p>{{ $line['date'] }} · ₹{{ \App\Support\Money::format($line['amount']) }} {{ $line['direction'] }}</p>
                <div>{{ $line['narration'] }} {{ $line['tx_id'] }}</div>
            @endforeach
        </div>
    </div>
    <form method="POST" action="{{ route('brs.propose', $session) }}">
        @csrf
        <input type="hidden" name="manual_form" value="batch">
        <input type="hidden" name="staff_pair" value="{{ $session->id }}">
        <input type="hidden" name="selected_pairs[]" value="{{ $key }}">
        <div style="display:flex;gap:8px 14px;align-items:end;flex-wrap:wrap">
        <label style="flex:1 1 240px">What confirms this match?
            <input style="display:block;width:100%" name="manual_note" required maxlength="2000" placeholder="Enter the reference or reason" value="{{ old('staff_pair') === (string) $session->id && old('selected_pairs') === [$key] ? old('manual_note') : '' }}">
        </label>
        <div style="display:flex;align-items:center;gap:16px;flex-wrap:wrap;margin:0">
            <button type="submit" class="button primary">Yes, save for review</button>
            @if($count > 1)
                <a href="{{ route('brs.show', [$session,'tab'=>'manual_match','pair'=>($position + 1) % $count]) }}#brs-check-pair">Skip for now</a>
            @endif
            <a href="#brs-staff-manual" data-open-panel="brs-staff-manual">No, find another entry</a>
        </div>
        </div>
    </form>
    <small>Check the payment advice before saving. Skipped entries stay open.</small>
</section>
