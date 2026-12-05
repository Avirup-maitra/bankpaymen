<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\JobCashFlow\Services\CashFlowBaselineImport;
use App\Modules\JobCashFlow\Services\CashFlowBatchImport;
use App\Modules\JobCashFlow\Services\CashFlowConsolidatedImport;
use App\Modules\JobCashFlow\Services\CashFlowImport;
use App\Modules\JobCashFlow\Services\IncrementalSyncService;
use App\Modules\JobCashFlow\Services\JobSbuMappingImport;
use App\Services\JobModuleLinkService;
use App\Support\AutomationOwner;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use PhpOffice\PhpSpreadsheet\IOFactory;

class ProcessCashFlowInbox extends Command
{
    protected $signature = 'cash-flow:process-inbox {--user= : Email of the owner user for imported cash flow files} {--dry-run : List queued inbox files without importing}';

    protected $description = 'Automated watched-folder ingestion for Oracle EBS R12.2 single-job XLS/XLSX, ZIP batches, consolidated multi-job feeds and job baselines';

    public function handle(
        CashFlowImport $singleImporter,
        CashFlowBatchImport $batchImporter,
        CashFlowConsolidatedImport $consolidatedImporter,
        CashFlowBaselineImport $baselineImporter,
        JobSbuMappingImport $sbuImporter,
        IncrementalSyncService $incrementalSync,
        JobModuleLinkService $linker
    ): int {
        $lock = Cache::lock('cash-flow-inbox-processor', 600);
        if (! $lock->get()) {
            $this->warn('Another cash-flow inbox run is currently active.');

            return self::SUCCESS;
        }

        try {
            $inboxDir = storage_path(config('bankfiles.cash_flow.inbox', 'app/cash_flow/inbox'));
            $processedDir = storage_path(config('bankfiles.cash_flow.processed', 'app/cash_flow/processed'));
            $rejectedDir = storage_path(config('bankfiles.cash_flow.rejected', 'app/cash_flow/rejected'));

            foreach ([$inboxDir, $processedDir, $rejectedDir] as $dir) {
                if (! is_dir($dir)) {
                    @mkdir($dir, 0755, true);
                }
            }

            $files = glob($inboxDir.DIRECTORY_SEPARATOR.'*.{xlsx,xls,zip,csv}', GLOB_BRACE) ?: [];
            sort($files, SORT_NATURAL | SORT_FLAG_CASE);

            if ($files === []) {
                $this->info('No pending files in '.$inboxDir);

                return self::SUCCESS;
            }

            if ($this->option('dry-run')) {
                foreach ($files as $f) {
                    $this->line('Pending: '.basename($f));
                }

                return self::SUCCESS;
            }

            $owner = $this->resolveOwner();
            if (! $owner) {
                $this->error('No active user with cash-flow.import permission found. Pass --user=email or configure CASH_FLOW_OWNER_EMAIL.');

                return self::FAILURE;
            }

            $anySyncedNeeded = false;
            $succeeded = 0;
            $failed = 0;

            foreach ($files as $path) {
                if (! is_file($path) || ! is_readable($path)) {
                    continue;
                }
                $filename = basename($path);
                if (str_starts_with($filename, '.') || str_starts_with($filename, '~$')) {
                    continue;
                }

                $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
                $uploaded = new UploadedFile($path, $filename, null, null, true);

                try {
                    if ($ext === 'zip') {
                        $res = $batchImporter->importFiles($owner, [$uploaded], false);
                        if ($res['failed'] > 0 && $res['imported'] === 0 && $res['reused'] === 0) {
                            throw new \RuntimeException($res['errors'][0]['message'] ?? 'ZIP batch failed.');
                        }
                        if ($res['imported'] > 0 || $res['reused'] > 0) {
                            $anySyncedNeeded = true;
                        }
                        $this->info("ZIP {$filename}: {$res['imported']} imported, {$res['reused']} reused, {$res['failed']} failed.");
                    } else {
                        $kind = $this->detectFeedKind($path, $ext);
                        if ($kind === 'delta') {
                            $res = $incrementalSync->importDeltaFile($owner, $uploaded, 'inbox', false);
                            $anySyncedNeeded = true;
                            $this->info("Delta {$filename}: {$res['jobs_updated']} job(s) updated, {$res['rows_inserted']} inserted, {$res['rows_skipped_duplicate']} skipped.");
                        } elseif ($kind === 'sbu') {
                            $res = $sbuImporter->importUploaded($owner, $uploaded);
                            $this->info("SBU Master {$filename}: {$res['upserted']} job(s) across {$res['sbu_count']} SBU(s).");
                        } elseif ($kind === 'baseline') {
                            $res = $baselineImporter->import($owner, $uploaded);
                            $this->info("Baseline {$filename}: {$res['updated']} job profile(s) updated.");
                        } elseif ($kind === 'consolidated') {
                            $res = $consolidatedImporter->import($owner, $uploaded, false);
                            $anySyncedNeeded = true;
                            $this->info("Consolidated {$filename}: {$res['jobs_created']} jobs created, {$res['jobs_reused']} reused.");
                        } else {
                            $report = $singleImporter->import($owner, $uploaded, null, false);
                            $anySyncedNeeded = true;
                            $this->info("Workbook {$filename}: job {$report->job_code} ready.");
                        }
                    }

                    $this->moveFile($path, $processedDir.DIRECTORY_SEPARATOR.date('Ymd_His').'_'.$filename);
                    $succeeded++;
                } catch (\Throwable $e) {
                    $failed++;
                    $this->error("Rejected {$filename}: ".$e->getMessage());
                    $dest = $rejectedDir.DIRECTORY_SEPARATOR.date('Ymd_His').'_'.$filename;
                    $this->moveFile($path, $dest);
                    @file_put_contents($dest.'.error.txt', $e->getMessage().PHP_EOL);
                }
            }

            if ($anySyncedNeeded) {
                $linker->syncOwner($owner->id);
            }

            $this->info("Cash-flow inbox done: {$succeeded} succeeded, {$failed} rejected.");

            return $failed > 0 && $succeeded === 0 ? self::FAILURE : self::SUCCESS;
        } finally {
            $lock->release();
        }
    }

