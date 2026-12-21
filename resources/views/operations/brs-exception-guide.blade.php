<section aria-label="Reconciliation guide" style="border:1px solid #bed3e7;border-left:4px solid #1e6099;border-radius:8px;padding:12px 16px;margin-bottom:12px;max-height:48vh;overflow:auto">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
        <strong>Reconciliation guide</strong>
        <a class="text-link" href="{{ route('brs.show', [$session, 'tab'=>'manual_match']) }}#brs-mm-workbench">Show all open rows</a>
    </div>
    @if(!empty($guide['unavailable']))
        <p>This row is no longer available in the open list. Check the saved proposals or matched entries.</p>
    @elseif($approvalSourceStale)
        <a href="#review-pack">Refresh this report before reviewing the evidence.</a>
    @else
        @php
            $focus = $guide['row'];
            $side = $guide['erpSide'] ? 'ERP' : 'Bank';
            $base = ['session'=>$session, 'tab'=>'manual_match', 'include_saved'=>1, ($guide['erpSide'] ? 'guide_erp' : 'guide_bank')=>$focus->id];
        @endphp
        <p style="margin:6px 0"><strong>{{ $side }} row {{ $focus->source_row }} · {{ $guide['date']->format('d M Y') }} · {{ $guide['direction'] }} ₹{{ \App\Support\Money::format($focus->amount) }}</strong></p>
        <p style="margin:6px 0">{{ $guide['why'] }} <strong>{{ $guide['action'] }}</strong></p>
        @if($guide['blocked'])
            <a class="text-link" href="#brs-source-validation" data-open-panel="brs-source-validation">Review source checks</a>
        @else
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:8px 0">
                @foreach($guide['options'] as $mode => $label)
                    <a href="{{ route('brs.show', $base + ['compare'=>$mode]) }}#brs-mm-workbench"
                        class="button {{ $guide['mode'] === $mode ? 'primary' : 'secondary' }}"
                        @if($guide['mode'] === $mode) aria-current="true" @endif>{{ $label }}</a>
                @endforeach
            </div>
            @if($guide['totals'])
                <div style="display:flex;flex-wrap:wrap;gap:6px 20px;margin:8px 0;font-weight:600">
                    <span>ERP net ₹{{ \App\Support\Money::format($guide['totals']['erp']) }}</span>
                    <span>Bank net ₹{{ \App\Support\Money::format($guide['totals']['bank']) }}</span>
                    <span>Difference ₹{{ \App\Support\Money::format($guide['totals']['difference']) }}</span>
                </div>
                <small>Debits reduce the balance. Equal totals alone do not verify the parties.</small>
            @endif
            <div class="muted">
                @if($guide['mode'] === 'previous')
                    Only open rows from the earlier group are shown. The group may be incomplete. Verify every row against the latest advice.
                @elseif($guide['mode'] === 'amount')
                    Comparing the exact amount across both directions. Check DR and CR before selecting.
                @elseif($guide['mode'] === 'dates')
                    Showing the other ledger from {{ $guide['start'] }} to {{ $guide['end'] }} using this run’s date tolerance.
                @else
                    These rows were flagged for comparison. Confirm the references independently.
                @endif
                @if(!$erpRows->total() || !$stmtRows->total())
                    <strong>No open counterpart in this view. Try another comparison or check the next statement.</strong>
                @endif
            </div>
        @endif
        @if($guide['next'])
            <a class="text-link" href="{{ route('brs.show', array_replace($base, [($guide['erpSide'] ? 'guide_erp' : 'guide_bank')=>$guide['next']])) }}#brs-mm-workbench">Next similar exception →</a>
        @endif
    @endif
</section>
