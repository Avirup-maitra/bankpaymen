<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DeploymentCheck extends Command
{
    protected $signature = 'payments:deployment-check';

    protected $description = 'Read-only readiness checks for bank payment operations, reconciliation and cash-flow modules';

    public function handle(): int
    {
        $checks = [];
        try {
            DB::select('SELECT 1');
            $checks['Database connection'] = true;
        } catch (\Throwable $e) {
            $checks['Database connection'] = false;
        }
        $checks['Valid APP_KEY configured'] = ! empty(config('app.key'));
        $checks['Writable storage'] = is_writable(storage_path()) && is_writable(storage_path('logs'));
        $checks['Private local upload disk'] = config('filesystems.default') === 'local';
        $checks['Queue retry interval > job timeout'] = (int) config('queue.connections.'.config('queue.default').'.retry_after', 0) > 3600;
        $checks['Explicit active ADMIN account'] = \App\Models\User::where('role', 'ADMIN')->where('is_active', true)->exists();
        $checks['Public registration disabled'] = ! config('auth.allow_registration');
        $checks['Production debug disabled'] = ! app()->environment('production') || ! config('app.debug');
        $checks['Production log level non-debug'] = ! app()->environment('production') || config('logging.channels.single.level') !== 'debug';
        $checks['Operations migration applied'] = Schema::hasTable('expected_payments');
        $checks['Bank statements migration applied'] = Schema::hasTable('bank_statements') && Schema::hasTable('bank_statement_lines');
        $checks['Two-book BRS migrations applied'] = Schema::hasTable('erp_cash_books')
            && Schema::hasTable('erp_cash_book_entries')
            && Schema::hasTable('direct_brs_sessions')
            && Schema::hasTable('direct_brs_erp_states')
            && Schema::hasTable('direct_brs_line_states')
            && Schema::hasTable('bank_transaction_references');
        $checks['Job cash flow migrations applied'] = Schema::hasTable('job_cash_flow_reports') && Schema::hasTable('job_cash_flow_profiles') && Schema::hasColumn('job_cash_flow_reports', 'is_consolidated');
        $checks['Job SBU master migration applied'] = Schema::hasTable('job_sbu_mappings');
        $checks['Incremental cash flow sync migrations applied'] = Schema::hasTable('cash_flow_sync_states') && Schema::hasTable('cash_flow_delta_logs');
        $checks['Cross-module job linking columns applied'] = Schema::hasColumn('job_cash_flow_lines', 'bank_transaction_id')
            && Schema::hasColumn('bank_transactions', 'job_code')
            && Schema::hasColumn('expected_payments', 'job_code');

        $manifestPath = public_path('build/manifest.json');
        $manifestOk = is_file($manifestPath);
        if ($manifestOk) {
            $manifest = json_decode((string) file_get_contents($manifestPath), true) ?: [];
            foreach ([
                'resources/css/app.css',
                'resources/js/app.js',
                'resources/js/payment-dashboard.js',
                'resources/js/job-cash-flow.js',
                'resources/js/job-cash-flow-workspace.js',
                'resources/js/ceo-dashboard.js',
            ] as $entry) {
                if (! isset($manifest[$entry])) {
                    $manifestOk = false;
                    break;
                }
            }
        }
        $checks['Built frontend assets'] = $manifestOk;

        $exposedData = array_filter(
            glob(public_path('*.{xlsx,xls,csv,txt,sql,zip}'), GLOB_BRACE) ?: [],
            fn (string $path) => basename($path) !== 'robots.txt'
        );
        $checks['No exposed data files in public/'] = count($exposedData) === 0;

        $checks['No development Vite server'] = ! app()->environment('production') || ! is_file(public_path('hot'));
        $checks['Production HTTPS URL'] = ! app()->environment('production') || str_starts_with(config('app.url', ''), 'https://');
        $checks['Production secure session cookie'] = ! app()->environment('production') || (bool) config('session.secure');
        $checks['Durable queue configured'] = in_array(config('queue.default'), ['database', 'redis', 'sqs', 'beanstalkd'], true);

        foreach ($checks as $label => $ok) {
            if (! app()->environment('production') && (str_starts_with($label, 'Production ') || $label === 'No development Vite server')) {
                $this->line('SKIP '.$label.' (local environment)');
                continue;
            }
            $this->line(($ok ? 'PASS ' : 'FAIL ').$label);
        }
        $this->warn('Also verify MySQL staging, actual worker process/cron, HTTPS, monitored backups, restore drill and source-format acceptance. These are not proven by this command.');

        return in_array(false, $checks, true) ? self::FAILURE : self::SUCCESS;
    }
}
