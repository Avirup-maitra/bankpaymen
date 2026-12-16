<x-app-layout>
<div class="payment-overview reconciliation-workspace">
    <div class="overview-heading"><div><p class="eyebrow">BANK STATEMENT RECONCILIATION</p><h1>{{ $statement->original_filename }}</h1><p class="muted">{{ $statement->bank_type }} · Account <span class="account-number">{{ $statement->account_number }}</span> · {{ $statement->date_from->format('d M Y') }} – {{ $statement->date_to->format('d M Y') }}</p></div><a class="button secondary" href="{{ route('statements.index') }}">All statements</a></div>
    @include('operations.messages')
    @if($statement->status === 'superseded')<div class="notice">This statement has been replaced. The entries below are historical results and no longer allocate payments.</div>@endif
    @if($statement->supersedes_id)<p class="muted">Corrected copy of statement #{{ $statement->supersedes_id }}. Original evidence is retained.</p>@endif
    @can('reconciliation.statements')
        @if(auth()->id() === $statement->user_id && !in_array($statement->status,['queued','running','superseded']))
            <p><a class="text-link" href="{{ route('statements.index',['replace'=>$statement->id]) }}">Import a corrected copy of this statement ↗</a></p>
        @endif
    @endcan
    <nav class="statement-tabs" aria-label="Reconciliation workflows"><a href="{{ route('brs.index') }}">Two-Book BRS (ERP ↔ Statement)</a><a href="{{ route('reconciliation.index') }}">Bank Account Master &amp; H2H</a><a class="active" href="{{ route('statements.index') }}">Bank statements &amp; invoices</a><a href="{{ route('brs.banks') }}">Bank Dashboard</a></nav>
    @if(in_array($statement->status, ['queued','running']))<div class="notice" role="status">Matching is {{ $statement->status }}. Refresh this page to see the result. Large statements are processed by the queue worker. Previous results, if shown, belong to the last completed run.</div>@endif
    @if($statement->failure_message)<div class="notice" role="alert">{{ $statement->failure_message }}</div>@endif
    @if($statement->controls['balance_break_rows'])<div class="notice" role="alert"><strong>Running balance needs review.</strong> Balance differences occur at source rows {{ implode(', ', array_slice($statement->controls['balance_break_rows'],0,20)) }}{{ count($statement->controls['balance_break_rows']) > 20 ? ' and more' : '' }}.@if(!empty($analytics['in_file_duplicate_rows'])) ({{ count($analytics['in_file_duplicate_rows']) }} duplicate bank-portal posting(s) detected inside this file accounting for ₹{{ \App\Support\Money::format($statement->controls['in_file_duplicate_debit'] ?? '0.00') }} raw DR.)@endif Entries bordering these differences need review; unaffected entries can match. The statement completeness warning remains open even after individual matches are approved. Check the original entries and obtain a corrected statement from Finance.</div>@endif
    @if(!empty($analytics['spillover_dates']))<div class="notice" role="status"><strong>Cross-month spillover entries detected:</strong> {{ collect($analytics['spillover_dates'])->map(fn($cnt,$dt)=>$dt.' ('.$cnt.')')->implode(', ') }}. Review month-end cut-off before GL accrual posting.</div>@endif
    <div class="kpi-grid reconciliation-summary statement-kpis">
        <div class="metric"><span>Unique entries</span><strong>{{ number_format($analytics['unique_count']) }}</strong><small>{{ number_format($statement->row_count) }} raw rows · {{ $analytics['duplicate_count'] }} dup(s)</small></div>
        <div class="metric"><span>Net unique debits</span><strong>₹{{ \App\Support\Money::format($analytics['unique_debit']) }}</strong><small>@if($analytics['duplicate_count'])Raw: ₹{{ \App\Support\Money::format($statement->debit_total) }}@else All outgoing entries, before classification @endif</small></div>
        <div class="metric"><span>Net unique credits</span><strong>₹{{ \App\Support\Money::format($analytics['unique_credit']) }}</strong><small>Closing bal: {{ ($statement->controls['closing_balance'] ?? null) !== null ? '₹'.\App\Support\Money::format($statement->controls['closing_balance']) : 'N/A' }}</small></div>
        <div class="metric"><span>Matched with invoice</span><strong>{{ $summary->firstWhere('status','matched')->count ?? 0 }}</strong><small>₹{{ \App\Support\Money::format($summary->firstWhere('status','matched')->amount ?? 0) }}</small></div>
        <div class="metric"><span>Recoverable GST ITC & fees</span><strong>₹{{ \App\Support\Money::format($analytics['gst_itc']['itc_amount']) }}</strong><small>Base fees ₹{{ \App\Support\Money::format($analytics['gst_itc']['fee_amount']) }} · Rev ₹{{ \App\Support\Money::format($analytics['gst_itc']['reversal_amount']) }}</small></div>
    </div>

    @if(!empty($analytics['continuity']['prev']) || !empty($analytics['continuity']['next']))
    <section class="report-panel"><div class="panel-heading"><div><h2>Continuity chain verification</h2><p class="muted">Derived Opening: <strong>{{ ($statement->controls['derived_opening_balance'] ?? null) !== null ? '₹'.\App\Support\Money::format($statement->controls['derived_opening_balance']) : '—' }}</strong> · Closing: <strong>{{ ($statement->controls['closing_balance'] ?? null) !== null ? '₹'.\App\Support\Money::format($statement->controls['closing_balance']) : '—' }}</strong></p></div></div>
        <div class="template-links">
            @if($prev = $analytics['continuity']['prev'])
                <span>Prior (<a class="text-link" href="{{ route('statements.show', $prev['prev_id']) }}">{{ $prev['prev_name'] }}</a>): Closing ₹{{ \App\Support\Money::format($prev['prev_closing'] ?? 0) }} →
                @if($prev['status']==='exact') <strong>Exact continuity (₹0.00 diff)</strong> @elseif($prev['status']==='duplicate') <strong>Duplicate of #{{ $prev['prev_id'] }} (identical totals)</strong> @elseif($prev['status']==='same_period_conflict') <strong>Same period as #{{ $prev['prev_id'] }} (totals differ)</strong> @elseif($prev['status']==='gap') <strong>Gap ₹{{ \App\Support\Money::format($prev['difference'] ?? 0) }}</strong> @else <strong>Insufficient balances</strong> @endif</span>
            @endif
            @if($next = $analytics['continuity']['next'])
                <span>Next (<a class="text-link" href="{{ route('statements.show', $next['curr_id']) }}">{{ $next['curr_name'] }}</a>): Opening ₹{{ \App\Support\Money::format($next['curr_opening'] ?? 0) }} →
                @if($next['status']==='exact') <strong>Exact continuity (₹0.00 diff)</strong> @elseif($next['status']==='duplicate') <strong>Duplicate copy (identical totals)</strong> @elseif($next['status']==='same_period_conflict') <strong>Same period copy (totals differ)</strong> @elseif($next['status']==='gap') <strong>Gap ₹{{ \App\Support\Money::format($next['difference'] ?? 0) }}</strong> @else <strong>Insufficient balances</strong> @endif</span>
            @endif
        </div>
    </section>
    @endif

    <section class="report-panel"><div class="panel-heading"><div><p class="eyebrow">CORPORATE TREASURY & GL SCHEDULE</p><h2>GL nature breakdown</h2><p class="muted">Separates overnight EOD Sweeps (REVERSAL OF SI), Zonal Pool Transfers, BG/LC Commissions, Recoverable Input GST, Statutory Tax Challans, and Genuine Payment Bounces. Click any category to filter lines.</p></div></div>
        <div class="table-scroll"><table class="enterprise-table"><thead><tr><th>Treasury / GL category</th><th>Suggested Oracle GL bucket</th><th>Unique rows</th><th class="amount">Total Debits</th><th class="amount">Total Credits</th></tr></thead><tbody>
            @foreach($analytics['categories'] as $cat)
            <tr>
                <td><a class="text-link" href="{{ route('statements.show', [$statement, 'tax_category' => $cat['key']]) }}">{{ $cat['label'] }}</a></td>
                <td><small>{{ $cat['gl_bucket'] }}</small></td>
                <td>{{ number_format($cat['count']) }}</td>
                <td class="amount no-wrap">{{ $cat['debit_paise'] ? '₹'.\App\Support\Money::format($cat['debit']) : '—' }}</td>
                <td class="amount no-wrap">{{ $cat['credit_paise'] ? '₹'.\App\Support\Money::format($cat['credit']) : '—' }}</td>
            </tr>
            @endforeach
        </tbody></table></div>
        @if(!empty($analytics['bounces']))
        <details open><summary><strong>Payment bounces & genuine reversals ({{ count($analytics['bounces']) }})</strong> — excludes routine EOD REVERSAL OF SI sweeps</summary>
            <div class="table-scroll"><table class="enterprise-table"><thead><tr><th>Row &amp; Date</th><th>Narration</th><th>UTR / Code</th><th>Dr/Cr</th><th class="amount">Amount</th><th>Linked Statement Debit</th></tr></thead><tbody>
                @foreach($analytics['bounces'] as $b)
                <tr>
                    <td>Row {{ $b['source_row'] }}<small>{{ $b['value_date'] }}</small></td>
                    <td><small>{{ $b['narration'] }}</small></td>
                    <td>{{ $b['utr'] ?: '—' }}@if($b['reason_code']) <span class="status-badge status-review">{{ $b['reason_code'] }}</span>@endif</td>
                    <td>{{ $b['direction'] }}</td>
                    <td class="amount no-wrap">₹{{ \App\Support\Money::format($b['amount']) }}</td>
                    <td>@if($b['original_source_row']) Row {{ $b['original_source_row'] }} ({{ $b['original_date'] }}) @else Not in same period @endif</td>
                </tr>
                @endforeach
            </tbody></table></div>
        </details>
        @endif
        @if(!empty($analytics['tax_subtypes']) || !empty($analytics['bg_facilities']) || !empty($analytics['pool_accounts']))
        <div class="template-links">
            @if(!empty($analytics['tax_subtypes']))
            <details><summary>Statutory tax challans ({{ count($analytics['tax_subtypes']) }} types)</summary><div class="table-scroll"><table class="enterprise-table"><thead><tr><th>Challan type</th><th>Entries</th><th class="amount">Amount</th></tr></thead><tbody>@foreach($analytics['tax_subtypes'] as $tx)<tr><td>{{ $tx['subtype'] }}</td><td>{{ $tx['count'] }}</td><td class="amount">₹{{ \App\Support\Money::format($tx['amount']) }}</td></tr>@endforeach</tbody></table></div></details>
            @endif
            @if(!empty($analytics['bg_facilities']))
            <details><summary>Top BG / LC facilities ({{ count($analytics['bg_facilities']) }})</summary><div class="table-scroll"><table class="enterprise-table"><thead><tr><th>BG / LC ref</th><th>Type / period</th><th class="amount">Charges</th><th class="amount">Fee Reversals</th></tr></thead><tbody>@foreach($analytics['bg_facilities'] as $f)<tr><td><strong>{{ $f['facility_ref'] }}</strong></td><td><small>{{ $f['latest_subtype'] }} {{ $f['latest_period'] ? '· '.$f['latest_period'] : '' }}</small></td><td class="amount">₹{{ \App\Support\Money::format($f['debit']) }}</td><td class="amount">{{ $f['reversal_paise'] ? '₹'.\App\Support\Money::format($f['reversal']) : '—' }}</td></tr>@endforeach</tbody></table></div></details>
            @endif
            @if(!empty($analytics['pool_accounts']))
            <details><summary>Top zonal pooling accounts ({{ count($analytics['pool_accounts']) }})</summary><div class="table-scroll"><table class="enterprise-table"><thead><tr><th>Counter A/c</th><th>Credits</th><th class="amount">Total pooled in</th></tr></thead><tbody>@foreach($analytics['pool_accounts'] as $p)<tr><td class="account-number">{{ $p['account'] }}</td><td>{{ $p['count'] }}</td><td class="amount">₹{{ \App\Support\Money::format($p['amount']) }}</td></tr>@endforeach</tbody></table></div></details>
            @endif
        </div>
        @endif
    </section>
    <section class="report-panel"><div class="panel-heading"><div><h2>Matching & controls</h2><p class="muted">Results use this statement owner’s payment responses. Value Date is compared with payment liquidation date, falling back to transaction date.</p></div></div>
        @if(!empty($statement->controls['balance_differences']))
        <details><summary>Inspect running-balance differences</summary><div class="table-scroll"><table class="enterprise-table"><thead><tr><th>Source row</th><th class="amount">Expected balance</th><th class="amount">Statement balance</th><th class="amount">Difference</th></tr></thead><tbody>
            @foreach($statement->controls['balance_differences'] as $difference)<tr><td>{{ $difference['row'] }}</td><td class="amount">{{ $difference['expected'] }}</td><td class="amount">{{ $difference['actual'] }}</td><td class="amount">{{ $difference['difference'] }}</td></tr>@endforeach
        </tbody></table></div></details>
        @endif
        @if(!empty($statement->controls['sequence_gaps']))<details><summary>Source numbering gaps (diagnostic)</summary><p class="muted">A numbering jump may indicate omitted entries or a bank numbering convention. It does not establish the cause or block matching on its own.</p>@foreach($statement->controls['sequence_gaps'] as $gap)<small>Row {{ $gap['row'] }}: {{ $gap['from'] }} → {{ $gap['to'] }}</small>@endforeach</details>@endif
        <p class="muted">Completed means the matching run finished. It does not certify statement completeness or accounting sign-off.</p>
        <div class="statement-controls">
            @can('reconciliation.run')<form method="POST" action="{{ route('statements.run',$statement) }}">@csrf<label>Date tolerance<select name="date_tolerance">@for($days=0;$days<=7;$days++)<option value="{{ $days }}" @selected($statement->date_tolerance==$days)>± {{ $days }} calendar days</option>@endfor</select></label><button class="button primary" @disabled(in_array($statement->status,['queued','running','superseded']))>Run matching again</button></form>@endcan
            <p class="muted">{{ $statement->controls['balance_checks'] }} consecutive balance checks. Account source: {{ str_replace('_',' ',$statement->controls['account_source']) }}.<br>Last completed run: {{ $statement->matched_at ?? 'Not run yet' }}. Rerun after importing additional payment responses.</p>
        </div>
        <div class="statement-status-list">@foreach($summary as $item)<a href="{{ route('statements.show',[$statement,'status'=>$item->status]) }}"><span>{{ $statuses[$item->status] }}</span><strong>{{ $item->count }}</strong></a>@endforeach</div>
    </section>
    @if(isset($proof))
    <section class="report-panel"><div class="panel-heading"><div><p class="eyebrow">AUTO-BRS AUDIT PROOF & GATE</p><h2>System-Calculated BRS Schedule <span class="status-badge {{ $proof['gate'] === 'CERTIFIED_READY' ? 'status-matched' : ($proof['gate'] === 'CRITICAL_BREAK' ? 'status-rejected' : 'status-review') }}">{{ str_replace('_', ' ', $proof['gate']) }}</span></h2><p class="muted">Reconciles statement closing balance against matched ERP items, unpresented cheques/UTRs, unbooked charges/GST ITC, statutory challans, and treasury sweeps.</p></div>@can('reconciliation.export')<a class="button secondary" href="{{ route('statements.export-brs-proof', $statement) }}">Export BRS Proof CSV ↓</a>@endcan</div>
        <div class="table-scroll"><table class="enterprise-table"><thead><tr><th>BRS Section</th><th>Particulars</th><th>Calculated INR</th></tr></thead><tbody>
            @foreach($proof['schedule'] as $item)
            <tr><td><small>{{ $item['section'] }}</small></td><td>{{ $item['particulars'] }}</td><td class="amount no-wrap">₹{{ \App\Support\Money::format($item['amount']) }}</td></tr>
            @endforeach
        </tbody></table></div>
        @if(!empty($proof['findings']))
        <details open><summary>System Control Findings ({{ count($proof['findings']) }})</summary><ul>@foreach($proof['findings'] as $f)<li><small>{{ $f }}</small></li>@endforeach</ul></details>
        @endif
    </section>
    @endif
    <section class="report-panel"><div class="panel-heading"><div><h2>Entries & invoice allocation</h2><p class="muted">{{ $lines->total() }} entries in this view. Source rows and original descriptions are retained.</p></div>@can('reconciliation.export')<div class="template-links"><a class="button secondary" href="{{ route('statements.export',array_merge(['statement'=>$statement], request()->only('status','tax_category','q','sort','direction'))) }}">Export filtered ↓</a><a class="button secondary" href="{{ route('statements.export-oracle-ce', $statement) }}">Oracle CE Interface ↓</a><a class="button secondary" href="{{ route('statements.export-gl-pack', $statement) }}">GL Charges & GST ITC ↓</a></div>@endcan</div>
        <form class="statement-filters" method="GET" action="{{ route('statements.show',$statement) }}">
            <label>Search<input name="q" value="{{ request('q') }}" placeholder="CMS, UTR, description or invoice" maxlength="100"></label>
            <label>Result<select name="status"><option value="">All results</option>@foreach($statuses as $key=>$label)<option value="{{ $key }}" @selected(request('status')===$key)>{{ $label }}</option>@endforeach</select></label>
            <label>Treasury / GL<select name="tax_category"><option value="">All GL natures</option>@foreach($taxCategories as $key=>$cat)<option value="{{ $key }}" @selected(request('tax_category')===$key)>{{ $cat['label'] }}</option>@endforeach</select></label>
            <label>Sort by<select name="sort">@foreach(['date'=>'Value date','row'=>'Source row','amount'=>'Amount'] as $key=>$label)<option value="{{ $key }}" @selected(request('sort','date')===$key)>{{ $label }}</option>@endforeach</select></label>
            <label>Order<select name="direction"><option value="asc" @selected(request('direction','asc')==='asc')>Ascending</option><option value="desc" @selected(request('direction')==='desc')>Descending</option></select></label>
            <button class="button primary">Apply</button><a class="text-link" href="{{ route('statements.show',$statement) }}">Reset</a>
        </form>
        @can('reconciliation.approve')
            @if($statement->status === 'completed' && $lines->getCollection()->contains(fn ($entry) => $entry->status === 'review' && !empty($entry->match_evidence['approval_signature'])))
            <form id="approve-candidates" class="statement-approval" method="POST" action="{{ route('statements.approve',$statement) }}">@csrf
                <div><h3>Approve reviewed candidates</h3><p class="muted">Select reviewed entries on this page after inspecting their evidence. Approval reruns all financial checks. It cannot resolve amount differences, returns, duplicate claims or conflicting references.</p></div>
                <label for="approval-note">Reason for approval<textarea id="approval-note" name="approval_note" maxlength="4000" required placeholder="Record how the reference or balance evidence was verified">{{ old('approval_note') }}</textarea></label>
                <button class="button primary">Approve selected candidates</button>
            </form>
            @endif
        @endcan
        <div class="table-scroll"><table class="enterprise-table statement-table"><thead><tr><th>Date / source</th><th>Description & references</th><th>Amount</th><th>Result & evidence</th><th>Invoice details</th><th>Review note</th></tr></thead><tbody>
        @forelse($lines as $line)
        @php $lineTax = \App\Services\StatementTaxonomy::classify($line->narration, $line->direction); @endphp
        <tr>
            <td><strong>{{ $line->value_date->format('d M Y') }}</strong><small>Row {{ $line->source_row }}@if($line->source_sequence !== null) · No. {{ $line->source_sequence }}@endif</small><small>{{ $line->statement_transaction_id ?: 'No statement ID' }}</small></td>
            <td><div class="statement-narration">{{ $line->narration }}</div><small>GL: {{ $lineTax['label'] }}@if($lineTax['subtype']) · {{ $lineTax['subtype'] }}@endif @if($lineTax['facility_ref']) · Ref {{ $lineTax['facility_ref'] }}@endif @if($lineTax['counter_account']) · Pool A/c {{ $lineTax['counter_account'] }}@endif</small><div class="statement-references">@foreach($line->references as $ref)<span>{{ $ref['type'] }} <b>{{ $ref['value'] }}</b></span>@endforeach</div></td>
            <td class="amount no-wrap">₹{{ \App\Support\Money::format($line->amount) }}<small>{{ $line->direction === 'DR' ? 'Debit' : 'Credit' }}</small></td>
            <td><span class="status-badge status-{{ $line->status }}">{{ $statuses[$line->status] }}</span><small>{{ $line->match_explanation ?: 'Awaiting a matching run.' }}</small>
                @if(!empty($line->match_evidence['matched_fields']))<details><summary>Matching evidence</summary>@foreach($line->match_evidence['matched_fields'] as $ref=>$field)<small>{{ $ref }} → {{ str_replace('_',' ',$field) }}</small>@endforeach<small>Payment date: {{ $line->match_evidence['payment_date'] }}</small></details>@endif
                @if(!empty($line->match_evidence['reference_evidence']))<details><summary>Reference comparison</summary>@foreach($line->match_evidence['reference_evidence'] as $evidence)<small>{{ $evidence['statement_type'] }} {{ $evidence['statement_value'] }} → {{ $evidence['value'] }} ({{ str_replace('_',' ',$evidence['rule']) }}; {{ str_replace('_',' ',$evidence['field']) }})</small>@endforeach</details>@endif
                @if($line->approved_at)<small>Approved by user #{{ $line->approved_by }} · {{ $line->approved_at->format('d M Y H:i') }}</small><small>{{ $line->approval_note }}</small>@endif
                @can('reconciliation.approve')
                    @if($statement->status === 'completed' && $line->status === 'review' && !empty($line->match_evidence['approval_signature']))
                        <label class="statement-select"><input type="checkbox" form="approve-candidates" name="candidates[{{ $line->id }}]" value="{{ $line->match_evidence['approval_signature'] }}"> Select row {{ $line->source_row }} for approval</label>
                    @endif
                @endcan
                @if(!empty($line->match_evidence['candidate_ids']))<small>Candidate response IDs: {{ implode(', ', array_slice($line->match_evidence['candidate_ids'],0,10)) }}</small>@endif
            </td>
            <td>
                @if($line->bank_transaction_id)
                    <strong>{{ $line->match_evidence['invoice_id'] ?: 'Invoice missing' }}</strong><small>{{ $line->match_evidence['beneficiary_name'] ?? '' }}</small><small>{{ $line->match_evidence['invoice_id_and_date'] ?? '' }}</small>
                    @can('transactions.view')
                        @if($line->transaction)
                            <a class="text-link" href="{{ route('transactions.show',$line->transaction) }}">Payment #{{ $line->bank_transaction_id }} ↗</a>
                            @if($line->transaction->job_code)
                                @can('cash-flow.view')<small><a class="text-link" href="{{ route('cash-flow.job', $line->transaction->job_code) }}">Job {{ $line->transaction->job_code }} ↗</a></small>@endcan
                            @endif
                        @else<small>Source response no longer available. Rerun matching.</small>
                        @endif
                    @endcan
                @elseif(!empty($line->match_evidence['suggested_payment_id']))
                    <small>Suggested invoice · not allocated</small><strong>{{ $line->match_evidence['invoice_id'] ?: 'Invoice missing' }}</strong><small>{{ $line->match_evidence['beneficiary_name'] ?? '' }}</small>
                    @can('transactions.view')<a class="text-link" href="{{ route('transactions.show',$line->match_evidence['suggested_payment_id']) }}">Inspect candidate ↗</a>@endcan
                @else<span class="muted">No allocation</span>
                @endif
            </td>
            <td><div class="statement-review-note">{{ $line->review_note }}</div>@can('reconciliation.review')<details><summary>Add / edit note</summary><form method="POST" action="{{ route('statements.review',$line) }}">@csrf<label class="sr-only" for="note-{{ $line->id }}">Review note for row {{ $line->source_row }}</label><textarea id="note-{{ $line->id }}" name="review_note" maxlength="4000" required>{{ $line->review_note }}</textarea><button class="button secondary">Save note</button></form></details>@endcan</td>
        </tr>@empty<tr><td colspan="6" class="empty-results">No entries match these filters.</td></tr>@endforelse
        </tbody></table></div><div class="pagination-bar">{{ $lines->links() }}</div>
    </section>
</div>
</x-app-layout>
