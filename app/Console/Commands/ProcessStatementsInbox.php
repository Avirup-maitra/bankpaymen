<?php

namespace App\Console\Commands;

use App\Jobs\ReconcileBankStatement;
use App\Models\BankStatement;
use App\Services\BankStatementImport;
use App\Services\StatementReconciliationService;
use App\Support\AutomationOwner;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class ProcessStatementsInbox extends Command
{
    protected $signature = 'statements:process-inbox
        {--user= : Owner user email (defaults to CASH_FLOW_OWNER_EMAIL or active ADMIN)}
        {--tolerance= : Value date matching tolerance in days (0-7, defaults to config bankfiles.statements.date_tolerance)}
        {--sync : Run Auto-BRS matching synchronously instead of queuing}';

    protected $description = 'Scan ICICI/SBI bank statement inbox folders, validate statements atomically, and run Auto-BRS matching';

    public function handle(BankStatementImport $importer, StatementReconciliationService $reconciler): int
    {
        $lock = Cache::lock('statements-inbox-processor', 600);
        if (! $lock->get()) {
            $this->warn('Another statement inbox run is currently active.');

            return self::SUCCESS;
        }

        try {
            $owner = AutomationOwner::resolve($this->option('user'), ['reconciliation.statements', 'reconciliation.run']);
            if (! $owner) {
                $this->error('No active user with reconciliation.statements and reconciliation.run access found. Configure CASH_FLOW_OWNER_EMAIL or pass --user.');

                return self::FAILURE;
            }

            $tolInput = $this->option('tolerance');
            $tolerance = $tolInput !== null
                ? max(0, min(7, (int) $tolInput))
                : max(0, min(7, (int) config('bankfiles.statements.date_tolerance', 3)));

            $sources = [
                'ICICI' => $this->resolvePath(config('bankfiles.statements.icici_inbox', 'app/bank_statements/icici/inbox')),
                'SBI' => $this->resolvePath(config('bankfiles.statements.sbi_inbox', 'app/bank_statements/sbi/inbox')),
            ];
            $processedDir = $this->resolvePath(config('bankfiles.statements.processed', 'app/bank_statements/processed'));
            $rejectedDir = $this->resolvePath(config('bankfiles.statements.rejected', 'app/bank_statements/rejected'));

            File::ensureDirectoryExists($processedDir, 0755, true);
            File::ensureDirectoryExists($rejectedDir, 0755, true);

            $succeeded = 0;
            $queued = 0;
            $failed = 0;

            foreach ($sources as $bankType => $inboxDir) {
                File::ensureDirectoryExists($inboxDir, 0755, true);

                $files = File::files($inboxDir);
                usort($files, fn ($a, $b) => strnatcasecmp($a->getFilename(), $b->getFilename()));

                foreach ($files as $file) {
                    $filename = $file->getFilename();
                    if (str_starts_with($filename, '.') || str_starts_with($filename, '~$')) {
                        continue;
                    }

                    $ext = strtolower($file->getExtension());
                    if (! in_array($ext, ['csv', 'xlsx', 'xls'], true)) {
                        $failed++;
                        $dest = $this->moveSourceFile($file->getPathname(), $rejectedDir, $bankType, 'unsupported');
                        @file_put_contents($dest.'.error.txt', 'Unsupported file extension. Expected CSV, XLS, or XLSX.'.PHP_EOL);
                        $this->warn("Rejected unsupported {$bankType} statement: {$filename}");
                        continue;
                    }

                    try {
                        if (! is_readable($file->getPathname())) {
                            throw new \RuntimeException('Statement file is not readable.');
                        }

                        $uploaded = new UploadedFile($file->getPathname(), $filename, null, null, true);
                        $accountHint = $this->extractAccountHint($filename);
                        $statements = $importer->import($owner, [$uploaded], $bankType, $accountHint);

                        foreach ($statements as $statement) {
                            if ($statement->status === 'imported') {
                                if ($this->option('sync')) {
                                    $reconciler->run($statement, $owner, $tolerance);
                                    $queued++;
                                } else {
                                    $changed = BankStatement::whereKey($statement->id)
                                        ->whereNotIn('status', ['queued', 'running', 'superseded'])
                                        ->update([
                                            'status' => 'queued',
                                            'failure_message' => null,
                                            'date_tolerance' => $tolerance,
                                        ]);
                                    if ($changed) {
                                        ReconcileBankStatement::dispatch($statement->id, $owner->id, $tolerance);
                                        $queued++;
                                    }
                                }
                            }
                        }

                        $this->moveSourceFile($file->getPathname(), $processedDir, $bankType, 'imported');
                        $succeeded++;
                        $this->info("Statement {$bankType} {$filename}: imported cleanly.");
                    } catch (\Throwable $e) {
                        $failed++;
                        $dest = $this->moveSourceFile($file->getPathname(), $rejectedDir, $bankType, 'error');
                        @file_put_contents($dest.'.error.txt', $e->getMessage().PHP_EOL);
                        $this->error("Rejected {$bankType} statement {$filename}: ".$e->getMessage());
                    }
                }
            }

            $this->info("Statement inbox done: {$succeeded} succeeded ({$queued} Auto-BRS runs triggered), {$failed} rejected.");

            return $failed > 0 && $succeeded === 0 ? self::FAILURE : self::SUCCESS;
        } finally {
            $lock->release();
        }
    }

    private function extractAccountHint(string $filename): ?string
    {
        if (preg_match('/^(?:acc?(?:ount)?[_-]?)?([0-9]{6,25})[_-]/i', $filename, $m)) {
            return $m[1];
        }

        return null;
    }

    private function moveSourceFile(string $sourcePath, string $archiveRoot, string $bankType, string $prefix): string
    {
        $targetDir = rtrim($archiveRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.strtolower($bankType).DIRECTORY_SEPARATOR.now()->format('Y-m-d');
        File::ensureDirectoryExists($targetDir, 0755, true);

        $targetPath = $targetDir.DIRECTORY_SEPARATOR.$prefix.'_'.now()->format('His').'_'.basename($sourcePath);
        if (File::exists($targetPath)) {
            $targetPath .= '_'.Str::random(6);
        }

        if (! @rename($sourcePath, $targetPath)) {
            if (@copy($sourcePath, $targetPath)) {
                @unlink($sourcePath);
            }
        }

        return $targetPath;
    }

    private function resolvePath(string $path): string
    {
        if (Str::startsWith($path, DIRECTORY_SEPARATOR) || preg_match('/^[A-Za-z]:[\\\\\/]/', $path)) {
            return $path;
        }

        return storage_path($path);
    }
}
