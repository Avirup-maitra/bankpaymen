@if(session('proposal_notice'))
    <div class="notice" role="status">{{ session('proposal_notice') }}</div>
@endif
@if($pendingProposals->isNotEmpty() && ($canSelectManual || ($approvalSourceStale && ($isManualMaker || $canEditManual))))
    <details class="report-panel" id="brs-saved" @if(!$isManualMaker) open @endif>
        <summary>Awaiting checker review ({{ $pendingProposals->count() }}) · Prepared by {{ $makerUser?->name }}</summary>
        @if($canSelectManual)
        <form method="POST" action="{{ route($isManualMaker ? 'brs.withdraw-proposals' : 'brs.confirm-proposals', $session) }}">
            @csrf
            <div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin:12px 0">
                <label><input type="checkbox" id="brs-proposals-all"> Select all</label>
                @unless($isManualMaker)
                    <input type="text" name="manual_note" required maxlength="2000" placeholder="Checker verification note" aria-label="Checker verification note">
                @endunless
                <button class="button {{ $isManualMaker ? 'secondary' : 'primary' }}" type="submit">
                    {{ $isManualMaker ? 'Withdraw selected proposals' : 'Confirm selected proposals' }}
                </button>
            </div>
        @endif
            <div class="table-scroll" style="max-height:300px">
                <table class="enterprise-table">
                    <thead><tr><th>Proposal</th><th>ERP entries</th><th>Bank lines</th><th>Maker note</th></tr></thead>
                    <tbody>
                    @foreach($pendingProposals as $proposal)
                        <tr>
                            <td><label>@if($canSelectManual)<input type="checkbox" name="proposal_ids[]" value="{{ $proposal->id }}">@endif #{{ $proposal->id }}</label></td>
                            @foreach(['erp_entry_ids','bank_line_ids'] as $side)
                                <td>
                                    @foreach($proposal->details[$side] as $line)
                                        <div><strong>Row {{ $line->source_row }}</strong> · {{ $line->day }} · {{ $line->direction }} ₹{{ \App\Support\Money::format($line->amount) }}</div>
                                        <small>{{ $line->label }}</small>
                                    @endforeach
                                </td>
                            @endforeach
                            <td>{{ $proposal->note }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @if($canSelectManual)</form>@endif
    </details>
    <script>
        document.getElementById('brs-proposals-all')?.addEventListener('change', function () {
            this.form.querySelectorAll('input[name="proposal_ids[]"]').forEach(box => box.checked = this.checked);
        });
    </script>
@endif
