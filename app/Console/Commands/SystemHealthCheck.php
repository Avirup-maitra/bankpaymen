<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class SystemHealthCheck extends Command
{
    protected $signature = 'system:health';

    protected $description = 'Check database, storage, and queue health';

    public function handle(): int
    {
        $ok = true;

        try {
            DB::select('SELECT 1');
            $this->info('Database: OK');
        } catch (\Throwable $e) {
            $this->error('Database: FAIL - ' . $e->getMessage());
            $ok = false;
        }

        $storagePath = Storage::disk('local')->path('');
        if (is_dir($storagePath) && is_writable($storagePath)) {
            $this->info('Storage: OK (' . $storagePath . ')');
        } else {
            $this->error('Storage: FAIL - not writable: ' . $storagePath);
            $ok = false;
        }

        if (!$ok) {
            return self::FAILURE;
        }

        $pending = DB::table('jobs')->count();
        $failed = DB::table('failed_jobs')->count();
        $this->info("Queue: pending={$pending}, failed={$failed}");

        $now = time();
        foreach (DB::table('jobs')->whereNull('reserved_at')->where('available_at', '<', $now - 300)
            ->selectRaw('queue, count(*) as waiting')->groupBy('queue')->get() as $row) {
            $this->error("{$row->queue} has {$row->waiting} unclaimed jobs overdue by more than five minutes.");
            $ok = false;
        }

        if ($directory = config('queue.worker_state_dir')) {
            foreach (array_filter(['default', config('queue.reconciliation_queue')]) as $queue) {
                $lastDrain = @filemtime("$directory/$queue.ok");
                $lock = @fopen("$directory/$queue.lock", 'r');
                $active = $lock && !flock($lock, LOCK_SH | LOCK_NB);
                if ($lock) {
                    fclose($lock);
                }
                if (!$active && $lastDrain < $now - 180) {
                    $this->error("$queue worker missed its last three checks.");
                    $ok = false;
                } else {
                    $this->info("$queue worker ".($active ? 'running' : 'checked in'));
                }
            }
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
