<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

class BackupApplicationData extends Command
{
    protected $signature = 'app:backup-data {--retention=14 : Keep automated backups newer than this many days} {--dry-run : Preview backup paths and pruning without writing files}';

    protected $description = 'Create compressed MySQL database dump and private uploads archive in storage/app/backups with rolling retention';

    public function handle(): int
    {
        $retention = max(1, (int) $this->option('retention'));
        $dryRun = (bool) $this->option('dry-run');
        $backupDir = storage_path('app/backups');
        $stamp = now()->timezone('Asia/Kolkata')->format('Ymd_His');

        $dbFile = $backupDir."/db_{$stamp}.sql.gz";
        $storageFile = $backupDir."/storage_{$stamp}.tar.gz";
        $privateDir = storage_path('app/private');

        $conn = config('database.default');
        $cfg = config("database.connections.{$conn}", []);
        $driver = (string) ($cfg['driver'] ?? '');
        $dbName = (string) ($cfg['database'] ?? '');

        if ($dryRun) {
            $this->info("[dry-run] Driver: {$driver} | Database: {$dbName}");
            $this->info("[dry-run] Would write DB dump: {$dbFile}");
            $this->info("[dry-run] Would write uploads archive: {$storageFile} (from {$privateDir})");
            $this->info("[dry-run] Retention: {$retention} days (always keeping 2 newest per prefix)");
            $this->pruneOld($backupDir, $retention, true);

            return self::SUCCESS;
        }

        if (! is_dir($backupDir)) {
            File::makeDirectory($backupDir, 0775, true);
        }

        $failed = false;

        if ($driver === 'mysql' && $dbName !== '') {
            if (! $this->dumpMysql($cfg, $dbFile)) {
                $failed = true;
            }
        } else {
            $this->warn("Skipping DB dump (unsupported driver '{$driver}').");
        }

        if (is_dir($privateDir)) {
            if (! $this->archivePrivate($privateDir, $storageFile)) {
                $failed = true;
            }
        } else {
            $this->warn("Skipping uploads archive ({$privateDir} not found).");
        }

        if (! $failed) {
            $this->pruneOld($backupDir, $retention, false);
        }

        return $failed ? self::FAILURE : self::SUCCESS;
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

            $cmd = sprintf(
                'mysqldump --defaults-extra-file=%s --single-transaction --quick --routines --no-tablespaces %s | gzip -9 > %s',
                escapeshellarg($tmpCnf),
                escapeshellarg((string) $cfg['database']),
                escapeshellarg($outputPath)
            );
            $process = new Process(['bash', '-c', 'set -o pipefail; '.$cmd], null, null, null, 600);
            $process->run();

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
            if (preg_match('/^(db|storage)_\d{8}_\d{6}\.(sql\.gz|tar\.gz)$/', $file->getFilename(), $m)) {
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
