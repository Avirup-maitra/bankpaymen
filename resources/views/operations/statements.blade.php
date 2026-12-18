<x-app-layout>
<div class="payment-overview reconciliation-workspace">
    <div class="overview-heading">
        <div>
            <p class="eyebrow">BANK RECONCILIATION</p>
            <h1>Bank statements &amp; invoices</h1>
            <p class="muted">Upload detailed bank statements, mark duplicates superseded, and verify monthly continuity.</p>
        </div>
        <div class="template-links">
            <a class="button secondary" href="{{ route('brs.index') }}">Two-Book BRS →</a>
            @can('reconciliation.templates')
                <a class="button secondary" href="{{ route('statements.sample') }}">Sample CSV ↓</a>
            @endcan
        </div>
    </div>
    @include('operations.messages')
    <nav class="statement-tabs" aria-label="Reconciliation workflows">
        <a href="{{ route('brs.index') }}">Two-Book BRS (ERP ↔ Statement)</a>
        <a href="{{ route('reconciliation.index') }}">Bank Account Master &amp; H2H</a>
        <a class="active" aria-current="page" href="{{ route('statements.index') }}">Bank statements &amp; invoices</a>
        <a href="{{ route('brs.banks') }}">Bank Dashboard</a>
    </nav>

    @can('reconciliation.statements')
    <section class="report-panel">
        <div class="panel-heading">
            <div>
                <p class="eyebrow">IMPORT STATEMENT</p>
                <h2>Upload detailed bank statement</h2>
                <p class="muted">Value Date, Description, Cr/Dr, Amount(INR) and Available Balance(INR) · up to 5 files (10 MB, 10,000 rows each).</p>
            </div>
        </div>
        <form class="brs-compact-form" method="POST" enctype="multipart/form-data" action="{{ route('statements.store') }}">
            @csrf
            @if($replacement)
                <div class="notice" style="grid-column:1 / -1;margin:0">
                    Replacing <strong>#{{ $replacement->id }} {{ $replacement->original_filename }}</strong>. Upload one corrected file for the same bank, account and full date period. The original remains in history.
                    <input type="hidden" name="replace_statement_id" value="{{ $replacement->id }}">
                </div>
            @endif
            <label>Bank
                <select name="bank_type" required>
                    <option value="ICICI" @selected(old('bank_type', $replacement?->bank_type)==='ICICI')>ICICI</option>
                    <option value="SBI" @selected(old('bank_type', $replacement?->bank_type)==='SBI')>SBI (same column structure)</option>
                </select>
            </label>
            <label>Account number (if absent in file)
                <input name="account_number" type="text" inputmode="numeric" maxlength="50" pattern="['_ ]*[0-9]{5,50}" value="{{ old('account_number', $replacement?->account_number) }}" placeholder="Preserves leading zeros">
            </label>
            <label>Statement file(s)
                <input type="file" name="files[]" accept=".xlsx,.xls,.csv" multiple required>
            </label>
            <div class="brs-compact-action">
                <button class="button primary" type="submit">Upload statements</button>
            </div>
        </form>
        <details class="brs-inline-details">
            <summary>Matching rules &amp; upload notes</summary>
            <ol class="statement-guide">
                <li>Extract CMS, UTR, INFT, GIB and BIL references from the description.</li>
                <li>Find responses for the same bank account and statement owner with exact amount, successful status, and settlement date within tolerance.</li>
                <li>The account in the statement header takes precedence. For a CSV without an account header, enter the complete account number.</li>
                <li>Charges, credits, service entries, returns, repeated rows and uncertain allocations remain visible separately. No fuzzy reference matching or automatic batch splitting is used.</li>
            </ol>
            <p class="muted">Import payment response files for the statement period first. Uploading a statement does not add to payment dashboard totals. @can('bank-files.view')<a class="text-link" href="{{ route('bank-files.index') }}">Check payment response files ↗</a>@endcan</p>
        </details>
    </section>
    @endcan

    <section class="report-panel">
        <div class="panel-heading">
            <h2>Imported statements</h2>
            <span class="muted">{{ $statements->total() }} file(s)</span>
        </div>
        <div class="table-scroll">
            <table class="enterprise-table">
                <thead>
                    <tr>
                        <th>Statement</th>
                        <th>Account &amp; period</th>
                        <th>Entries</th>
                        <th class="amount">Debits</th>
                        <th class="amount">Credits</th>
                        <th>Closing / status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($statements as $statement)
                @php
                    $dupCount = count($statement->controls['in_file_duplicate_rows'] ?? []);
                    $closingBal = $statement->controls['closing_balance'] ?? null;
                    $brsCount = $brsSessionCounts[$statement->id] ?? 0;
                    $samePeriodIds = $duplicatePeriods[$statement->id] ?? [];
                    $isActive = ! in_array($statement->status, ['queued', 'running', 'superseded'], true);
                    $confirmMsg = $brsCount > 0
                        ? "Statement #{$statement->id} is used by {$brsCount} historical BRS session(s). Mark it superseded? Historical sessions remain viewable, and it will be excluded from continuity checks and future allocation."
                        : "Mark unused statement #{$statement->id} superseded? It stays in history for audit and is removed from continuity checks.";
                @endphp
                <tr @if($statement->status === 'superseded') class="brs-row-muted" @endif>
                    <td>
                        <a class="text-link" href="{{ route('statements.show', $statement) }}">#{{ $statement->id }} · {{ $statement->original_filename }}</a>
                        <small>Imported {{ $statement->created_at->format('d M Y H:i') }}@if($brsCount > 0) · Used in {{ $brsCount }} BRS run(s)@else · Unused in BRS @endif</small>
                        @if($dupCount)<small>Caught {{ $dupCount }} in-file duplicate row(s)</small>@endif
                        @if($samePeriodIds)
                            <small><span class="status-badge status-review">Duplicate period</span> Matches #{{ implode(', #', $samePeriodIds) }}</small>
                        @endif
                    </td>
                    <td>
                        {{ $statement->bank_type }} <span class="account-number">{{ $statement->account_number }}</span>
                        <small>{{ $statement->date_from->format('d M Y') }} – {{ $statement->date_to->format('d M Y') }}</small>
                    </td>
                    <td>{{ number_format($statement->row_count) }}</td>
                    <td class="amount no-wrap">₹{{ \App\Support\Money::format($statement->controls['unique_debit_total'] ?? $statement->debit_total) }}@if($dupCount)<small>Raw: ₹{{ \App\Support\Money::format($statement->debit_total) }}</small>@endif</td>
                    <td class="amount no-wrap">₹{{ \App\Support\Money::format($statement->controls['unique_credit_total'] ?? $statement->credit_total) }}</td>
                    <td>
                        @if($closingBal !== null)<strong>₹{{ \App\Support\Money::format($closingBal) }}</strong>@endif
                        <small><span class="status-badge @if($statement->status==='superseded') brs-badge-muted @endif">{{ ucfirst($statement->status) }}</span>{{ $statement->matched_at ? ' · Matched '.$statement->matched_at->format('d M H:i') : '' }}</small>
                    </td>
                    <td class="no-wrap">
                        <div class="brs-row-actions">
                            <a class="button secondary brs-btn-sm" href="{{ route('statements.show', $statement) }}">Open</a>
                            @can('reconciliation.statements')
                                @if($isActive && auth()->id() === $statement->user_id)
                                    <a class="button secondary brs-btn-sm" href="{{ route('statements.index', ['replace' => $statement->id]) }}">Replace</a>
                                @endif
                                @if($isActive)
                                    <form method="POST" action="{{ route('statements.supersede', $statement) }}" style="margin:0;display:inline" onsubmit="return confirm(@js($confirmMsg))">
                                        @csrf
                                        <button type="submit" class="button secondary brs-btn-sm">Mark superseded</button>
                                    </form>
                                @endif
                            @endcan
                        </div>
                    </td>
                </tr>
                @empty
                <tr><td colspan="7" class="empty-results">No statements imported. Upload the bank statement to extract its CMS / UTR references.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="pagination-bar">{{ $statements->links() }}</div>
    </section>

    @if(!empty($chains))
    <section class="report-panel">
        <div class="panel-heading">
            <div>
                <p class="eyebrow">FINANCE CONTINUITY CONTROL</p>
                <h2>Multi-month balance &amp; overlap chain</h2>
            </div>
            <span class="muted">{{ count($chains) }} bank account(s)</span>
        </div>
        @foreach($chains as $chain)
        @php
            $hasChainIssues = collect($chain['nodes'])->contains(function ($n) {
                $st = $n['prev_link']['status'] ?? null;
                return in_array($st, ['gap', 'duplicate', 'same_period_conflict'], true);
            });
        @endphp
        <details @if($hasChainIssues || count($chains) === 1) open @endif>
            <summary>{{ $chain['bank_type'] }} <span class="account-number">{{ $chain['account_number'] }}</span> · {{ $chain['statement_count'] }} active statement(s) · Latest closing ({{ $chain['latest_date'] }}): <strong>₹{{ $chain['latest_closing'] !== null ? \App\Support\Money::format($chain['latest_closing']) : 'N/A' }}</strong></summary>
            <div class="table-scroll" style="margin-top:10px">
                <table class="enterprise-table">
                    <thead>
                        <tr>
                            <th>Statement</th>
                            <th>Period</th>
                            <th class="amount">Derived Opening</th>
                            <th class="amount">Closing Balance</th>
                            <th>Continuity vs Prior</th>
                            <th>Quality Checks</th>
                        </tr>
                    </thead>
                    <tbody>
                    @foreach($chain['nodes'] as $node)
                    @php
                        $st = $node['statement'];
                        $link = $node['prev_link'];
                    @endphp
                    <tr>
                        <td><a class="text-link" href="{{ route('statements.show', $st) }}">#{{ $st->id }} · {{ $st->original_filename }}</a></td>
                        <td class="no-wrap">{{ $st->date_from->format('d M Y') }} – {{ $st->date_to->format('d M Y') }}</td>
                        <td class="amount no-wrap">{{ $node['opening'] !== null ? '₹'.\App\Support\Money::format($node['opening']) : '—' }}</td>
                        <td class="amount no-wrap">{{ $node['closing'] !== null ? '₹'.\App\Support\Money::format($node['closing']) : '—' }}</td>
                        <td>
                            @if(!$link)
                                <span class="muted">Baseline period</span>
                            @elseif($link['status']==='exact')
                                <span class="status-badge status-matched">Exact match (₹0.00 diff)</span>
                            @elseif($link['status']==='duplicate')
                                <span class="status-badge status-review">Duplicate of #{{ $link['prev_id'] }} (identical totals)</span>
                                <small>Mark the unused copy superseded above to clean this chain.</small>
                            @elseif($link['status']==='same_period_conflict')
                                <span class="status-badge status-review">Same period as #{{ $link['prev_id'] }} (totals differ)</span>
                                <small>Review both files and supersede the incorrect copy.</small>
                            @elseif($link['status']==='gap')
                                <span class="status-badge status-review">Gap: ₹{{ \App\Support\Money::format($link['difference']) }}</span>
                            @else
                                <span class="muted">Insufficient balances</span>
                            @endif
                            @if($link && $link['overlap_days'] > 0 && !in_array($link['status'], ['duplicate', 'same_period_conflict'], true))
                                <small>Date overlap: {{ $link['overlap_days'] }} day(s) with prior</small>
                            @endif
                        </td>
                        <td>
                            @if($node['in_file_dups'])<small>{{ $node['in_file_dups'] }} in-file duplicate(s)</small>@endif
                            @if($node['unexplained_breaks'])<small>{{ $node['unexplained_breaks'] }} omitted-row break(s)</small>@endif
                            @if(!$node['in_file_dups'] && !$node['unexplained_breaks'])<small>Clean chain</small>@endif
                        </td>
                    </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </details>
        @endforeach
    </section>
    @endif
</div>
@if($statements->getCollection()->contains(fn ($s) => in_array($s->status, ['queued', 'running'], true)))
<script>
setTimeout(() => { window.location.reload(); }, 8000);
</script>
@endif
</x-app-layout>
