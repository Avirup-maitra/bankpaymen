<?php

namespace App\Console\Commands;

use App\Jobs\ProcessBankFile;
use App\Models\BankFile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class RetryUnreadableBankUploads extends Command
{
    protected $signature = 'bank-files:retry-unreadable {month : Upload folder YYYY/MM}
        {--id=* : Restrict to these bank file IDs}
        {--apply : Process verified files now under the current worker login}';

    protected $description = 'Check failed ICICI and SBI bulk files after an access repair. Preview by default.';

    public function handle(): int
    {
        $month = $this->argument('month');
        $ids = $this->option('id');
        if (!preg_match('~^\d{4}/(?:0[1-9]|1[0-2])$~D', $month)
            || array_filter($ids, fn ($id) => !ctype_digit((string) $id) || (int) $id < 1)
            || config('filesystems.default') !== 'local') {
            $this->error('Use YYYY/MM and positive numeric IDs on the private local disk.');
            return self::INVALID;
        }

        $files = BankFile::where('status', 'FAILED')->whereNotNull('bulk_upload_session_id')
            ->whereIn('bank_type', ['SBI', 'ICICI'])
            ->where('stored_path', 'like', "bank_uploads/$month/%")
            ->where(fn ($q) => $q->where('error_summary', 'like', 'Stored source file is not readable%')
                ->orWhere('error_summary', 'like', 'Stored source directory is not readable%'))
            ->when($ids, fn ($q) => $q->whereIn('id', $ids))
            ->lazyById(100);

        $checked = $blocked = $processed = 0;
        $disk = Storage::disk('local');
        $directory = realpath($disk->path("bank_uploads/$month"));
        foreach ($files as $file) {
            $checked++;
            $path = $disk->path($file->stored_path);
            clearstatcache(true, $path);
            if (!$directory || dirname((string) realpath($path)) !== $directory || is_link($path)
                || !is_file($path) || !is_readable($path) || !$file->file_hash
                || !hash_equals($file->file_hash, (string) @hash_file('sha256', $path))
                || $file->total_rows > 0 || $file->transactions()->withTrashed()->exists() || $file->errors()->exists()) {
                $this->warn("Held #{$file->id}. Verify permissions, original hash and existing rows.");
                $blocked++;
                continue;
            }
            if (!$this->option('apply')) {
                $this->info("Verified {$file->bank_type} #{$file->id}. Preview only.");
                continue;
            }
            try {
                ProcessBankFile::dispatchSync($file);
                $file->refresh();
                if ($file->status !== 'PROCESSED') {
                    $this->warn("Check #{$file->id} ({$file->status}).");
                    $blocked++;
                    continue;
                }
                $processed++;
                $this->info("Processed {$file->bank_type} #{$file->id}.");
            } catch (\Throwable $e) {
                report($e);
                $blocked++;
                $this->error("Retry failed for #{$file->id}. Check processing history.");
            }
        }
        $this->line("Checked $checked, processed $processed, held for review $blocked.");
        return $blocked ? self::FAILURE : self::SUCCESS;
    }
}
