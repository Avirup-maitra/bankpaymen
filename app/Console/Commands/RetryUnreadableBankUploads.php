<?php

namespace App\Console\Commands;

use App\Jobs\ProcessBankFile;
use App\Models\BankFile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class RetryUnreadableBankUploads extends Command
{
    protected $signature = 'bank-files:retry-unreadable {month : Upload folder YYYY/MM or all}
        {--all-failed : Include every FAILED ICICI/SBI upload, including scheduled imports}
        {--list-months : Print affected folders and the current upload month as JSON without importing}
        {--count-failed : Print the number of remaining failures without importing}
        {--id=* : Restrict to these bank file IDs}
        {--apply : Process verified files now under the current worker login}';

    protected $description = 'Verify ICICI and SBI files after an access repair. Defaults to unreadable bulk failures and preview only.';

    public function handle(): int
    {
        $month = $this->argument('month');
        $ids = $this->option('id');
        if (($month !== 'all' && !preg_match('~^[0-9]{4}/(?:0[1-9]|1[0-2])$~D', $month))
            || array_sum([$this->option('list-months'), $this->option('count-failed'), $this->option('apply')]) > 1
            || array_filter($ids, fn ($id) => !ctype_digit((string) $id) || (int) $id < 1)
            || config('filesystems.default') !== 'local') {
            $this->error('Use YYYY/MM or all and positive IDs on the local disk. List, count and apply are separate actions.');
            return self::INVALID;
        }

        $query = BankFile::where('status', 'FAILED')
            ->whereIn('bank_type', ['SBI', 'ICICI'])
            ->when($month !== 'all', fn ($q) => $q->where('stored_path', 'like', "bank_uploads/$month/%"))
            ->when($ids, fn ($q) => $q->whereIn('id', $ids));
        if (!$this->option('all-failed')) {
            $query->whereNotNull('bulk_upload_session_id')
                ->where(fn ($q) => $q->where('error_summary', 'like', 'Stored source file is not readable%')
                    ->orWhere('error_summary', 'like', 'Stored source directory is not readable%'));
        }
        if ($this->option('count-failed')) {
            $this->line((string) $query->count());
            return self::SUCCESS;
        }
        if ($this->option('list-months')) {
            $months = [date('Y/m') => true];
            foreach ($query->select('id', 'stored_path')->lazyById(500) as $file) {
                if ($folder = $this->folder($file)) {
                    $months[$folder] = true;
                }
            }
            $this->line(json_encode(array_keys($months), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            return self::SUCCESS;
        }

        $checked = $blocked = $processed = 0;
        foreach ($query->lazyById(100) as $file) {
            $checked++;
            if ($reason = $this->holdReason($file)) {
                $this->warn("Held #{$file->id} ({$file->bank_type}). $reason");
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

    private function folder(BankFile $file): ?string
    {
        return preg_match('~\Abank_uploads/([0-9]{4}/(?:0[1-9]|1[0-2]))/(?!\.{1,2}\z)[^/\\\\\x00-\x1f]+\z~',
            $file->stored_path, $match) ? $match[1] : null;
    }

    private function holdReason(BankFile $file): ?string
    {
        if (!$this->folder($file)) {
            return 'Invalid private upload path.';
        }
        $path = Storage::disk('local')->path($file->stored_path);
        clearstatcache(true);
        foreach ([$path, dirname($path), dirname($path, 2), dirname($path, 3)] as $part) {
            if (is_link($part)) {
                return 'Linked source or upload directory.';
            }
        }
        if (!is_file($path) || !is_readable($path) || (@stat($path)['nlink'] ?? 0) !== 1) {
            return 'Missing, unreadable or multiply linked original.';
        }
        if ($file->total_rows || $file->success_rows || $file->rejected_rows
            || $file->transactions()->withTrashed()->exists() || $file->errors()->exists()) {
            return 'Existing rows or processing errors require review.';
        }
        if (!$file->file_hash || !hash_equals($file->file_hash, (string) @hash_file('sha256', $path))) {
            return 'Original checksum missing or changed.';
        }
        return null;
    }
}
