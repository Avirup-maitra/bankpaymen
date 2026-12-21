<div class="overview-heading">
    <h1>Bank reconciliation</h1>
    <div class="template-links">
        @if(auth()->user()->canUseAdvancedBrs())
            <a class="button secondary" href="{{ route('brs.banks') }}">Advanced tools</a>
        @endif
        @can('reconciliation.run')
            <a class="button primary" href="{{ route('brs.index') }}">Upload files</a>
        @endcan
    </div>
</div>
@include('operations.messages')
<section class="report-panel">
    <form class="statement-filters" action="{{ route('brs.banks') }}" method="GET">
        @if(request()->boolean('simple'))<input type="hidden" name="simple" value="1">@endif
        <label>Find a bank, account or month
            <input type="search" name="q" value="{{ $q }}" maxlength="100" placeholder="SBI or November 2026">
        </label>
        <label>Show
            <select name="status">
                <option value="ALL">All periods</option>
                <option value="review" @selected($status === 'review')>Waiting for approval</option>
                <option value="pending" @selected($status === 'pending')>Statement ready</option>
            </select>
        </label>
        <button class="button secondary">Find</button>
    </form>
    @forelse($banks as $bank)
        <h2 style="margin-top:20px">{{ $bank['erp_bank_name'] }} · {{ $bank['account_number'] }}</h2>
        @forelse($bank['periods'] as $per)
            @continue(!empty($per['overlap_run']) || ($status === 'pending' && $per['has_session']) || ($status === 'review' && $per['close_status'] !== 'REVIEW'))
            <div style="display:flex;align-items:center;flex-wrap:wrap;gap:10px 24px;padding:14px 0;border-top:1px solid #dae5ef">
                <strong>{{ $per['month_label'] }}</strong>
                @if($per['has_session'])
                    @php
                        $mine = $per['run_by_id'] === auth()->id();
                        $action = match (true) {
                            $per['is_complete'] => 'View approved report',
                            $per['close_status'] === 'REVIEW' => !$mine && auth()->user()->can('reconciliation.approve') ? 'Review submission' : 'View submission',
                            $mine && auth()->user()->can('reconciliation.run') => 'Continue reconciliation',
                            default => 'View report',
                        };
                    @endphp
                    <div style="flex:1 1 200px">
                        {{ $per['status_label'] }}
                        @if(!$per['is_complete'])
                            <div class="muted">{{ $per['erp_matched'] }} of {{ $per['erp_total'] }} cash book entries matched · {{ $per['bank_open'] }} bank entries open</div>
                            @if($per['balance_breaks_count'])<strong>Check bank balances</strong>@endif
                        @endif
                    </div>
                    <a class="button secondary" href="{{ route('brs.show', [$per['session'], 'tab'=>'manual_match']) }}">{{ $action }}</a>
                @else
                    <span style="flex:1">Bank statement ready</span>
                    @can('reconciliation.run')
                        <a class="button secondary" href="{{ route('brs.index', ['bank_type'=>$bank['bank_type'], 'account_number'=>$bank['account_number'], 'period_from'=>$per['period_from'], 'period_to'=>$per['period_to']]) }}">Add cash book</a>
                    @endcan
                @endif
            </div>
        @empty
            <p class="muted">No files yet.</p>
        @endforelse
    @empty
        <p>No accounts found.</p>
    @endforelse
    {{ $banks->links() }}
    <a class="text-link" href="{{ route('brs.index', ['history'=>1]) }}{{ auth()->user()->canUseAdvancedBrs() ? '' : '#brs-history' }}">Previous reports</a>
    @can('reconciliation.statements')
        <a class="text-link" href="{{ route('statements.index') }}">Bank statements</a>
    @endcan
</section>
