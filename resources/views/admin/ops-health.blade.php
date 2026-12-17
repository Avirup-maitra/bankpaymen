<x-app-layout>
<div class="payment-overview reconciliation-workspace">
    <div class="overview-heading">
        <div>
            <p class="eyebrow">OPERATIONS MONITORING</p>
            <h1>Ops &amp; security health</h1>
            <p class="muted">Live snapshot of queue worker heartbeat, H2H indexing coverage, rejected inbox files, 2FA adoption, and security flags.</p>
        </div>
        <div class="template-links">
            <a class="button secondary" href="{{ route('admin.config') }}">← Configuration</a>
            @if(auth()->user()?->isAdmin())
                <a class="button secondary" href="{{ route('admin.audit-logs') }}">Audit logs</a>
            @endif
        </div>
    </div>

    <div class="kpi-grid statement-kpis reconciliation-summary">
        <div class="metric">
            <span>Queue Worker</span>
            <strong>{{ $metrics['worker_running'] ? 'RUNNING' : 'STOPPED' }}</strong>
            <small>PID: {{ $metrics['worker_pid'] ?? 'None' }} · Pending: {{ number_format($metrics['pending_jobs']) }}</small>
        </div>
        <div class="metric">
            <span>Failed Jobs</span>
            <strong>{{ number_format($metrics['failed_jobs']) }}</strong>
            <small>Check queue errors if &gt; 0</small>
        </div>
        <div class="metric">
            <span>H2H Ref Index</span>
            <strong>{{ number_format($metrics['indexed_transactions']) }} / {{ number_format($metrics['total_transactions']) }}</strong>
            <small>{{ number_format($metrics['reference_keys']) }} keys · {{ number_format($metrics['unindexed_transactions']) }} pending</small>
        </div>
        <div class="metric">
            <span>Payment Identity</span>
            <strong>{{ number_format($metrics['with_payment_identity']) }} / {{ number_format($metrics['total_transactions']) }}</strong>
            <small>{{ number_format($metrics['missing_payment_identity']) }} missing</small>
        </div>
        <div class="metric">
            <span>Privileged 2FA</span>
            <strong>{{ $metrics['privileged_without_mfa'] === 0 ? 'ALL ON' : $metrics['privileged_without_mfa'].' OFF' }}</strong>
            <small>{{ $metrics['users_mfa_enabled'] }} / {{ $metrics['users_total'] }} total users enabled</small>
        </div>
        <div class="metric">
            <span>Disk Space Free</span>
            <strong>{{ $metrics['disk_free_gb'] !== null ? $metrics['disk_free_gb'].' GB' : 'N/A' }}</strong>
            <small>{{ $metrics['disk_total_gb'] !== null ? $metrics['disk_free_pct'].'% free of '.$metrics['disk_total_gb'].' GB' : 'Unavailable' }}</small>
        </div>
        <div class="metric">
            <span>Latest Local Backup</span>
            <strong>{{ !empty($metrics['latest_backup']) ? $metrics['latest_backup']['size_mb'].' MB' : 'NONE FOUND' }}</strong>
            <small>{{ !empty($metrics['latest_backup']) ? $metrics['latest_backup']['modified_ist'] : 'No backup file in storage/app/backups' }}</small>
        </div>
    </div>

    <section class="report-panel">
        <h2>Bank files, BRS &amp; master coverage</h2>
        <div class="table-scroll">
            <table class="enterprise-table">
                <tbody>
                    <tr><td>Bank files (PROCESSED / PARTIAL / REJECTED)</td><td>{{ number_format($metrics['bank_files']['PROCESSED'] ?? 0) }} / {{ number_format($metrics['bank_files']['PARTIAL'] ?? 0) }} / {{ number_format($metrics['bank_files']['REJECTED'] ?? 0) }}</td></tr>
                    <tr><td>Bank account master mappings</td><td>{{ number_format($metrics['account_mappings']) }}</td></tr>
                    <tr><td>Uploaded Bank Statements / ERP Cash Books / BRS Sessions</td><td>{{ number_format($metrics['bank_statements']) }} / {{ number_format($metrics['erp_cash_books']) }} / {{ number_format($metrics['direct_brs_sessions']) }}</td></tr>
                    <tr><td>Open exception cases</td><td>{{ number_format($metrics['open_exceptions']) }}</td></tr>
                    <tr><td>Active users</td><td>{{ number_format($metrics['users_active']) }} / {{ number_format($metrics['users_total']) }}</td></tr>
                </tbody>
            </table>
        </div>
    </section>

    @if(!empty($metrics['failed_breakdown']))
    <section class="report-panel">
        <h2>Failed jobs summary ({{ number_format($metrics['failed_jobs']) }} recorded)</h2>
        <div class="table-scroll">
            <table class="enterprise-table">
                <thead><tr><th>Error</th><th>Count</th><th>Latest</th></tr></thead>
                <tbody>
                @foreach($metrics['failed_breakdown'] as $errMsg => $info)
                    <tr><td><small><code>{{ $errMsg }}</code></small></td><td><strong>{{ $info['count'] }}</strong></td><td class="no-wrap">{{ $info['latest'] }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </section>
    @endif

    <section class="report-panel">
        <h2>Rejected inbox error files (<code>.error.txt</code>)</h2>
        @if(empty($metrics['rejected_error_files']))
            <p class="muted">None found in statement, ERP BRS, bank auto-import, or cash-flow rejected folders.</p>
        @else
            <div class="table-scroll">
                <table class="enterprise-table">
                    <thead><tr><th>Folder</th><th>Filename</th><th>Modified</th></tr></thead>
                    <tbody>
                    @foreach($metrics['rejected_error_files'] as $ef)
                        <tr><td><code>{{ $ef['dir'] }}</code></td><td>{{ $ef['name'] }}</td><td>{{ $ef['modified'] }}</td></tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <section class="report-panel">
        <h2>Effective runtime security &amp; BRS flags (read-only)</h2>
        <div class="table-scroll">
            <table class="enterprise-table">
                <thead><tr><th>Flag</th><th>Value</th></tr></thead>
                <tbody>
                @foreach($metrics['security_flags'] as $flag => $val)
                    <tr><td><code>{{ $flag }}</code></td><td><strong>{{ $val }}</strong></td></tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section class="report-panel">
        <h2>Recent failed logins, lockouts &amp; MFA failures</h2>
        @if($recentLogins->isEmpty())
            <p class="muted">No recent failed auth events recorded.</p>
        @else
            <div class="table-scroll">
                <table class="enterprise-table">
                    <thead><tr><th>Time (IST)</th><th>Action</th><th>IP</th><th>Details</th></tr></thead>
                    <tbody>
                    @foreach($recentLogins as $ev)
                        <tr>
                            <td class="no-wrap">{{ $ev->created_at?->timezone('Asia/Kolkata')->format('d M Y, H:i:s') }} IST</td>
                            <td><code>{{ $ev->action }}</code></td>
                            <td class="account-number">{{ $ev->ip_address ?? '—' }}</td>
                            <td><small><code>{{ json_encode($ev->metadata ?? [], JSON_UNESCAPED_SLASHES) }}</code></small></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</div>
</x-app-layout>
