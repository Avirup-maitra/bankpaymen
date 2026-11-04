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

        $pending = DB::table('jobs')->count();
        $failed = DB::table('failed_jobs')->count();
        $this->info("Queue: pending={$pending}, failed={$failed}");

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
