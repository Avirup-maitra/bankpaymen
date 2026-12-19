<?php
namespace App\Services;
use App\Models\BankFile;
use App\Models\BulkUploadSession;
use App\Models\User;
use App\Imports\BankFileImport;
use App\Imports\FastIciciBankFileImport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Support\Str;
class BankFileService {
    public function handleUpload(UploadedFile $file, ?User $user, string $sourceType = 'MANUAL', string $bankType = 'ICICI', ?BulkUploadSession $bulkUploadSession = null, bool $replaceExisting = false): BankFile {
        $filename = basename($file->getClientOriginalName());
        $hash = hash_file('sha256', $file->getRealPath());
        $same = BankFile::where('file_hash', $hash)->first();
        if ($same && $same->stored_path && Storage::exists($same->stored_path)) throw new \RuntimeException('Identical file already exists (ID '.$same->id.').');
        $older = BankFile::where('bank_type',$bankType)->where('original_filename',$filename)->latest('id')->first();
        $path = $file->storeAs('bank_uploads/'.date('Y/m'), Str::uuid().'.'.$file->getClientOriginalExtension());
        if (!$path || !Storage::exists($path)) throw new \RuntimeException('Upload could not be stored.');
        try {
            self::ensureReadablePermissions($path);
            return DB::transaction(function() use ($same,$older,$path,$filename,$sourceType,$bankType,$hash,$user,$bulkUploadSession) {
                if ($same) {
                    // Restore missing bytes without deleting payment history or changing ownership.
                    $same->update(['stored_path'=>$path]);
                    $result = $same;
                } else {
                    $result = BankFile::create(['original_filename'=>$filename,'stored_path'=>$path,'source_type'=>$sourceType,'bank_type'=>$bankType,'received_at'=>now(),'status'=>'RECEIVED','file_hash'=>$hash,'created_by'=>$user?->id,'bulk_upload_session_id'=>$bulkUploadSession?->id,'supersedes_id'=>$older?->id]);
                }
                \App\Models\AuditLog::create(['user_id'=>$user?->id,'action'=>$same ? 'bank_file_restored' : 'bank_file_uploaded','entity_type'=>'BankFile','entity_id'=>$result->id,'metadata'=>['supersedes_id'=>$older?->id],'ip_address'=>request()?->ip()]);
                return $result;
            });
        } catch (\Throwable $e) { Storage::delete($path); throw $e; }
    }
    public function processFile(BankFile $bankFile, bool $syncCrossModules = true) {
        $lock=Cache::lock('bank_file_processing_'.$bankFile->id,3660);
        if (!$lock->get()) return;
        try {
        $bankFile->refresh();
        if (in_array($bankFile->status,['PROCESSED','PARTIAL','REJECTED']) && $bankFile->total_rows>0) return;
        $bankFile->update(['status'=>'PROCESSING']);
        try {
            DB::transaction(function() use ($bankFile) {
                $file = BankFile::whereKey($bankFile->id)->lockForUpdate()->firstOrFail();
                if (in_array($file->status, ['PROCESSED','PARTIAL','REJECTED']) && $file->total_rows > 0) return;
                if ($file->transactions()->withTrashed()->exists()) throw new \RuntimeException('Existing partial records require review; automatic retry will not overwrite history.');
                $file->update(['status'=>'PROCESSING','error_summary'=>null]);
                $this->repairStoredPath($file);
                if (!$file->stored_path || !Storage::exists($file->stored_path)) throw new \RuntimeException('Stored source file is missing. Restore the original file before retrying.');
                $this->updateProgressStage($file,'reading','Reading and validating bank response',15);
                if ($file->bank_type === 'SBI') {
                    (new \App\Imports\SBIBankFileImport($file))->import(Storage::path($file->stored_path));
                } elseif (!(new FastIciciBankFileImport($file))->import(Storage::path($file->stored_path))) {
                    $import = new BankFileImport($file);
                    Excel::import($import, $file->stored_path);
                    $import->finish();
                }
                $file->refresh();
                if (!$file->total_rows) throw new \RuntimeException('No transaction rows found. Check the selected bank and file layout.');
                // SQL totals reflect records that actually reached this transaction.
                $ok = $file->transactions()->where('import_status','OK')->count();
                $rejected = $file->errors()->distinct()->count('row_number');
                $file->update(['success_rows'=>$ok,'rejected_rows'=>$rejected,'total_rows'=>$ok+$rejected,'total_amount'=>$file->transactions()->where('import_status','OK')->sum('amount'),'status'=>$rejected ? ($ok ? 'PARTIAL':'REJECTED') : 'PROCESSED','processed_at'=>now()]);
                PaymentHistory::indexFile($file);
                app(BrsResponseReferenceIndex::class)->pending(null, $file->id);
            });
        } catch (\Throwable $e) {
            $bankFile->refresh();
            $bankFile->update(['status'=>'FAILED','error_summary'=>mb_strcut($e->getMessage(), 0, 60000, 'UTF-8'),'processed_at'=>now()]);
            $this->updateProgressStage($bankFile,'failed',$e->getMessage(),100);
            throw $e;
        }
        $bankFile->refresh();
        $this->updateProgressStage($bankFile,'completed','File processing completed',100);
        if ($bankFile->created_by) {
            if ($syncCrossModules) {
                app(JobModuleLinkService::class)->syncOwner((int) $bankFile->created_by);
            }
            if ($owner = User::find($bankFile->created_by)) {
                if ($syncCrossModules) {
                    try {
                        app(\App\Modules\JobCashFlow\Services\IncrementalSyncService::class)->recomputePriorities($owner, false);
                    } catch (\Throwable $e) {
                        \Log::warning('Priority refresh after bank import failed', ['file_id' => $bankFile->id, 'error' => $e->getMessage()]);
                    }
                }
                try {
                    $owner->notify(new \App\Notifications\BankFileProcessed($bankFile));
                } catch (\Throwable $e) {
                    \Log::warning('Processing notification failed', ['file_id' => $bankFile->id]);
                }
            }
        }
        } finally { $lock->release(); }
    }
    /**
     * Ensure newly written upload directories and files remain readable across web and worker users.
     */
    public static function ensureReadablePermissions(string $relativePath): void
    {
        if (!preg_match('~\Abank_uploads/\d{4}/(?:0[1-9]|1[0-2])/[^/\\\\]+\z~D', $relativePath)) {
            throw new \InvalidArgumentException('Invalid bank upload path.');
        }

        $disk = Storage::disk('local');
        $fullPath = $disk->path($relativePath);
        $month = dirname($fullPath);
        $year = dirname($month);
        if (PHP_OS_FAMILY !== 'Windows') {
            // Retain the shared group on rollover even under a restrictive web umask.
            // chmod also sets the effective mask of inherited named worker ACLs.
            foreach ([$disk->path('bank_uploads'), $year, $month] as $dir) {
                if (!is_dir($dir) || is_link($dir)) {
                    throw new \RuntimeException('Invalid private bank upload directory.');
                }
                $mode = fileperms($dir) & 02777;
                if ($mode !== 02770 && !@chmod($dir, 02770)) {
                    // An administrator may own the parent. Do not reject working
                    // access through a named ACL just because chmod is forbidden.
                    Log::warning('Bank upload directory permissions are managed externally.', ['directory' => $dir]);
                }
            }
            if (!is_file($fullPath) || is_link($fullPath)) {
                throw new \RuntimeException('Invalid private bank upload file.');
            }
            if ((fileperms($fullPath) & 0777) !== 0660 && !@chmod($fullPath, 0660)) {
                throw new \RuntimeException('Cannot set private bank upload permissions. Check the upload owner and worker ACL.');
            }
        }
        clearstatcache(true, $fullPath);
        if (!is_file($fullPath) || !is_readable($fullPath)) {
            throw new \RuntimeException('The saved bank upload could not be read by the uploader.');
        }
    }

