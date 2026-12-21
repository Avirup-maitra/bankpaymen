@php
    $workUrl = ['session' => $session, 'tab' => 'manual_match', 'include_saved' => 1];
    $priorRun = $workReview['previous'];
@endphp
@if($workReview['reasons'] || $priorRun)
    <details style="margin-top:12px;padding:10px 0;border-top:1px solid #dae5ef">
        <summary style="cursor:pointer;font-weight:600">
            @if($priorRun)
                What changed since run #{{ $priorRun }}? · {{ $workReview['reopened'] }} ERP rows reopened · {{ $workReview['newMatches'] }} newly matched
            @else
                Review open ERP entries by reason
            @endif
        </summary>
        <p class="muted" style="margin:8px 0">Counts include saved proposals until confirmed. The links filter ERP entries and keep the bank ledger available for comparison.</p>
        @if($priorRun)
            <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin:8px 0">
                @if($workReview['reopened'])
                    <a class="button secondary" href="{{ route('brs.show', $workUrl + ['reopened'=>1]) }}#brs-mm-workbench">Review all {{ $workReview['reopened'] }} reopened rows</a>
                @endif
                <a class="text-link" href="{{ route('brs.show', $priorRun) }}">Open run #{{ $priorRun }}</a>
            </div>
        @endif
        @if($workReview['reasons'])
            <div class="table-scroll">
                <table class="enterprise-table">
                    <thead><tr><th>Reason</th><th>All open</th>@if($priorRun)<th>Reopened</th>@endif<th>What to check</th></tr></thead>
                    <tbody>
                    @foreach($workReview['reasons'] as $reason => $group)
                        <tr>
                            <td>{{ $group['label'] }}</td>
                            <td><a class="text-link" aria-label="Review {{ $group['count'] }} open rows for {{ $group['label'] }}" href="{{ route('brs.show', $workUrl + ['erp_reason'=>$reason]) }}#brs-mm-workbench">{{ $group['count'] }} rows</a></td>
                            @if($priorRun)
                                <td>
                                    @if($group['reopened'])
                                        <a class="text-link" aria-label="Review {{ $group['reopened'] }} reopened rows for {{ $group['label'] }}" href="{{ route('brs.show', $workUrl + ['erp_reason'=>$reason, 'reopened'=>1]) }}#brs-mm-workbench">{{ $group['reopened'] }} rows</a>
                                    @else
                                        —
                                    @endif
                                </td>
                            @endif
                            <td>{{ $group['action'] }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </details>
@endif
