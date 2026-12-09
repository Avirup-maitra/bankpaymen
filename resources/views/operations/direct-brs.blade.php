<x-app-layout>
<div class="payment-overview reconciliation-workspace">
    <div class="overview-heading">
        <div>
            <p class="eyebrow">TWO-BOOK BANK RECONCILIATION (FINANCE WORKFLOW)</p>
            <h1>ERP Cash Book ↔ Bank Statement BRS</h1>
            <p class="muted">Upload the ERP Cash/Bank Book and the Bank Account Statement side-by-side to automatically match transactions (including N:1 batch payments) and isolate every discrepancy.</p>
        </div>
        @can('reconciliation.view')
            <a class="button secondary" href="{{ route('reconciliation.index') }}">H2H Response Matching ↗</a>
        @endcan
    </div>
    @include('operations.messages')
    <nav class="statement-tabs" aria-label="Reconciliation workflows">
        <a class="active" aria-current="page" href="{{ route('brs.index') }}">Two-Book BRS (ERP ↔ Statement)</a>
        <a href="{{ route('reconciliation.index') }}">ERP cash book (Responses)</a>
        <a href="{{ route('statements.index') }}">Bank statements & invoices</a>
    </nav>

    <div class="statement-intro">
        <section class="report-panel">
            <p class="eyebrow">01 · ONE-SHOT UPLOAD & RECONCILE</p>
            <h2>Upload ERP Cash Book + Bank Statement</h2>
            <p class="notice">First map the ERP ledger name to the exact bank account in the <a href="{{ route('reconciliation.index') }}">account master</a>. Existing successful payment responses can link invoices/check numbers to CMS/UTR numbers. Missing or competing references require review.</p>
            @can('reconciliation.templates')
                <div class="template-links"><a href="{{ route('reconciliation.sample', ['kind'=>'mapping','format'=>'xlsx']) }}">Account master Excel template ↓</a><a href="{{ route('reconciliation.sample', ['kind'=>'mapping','format'=>'csv']) }}">Account master CSV template ↓</a></div>
            @endcan
            <p class="muted">Matches both Debits & Credits directly using Check/UTR/CMS/INFT/GIB references, sums multi-invoice batches, and computes the formal Closing Balance BRS Proof.</p>
            @can('reconciliation.run')
            <form class="statement-upload" method="POST" enctype="multipart/form-data" action="{{ route('brs.upload-run') }}">@csrf
                <label>Bank
                    <select name="bank_type" required>
                        <option value="ICICI" @selected(old('bank_type')==='ICICI')>ICICI</option>
                        <option value="SBI" @selected(old('bank_type')==='SBI')>SBI</option>
                    </select>
                </label>
                <label>Account number (optional if statement header or ERP master supplies it)
                    <input name="account_number" type="text" inputmode="numeric" maxlength="50" pattern="['_ ]*[0-9]{5,50}" value="{{ old('account_number') }}" placeholder="Keep leading zeros (_ optional)">
                </label>
                <label>ERP Cash Book outgoing-payment column
                    <select name="payment_side" required>
                        <option value="debit" @selected(old('payment_side','debit')==='debit')>Debit column = Payments (AP/Cash Book report)</option>
                        <option value="credit" @selected(old('payment_side')==='credit')>Credit column = Payments (GL Asset Bank Book)</option>
                    </select>
                </label>
                <label>Clearing date tolerance
                    <select name="date_tolerance">
                        @foreach([0,1,2,3,5,7,10,15] as $days)
                            <option value="{{ $days }}" @selected((int)old('date_tolerance',3)===$days)>± {{ $days }} calendar days</option>
                        @endforeach
                    </select>
                </label>
                <label>1. ERP Cash / Bank Book (.xls, .xlsx, .csv, .doc, .rtf)
                    <input type="file" name="erp_file" accept=".xls,.xlsx,.csv,.doc,.rtf" required>
                </label>
                <label>2. Bank Account Statement (.xls, .xlsx, .csv)
                    <input type="file" name="statement_file" accept=".xls,.xlsx,.csv" required>
                </label>
                @include('operations.brs-period-fields')
                <button class="button primary">Reconcile Two Books Now</button>
            </form>
            @endcan
        </section>

        <section class="report-panel">
            <p class="eyebrow">02 · RE-RUN ALREADY IMPORTED FILES</p>
            <h2>Pair existing Cash Book & Statement</h2>
            <p class="muted">Compare any imported ERP Cash Book ({{ $cashBooks->count() }}) against any active Bank Statement ({{ $statements->count() }}).</p>
            @can('reconciliation.run')
            @if($cashBooks->isNotEmpty() && $statements->isNotEmpty())
            <form class="statement-upload" method="POST" action="{{ route('brs.run') }}">@csrf
                <label>ERP Cash / Bank Book
                    <select name="erp_cash_book_id" required>
                        @foreach($cashBooks as $cb)
                            <option value="{{ $cb->id }}">{{ $cb->original_filename }} · {{ $cb->erp_bank_name }} ({{ $cb->date_from->format('d M y') }}–{{ $cb->date_to->format('d M y') }}, {{ $cb->row_count }} rows)</option>
                        @endforeach
                    </select>
                </label>
                <label>Bank Statement
                    <select name="bank_statement_id" required>
                        @foreach($statements as $st)
                            <option value="{{ $st->id }}">{{ $st->original_filename }} · {{ $st->bank_type }} {{ $st->account_number }} ({{ $st->date_from->format('d M y') }}–{{ $st->date_to->format('d M y') }})</option>
                        @endforeach
                    </select>
                </label>
                <label>Clearing date tolerance
                    <select name="date_tolerance">
                        @foreach([0,1,2,3,5,7,10,15] as $days)
                            <option value="{{ $days }}" @selected($days===3)>± {{ $days }} calendar days</option>
                        @endforeach
                    </select>
                </label>
                @include('operations.brs-period-fields')
                <button class="button secondary">Run Direct Two-Book Match</button>
            </form>
            @else
                <p class="notice">Upload both an ERP Cash Book and a Bank Statement on the left to start your first Two-Book BRS session.</p>
            @endif
            @endcan
        </section>
    </div>

    <section class="report-panel">
        <div class="panel-heading">
            <div>
                <p class="eyebrow">HISTORY & AUDIT SESSIONS</p>
                <h2>Two-Book Reconciliation Sessions</h2>
            </div>
            <span class="muted">{{ $sessions->total() }} run(s)</span>
        </div>
        <div class="table-scroll">
            <table class="enterprise-table">
                <thead>
                    <tr>
                        <th>Books compared</th>
                        <th>Account & window</th>
                        <th>Matched</th>
                        <th>Unpresented (ERP)</th>
                        <th>Unbooked (Bank)</th>
                        <th>BRS Status & Export</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($sessions as $sess)
                    <tr>
                        <td>
                            <a class="text-link" href="{{ route('brs.show', $sess) }}"><strong>{{ $sess->cashBook->original_filename }}</strong> ↔ {{ $sess->statement->original_filename }}</a>
                            <small>{{ $sess->created_at->format('d M Y H:i') }} · {{ $sess->cashBook->erp_bank_name }}</small>
                        </td>
                        <td>
                            <span class="account-number">{{ $sess->statement->account_number }}</span>
                            <small>± {{ $sess->date_tolerance }}d tolerance · {{ $sess->summary['period_from'] ?? $sess->statement->date_from->toDateString() }}–{{ $sess->summary['period_to'] ?? $sess->statement->date_to->toDateString() }}</small>
                        </td>
                        <td class="amount no-wrap"><strong>{{ number_format($sess->matched_count) }}</strong><small>₹{{ \App\Support\Money::format($sess->matched_amount) }}</small></td>
                        <td class="amount no-wrap">₹{{ \App\Support\Money::format($sess->unpresented_erp_dr_amount) }}<small>CR in transit: ₹{{ \App\Support\Money::format($sess->uncredited_erp_cr_amount) }}</small></td>
                        <td class="amount no-wrap">DR ₹{{ \App\Support\Money::format($sess->unbooked_bank_dr_amount) }}<small>CR ₹{{ \App\Support\Money::format($sess->unbooked_bank_cr_amount) }}</small></td>
                        <td>
                            <span class="status-badge {{ $sess->status === 'TALLIED' ? 'status-matched' : ($sess->status === 'CRITICAL_VARIANCE' ? 'status-rejected' : 'status-review') }}">{{ str_replace('_', ' ', $sess->status) }}</span>
                            <div class="template-links">
                                <a class="text-link" href="{{ route('brs.show', $sess) }}">Inspect ↗</a>
                                @can('reconciliation.export')
                                    <a class="text-link" href="{{ route('brs.export', $sess) }}">CSV Pack ↓</a>
                                @endcan
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="empty-results">No Two-Book BRS sessions yet. Upload both books above to reconcile automatically.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="pagination-bar">{{ $sessions->links() }}</div>
    </section>
</div>
</x-app-layout>
