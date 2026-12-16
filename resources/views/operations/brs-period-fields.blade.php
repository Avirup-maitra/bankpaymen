<label>Reconciliation from (optional)<input type="date" name="period_from" value="{{ old('period_from', $prefillFrom ?? '') }}"></label>
<label>Reconciliation through (optional)<input type="date" name="period_to" value="{{ old('period_to', $prefillTo ?? '') }}"></label>
<p class="muted">Default: the statement's first date through its last date in that calendar month. Later-month entries remain visible as outside the period. ERP balances are calculated at the same cutoff.</p>
