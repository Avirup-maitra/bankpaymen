@php
    $closedPack = \App\Services\BrsReviewPack::closed($session);
    $preparedHere = (int) ($session->summary['maker_id'] ?? $session->user_id) === (int) auth()->id();
    $proposalCount = $reviewPack['pending']->count();
@endphp
<section class="report-panel" style="padding:16px;margin:12px 0" id="review-pack">
    <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px">
        <div>
            <strong>{{ $closedPack ? 'Completed & approved' : ($reviewPack['current'] ? 'Pending approval' : 'Draft for review') }}</strong>
            <div class="muted">Report {{ $reviewPack['code'] }} · {{ $proposalCount }} pending proposals</div>
        </div>
        <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
            @can('reconciliation.export')
                <a class="button secondary" target="_blank" rel="noopener" href="{{ route('brs.print', [$session, 'tab' => 'pack']) }}">{{ $closedPack ? 'Print approved report' : 'Print draft' }} / Save PDF</a>
            @endcan
            @if(!$closedPack && !$approvalSourceStale && $preparedHere && !$reviewPack['current'])
                @can('reconciliation.run')
                    <form method="POST" action="{{ route('brs.submit-pack', $session) }}" style="margin:0">
                        @csrf
                        <input type="hidden" name="version" value="{{ $reviewPack['version'] }}">
                        <button class="button {{ !$advanced && ($remainingErp || $remainingBank) ? 'secondary' : 'primary' }}" type="submit">{{ $reviewPack['submission'] ? 'Resubmit updated report' : 'Submit for approval' }}</button>
                    </form>
                @endcan
            @endif
        </div>
    </div>
    @if(!$closedPack)
        @if($reviewPack['submission'] && !$reviewPack['current'])
            <p role="alert">The saved work has changed. The preparer must submit the updated version and replace the earlier printout.</p>
        @elseif(!$reviewPack['current'] && $preparedHere)
            <p class="muted">Save your selections before submitting. Only saved proposals are included in the report.</p>
        @endif
        @if($session->status === 'CRITICAL_VARIANCE')
            <p class="notice">Source differences remain. A checker can confirm valid proposals, but the period stays open until the balance checks pass.</p>
        @endif
        @if(!$preparedHere && $reviewPack['current'] && !$approvalSourceStale)
            @can('reconciliation.approve')
                <form method="POST" action="{{ route('brs.confirm-pack', $session) }}" style="margin-top:12px">
                    @csrf
                    <input type="hidden" name="version" value="{{ $reviewPack['version'] }}">
                    <input type="hidden" name="submission" value="{{ $reviewPack['submission']->id }}">
                    <label style="display:block;margin:10px 0"><input type="checkbox" name="verified" value="1" required>
                        I checked report {{ $reviewPack['code'] }} and verified the proposed matches and balances.</label>
                    <button class="button primary" type="submit">{{ $proposalCount ? "Confirm all $proposalCount proposals and close if eligible" : 'Approve period close' }}</button>
                    @if($proposalCount)
                        <p class="muted">If closure is blocked, confirmed matches are retained and the period returns to Open.</p>
                    @endif
                </form>
            @endcan
        @endif
    @endif
</section>