    /**
     * Yield relativePath => absolutePath for readable files under bank_uploads,
     * safely skipping any unreadable subdirectories.
     *
     * @return \Generator<string, string>
     */
    public static function readableBankUploadFiles(string $baseRelativeDir = 'bank_uploads'): \Generator
    {
        $disk = Storage::disk('local');
        $rootPath = rtrim($disk->path($baseRelativeDir), DIRECTORY_SEPARATOR);

        if (!is_dir($rootPath) || !is_readable($rootPath)) {
            if (is_dir($rootPath)) {
                Log::warning('Skipping unreadable storage directory', ['path' => $rootPath]);
            }

            return;
        }

        $queue = [['rel' => trim($baseRelativeDir, '/'), 'abs' => $rootPath]];

        while (!empty($queue)) {
            $current = array_shift($queue);

            try {
                $iterator = new \FilesystemIterator(
                    $current['abs'],
                    \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_FILEINFO
                );
            } catch (\Throwable $e) {
                Log::warning('Skipping unreadable storage directory', [
                    'path' => $current['abs'],
                    'error' => $e->getMessage(),
                ]);

                continue;
            }

            foreach ($iterator as $item) {
                $relPath = $current['rel'] . '/' . $item->getFilename();
                $absPath = $item->getPathname();

                if ($item->isLink()) {
                    continue;
                }

                if ($item->isDir()) {
                    if (is_readable($absPath)) {
                        $queue[] = ['rel' => $relPath, 'abs' => $absPath];
                    } else {
                        Log::warning('Skipping unreadable storage directory', ['path' => $absPath]);
                    }

                    continue;
                }

                if ($item->isFile() && is_readable($absPath)) {
                    yield $relPath => $absPath;
                }
            }
        }
    }

