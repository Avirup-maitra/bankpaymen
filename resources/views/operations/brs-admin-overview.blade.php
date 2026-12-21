<header class="bd-head">
    <h1>Bank reconciliation</h1>
    <div class="bd-actions">
        <a class="button secondary" href="{{ route('brs.banks', ['simple'=>1]) }}">Staff dashboard</a>
        @can('reconciliation.run')
            <a class="button primary" href="{{ route('brs.index') }}#brs-upload-card">Upload files</a>
        @endcan
    </div>
</header>
<nav class="bd-nav" aria-label="Reconciliation workflows">
    <a aria-current="page" href="{{ route('brs.banks') }}">Overview</a>
    <a href="{{ route('brs.index') }}">Runs &amp; reports</a>
    <a href="{{ route('statements.index') }}">Statements &amp; invoices</a>
    <a href="{{ route('reconciliation.index') }}">Bank accounts &amp; H2H</a>
</nav>
@include('operations.messages')
<section aria-label="All accounts overview" class="bd-stats">
    <div>
        <span>Bank accounts</span>
        <strong>{{ number_format($summary['banks_total']) }}</strong>
        <small>{{ $summary['icici_count'] }} ICICI · {{ $summary['sbi_count'] }} SBI</small>
    </div>
    <a href="{{ route('brs.banks', ['status'=>'review']) }}#accounts" class="bd-review">
        <span>Pending approval ↗</span>
        <strong>{{ number_format($summary['periods_review']) }}</strong>
        <small>{{ number_format($summary['periods_approved']) }} periods approved</small>
    </a>
    <div>
        <span>ERP matched</span>
        <strong>{{ $summary['erp_total'] ? number_format($summary['erp_pct'], 1).'%' : '—' }}</strong>
        <small>{{ number_format($summary['erp_matched']) }} of {{ number_format($summary['erp_total']) }} entries</small>
    </div>
    <div>
        <span>Open entries</span>
        <strong>{{ number_format($summary['erp_open']) }} <small>ERP</small> · {{ number_format($summary['bank_open']) }} <small>bank</small></strong>
        <small>{{ number_format($summary['periods_pending_run']) }} periods awaiting a run</small>
    </div>
</section>
@include('operations.brs-my-work')
