<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Services\ErpCashBookImportService;
use App\Services\ErpWorkbook;
use App\Services\JobModuleLinkService;
use App\Support\AutomationOwner;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class ProcessErpBrsInbox extends Command
{
    protected $signature = 'reconciliation:process-erp-inbox
        {--user= : Owner user email (defaults to CASH_FLOW_OWNER_EMAIL or active ADMIN)}
        {--side= : Amount side in ERP cash book report (debit or credit; defaults to bankfiles.erp_brs.default_side)}';

    protected $description = 'Scan ERP account master and ERP cash-book inbox folders and import new entries atomically';

    public function handle(
        ErpWorkbook $reader,
        ErpCashBookImportService $importer,
        JobModuleLinkService $linker
    ): int {
        $lock = Cache::lock('erp-brs-inbox-processor', 600);
        if (! $lock->get()) {
            $this->warn('Another ERP BRS inbox run is currently active.');

            return self::FAILURE;
        }

        try {
            $owner = AutomationOwner::resolve($this->option('user'), ['reconciliation.mapping', 'reconciliation.import']);
            if (! $owner) {
                $this->error('No active user with reconciliation.mapping and reconciliation.import permissions found.');

                return self::FAILURE;
            }

            $side = strtolower((string) ($this->option('side') ?: config('bankfiles.erp_brs.default_side', 'debit')));
            if (! in_array($side, ['debit', 'credit'], true)) {
                $side = 'debit';
            }

            $mappingDir = $this->resolvePath(config('bankfiles.erp_brs.mapping_inbox', 'app/erp_brs/mapping/inbox'));
            $cashbookDir = $this->resolvePath(config('bankfiles.erp_brs.cashbook_inbox', 'app/erp_brs/cashbook/inbox'));
            $processedDir = $this->resolvePath(config('bankfiles.erp_brs.processed', 'app/erp_brs/processed'));
            $rejectedDir = $this->resolvePath(config('bankfiles.erp_brs.rejected', 'app/erp_brs/rejected'));

            foreach ([$mappingDir, $cashbookDir, $processedDir, $rejectedDir] as $dir) {
                File::ensureDirectoryExists($dir, 0755, true);
            }

            $succeeded = 0;
            $failed = 0;
            $cashbookImported = 0;

            foreach (['mapping' => $mappingDir, 'cashbook' => $cashbookDir] as $kind => $dir) {
                $files = File::files($dir);
                usort($files, fn ($a, $b) => strnatcasecmp($a->getFilename(), $b->getFilename()));

                foreach ($files as $file) {
                    $filename = $file->getFilename();
                    if (str_starts_with($filename, '.') || str_starts_with($filename, '~$')) {
                        continue;
                    }

                    $ext = strtolower($file->getExtension());
                    if (! in_array($ext, ['csv', 'xlsx', 'xls'], true)) {
                        $failed++;
                        $dest = $this->moveSourceFile($file->getPathname(), $rejectedDir, $kind, 'unsupported');
                        @file_put_contents($dest.'.error.txt', 'Unsupported file extension. Expected CSV, XLS, or XLSX.'.PHP_EOL);
                        $this->warn("Rejected unsupported {$kind} file: {$filename}");
                        continue;
                    }

                    try {
                        if (! is_readable($file->getPathname())) {
                            throw new \RuntimeException('File is not readable by the scheduler user.');
                        }
                        $uploaded = new UploadedFile($file->getPathname(), $filename, null, null, true);
                        $fileHash = hash_file('sha256', $file->getPathname());
                        $batch = (string) Str::uuid();
                        $rowsCount = 0;

                        DB::transaction(function () use ($reader, $importer, $uploaded, $kind, $owner, $batch, $filename, $side, $fileHash, &$rowsCount) {
                            $rows = $reader->rows($uploaded);
                            if ($kind === 'mapping') {
                                $rowsCount = $importer->importMappings($owner, $rows);
                            } else {
                                $rowsCount = $importer->importCashBook($owner, $rows, $batch, $filename, $side, true, $fileHash, 'AUTO', false);
                            }
                            AuditLog::create([
                                'user_id' => $owner->id,
                                'action' => 'erp_'.$kind.'_imported',
                                'metadata' => ['batch_id' => $batch, 'rows' => $rowsCount, 'source' => 'auto_inbox', 'filename' => $filename],
                            ]);
                        });

                        if ($kind === 'cashbook' && $rowsCount > 0) {
                            $cashbookImported += $rowsCount;
                        }

                        $this->moveSourceFile($file->getPathname(), $processedDir, $kind, 'imported');
                        $succeeded++;
                        $this->info("ERP {$kind} {$filename}: imported {$rowsCount} row(s).");
                    } catch (\Throwable $e) {
                        $failed++;
                        $dest = $this->moveSourceFile($file->getPathname(), $rejectedDir, $kind, 'error');
                        @file_put_contents($dest.'.error.txt', $e->getMessage().PHP_EOL);
                        $this->error("Rejected {$kind} {$filename}: ".$e->getMessage());
                    }
                }
            }

            if ($cashbookImported > 0) {
                $linker->syncOwner($owner->id);
            }

            $this->info("ERP BRS inbox summary: files_ok={$succeeded}, cashbook_rows={$cashbookImported}, rejected={$failed}");

            return $failed > 0 ? self::FAILURE : self::SUCCESS;
        } finally {
            $lock->release();
        }
    }

    private function resolvePath(string $configuredPath): string
    {
        if (str_starts_with($configuredPath, '/') || preg_match('/^[A-Za-z]:[\\\\\\/]/', $configuredPath) === 1) {
            return rtrim($configuredPath, '\\/');
        }

        return storage_path(trim($configuredPath, '\\/'));
    }

    private function moveSourceFile(string $sourcePath, string $targetDir, string $kind, string $tag): string
    {
        $subDir = $targetDir.DIRECTORY_SEPARATOR.$kind;
        File::ensureDirectoryExists($subDir, 0755, true);
        $base = pathinfo(basename($sourcePath), PATHINFO_FILENAME);
        $ext = pathinfo(basename($sourcePath), PATHINFO_EXTENSION);
        $dest = $subDir.DIRECTORY_SEPARATOR.now()->format('Ymd_His').'_'.$tag.'_'.Str::limit($base, 60, '').($ext ? '.'.$ext : '');
        if (! @rename($sourcePath, $dest)) {
            File::copy($sourcePath, $dest);
            @unlink($sourcePath);
        }

        return $dest;
    }
}

