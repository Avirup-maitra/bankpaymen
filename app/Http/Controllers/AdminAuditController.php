<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\SafeCsv;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

class AdminAuditController extends Controller
{
    private function filteredAuditQuery(Request $request): array
    {
        $filters = $request->validate([
            'q' => 'nullable|string|max:120',
            'action' => 'nullable|string|max:100',
            'user_id' => 'nullable|integer|min:1',
            'date_from' => 'nullable|date_format:Y-m-d',
            'date_to' => 'nullable|date_format:Y-m-d',
        ]);

        $query = AuditLog::query()->with('user:id,name,employee_no,email')->orderByDesc('id');

        if (! empty($filters['action'])) {
            $query->where('action', $filters['action']);
        }
        if (! empty($filters['user_id'])) {
            $query->where('user_id', (int) $filters['user_id']);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('created_at', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('created_at', '<=', $filters['date_to']);
        }
        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $query->where(function ($sub) use ($term) {
                $sub->whereRaw("action LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("entity_type LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("ip_address LIKE ? ESCAPE '!'", [$term]);
            });
        }

        return [$query, [
            'q' => $search,
            'action' => $filters['action'] ?? '',
            'user_id' => $filters['user_id'] ?? '',
            'date_from' => $filters['date_from'] ?? '',
            'date_to' => $filters['date_to'] ?? '',
        ]];
    }

    public function auditLogs(Request $request)
    {
        abort_unless($request->user()->isAdmin(), 403);
        [$query, $filters] = $this->filteredAuditQuery($request);

        $logs = $query->paginate(50)->withQueryString();
        $actions = AuditLog::query()->distinct()->orderBy('action')->pluck('action');
        $users = User::query()->orderBy('name')->get(['id', 'name', 'employee_no', 'email']);

        return view('admin.audit-logs', compact('logs', 'actions', 'users', 'filters'));
    }

    public function exportAuditLogs(Request $request)
    {
        abort_unless($request->user()->isAdmin(), 403);
        [$query, $filters] = $this->filteredAuditQuery($request);

        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'audit_logs_exported',
            'entity_type' => 'AuditLog',
            'entity_id' => null,
            'metadata' => ['filters' => $filters],
            'ip_address' => $request->ip(),
        ]);

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'wb');
            fwrite($out, "\xEF\xBB\xBF");
            SafeCsv::write($out, ['ID', 'Timestamp', 'User', 'Action', 'Entity Type', 'Entity ID', 'IP Address', 'Metadata JSON']);
            foreach ($query->limit(25000)->lazy(500) as $log) {
                $actor = $log->user
                    ? ($log->user->name.($log->user->employee_no ? " ({$log->user->employee_no})" : ''))
                    : 'System / Guest';
                SafeCsv::write($out, [
                    $log->id,
                    $log->created_at?->format('Y-m-d H:i:s') ?? '',
                    $actor,
                    $log->action,
                    $log->entity_type ?? '',
                    $log->entity_id ?? '',
                    $log->ip_address ?? '',
                    json_encode($log->metadata ?? [], JSON_UNESCAPED_SLASHES),
                ]);
            }
            fclose($out);
        }, 'audit-logs.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function opsHealth(Request $request)
    {
        abort_unless($request->user()->hasAccess('config.view'), 403);

        $pidFile = storage_path('logs/queue_worker.pid');
        $workerPid = is_file($pidFile) ? trim((string) @file_get_contents($pidFile)) : '';
        $workerRunning = $workerPid !== '' && ctype_digit($workerPid) && is_dir('/proc/'.$workerPid);

        $rejectedErrorFiles = [];
        foreach ([
            storage_path((string) config('bankfiles.auto_import.rejected', 'app/bank_files/auto/rejected')),
            storage_path((string) config('bankfiles.statements.rejected', 'app/bank_statements/rejected')),
            storage_path((string) config('bankfiles.erp_brs.rejected', 'app/erp_brs/rejected')),
            storage_path((string) config('bankfiles.cash_flow.rejected', 'app/cash_flow/rejected')),
        ] as $dir) {
            if (! is_dir($dir)) {
                continue;
            }
            foreach (File::files($dir) as $file) {
                if (str_ends_with($file->getFilename(), '.error.txt')) {
                    $rejectedErrorFiles[] = [
                        'name' => $file->getFilename(),
                        'dir' => basename(dirname($dir)).'/'.basename($dir),
                        'modified' => \Carbon\Carbon::createFromTimestamp($file->getMTime(), 'UTC')->timezone('Asia/Kolkata')->format('d M Y, H:i').' IST',
                    ];
                }
            }
        }

        $totalTxns = DB::table('bank_transactions')->count();
        $indexedRefs = DB::table('bank_transactions')->whereNotNull('brs_references_indexed_at')->count();
        $withPid = DB::table('bank_transactions')->whereNotNull('payment_identity')->where('payment_identity', '!=', '')->count();

        $diskFree = @disk_free_space(base_path());
        $diskTotal = @disk_total_space(base_path());
        $diskFreeGb = is_numeric($diskFree) ? round($diskFree / 1073741824, 1) : null;
        $diskTotalGb = is_numeric($diskTotal) && $diskTotal > 0 ? round($diskTotal / 1073741824, 1) : null;
        $diskFreePct = ($diskFreeGb !== null && $diskTotalGb) ? round(100 * $diskFree / $diskTotal, 1) : null;

        $latestBackup = null;
        foreach ([storage_path('app/backups'), storage_path('backups'), base_path('backups')] as $bDir) {
            if (! is_dir($bDir)) {
                continue;
            }
            foreach (File::files($bDir) as $bf) {
                $name = $bf->getFilename();
                if (! preg_match('/\.(sql|sqlite|gz|zip|tar|bak)$/i', $name)) {
                    continue;
                }
                if ($latestBackup === null || $bf->getMTime() > $latestBackup['mtime']) {
                    $latestBackup = [
                        'name' => $name,
                        'mtime' => $bf->getMTime(),
                        'modified_ist' => \Carbon\Carbon::createFromTimestamp($bf->getMTime(), 'UTC')->timezone('Asia/Kolkata')->format('d M Y, H:i').' IST',
                        'size_mb' => round($bf->getSize() / 1048576, 2),
                    ];
                }
            }
        }

        $failedBreakdown = [];
        if (Schema::hasTable('failed_jobs')) {
            foreach (DB::table('failed_jobs')->orderByDesc('id')->limit(500)->get(['exception', 'failed_at']) as $fj) {
                $firstLine = \Illuminate\Support\Str::limit(trim((string) strtok((string) $fj->exception, "\n")), 120);
                if (! isset($failedBreakdown[$firstLine])) {
                    $failedBreakdown[$firstLine] = ['count' => 0, 'latest' => (string) $fj->failed_at];
                }
                $failedBreakdown[$firstLine]['count']++;
            }
        }

        $metrics = [
            'worker_running' => $workerRunning,
            'worker_pid' => $workerPid ?: null,
            'disk_free_gb' => $diskFreeGb,
            'disk_total_gb' => $diskTotalGb,
            'disk_free_pct' => $diskFreePct,
            'latest_backup' => $latestBackup,
            'failed_breakdown' => $failedBreakdown,
            'pending_jobs' => Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0,
            'failed_jobs' => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0,
            'total_transactions' => $totalTxns,
            'indexed_transactions' => $indexedRefs,
            'unindexed_transactions' => max(0, $totalTxns - $indexedRefs),
            'with_payment_identity' => $withPid,
            'missing_payment_identity' => max(0, $totalTxns - $withPid),
            'reference_keys' => Schema::hasTable('bank_transaction_references') ? DB::table('bank_transaction_references')->count() : 0,
            'bank_files' => DB::table('bank_files')->selectRaw('status, COUNT(*) as c')->groupBy('status')->pluck('c', 'status')->all(),
            'account_mappings' => Schema::hasTable('bank_account_mappings') ? DB::table('bank_account_mappings')->count() : 0,
            'bank_statements' => Schema::hasTable('bank_statements') ? DB::table('bank_statements')->count() : 0,
            'erp_cash_books' => Schema::hasTable('erp_cash_books') ? DB::table('erp_cash_books')->count() : 0,
            'direct_brs_sessions' => Schema::hasTable('direct_brs_sessions') ? DB::table('direct_brs_sessions')->count() : 0,
            'open_exceptions' => Schema::hasTable('exception_cases') ? DB::table('exception_cases')->where('status', 'open')->count() : 0,
            'users_total' => User::count(),
            'users_active' => User::where('is_active', true)->count(),
            'users_mfa_enabled' => User::where('mfa_enabled', true)->count(),
            'privileged_without_mfa' => User::where('is_active', true)->whereIn('role', ['ADMIN', 'SUPERUSER'])->where('mfa_enabled', false)->count(),
            'rejected_error_files' => $rejectedErrorFiles,
            'security_flags' => [
                'APP_ENV' => config('app.env'),
                'APP_DEBUG' => config('app.debug') ? 'true' : 'false',
                'LOG_LEVEL' => config('logging.channels.daily.level'),
                'SESSION_DRIVER' => config('session.driver'),
                'SESSION_ENCRYPT' => config('session.encrypt') ? 'true' : 'false',
                'SESSION_SECURE_COOKIE' => config('session.secure') ? 'true' : 'false',
                'BRS_ROUNDING_TOLERANCE' => config('bankfiles.brs_rounding_tolerance'),
                'BRS_REQUIRE_MAKER_CHECKER' => config('bankfiles.brs_require_maker_checker') ? 'true' : 'false',
                'BRS_REQUIRE_STEP_UP' => config('bankfiles.brs_require_step_up') ? 'true' : 'false',
                'BRS_BLOCK_OVERLAPS' => config('bankfiles.brs_block_overlaps') ? 'true' : 'false',
                'MFA_REQUIRE_PRIVILEGED' => config('auth.mfa_require_privileged') ? 'true' : 'false',
            ],
        ];

        $recentLogins = AuditLog::query()
            ->whereIn('action', ['user_login_failed', 'user_login_locked', 'mfa_challenge_failed'])
            ->orderByDesc('id')
            ->limit(15)
            ->get();

        return view('admin.ops-health', compact('metrics', 'recentLogins'));
    }
}
