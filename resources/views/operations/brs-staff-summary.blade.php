<section class="report-panel" style="padding:12px 18px">
    <a style="float:right" class="text-link" href="{{ route('brs.banks') }}">← Bank dashboard</a>
    <h1 style="font-size:22px;margin:8px 0">{{ $session->cashBook->erp_bank_name }} · {{ $session->statement->account_number }}</h1>
    <div class="muted">{{ $session->summary['period_from'] ?? $session->statement->date_from->toDateString() }} – {{ $session->summary['period_to'] ?? $session->statement->date_to->toDateString() }} · Prepared by {{ $makerUser?->name ?? 'System' }}</div>
    @unless($approvalSourceStale || $finished)
        <div style="display:flex;flex-wrap:wrap;gap:4px 20px">
        <strong>{{ number_format($session->matched_count) }} cash book entries matched · {{ $pendingProposals->count() }} saved for review</strong>
        <div class="muted">Still to check · Cash book {{ $remainingErp }} · Bank {{ $remainingBank }}</div>
        </div>
        @if(!$showPair && !$reviewPack['current'] && $isManualMaker && $canSelectManual && ($remainingErp || $remainingBank))
            <p>Save your matches, then print or submit the report for approval.</p>
        @endif
    @endunless
    @if($newerSession && !$approvalSourceStale)
        <p>A newer report is available. <a href="{{ route('brs.show', $newerSession) }}">Open newer report</a></p>
    @endif
</section>
