@php
    $myWork = [];
    foreach ($banks as $account) {
        foreach ($account['periods'] as $period) {
            if (empty($period['session']) || !empty($period['overlap_run'])) continue;
            $mine = (int) $period['run_by_id'] === (int) auth()->id();
            $check = !$mine && $period['close_status'] === 'REVIEW' && auth()->user()->can('reconciliation.approve');
            $resume = $mine && $period['close_status'] === 'OPEN' && auth()->user()->can('reconciliation.run');
            if (!$check && (!$resume || $status === 'review')) continue;
            $myWork[] = ['check' => $check, 'name' => $account['erp_bank_name'], 'period' => $period];
        }
    }
    $myWork = collect($myWork)->sortByDesc('check');
@endphp
@if($myWork->isNotEmpty())
    <details class="report-panel bd-work">
        <summary>My work <span class="bd-meta">{{ $myWork->where('check', true)->count() }} to review · {{ $myWork->where('check', false)->count() }} in progress @if($banks->hasPages()) on this page @endif</span></summary>
        @foreach($myWork as $work)
            @php
                $item = $work['period'];
            @endphp
            <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px;padding:10px 0;border-top:1px solid #dde6ee">
                <div>
                    <strong>{{ $work['name'] }} · {{ $item['month_label'] }}</strong>
                    <div class="muted">Run #{{ $item['session']->id }} · {{ $item['erp_open'] }} ERP open · {{ $item['bank_open'] }} bank open
                        @if($work['check']) · Prepared by {{ $item['run_by_name'] }} @endif
                        @if($item['balance_breaks_count']) · {{ $item['balance_breaks_count'] }} balance breaks @endif
                    </div>
                </div>
                <a class="button secondary" href="{{ route('brs.show', [$item['session'], 'tab'=>'manual_match']) }}">{{ $work['check'] ? 'Review submission' : 'Continue work' }}</a>
                <a class="bd-link" href="{{ route('brs.show', [$item['session'], 'tab'=>'manual_match']) }}#brs-guide-start">Reconciliation guide</a>
            </div>
        @endforeach
    </details>
@endif
