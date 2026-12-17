<x-app-layout>
<div class="payment-overview reconciliation-workspace">
    <div class="overview-heading">
        <div>
            <p class="eyebrow">SECURITY &amp; GOVERNANCE</p>
            <h1>Audit logs</h1>
            <p class="muted">Searchable trail of logins, lockouts, MFA events, password changes, user/rights edits, and BRS actions.</p>
        </div>
        <div class="template-links">
            <a class="button secondary" href="{{ route('admin.users') }}">← Users &amp; rights</a>
            @can('config.view')
                <a class="button secondary" href="{{ route('admin.ops-health') }}">Ops health</a>
            @endcan
        </div>
    </div>

    <form class="filter-panel" method="GET" action="{{ route('admin.audit-logs') }}" style="margin-bottom:18px;">
        <div class="transaction-filter-grid">
            <label>Search (action / entity / IP)<input name="q" value="{{ $filters['q'] ?? '' }}" maxlength="120" placeholder="e.g. login_failed or 192.168."></label>
            <label>Action<select name="action"><option value="">All actions</option>@foreach($actions as $action)<option value="{{ $action }}" @selected(($filters['action'] ?? '') === $action)>{{ $action }}</option>@endforeach</select></label>
            <label>User<select name="user_id"><option value="">All users</option>@foreach($users as $u)<option value="{{ $u->id }}" @selected((string) ($filters['user_id'] ?? '') === (string) $u->id)>{{ $u->name }}{{ $u->employee_no ? " ({$u->employee_no})" : '' }}</option>@endforeach</select></label>
            <label>From date<input type="date" name="date_from" value="{{ $filters['date_from'] ?? '' }}"></label>
            <label>To date<input type="date" name="date_to" value="{{ $filters['date_to'] ?? '' }}"></label>
        </div>
        <div class="filter-footer">
            <span class="muted">{{ number_format($logs->total()) }} event(s)</span>
            <div class="heading-actions">
                <a class="text-link" href="{{ route('admin.audit-logs') }}">Reset</a>
                <button type="submit" class="button primary">Filter logs</button>
                <button type="submit" class="button secondary" formaction="{{ route('admin.audit-logs.export') }}">Export CSV ↓</button>
            </div>
        </div>
    </form>

    <section class="report-panel">
        <div class="table-scroll">
            <table class="enterprise-table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Timestamp (IST)</th>
                        <th>User</th>
                        <th>Action</th>
                        <th>Entity</th>
                        <th>IP</th>
                        <th>Metadata</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($logs as $log)
                        <tr>
                            <td>{{ $log->id }}</td>
                            <td class="no-wrap">{{ $log->created_at?->timezone('Asia/Kolkata')->format('d M Y, H:i:s') }}</td>
                            <td>
                                @if($log->user)
                                    <strong>{{ $log->user->name }}</strong>
                                    @if($log->user->employee_no)<br><small class="muted">{{ $log->user->employee_no }}</small>@endif
                                @else
                                    <span class="muted">System / Guest</span>
                                @endif
                            </td>
                            <td><code>{{ $log->action }}</code></td>
                            <td>{{ $log->entity_type ?? '—' }}@if($log->entity_id) #{{ $log->entity_id }}@endif</td>
                            <td class="account-number">{{ $log->ip_address ?? '—' }}</td>
                            <td style="max-width:340px;word-break:break-word;"><small><code>{{ json_encode($log->metadata ?? [], JSON_UNESCAPED_SLASHES) }}</code></small></td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="muted">No audit events match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div style="margin-top:12px;">{{ $logs->links() }}</div>
    </section>
</div>
</x-app-layout>
