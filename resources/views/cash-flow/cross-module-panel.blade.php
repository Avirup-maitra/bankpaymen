@php $xm = $data['cross_module'] ?? null; @endphp
@if($xm)
<section class="report-panel cf-xm-panel">
    <div class="panel-heading">
        <div>
            <p class="eyebrow">INTERCONNECTED BANK &amp; BRS VERIFICATION · JOB {{ $report->job_code }}</p>
            <h2>From Job Payables → Bank Payouts → Bank Statement Auto-BRS</h2>
            <p class="muted">Live cross-check linking ERP vendor/transfer disbursements in this job with ICICI/SBI bank response records and Auto-BRS bank statements.</p>
        </div>
        <div class="cf-actions">
            @can('transactions.view')
                <a class="button secondary" href="{{ route('transactions.index', ['job_code' => $report->job_code]) }}">View job bank transactions ↗</a>
            @endcan
            @can('reconciliation.view')
                <a class="button secondary" href="{{ route('statements.index') }}">Open Auto-BRS statements ↗</a>
            @endcan
            @can('cash-flow.import')
                <form method="POST" action="{{ route('cash-flow.sync-links') }}">
                    @csrf
                    <button type="submit" class="button secondary">Refresh links</button>
                </form>
            @endcan
        </div>
    </div>

    <div class="cf-xm-kpis">
        <div class="cf-exec-card">
            <span>ERP Disbursements (Window)</span>
            <strong>₹{{ \App\Support\Money::format($xm['erp_disbursed']) }}</strong>
            <small>Vendors: ₹{{ \App\Support\Money::format($xm['vendor_disbursed']) }} · Zone transfers: ₹{{ \App\Support\Money::format($xm['transfer_disbursed']) }}</small>
        </div>
        <div class="cf-exec-card">
            <span>Matched in Expected Register</span>
            <strong>₹{{ \App\Support\Money::format($xm['erp_register_matched']) }}</strong>
            <small>{{ number_format($xm['counts']['erp_only'] + $xm['counts']['bank_paid'] + $xm['counts']['brs_cleared'] + $xm['counts']['brs_review']) }} lines linked to payment instructions</small>
        </div>
        <div class="cf-exec-card cf-collections">
            <span>Bank Confirmed Paid (ICICI / SBI)</span>
            <strong>₹{{ \App\Support\Money::format($xm['bank_paid']) }}</strong>
            <small>
                @if($xm['bank_coverage_pct'] !== null){{ number_format($xm['bank_coverage_pct'], 1) }}% of ERP payouts · @endif
                Rejected: ₹{{ \App\Support\Money::format($xm['bank_rejected']) }} · Pending: ₹{{ \App\Support\Money::format($xm['bank_pending']) }}
            </small>
        </div>
        <div class="cf-exec-card cf-collections">
            <span>Auto-BRS Cleared in Statement</span>
            <strong>₹{{ \App\Support\Money::format($xm['brs_cleared']) }}</strong>
            <small>
                @if($xm['brs_coverage_pct'] !== null){{ number_format($xm['brs_coverage_pct'], 1) }}% statement-verified · @endif
                BRS Float / Unverified: ₹{{ \App\Support\Money::format($xm['brs_float']) }}
            </small>
        </div>
    </div>

    <div class="cf-settlement-chips">
        <span class="cf-chip cf-chip-ok"><b>{{ number_format($xm['counts']['brs_cleared']) }}</b> BRS statement cleared</span>
        <span class="cf-chip cf-chip-info"><b>{{ number_format($xm['counts']['bank_paid']) }}</b> Bank paid (awaiting BRS)</span>
        <span class="cf-chip cf-chip-warn"><b>{{ number_format($xm['counts']['brs_review'] + $xm['counts']['bank_pending']) }}</b> Under review / pending</span>
        <span class="cf-chip"><b>{{ number_format($xm['counts']['bank_rejected']) }}</b> Bank rejected</span>
        <span class="cf-chip"><b>{{ number_format($xm['counts']['unlinked']) }}</b> ERP cash flow only (unlinked)</span>
    </div>

    @if(!empty($xm['linked_items']))
        <div class="table-scroll">
            <table class="enterprise-table cf-xm-table">
                <thead>
                    <tr>
                        <th>Cash Flow Entry</th>
                        <th>Party / Vendor</th>
                        <th>Cheque / Inv Ref</th>
                        <th>Amount</th>
                        <th>Bank Transaction</th>
                        <th>Auto-BRS Statement</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($xm['linked_items'] as $li)
                        <tr>
                            <td>
                                <span class="status-badge">{{ $li['kind'] }}</span>
                                <small>{{ \Carbon\Carbon::parse($li['flow_date'])->format('d M Y') }}</small>
                            </td>
                            <td>{{ $li['party_name'] }}</td>
                            <td>
                                <strong>{{ $li['cheque_number'] ?: $li['invoice_number'] }}</strong>
                                <small>Inv: {{ $li['invoice_number'] }}</small>
                            </td>
                            <td class="amount">₹{{ \App\Support\Money::format($li['amount']) }}</td>
                            <td>
                                @if($li['bank_transaction_id'])
                                    @can('transactions.view')
                                        <a class="text-link" href="{{ route('transactions.show', $li['bank_transaction_id']) }}">{{ $li['bank_type'] }} #{{ $li['bank_transaction_id'] }} ↗</a>
                                    @else
                                        <span>{{ $li['bank_type'] }} #{{ $li['bank_transaction_id'] }}</span>
                                    @endcan
                                    <small>{{ $li['bank_ref'] ?: '—' }} · {{ $li['bank_status'] ?: '—' }}</small>
                                @elseif($li['expected_payment_ref'])
                                    <span>Register: {{ $li['expected_payment_ref'] }}</span>
                                    <small>Awaiting bank response</small>
                                @else
                                    <span class="muted">Not matched yet</span>
                                @endif
                            </td>
                            <td>
                                @if($li['bank_statement_id'])
                                    @can('reconciliation.view')
                                        <a class="text-link" href="{{ route('statements.show', $li['bank_statement_id']) }}">{{ $li['statement_name'] }} (Row {{ $li['statement_row'] }}) ↗</a>
                                    @else
                                        <span>{{ $li['statement_name'] }} (Row {{ $li['statement_row'] }})</span>
                                    @endcan
                                    <small>{{ $li['statement_value_date'] ? \Carbon\Carbon::parse($li['statement_value_date'])->format('d M Y') : '' }} · {{ $li['link_status_label'] }}</small>
                                @else
                                    <span class="status-badge status-{{ $li['link_status'] === 'bank_rejected' ? 'rejected' : ($li['link_status'] === 'bank_paid' ? 'matched' : 'pending') }}">{{ $li['link_status_label'] }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
@endif
