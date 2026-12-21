@php
    $canRestore = app(\App\Services\BrsMatchProposals::class)->isMaker($session, auth()->user());
    $failedSelection = old('manual_form') === 'batch' && is_array(old('selected_pairs'));
    $recover = [];
    if ($canRestore) {
        foreach ($batchSuggestions as $pair) {
            $key = $pair['erp_id'].'|'.implode(',', $pair['bank_ids']);
            if ($failedSelection ? in_array($key, old('selected_pairs'), true) : isset($priorMatches[$pair['erp_id']])) {
                $recover[] = $key;
            }
        }
    }
    $recover = array_slice($recover, 0, 200);
@endphp
<section id="review-pack">
    <div id="brs-mm-stale-notice" role="alert" style="padding:16px;border:1px solid #efcb80;border-radius:10px;background:#fffbef;color:#683807;margin-bottom:12px">
        <strong>Run #{{ $session->id }} needs a fresh check before editing.</strong>
        @if($session->statement->status === 'superseded')
            <p>A corrected statement is available. Open the current period from the bank dashboard.</p>
            <a class="button primary" href="{{ route('brs.banks') }}">Open bank dashboard</a>
        @elseif(!$advanced && $newerSession && !$recover && $pendingProposals->isEmpty())
            <p>A newer report is available for this period.</p>
            <a class="button primary" href="{{ route('brs.show', $newerSession) }}">Open newer report</a>
        @else
            <p>The files or matching checks have changed. Refresh uses the same files and dates. Match totals may change. This report stays in history.</p>
            @if($pendingProposals->isNotEmpty())
                <p>{{ $pendingProposals->count() }} saved proposals remain on this report. They will not be transferred automatically.</p>
            @endif
            @can('reconciliation.run')
                <form method="POST" action="{{ route('brs.run') }}">
                    @csrf
                    <input type="hidden" name="refresh_run_id" value="{{ $session->id }}">
                    @if($recover)
                        <p>{{ $failedSelection ? 'Your last selection' : 'Previously confirmed pairs' }} can be checked again. Only pairs still suggested after refresh will be ticked. Verify them before saving.</p>
                        @foreach($recover as $key)
                            <input type="hidden" name="selected_pairs[]" value="{{ $key }}">
                        @endforeach
                    @endif
                    <button type="submit" class="button primary">{{ $recover ? 'Refresh and recover '.count($recover).' '.(count($recover) === 1 ? 'selection' : 'selections') : 'Refresh using saved files' }}</button>
                </form>
            @else
                <p>Ask the preparer to refresh this run before review.</p>
            @endcan
            @if($newerSession)
                <a class="text-link" href="{{ route('brs.show', [$newerSession, 'tab' => 'manual_match']) }}">View newer run #{{ $newerSession->id }}</a>
            @endif
        @endif
    </div>
</section>
