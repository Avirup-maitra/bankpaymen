<div class="cf-rp-grid">
    <section class="report-panel cf-rp-card cf-rp-receiving">
        <div class="panel-heading">
            <div>
                <p class="eyebrow">RECEIVING STATUS</p>
                <h2>Corporate collections &amp; HO transfers</h2>
            </div>
            <span class="status-badge status-{{ $data['status']['receiving_tone'] }}">{{ $data['status']['receiving_label'] }}</span>
        </div>
        <dl class="cf-rp-stats">
            <div>
                <dt>Corporate collections (received)</dt>
                <dd data-money="{{ $data['receiving']['collections'] }}">₹{{ \App\Support\Money::format($data['receiving']['collections']) }}</dd>
                <small>{{ number_format($data['receiving']['collection_count']) }} receipt {{ $data['receiving']['collection_count'] === 1 ? 'entry' : 'entries' }}@if($data['receiving']['latest_collection_date']) · Latest {{ \Carbon\Carbon::parse($data['receiving']['latest_collection_date'])->format('d M Y') }} @endif</small>
            </div>
            <div>
                <dt>HO to zone transfers</dt>
                <dd data-money="{{ $data['receiving']['transfers'] }}">₹{{ \App\Support\Money::format($data['receiving']['transfers']) }}</dd>
                <small>{{ number_format($data['receiving']['transfer_count']) }} {{ $data['receiving']['transfer_count'] === 1 ? 'transfer' : 'transfers' }}@if($data['receiving']['transfer_coverage_pct'] !== null) · {{ number_format($data['receiving']['transfer_coverage_pct'], 1) }}% of collections @endif</small>
            </div>
            <div>
                <dt>Retained at corporate / HO</dt>
                <dd data-money="{{ $data['receiving']['retained_at_ho'] }}">₹{{ \App\Support\Money::format($data['receiving']['retained_at_ho']) }}</dd>
                <small>Collections minus HO-to-zone transfers</small>
            </div>
        </dl>
        @if(!empty($data['receiving']['customers']) || !empty($data['receiving']['zones']))
            <div class="cf-rp-sublists">
                @if(!empty($data['receiving']['customers']))
                    <div>
                        <h3>Receiving sources (customers)</h3>
                        <ul class="cf-rp-list">
                            @foreach(array_slice($data['receiving']['customers'], 0, 4) as $customer)
                                <li>
                                    <span>{{ $customer['name'] }} <small>({{ $customer['entries'] }})</small></span>
                                    <strong>₹{{ \App\Support\Money::format($customer['amount']) }}</strong>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
                @if(!empty($data['receiving']['zones']))
                    <div>
                        <h3>Zone bank transfers</h3>
                        <ul class="cf-rp-list">
                            @foreach($data['receiving']['zones'] as $zone)
                                <li>
                                    <span>Zone bank {{ $zone['zone_bank_code'] }} <small>({{ $zone['entries'] }})</small></span>
                                    <strong>₹{{ \App\Support\Money::format($zone['amount']) }}</strong>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>
        @endif
    </section>

    <section class="report-panel cf-rp-card cf-rp-payables">
        <div class="panel-heading">
            <div>
                <p class="eyebrow">PAYABLES STATUS</p>
                <h2>Site invoices, payouts &amp; settlement</h2>
            </div>
            <span class="status-badge status-{{ $data['status']['payables_tone'] }}">{{ $data['status']['payables_label'] }}</span>
        </div>
        <dl class="cf-rp-stats">
            <div>
                <dt>Gross invoiced payables</dt>
                <dd data-money="{{ $data['payables']['invoiced_gross'] }}">₹{{ \App\Support\Money::format($data['payables']['invoiced_gross']) }}</dd>
                <small>Net invoiced: ₹{{ \App\Support\Money::format($data['payables']['invoiced_net']) }} ({{ number_format($data['invoice_groups']) }} invoice groups)</small>
            </div>
            <div>
                <dt>Positive cheque payouts</dt>
                <dd data-money="{{ $data['payables']['paid_positive'] }}">₹{{ \App\Support\Money::format($data['payables']['paid_positive']) }}</dd>
                <small>Adjustments: ₹{{ \App\Support\Money::format($data['payables']['paid_adjustments']) }} · Net: ₹{{ \App\Support\Money::format($data['payables']['paid_net']) }}</small>
            </div>
            <div>
                <dt>Transfers minus positive payouts</dt>
                <dd data-money="{{ $data['payables']['zone_funding_balance'] }}">₹{{ \App\Support\Money::format($data['payables']['zone_funding_balance']) }}</dd>
                <small>Report closing balance: ₹{{ \App\Support\Money::format($data['closing']) }}</small>
            </div>
        </dl>
        <div class="cf-settlement-chips">
            <span class="cf-chip cf-chip-ok"><b>{{ number_format($data['payables']['settlement']['matched_count']) }}</b> matched invoices</span>
            <span class="cf-chip cf-chip-warn"><b>{{ number_format($data['payables']['settlement']['underpaid_count']) }}</b> short / unpaid diff (₹{{ \App\Support\Money::format($data['payables']['settlement']['underpaid_variance']) }})</span>
            <span class="cf-chip cf-chip-info"><b>{{ number_format($data['payables']['settlement']['over_cheque_count']) }}</b> combined / over-cheque (₹{{ \App\Support\Money::format($data['payables']['settlement']['over_cheque_variance']) }})</span>
            <span class="cf-chip"><b>{{ number_format($data['payables']['settlement']['multi_cheque_count']) }}</b> multi-cheque splits</span>
        </div>
    </section>
</div>
