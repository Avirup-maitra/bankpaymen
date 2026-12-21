@php
    $finished = \App\Services\BrsReviewPack::closed($session);
    $hasDraft = $pendingProposals->isNotEmpty();
    $guideErp = $erpRows->first()?->id;
    $guideBank = $stmtRows->first()?->bank_statement_line_id;
    if (!$guideErp && !$guideBank && $hasDraft) {
        $guideErp = $pendingProposals->first()->pair['erp_entry_ids'][0] ?? null;
    }
    $checks = count($session->summary['balance_breaks'] ?? []);
    $from = $session->summary['period_from'] ?? $session->statement->date_from->toDateString();
    $to = $session->summary['period_to'] ?? $session->statement->date_to->toDateString();
@endphp
<section class="report-panel" aria-labelledby="brs-work-title" style="padding:16px">
    <div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:10px;align-items:center">
        <div>
            <p class="eyebrow">My reconciliation work · Run #{{ $session->id }}</p>
            <h1 id="brs-work-title" style="font-size:21px;margin:4px 0">{{ $session->cashBook->erp_bank_name }} · {{ $session->statement->account_number }}</h1>
            <span class="muted">{{ \Carbon\Carbon::parse($from)->format('d M Y') }} – {{ \Carbon\Carbon::parse($to)->format('d M Y') }} · Prepared by {{ $makerUser?->name ?? 'System' }}</span>
        </div>
        <a class="button secondary" href="{{ route('brs.banks') }}">Bank dashboard</a>
    </div>
    <div id="brs-guide-start" style="scroll-margin-top:80px;display:flex;align-items:center;flex-wrap:wrap;gap:10px 16px;margin-top:14px;padding:12px 14px;border:1px solid #b7d3ec;border-left:4px solid #1d5fa7;border-radius:8px">
        <div style="flex:1 1 260px">
            <strong style="font-size:16px">Reconciliation guide</strong>
            <div class="muted">
                @if($approvalSourceStale)
                    Refresh the report below to see current comparisons.
                @elseif($guideErp || $guideBank || $guide)
                    See why an entry is open and what to check. Choose <strong>Guide me</strong> beside any suggestion or open row.
                @else
                    No open entries in this view.
                @endif
            </div>
        </div>
        @if($approvalSourceStale)
            <a class="button secondary" href="#review-pack">View refresh options</a>
        @elseif($guide && empty($guide['unavailable']))
            <a class="button primary" href="#brs-mm-workbench">Go to active guide</a>
        @elseif($guideErp || $guideBank)
            <a class="button primary" id="brs-start-guide" href="{{ route('brs.show', ['session'=>$session, 'tab'=>'manual_match', 'include_saved'=>1, ($guideErp ? 'guide_erp' : 'guide_bank')=>($guideErp ?: $guideBank)]) }}#brs-mm-workbench">Start guided review</a>
        @elseif(request()->hasAny(['erp_q','bank_q','erp_reason','reopened','dir','erp_page','stmt_page','erp_from','bank_from','erp_to','bank_to','erp_min','bank_min','erp_max','bank_max']))
            <a class="button secondary" href="{{ route('brs.show', [$session,'tab'=>'manual_match']) }}#brs-guide-start">Clear filters</a>
        @endif
    </div>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:10px;margin:14px 0">
        @foreach(['Matched ERP entries' => $session->matched_count, 'Suggestions' => count($batchSuggestions),
            'Saved proposals' => $pendingProposals->count(), 'ERP remaining' => $remainingErp, 'Bank remaining' => $remainingBank] as $label => $value)
            <div style="padding:10px 14px;background:#f0f6fb;border-radius:8px">
                <span class="muted">{{ $label }}</span>
                <strong style="display:block;font-size:21px;color:#143f65">{{ number_format($value) }}</strong>
            </div>
        @endforeach
    </div>
    <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
        @if(!$approvalSourceStale && !$finished && count($batchSuggestions))
            <a class="button primary" href="#brs-suggested-pairs-card" data-open-panel="brs-suggested-pairs-card">Review suggestions</a>
        @endif
        @if($remainingErp || $remainingBank)
            <a class="button secondary" href="#brs-mm-workbench">Review remaining rows</a>
        @endif
        @if($checks || !empty($session->summary['source_checks']) || $session->status === 'CRITICAL_VARIANCE')
            <a class="button secondary" style="color:#8a4000;background:#fff7e5" href="#brs-source-validation" data-open-panel="brs-source-validation">Check source files @if($checks) · {{ $checks }} balance breaks @endif</a>
        @endif
        <a class="text-link" href="{{ route('brs.show', [$session, 'tab' => $isAutomatic ? 'exceptions' : 'unpresented']) }}">Detailed report</a>
    </div>
    @if($hasDraft || count($batchSuggestions))
        <p class="muted" style="margin:8px 0 0">Remaining rows include suggestions and exclude saved proposals. Only confirmed matches change the balances.</p>
    @endif
    @include('operations.brs-work-review')
</section>