    private function resolveOwner(): ?User
    {
        return AutomationOwner::resolve($this->option('user'), ['cash-flow.import']);
    }

    private function detectFeedKind(string $path, string $ext): string
    {
        $header = [];
        if ($ext === 'csv') {
            $handle = fopen($path, 'rb');
            if ($handle) {
                try {
                    $first = fgetcsv($handle, null, ',', '"', '') ?: [];
                    if ($first) {
                        $first[0] = preg_replace('/^\xEF\xBB\xBF/', '', $first[0] ?? '');
                    }
                    $header = array_map(fn ($v) => strtolower(trim(str_replace(' ', '_', (string) $v))), $first);
                } finally {
                    fclose($handle);
                }
            }
            if ($header === CashFlowBaselineImport::HEADERS) {
                return 'baseline';
            }
            if (JobSbuMappingImport::matchesHeaders($header)) {
                return 'sbu';
            }
            if (IncrementalSyncService::matchesDeltaHeaders($header)) {
                return 'delta';
            }

            return 'consolidated';
        }

        $prefix = file_get_contents($path, false, null, 0, 2048) ?: '';
        if (! preg_match('/<(?:!doctype\s+html|html|table)\b/i', $prefix)) {
            try {
                $reader = IOFactory::createReaderForFile($path);
                $reader->setReadDataOnly(true);
                $book = $reader->load($path);
                try {
                    $row = $book->getActiveSheet()->rangeToArray('A1:O1', null, false, false, false)[0] ?? [];
                    $header = array_map(fn ($v) => strtolower(trim(str_replace(' ', '_', (string) $v))), $row);
                } finally {
                    $book->disconnectWorksheets();
                }
            } catch (\Throwable) {
                // Fall back to single-job parser
            }
        }

        if (array_slice($header, 0, count(CashFlowBaselineImport::HEADERS)) === CashFlowBaselineImport::HEADERS) {
            return 'baseline';
        }
        if (JobSbuMappingImport::matchesHeaders($header)) {
            return 'sbu';
        }
        if (IncrementalSyncService::matchesDeltaHeaders($header)) {
            return 'delta';
        }
        if ($header === CashFlowConsolidatedImport::REQUIRED_HEADERS) {
            return 'consolidated';
        }

        return 'single';
    }

    private function moveFile(string $from, string $to): void
    {
        if (! @rename($from, $to)) {
            if (@copy($from, $to)) {
                @unlink($from);
            }
        }
    }
}
