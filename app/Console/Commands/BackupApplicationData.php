<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

class BackupApplicationData extends Command
{
    protected $signature = 'app:backup-data {--retention=14 : Keep automated backups newer than this many days} {--dry-run : Preview backup paths and pruning without writing files}';

    protected $description = 'Create MySQL or SQLite database backup and private uploads archive in storage/app/backups with rolling retention';

    public function handle(): int
    {
        $retention = max(1, (int) $this->option('retention'));
        $dryRun = (bool) $this->option('dry-run');
        $backupDir = storage_path('app/backups');
        $stamp = now()->timezone('Asia/Kolkata')->format('Ymd_His');

        $dbFile = $backupDir."/db_{$stamp}.sql.gz";
        $storageFile = $backupDir."/storage_{$stamp}.tar.gz";
        $privateDir = config('filesystems.disks.local.root');

        $conn = config('database.default');
        $cfg = config("database.connections.{$conn}", []);
        $driver = (string) ($cfg['driver'] ?? '');
        $dbName = (string) ($cfg['database'] ?? '');

        if (!in_array($driver, ['mysql','sqlite'], true) || $dbName === '' || $dbName === ':memory:'
            || config('filesystems.default') !== 'local' || !is_dir($privateDir)) {
            $this->error('A persistent MySQL or SQLite database and readable local uploads directory are required.');
            return self::FAILURE;
        }
        if ($driver === 'sqlite') $dbFile = $backupDir."/db_{$stamp}.sqlite";
        if ($dryRun) {
            $this->info("[dry-run] Driver: {$driver} | Database: {$dbName}");
            $this->info("[dry-run] Would write DB dump: {$dbFile}");
            $this->info("[dry-run] Would write uploads archive: {$storageFile} (from {$privateDir})");
            $this->info("[dry-run] Retention: {$retention} days (always keeping 2 newest per prefix)");
            $this->pruneOld($backupDir, $retention, true);

            return self::SUCCESS;
        }

        if (! is_dir($backupDir)) {
            File::makeDirectory($backupDir, 0700, true);
        }

        if (is_file($dbFile) || is_file($storageFile)) {
            $this->error('Backup already exists for this timestamp.');
            return self::FAILURE;
        }

        $partial = $dbFile.'.part';
        $archive = $storageFile.'.part';
        foreach ([$partial, $archive] as $stale) {
            if (is_file($stale)) {
                @unlink($stale);
            }
        }
        try {
            if ($driver === 'sqlite') {
                \Illuminate\Support\Facades\DB::statement('VACUUM INTO ?', [$partial]);
                $check = new \PDO('sqlite:'.$partial);
                $ok = $check->query('PRAGMA integrity_check')->fetchColumn() === 'ok';
                unset($check);
                if (! $ok) {
                    throw new \RuntimeException('SQLite backup integrity check failed.');
                }
            } elseif (! $this->dumpMysql($cfg, $partial)) {
                return self::FAILURE;
            }
            if (! $this->archivePrivate($privateDir, $archive)) {
                return self::FAILURE;
            }
            chmod($partial, 0600);
            chmod($archive, 0600);
            if (! rename($partial, $dbFile)) {
                throw new \RuntimeException('Could not publish the database backup.');
            }
            if (! rename($archive, $storageFile)) {
                // Avoid leaving an orphaned DB dump without its matching uploads archive.
                @unlink($dbFile);
                throw new \RuntimeException('Could not publish the uploads archive.');
            }
            $this->info("Verified database and uploads written to {$backupDir}");
            $this->pruneOld($backupDir, $retention, false);
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        } finally {
            foreach ([$partial,$archive] as $file) if (is_file($file)) @unlink($file);
        }
    }

