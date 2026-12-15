<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class PruneExportOutbox extends Command
{
    protected $signature = 'exports:prune-outbox {--days=14 : Delete scheduled transactions_today_*.xlsx files older than this many days} {--dry-run : List files without deleting}';

    protected $description = 'Prune old scheduled transactions_today_*.xlsx exports from the outbox while preserving BRS packs and manual exports.';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $dryRun = (bool) $this->option('dry-run');
        $outbox = storage_path((string) config('bankfiles.export_outbox', 'app/exports/outbox'));

        if (! is_dir($outbox)) {
            $this->info("Outbox directory does not exist: {$outbox}");

            return self::SUCCESS;
        }

        $cutoff = now()->subDays($days)->getTimestamp();
        $deleted = 0;
        $bytes = 0;

        foreach (File::files($outbox) as $file) {
            $name = $file->getFilename();
            // Strictly scope deletion to recurring scheduled daily snapshot exports.
            if (! str_starts_with($name, 'transactions_today_') || ! str_ends_with($name, '.xlsx')) {
                continue;
            }
            if ($file->getMTime() >= $cutoff) {
                continue;
            }
            $size = $file->getSize();
            if ($dryRun) {
                $this->line("[DRY RUN] Would delete {$name} ({$size} bytes)");
            } else {
                File::delete($file->getPathname());
            }
            $deleted++;
            $bytes += $size;
        }

        $this->info(($dryRun ? 'Dry run: ' : 'Pruned ')."{$deleted} file(s) (".round($bytes / 1024, 1).' KB).');

        return self::SUCCESS;
    }
}
