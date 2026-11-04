<?php

namespace App\Console\Commands;

use App\Models\BankFile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class RepairStoredBankFilePaths extends Command
{
    protected $signature = 'bank:repair-stored-paths {--dry-run : Report only}';

    protected $description = 'Repair bank_files rows whose stored_path is invalid by matching file hash in storage';

    public function handle(): int
    {
        $disk = Storage::disk('local');
        $files = $disk->allFiles('bank_uploads');

        $map = [];
        foreach ($files as $rel) {
            $abs = $disk->path($rel);
            if (!is_file($abs) || !is_readable($abs)) {
                continue;
            }
            $hash = hash_file('sha256', $abs);
            if (!isset($map[$hash])) {
                $map[$hash] = $rel;
            }
        }

        $targets = BankFile::where(function ($q) {
            $q->where('stored_path', '0')
                ->orWhere('stored_path', '')
                ->orWhereNull('stored_path');
        })->get();

        $repaired = 0;
        $unrecoverable = 0;

        foreach ($targets as $bankFile) {
            if (!isset($map[$bankFile->file_hash])) {
                $unrecoverable++;
                continue;
            }

            if ($this->option('dry-run')) {
                $this->line("Would repair BankFile #{$bankFile->id} -> {$map[$bankFile->file_hash]}");
                $repaired++;
                continue;
            }

            $bankFile->update([
                'stored_path' => $map[$bankFile->file_hash],
                'status' => 'RECEIVED',
                'error_summary' => null,
                'processed_at' => null,
            ]);
            $repaired++;
        }

        $this->info("Scanned storage files: " . count($files));
        $this->info("Candidate rows: " . $targets->count());
        $this->info("Repaired: $repaired");
        $this->warn("Unrecoverable (no matching file in storage): $unrecoverable");

        return self::SUCCESS;
    }
}