    /**
     * Write credentials to a short-lived 0600 option file so passwords never appear in CLI args or logs.
     *
     * @param  array<string, mixed>  $cfg
     */
    private function dumpMysql(array $cfg, string $outputPath): bool
    {
        $tmpCnf = tempnam(sys_get_temp_dir(), 'brs_my_');
        if ($tmpCnf === false) {
            $this->error('Unable to allocate temporary MySQL option file.');

            return false;
        }

        try {
            chmod($tmpCnf, 0600);
            $lines = ['[client]'];
            $escape = static fn (string $v): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $v).'"';
            if (! empty($cfg['host'])) {
                $lines[] = 'host='.$escape((string) $cfg['host']);
            }
            if (! empty($cfg['port'])) {
                $lines[] = 'port='.(int) $cfg['port'];
            }
            if (! empty($cfg['username'])) {
                $lines[] = 'user='.$escape((string) $cfg['username']);
            }
            if (array_key_exists('password', $cfg) && $cfg['password'] !== null && $cfg['password'] !== '') {
                $lines[] = 'password='.$escape((string) $cfg['password']);
            }
            if (! empty($cfg['unix_socket'])) {
                $lines[] = 'socket='.$escape((string) $cfg['unix_socket']);
            }
            file_put_contents($tmpCnf, implode("\n", $lines)."\n");

            // No shell pipeline. Preserve the dump exit code on Windows and Linux.
            $process = new Process([
                'mysqldump', '--defaults-extra-file='.$tmpCnf, '--single-transaction',
                '--quick', '--routines', '--triggers', '--no-tablespaces', (string) $cfg['database'],
            ], null, null, null, 1800);
            $gzip = gzopen($outputPath, 'wb6');
            if (!$gzip) throw new \RuntimeException('Cannot open compressed database backup.');
            try {
                $process->run(function ($type, $bytes) use ($gzip, $process) {
                    if ($type === Process::OUT) {
                        if (gzwrite($gzip, $bytes) !== strlen($bytes)) throw new \RuntimeException('Incomplete backup write.');
                        $process->clearOutput();
                    }
                });
            } finally {
                gzclose($gzip);
            }

            if (! $process->isSuccessful() || ! is_file($outputPath) || filesize($outputPath) < 64) {
                @unlink($outputPath);
                $this->error('Database dump failed: '.trim($process->getErrorOutput()));

                return false;
            }

            $mb = round(filesize($outputPath) / 1048576, 2);
            $this->info("Database backup saved: {$outputPath} ({$mb} MB)");

            return true;
        } finally {
            @unlink($tmpCnf);
        }
    }

    private function archivePrivate(string $privateDir, string $outputPath): bool
    {
        $process = new Process([
            'tar', '-czf', $outputPath,
            '-C', dirname($privateDir),
            basename($privateDir),
        ], null, null, null, 600);
        $process->run();

        if (! $process->isSuccessful() || ! is_file($outputPath)) {
            @unlink($outputPath);
            $this->error('Uploads archive failed: '.trim($process->getErrorOutput()));

            return false;
        }

        $mb = round(filesize($outputPath) / 1048576, 2);
        $this->info("Uploads backup saved: {$outputPath} ({$mb} MB)");

        return true;
    }

    private function pruneOld(string $backupDir, int $retentionDays, bool $dryRun): void
    {
        if (! is_dir($backupDir)) {
            return;
        }
        $cutoff = time() - ($retentionDays * 86400);
        $byPrefix = ['db' => [], 'storage' => []];

        foreach (File::files($backupDir) as $file) {
            if (preg_match('/^(db|storage)_\d{8}_\d{6}\.(sql\.gz|sqlite|tar\.gz)$/', $file->getFilename(), $m)) {
                $byPrefix[$m[1]][] = ['path' => $file->getPathname(), 'name' => $file->getFilename(), 'mtime' => $file->getMTime()];
            }
        }

        foreach ($byPrefix as $prefix => $files) {
            usort($files, fn ($a, $b) => $b['mtime'] <=> $a['mtime']);
            foreach ($files as $idx => $info) {
                // Always retain the 2 newest backups per prefix even if older than retention window
                if ($idx < 2 || $info['mtime'] >= $cutoff) {
                    continue;
                }
                if ($dryRun) {
                    $this->line("[dry-run] Would prune old {$prefix} backup: {$info['name']}");
                } else {
                    @unlink($info['path']);
                    $this->line("Pruned old {$prefix} backup: {$info['name']}");
                }
            }
        }
    }
}
