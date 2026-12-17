<x-app-layout>
<div class="payment-overview reconciliation-workspace">
    <div class="overview-heading">
        <div>
            <p class="eyebrow">RECONCILIATION SETUP</p>
            <h1>Bank Account Master &amp; H2H</h1>
            <p class="muted">Manage ERP-to-bank account mappings here, then run monthly reconciliation in Two-Book BRS.</p>
        </div>
        <div class="template-links">
            @can('reconciliation.view')
                <a class="button primary" href="{{ route('brs.index') }}">Open Two-Book BRS →</a>
            @endcan
            @can('bank-files.view')
                <a class="button secondary" href="{{ route('bank-files.index') }}">Bank response files ↗</a>
            @endcan
        </div>
    </div>

    @include('operations.messages')

    <nav class="statement-tabs" aria-label="Reconciliation workflows">
        <a href="{{ route('brs.index') }}">Two-Book BRS (ERP ↔ Statement)</a>
        <a class="active" aria-current="page" href="{{ route('reconciliation.index') }}">Bank Account Master &amp; H2H</a>
        <a href="{{ route('statements.index') }}">Bank statements &amp; invoices</a>
        <a href="{{ route('brs.banks') }}">Bank Dashboard</a>
    </nav>

    <section class="report-panel" style="display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;border-left:4px solid #248a73;">
        <div>
            <h2 style="margin:0 0 4px;">Reconciling an ERP Cash Book against a Bank Statement?</h2>
            <p class="muted" style="margin:0;">Use <strong>Two-Book BRS</strong> to upload both files together and auto-match debits, credits, batches, and fees. The H2H matcher at the bottom of this page is only for response-file checks (no bank statement).</p>
        </div>
        @can('reconciliation.view')
            <a class="button primary" href="{{ route('brs.index') }}">Go to Two-Book BRS →</a>
        @endcan
    </section>

    <section class="report-panel">
        <div class="panel-heading">
            <div>
                <p class="eyebrow">ACCOUNT MASTER</p>
                <h2>Mapped ERP bank accounts ({{ $mappings->total() }})</h2>
                <p class="muted">Shared bank master linking each ERP Cash Book ledger name to its full bank account number (leading zeros preserved). Spaces around hyphens/commas are matched automatically.</p>
            </div>
        </div>

        @if(auth()->user()->canManageBankMappings())
            <form method="POST" action="{{ route('reconciliation.mappings.store') }}" style="margin-bottom:16px;">
                @csrf
                <div class="transaction-filter-grid" style="align-items:end;">
                    <label>ERP Bank Name (exact Cash Book header)
                        <input type="text" name="erp_bank_name" value="{{ old('erp_bank_name') }}" maxlength="190" required placeholder="e.g. ICICI BANK (CC A/C)-104">
                    </label>
                    <label>Bank Type
                        <select name="bank_type" required>
                            <option value="ICICI" @selected(old('bank_type')==='ICICI')>ICICI</option>
                            <option value="SBI" @selected(old('bank_type')==='SBI')>SBI</option>
                        </select>
                    </label>
                    <label>Full Account Number (keep leading zeros)
                        <input type="text" name="account_number" value="{{ old('account_number') }}" maxlength="50" inputmode="numeric" required placeholder="e.g. 000651000129">
                    </label>
                    <div>
                        <button type="submit" class="button primary">Save bank mapping</button>
                    </div>
                </div>
            </form>

            <details style="margin-bottom:16px;">
                <summary class="text-link" style="cursor:pointer;">Bulk upload multiple mappings via Excel / CSV</summary>
                <div class="template-links" style="margin-top:8px;">
                    @can('reconciliation.templates')
                        <a href="{{ route('reconciliation.sample',['kind'=>'mapping','format'=>'xlsx']) }}">Sample Excel ↓</a>
                        <a href="{{ route('reconciliation.sample',['kind'=>'mapping','format'=>'csv']) }}">Sample CSV ↓</a>
                    @endcan
                </div>
                <form method="POST" enctype="multipart/form-data" action="{{ route('reconciliation.import','mapping') }}" style="margin-top:8px;display:flex;gap:12px;align-items:end;flex-wrap:wrap;">
                    @csrf
                    <label>Master files (.csv, .xlsx, .xls)
                        <input type="file" name="files[]" accept=".csv,.xlsx,.xls" multiple required>
                    </label>
                    <button class="button secondary">Import account mappings</button>
                </form>
            </details>
        @else
            <p class="notice" style="margin-bottom:16px;">Read-only view — only <strong>ADMIN</strong> and <strong>SUPERUSER</strong> accounts can add, import, or delete bank account mappings.</p>
        @endif

        <div class="table-scroll">
            <table class="enterprise-table">
                <thead>
                    <tr>
                        <th>ERP bank name</th>
                        <th>Bank</th>
                        <th>Bank account number</th>
                        <th>Added by</th>
                        @if(auth()->user()->canManageBankMappings())
                            <th>Action</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @forelse($mappings as $mapping)
                        <tr>
                            <td><strong>{{ $mapping->erp_bank_name }}</strong></td>
                            <td>{{ $mapping->bank_type }}</td>
                            <td class="account-number">{{ $mapping->account_number }}</td>
                            <td class="muted">{{ $mapping->user?->name ?? 'User #'.$mapping->user_id }}</td>
                            @if(auth()->user()->canManageBankMappings())
                                <td class="no-wrap">
                                    <form method="POST" action="{{ route('reconciliation.mappings.destroy', $mapping) }}" style="margin:0;display:inline;" onsubmit="return confirm('Delete this bank mapping? Allowed only if unused by any Cash Book or Expected Payment.');">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="button secondary brs-btn-sm">Delete</button>
                                    </form>
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ auth()->user()->canManageBankMappings() ? 5 : 4 }}" class="muted">No bank account mappings yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div style="margin-top:10px;">{{ $mappings->links() }}</div>
    </section>

    <details class="report-panel">
        <summary><strong>Advanced / Secondary: H2H Response-Only Matching</strong> <span class="muted">(optional — does not use Bank Statements)</span></summary>
        <p class="notice" style="margin:12px 0;">
            For regular monthly reconciliation, use <a class="text-link" href="{{ route('brs.index') }}">Two-Book BRS (ERP ↔ Statement)</a>. Only use the tools below if you specifically want to check ERP payment instructions against H2H payment-response files alone.
        </p>

        <div class="reconciliation-steps" style="grid-template-columns:repeat(auto-fit,minmax(280px,1fr));">
            <section class="report-panel">
                <p class="eyebrow">OPTIONAL · H2H CASH BOOK</p>
                <h2>Upload cash-book entries</h2>
                <p class="muted">Populates Expected Payments for H2H response matching only (not Two-Book BRS).</p>
                <div class="template-links">
                    @can('reconciliation.templates')
                        <a href="{{ route('reconciliation.sample',['kind'=>'cashbook','format'=>'xlsx']) }}">Sample Excel ↓</a>
                        <a href="{{ route('reconciliation.sample',['kind'=>'cashbook','format'=>'csv']) }}">Sample CSV ↓</a>
                    @endcan
                </div>
                @can('reconciliation.import')
                    <form method="POST" enctype="multipart/form-data" action="{{ route('reconciliation.import','cashbook') }}">
                        @csrf
                        <label>Cash-book files<input type="file" name="files[]" accept=".csv,.xlsx,.xls" multiple required></label>
                        <label>Payment amount column
                            <select name="amount_column">
                                <option value="debit">Debit (payments)</option>
                                <option value="credit">Credit</option>
                            </select>
                        </label>
                        <button class="button secondary">Import for H2H matching</button>
                    </form>
                @endcan
            </section>

            <section class="report-panel">
                <p class="eyebrow">OPTIONAL · H2H RUN</p>
                <h2>Run H2H response match</h2>
                <p class="muted">Matches Expected Payments strictly against H2H bank responses (no bank statement fees, sweeps, or direct debits).</p>
                @can('bulk-upload-bank-files')
                    @can('uploads.view')
                        <a class="text-link" href="{{ route('bulk-upload.create') }}">Upload bank response files ↗</a>
                    @endcan
                @endcan
                @can('reconciliation.run')
                    <form method="POST" action="{{ route('reconciliation.run') }}">
                        @csrf
                        <label>Date tolerance
                            <select name="date_tolerance">
                                @foreach([0,1,2,3,5,7] as $days)
                                    <option value="{{ $days }}" @selected($days===3)>± {{ $days }} calendar days</option>
                                @endforeach
                            </select>
                        </label>
                        <button class="button secondary">Run H2H match</button>
                    </form>
                @endcan
                @if($lastRun)
                    <p class="muted" role="status" style="margin-top:8px;">Latest H2H run: {{ str_replace('_',' ',$lastRun->action) }} · {{ $lastRun->created_at }}@if(isset($lastRun->metadata['checked'])) · {{ $lastRun->metadata['checked'] }} checked @endif</p>
                @endif
            </section>
        </div>

        <div class="kpi-grid reconciliation-summary" style="margin-top:16px;">
            @foreach($summary as $item)
                @can('reconciliation.view')
                    <a class="metric" href="{{ route('reconciliation.index',['status'=>$item->status]) }}">
                        <span>{{ ucwords(str_replace('_',' ',$item->status)) }}</span>
                        <strong>{{ $item->count }}</strong>
                        <small>₹{{ \App\Support\Money::format($item->amount) }}</small>
                    </a>
                @endcan
            @endforeach
        </div>

        @if(isset($brsAnalytics))
            <div style="margin-top:16px;">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">3-WAY BRS BRIDGE &amp; AGEING</p>
                        <h2>Open H2H instructions vs statements</h2>
                    </div>
                    @can('reconciliation.export')
                        <a class="button secondary" href="{{ route('reconciliation.export-brs', request()->only('status')) }}">Export BRS Ageing Pack ↓</a>
                    @endcan
                </div>
                <div class="kpi-grid reconciliation-summary">
                    <div class="metric"><span>Matched (Response verified)</span><strong>{{ number_format($brsAnalytics['matched_count']) }}</strong><small>₹{{ \App\Support\Money::format($brsAnalytics['matched_amount']) }}</small></div>
                    <div class="metric"><span>Cleared in Statement only</span><strong>{{ number_format($brsAnalytics['cleared_stmt_only_count']) }}</strong><small>₹{{ \App\Support\Money::format($brsAnalytics['cleared_stmt_only_amount']) }}</small></div>
                    <div class="metric"><span>Unpresented in Bank</span><strong>{{ number_format($brsAnalytics['truly_unpresented_count']) }}</strong><small>₹{{ \App\Support\Money::format($brsAnalytics['truly_unpresented_amount']) }}</small></div>
                    <div class="metric"><span>Imported bank A/cs</span><strong>{{ count($brsAnalytics['chains']) }}</strong><small><a class="text-link" href="{{ route('statements.index') }}">View statement chains ↗</a></small></div>
                </div>
                @if($brsAnalytics['open_count'] > 0)
                    <div class="table-scroll" style="margin-top:10px;">
                        <table class="enterprise-table">
                            <thead><tr><th>Open ERP ageing bucket</th><th>Instructions</th><th>Unreconciled amount</th></tr></thead>
                            <tbody>
                                @foreach($brsAnalytics['ageing'] as $bucket)
                                    <tr><td>{{ $bucket['label'] }}</td><td>{{ number_format($bucket['count']) }}</td><td class="amount no-wrap">₹{{ \App\Support\Money::format($bucket['amount']) }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        @endif

        <div style="margin-top:18px;">
            <div class="panel-heading">
                <div><h2>H2H Instructions &amp; match results</h2></div>
                @can('reconciliation.view')
                    <a href="{{ route('reconciliation.index') }}" class="text-link">All statuses</a>
                @endcan
            </div>
            <div class="table-scroll">
                <table class="enterprise-table">
                    <thead><tr><th>ERP instruction</th><th>Mapped bank account</th><th class="amount">Amount</th><th>Match result</th><th>Bank response &amp; statement</th><th>Review</th></tr></thead>
                    <tbody>
                        @forelse($payments as $payment)
                            <tr>
                                <td><strong>{{ $payment->reference }}</strong><small>{{ $payment->beneficiary_name }}</small><small>{{ $payment->expected_date->format('d M Y') }} · {{ $payment->source_filename }} @if($payment->source_row) row {{ $payment->source_row }} @endif</small></td>
                                <td>{{ $payment->erp_bank_name ?: $payment->bank_type }}<small class="account-number">{{ $payment->debit_account_no ?: 'Mapping required' }}</small></td>
                                <td class="amount no-wrap">₹{{ \App\Support\Money::format($payment->amount) }}</td>
                                <td><span class="status-badge status-{{ $payment->status }}">{{ ucwords(str_replace('_',' ',$payment->status)) }}</span><small>{{ $payment->match_explanation }}</small><small>{{ $payment->match_rule }} · {{ $payment->checked_at ?? 'Not checked' }}</small></td>
                                <td>
                                    @if($payment->transaction)
                                        @can('transactions.history')
                                            <a class="text-link" href="{{ route('transactions.history',$payment->transaction) }}">Inspect response ↗</a>
                                        @endcan
                                        <small>Debit: {{ $payment->transaction->debit_account_no }}</small>
                                    @elseif(isset($brsAnalytics['statement_hints'][$payment->id]))
                                        @php
                                            $hint = $brsAnalytics['statement_hints'][$payment->id];
                                        @endphp
                                        <a class="text-link" href="{{ route('statements.show', [$hint['statement_id'], 'q' => $payment->reference]) }}">Cleared in Statement (Row {{ $hint['source_row'] }}) ↗</a>
                                        <small>{{ $hint['value_date'] }} · {{ $hint['statement_file'] }}</small>
                                    @else
                                        —
                                    @endif
                                </td>
                                <td>
                                    {{ $payment->review_note }}
                                    @can('reconciliation.review')
                                        <details><summary>Add note</summary>
                                            <form method="POST" action="{{ route('reconciliation.review',$payment) }}">
                                                @csrf
                                                <textarea name="review_note" required maxlength="4000">{{ $payment->review_note }}</textarea>
                                                <button class="button secondary">Save note</button>
                                            </form>
                                        </details>
                                    @endcan
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="empty-results">No H2H instructions loaded.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="pagination-bar">{{ $payments->links() }}</div>
        </div>

        @can('reconciliation.import')
            <details style="margin-top:14px;">
                <summary class="text-link" style="cursor:pointer;">Legacy direct-account CSV register</summary>
                <p class="muted" style="margin:6px 0;">For older integrations supplying explicit debit and beneficiary accounts without bank-name mapping.</p>
                @can('reconciliation.templates')
                    <a href="{{ route('reconciliation.template') }}">Download legacy CSV columns ↓</a>
                @endcan
                <form method="POST" enctype="multipart/form-data" action="{{ route('reconciliation.upload') }}" style="margin-top:8px;">
                    @csrf
                    <input type="file" name="register" accept=".csv" required>
                    <button class="button secondary">Import legacy register</button>
                </form>
            </details>
        @endcan
    </details>
</div>
</x-app-layout>