    private function repairStoredPath(BankFile $bankFile): void
    {
        $storedPath = $bankFile->stored_path;

        if ($storedPath && $storedPath !== '0' && $storedPath !== 0) {
            $fullPath = Storage::path($storedPath);
            // Queue workers are long lived. Probe the actual open after a permissions
            // repair instead of relying on cached filesystem metadata.
            clearstatcache(true, $fullPath);
            if (is_file($fullPath)) {
                $stream = @fopen($fullPath, 'rb');
                if ($stream === false) {
                    Log::error('Bank upload read denied.', [
                        'file_id' => $bankFile->id,
                        'worker_uid' => function_exists('posix_geteuid') ? posix_geteuid() : null,
                        'file_uid' => @fileowner($fullPath),
                        'file_gid' => @filegroup($fullPath),
                        'mode' => sprintf('%04o', fileperms($fullPath) & 07777),
                    ]);
                    throw new \RuntimeException('Stored source file is not readable. Repair the queue worker access to private bank uploads and retry this file.');
                }
                fclose($stream);

                return;
            }

            $parentDir = dirname($fullPath);
            if (is_dir($parentDir) && !is_readable($parentDir)) {
                throw new \RuntimeException("Stored source directory is not readable: {$parentDir}");
            }
        }

        if (empty($bankFile->file_hash)) {
            return;
        }

        foreach (self::readableBankUploadFiles() as $relativePath => $absolutePath) {
            if (hash_file('sha256', $absolutePath) === $bankFile->file_hash) {
                $bankFile->update(['stored_path' => $relativePath]);
                return;
            }
        }
    }

    private function updateProgressStage(BankFile $bankFile, string $stage, string $message, int $percentage): void
    {
        Cache::put("bank_file_progress_{$bankFile->id}", [
            'bank_file_id' => $bankFile->id,
            'filename' => $bankFile->original_filename,
            'bank_type' => $bankFile->bank_type,
            'status' => $bankFile->status,
            'stage' => $stage,
            'stage_message' => $message,
            'total_rows' => $bankFile->total_rows,
            'success_rows' => $bankFile->success_rows,
            'rejected_rows' => $bankFile->rejected_rows,
            'total_amount' => $bankFile->total_amount,
            'percentage' => $percentage,
            'timestamp' => now(),
        ], now()->addHours(24));
    }
}
