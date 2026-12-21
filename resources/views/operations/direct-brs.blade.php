<x-app-layout>
@php
    $advanced = auth()->user()->canUseAdvancedBrs();
@endphp
<div class="payment-overview reconciliation-workspace">
    <div class="overview-heading">
        <div>
            <p class="eyebrow">BANK RECONCILIATION</p>
            <h1>Compare Books &amp; Bank Statement</h1>
            <p class="muted">Upload your ERP Book and Bank Statement. The system matches payments automatically and shows what is still pending.</p>
        </div>
        <a class="button secondary" href="{{ route('brs.banks') }}">Bank dashboard</a>
        @if($advanced)
        @can('reconciliation.view')
            <a class="button secondary" href="{{ route('reconciliation.index') }}">Bank Account List</a>
        @endcan
        @endif
    </div>
    @include('operations.messages')
    @if($advanced)
    <nav class="statement-tabs" aria-label="Reconciliation workflows">
        <a class="active" aria-current="page" href="{{ route('brs.index') }}">Two-Book BRS (ERP ↔ Statement)</a>
        <a href="{{ route('reconciliation.index') }}">Bank Account Master &amp; H2H</a>
        <a href="{{ route('statements.index') }}">Bank statements &amp; invoices</a>
        <a href="{{ route('brs.banks') }}">Bank Dashboard</a>
    </nav>
    @endif

    <div class="statement-intro" @unless($advanced) style="grid-template-columns:minmax(0,1fr)" @endunless>
        <section class="report-panel" id="brs-upload-card">
            <p class="eyebrow">STEP 1 · NEW RECONCILIATION</p>
            <h2>Upload ERP Book &amp; Bank Statement</h2>
            <p class="muted">Both files are matched automatically — including combined batch payments, taxes, and bank charges.</p>
            @if(auth()->user()->canManageBankMappings())
                <details style="margin:10px 0;" @if($errors->has('erp_bank_name') || $errors->has('account_number')) open @endif>
                    <summary class="text-link" style="cursor:pointer;"><strong>+ Add a new bank account (no Excel needed)</strong></summary>
                    <form method="POST" action="{{ route('reconciliation.mappings.store') }}" class="statement-upload" style="margin-top:8px;">
                        @csrf
                        <label>Bank name shown in your ERP file<input type="text" name="erp_bank_name" value="{{ old('erp_bank_name') }}" maxlength="190" required placeholder="e.g. SBI CC A/C-101"></label>
                        <label>Bank<select name="bank_type" required><option value="ICICI" @selected(old('bank_type')==='ICICI')>ICICI</option><option value="SBI" @selected(old('bank_type')==='SBI')>SBI</option></select></label>
                        <label>Full account number (keep leading zeros)<input type="text" name="account_number" value="{{ old('account_number') }}" maxlength="50" inputmode="numeric" required placeholder="e.g. 000651000129"></label>
                        <div><button type="submit" class="button secondary">Save bank account</button></div>
                    </form>
                </details>
            @endif
            @can('reconciliation.templates')
                <details style="margin:8px 0;">
                    <summary class="muted" style="cursor:pointer;">Need a sample bank-mapping file?</summary>
                    <div class="template-links" style="margin:8px 0 0;">
                        <a href="{{ route('reconciliation.sample', ['kind'=>'mapping','format'=>'xlsx']) }}">Excel sample ↓</a>
                        <a href="{{ route('reconciliation.sample', ['kind'=>'mapping','format'=>'csv']) }}">CSV sample ↓</a>
                    </div>
                </details>
            @endcan
            @can('reconciliation.run')
            <form class="statement-upload" method="POST" enctype="multipart/form-data" action="{{ route('brs.upload-run') }}">@csrf
                @unless($advanced)
                    <details @if($errors->any() || old('payment_side') === 'credit' || array_filter($prefill)) open @endif>
                        <summary>Bank, payment column and date settings</summary>
                @endunless
                <label>Bank
                    <select name="bank_type" id="brs-upload-bank-type" required>
                        <option value="AUTO" @selected(old('bank_type', $prefill['bank_type'] ?? 'AUTO')==='AUTO')>Detect from ERP account mapping</option>
                        <option value="ICICI" @selected(old('bank_type', $prefill['bank_type'] ?? null)==='ICICI')>ICICI</option>
                        <option value="SBI" @selected(old('bank_type', $prefill['bank_type'] ?? null)==='SBI')>SBI</option>
                    </select>
                </label>
                <label>Account number (optional if inside the file)
                    <input name="account_number" id="brs-upload-account" type="text" inputmode="numeric" maxlength="50" pattern="['_ ]*[0-9]{5,50}" value="{{ old('account_number', $prefill['account_number'] ?? '') }}" placeholder="Keep leading zeros">
                </label>
                <label>Which column shows payments in your ERP file?
                    <select name="payment_side" required>
                        <option value="debit" @selected(old('payment_side','debit')==='debit')>Debit column (most ERP reports)</option>
                        <option value="credit" @selected(old('payment_side')==='credit')>Credit column (GL Bank Book)</option>
                    </select>
                </label>
                <label>Allowed date gap between ERP &amp; Bank
                    <select name="date_tolerance">
                        @foreach([0,1,2,3,5,7,10,15] as $days)
                            <option value="{{ $days }}" @selected((int)old('date_tolerance',3)===$days)>{{ $days === 0 ? 'Same day only' : ($days === 3 ? 'Up to 3 days (recommended)' : "Up to {$days} days") }}</option>
                        @endforeach
                    </select>
                </label>
                @unless($advanced)
                    </details>
                @endunless
                <label>1. ERP Cash / Bank Book (.xls, .xlsx, .csv)
                    <input type="file" name="erp_file" accept=".xls,.xlsx,.csv,.doc,.rtf" required>
                </label>
                <label>2. Bank Statement (.xls, .xlsx, .csv)
                    <input type="file" name="statement_file" accept=".xls,.xlsx,.csv" required>
                </label>
                @include('operations.brs-period-fields', ['prefillFrom' => $prefill['period_from'] ?? '', 'prefillTo' => $prefill['period_to'] ?? ''])
                <p class="muted">Already uploaded these files? Start Reconciliation opens your saved work when both files, settings and checks still match.</p>
                <label class="brs-replace-opt">
                    <input type="checkbox" name="fresh_run" value="1" @checked(old('fresh_run'))>
                    <span>Run again even if nothing changed<small>Creates a separate run and keeps the earlier one in history.</small></span>
                </label>
                <label class="brs-replace-opt">
                    <input type="checkbox" name="replace_existing_statement" value="1" @checked($errors->any() ? (bool) old('replace_existing_statement') : true)>
                    <span>
                        Replace the earlier statement if this is a correction
                        <small>Only for the same bank, account and exact dates. Statements under review or already approved stay protected.</small>
                    </span>
                </label>
                <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center">
                    <button class="button primary" type="submit">Start Reconciliation</button>
                    <button class="button secondary" type="button" id="brs-preflight-btn">Verify Files First</button>
                </div>
                <div id="brs-preflight-out" style="display:none;margin-top:8px" role="status"></div>
            </form>
            <script>
            (() => {
                const btn = document.getElementById('brs-preflight-btn');
                const out = document.getElementById('brs-preflight-out');
                const form = btn?.closest('form');
                if (!btn || !out || !form) return;
                const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
                let revision = 0;
                form.addEventListener('input', () => {
                    revision++;
                    out.style.display = 'none';
                });
                btn.addEventListener('click', async () => {
                    const erpInput = form.querySelector('input[name="erp_file"]');
                    const stmtInput = form.querySelector('input[name="statement_file"]');
                    if (!erpInput?.files?.length || !stmtInput?.files?.length) {
                        out.style.display = 'block';
                        out.className = 'notice';
                        out.innerHTML = '<strong>Choose both files first:</strong> select your ERP Cash Book and Bank Statement before verifying.';
                        return;
                    }
                    const fd = new FormData(form);
                    const checkedRevision = revision;
                    out.style.display = 'none';
                    out.style.borderLeft = '';
                    btn.disabled = true;
                    const oldTxt = btn.textContent;
                    btn.textContent = 'Checking…';
                    try {
                        const res = await fetch(@js(route('brs.preflight')), { method: 'POST', body: fd, headers: { 'Accept': 'application/json' } });
                        const d = await res.json();
                        if (checkedRevision !== revision) return;
                        out.style.display = 'block';
                        if (d.history?.protected && !d.issues?.length) {
                            out.className = 'notice';
                            out.style.borderLeft = '4px solid #d97706';
                            out.innerHTML = '<strong>Existing statement protected</strong>';
                        } else if (res.ok && d.ok && !(d.issues && d.issues.length)) {
                            out.className = 'notice';
                            out.innerHTML = '<strong>Files look ready:</strong> ' + esc(d.bank_type) + ' · A/c <code>' + esc(d.account_number) + '</code> (' + esc(d.erp_bank_name) + ') · Period ' + esc(d.period_from) + ' to ' + esc(d.period_to) + ' · ' + esc(d.statement_rows) + ' bank row(s), ' + esc(d.duplicates) + ' duplicate(s), 0 balance breaks.';
                        } else {
                            const summary = d.account_number
                                ? ('<strong>' + (d.ok ? 'Check notes before running:' : 'Issue found:') + '</strong> ' + esc(d.bank_type) + ' · A/c <code>' + esc(d.account_number) + '</code> · ' + esc(d.period_from) + ' to ' + esc(d.period_to) + ' · ' + esc(d.statement_rows) + ' row(s), ' + esc(d.balance_breaks) + ' break(s).')
                                : '<strong>Pre-flight check failed:</strong>';
                            const list = (d.issues || []).map((i) => '<li>' + esc(i) + '</li>').join('');
                            out.className = 'notice';
                            out.style.borderLeft = d.ok ? '4px solid #d97706' : '4px solid #dc2626';
                            out.innerHTML = summary + (list ? '<ul style="margin:6px 0 0;padding-left:18px">' + list + '</ul>' : '');
                        }
                        if (d.history?.message) {
                            const info = document.createElement('p');
                            info.textContent = d.history.message;
                            out.append(info);
                            if (d.history.url) {
                                const link = document.createElement('a');
                                link.className = 'button secondary';
                                link.href = d.history.url;
                                link.textContent = 'Open saved reconciliation';
                                out.append(link);
                            }
                        }
                    } catch (e) {
                        if (checkedRevision !== revision) return;
                        out.style.display = 'block';
                        out.className = 'notice';
                        out.innerHTML = '<strong>Could not verify files right now.</strong> Please try again or start reconciliation directly.';
                    } finally {
                        btn.disabled = false;
                        btn.textContent = oldTxt;
                    }
                });
            })();
            </script>
            @endcan
        </section>

        @unless($advanced)
        <details @if($errors->hasAny(['erp_cash_book_id','bank_statement_id'])) open @endif>
            <summary>Use files already uploaded</summary>
        @endunless
        <section class="report-panel">
            @if($advanced)<p class="eyebrow">STEP 2 · RE-RUN UPLOADED FILES</p>@endif
            <h2>Match files you already uploaded</h2>
            <p class="muted">Pick one ERP Book ({{ $cashBooks->count() }}) and one Bank Statement ({{ $statements->count() }}) to run again without re-uploading.</p>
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
                <label>Allowed date gap between ERP &amp; Bank
                    <select name="date_tolerance">
                        @foreach([0,1,2,3,5,7,10,15] as $days)
                            <option value="{{ $days }}" @selected($days===3)>{{ $days === 0 ? 'Same day only' : ($days === 3 ? 'Up to 3 days (recommended)' : "Up to {$days} days") }}</option>
                        @endforeach
                    </select>
                </label>
                @include('operations.brs-period-fields', ['prefillFrom' => $prefill['period_from'] ?? '', 'prefillTo' => $prefill['period_to'] ?? ''])
                <button class="button secondary">Re-run Matching</button>
            </form>
            @else
                <p class="notice">Upload an ERP Book and a Bank Statement to run your first reconciliation.</p>
            @endif
            @endcan
        </section>
        @unless($advanced)
        </details>
        @endunless
    </div>

    @if($advanced)
    <section class="report-panel">
        <div class="panel-heading">
            <div>
                <p class="eyebrow">PAST RESULTS</p>
                <h2>Past Reconciliations</h2>
                <p class="muted" style="margin:0;">Click <strong>Open Report</strong> to see what matched and what needs follow-up.</p>
            </div>
            <span class="muted">{{ $sessions->total() }} run(s)</span>
        </div>
        <div class="table-scroll">
            <table class="enterprise-table">
                <thead>
                    <tr>
                        <th>Bank &amp; Month</th>
                        <th>Matched</th>
                        <th>Pending in Bank<small style="display:block;font-weight:400;text-transform:none;letter-spacing:0;">In ERP, not yet in Bank</small></th>
                        <th>Missing in ERP<small style="display:block;font-weight:400;text-transform:none;letter-spacing:0;">In Bank, not yet in ERP</small></th>
                        <th>Result &amp; Actions</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($sessions as $sess)
                    @php
                        $sessErpTotal = (int) ($sess->summary['erp_row_count'] ?? 0);
                        $sessPct = $sessErpTotal > 0 ? round(100 * $sess->matched_count / $sessErpTotal, 2) : null;
                        $sessAdjDiff = $sess->summary['adjusted_proof_difference'] ?? null;
                        $sessBreaks = count($sess->summary['balance_breaks'] ?? []);
                        $pFrom = $sess->summary['period_from'] ?? $sess->statement->date_from->toDateString();
                        $pTo = $sess->summary['period_to'] ?? $sess->statement->date_to->toDateString();
                        $cFrom = \Carbon\Carbon::parse($pFrom);
                        $cTo = \Carbon\Carbon::parse($pTo);
                        $monthLabel = ($cFrom->year === $cTo->year && $cFrom->month === $cTo->month)
                            ? $cFrom->format('F Y')
                            : $cFrom->format('d M Y').' – '.$cTo->format('d M Y');
                        $isAllMatched = $sess->status === 'TALLIED';
                        $isMathBalanced = $sessAdjDiff !== null && \App\Services\BankStatementParser::paise(\App\Support\Money::parse((string) $sessAdjDiff) ?? '0.00') === 0;
                        $resultLabel = $isAllMatched ? 'All Matched' : ($isMathBalanced ? 'Balanced — Items Pending' : 'Needs Check');
                        $resultClass = $isAllMatched ? 'status-matched' : ($isMathBalanced ? 'brs-badge-warn' : 'status-rejected');
                        $maker = $makerUsers->get((int) ($sess->summary['maker_id'] ?? $sess->user_id));
                        $makerText = $maker ? $maker->name.' (#'.$maker->id.($maker->employee_no ? ' · '.$maker->employee_no : '').')' : null;
                    @endphp
                    <tr>
                        <td>
                            <a class="text-link" style="margin:0;font-size:14px;" href="{{ route('brs.show', $sess) }}"><strong>{{ $monthLabel }}</strong> · {{ $sess->cashBook->erp_bank_name }}</a>
                            <small>A/c <span class="account-number">{{ $sess->statement->account_number }}</span> · Run #{{ $sess->id }} ({{ $sess->created_at->timezone('Asia/Kolkata')->format('d M Y, H:i') }} IST)@if($makerText) · By <strong>{{ $makerText }}</strong>@endif</small>
                            <small title="{{ $sess->cashBook->original_filename }} ↔ {{ $sess->statement->original_filename }}">{{ \Illuminate\Support\Str::limit($sess->cashBook->original_filename, 28) }} ↔ {{ \Illuminate\Support\Str::limit($sess->statement->original_filename, 28) }}</small>
                        </td>
                        <td class="no-wrap" style="min-width:155px;">
                            <strong>{{ number_format($sess->matched_count) }}@if($sessErpTotal > 0) of {{ number_format($sessErpTotal) }}@endif</strong>
                            @if($sessPct !== null)
                                <div class="brs-mini-bar" aria-label="{{ number_format($sessPct, 1) }} percent matched"><span style="width:{{ min(100, $sessPct) }}%"></span></div>
                                <small><strong>{{ number_format($sessPct, 1) }}% done</strong> · ₹{{ \App\Support\Money::format($sess->matched_amount) }}</small>
                            @else
                                <small>₹{{ \App\Support\Money::format($sess->matched_amount) }}</small>
                            @endif
                        </td>
                        <td class="no-wrap">
                            <strong>₹{{ \App\Support\Money::format($sess->unpresented_erp_dr_amount) }}</strong>
                            <small>Paid out (in ERP only)</small>
                            @if((float) $sess->uncredited_erp_cr_amount > 0)
                                <small>+ ₹{{ \App\Support\Money::format($sess->uncredited_erp_cr_amount) }} received</small>
                            @endif
                        </td>
                        <td class="no-wrap">
                            <strong>₹{{ \App\Support\Money::format($sess->unbooked_bank_dr_amount) }}</strong>
                            <small>Paid out (in Bank only)</small>
                            @if((float) $sess->unbooked_bank_cr_amount > 0)
                                <small>+ ₹{{ \App\Support\Money::format($sess->unbooked_bank_cr_amount) }} received</small>
                            @endif
                        </td>
                        <td style="min-width:225px;">
                            <span class="status-badge {{ $resultClass }}">{{ $resultLabel }}</span>
                            @if($isMathBalanced)
                                <small>Math checks out (₹0.00 diff)@if($sessBreaks > 0) · {{ $sessBreaks }} bank-file gap(s)@endif</small>
                            @elseif($sessAdjDiff !== null)
                                <small>Difference: <strong>₹{{ \App\Support\Money::format($sessAdjDiff) }}</strong></small>
                            @endif
                            <div class="brs-session-actions">
                                <a class="button primary brs-btn-sm" href="{{ route('brs.show', $sess) }}">Open Report</a>
                                <a class="button secondary brs-btn-sm" href="{{ route('brs.show', [$sess, 'tab'=>'manual_match']) }}#brs-guide-start">Reconciliation guide</a>
                                @can('reconciliation.export')
                                    <a class="button secondary brs-btn-sm" target="_blank" rel="noopener" href="{{ route('brs.print', [$sess, 'tab' => 'sheet']) }}">BRS Sheet</a>
                                    <a class="button secondary brs-btn-sm" target="_blank" rel="noopener" href="{{ route('brs.print', [$sess, 'tab' => 'summary']) }}">Summary</a>
                                    <a class="button secondary brs-btn-sm" target="_blank" rel="noopener" href="{{ route('brs.print', [$sess, 'tab' => 'pack']) }}">Final Pack</a>
                                    <a class="button secondary brs-btn-sm" href="{{ route('brs.export', $sess) }}">CSV ↓</a>
                                @endcan
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="empty-results">No reconciliations yet. Upload your ERP Book and Bank Statement above to begin.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="pagination-bar">{{ $sessions->links() }}</div>
    </section>
    @else
    <details id="brs-history" class="report-panel" @if(request()->hasAny(['page','history'])) open @endif>
        <summary>Previous reports</summary>
        @foreach($sessions as $report)
            <p><a href="{{ route('brs.show', $report) }}">{{ $report->cashBook->erp_bank_name }} · {{ $report->statement->account_number }} · {{ $report->summary['period_from'] ?? $report->statement->date_from->toDateString() }} – {{ $report->summary['period_to'] ?? $report->statement->date_to->toDateString() }} · #{{ $report->id }}</a></p>
        @endforeach
        {{ $sessions->links() }}
    </details>
    @endif
</div>
</x-app-layout>
