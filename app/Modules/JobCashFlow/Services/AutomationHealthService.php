<?php

namespace App\Modules\JobCashFlow\Services;

use Illuminate\Support\Str;

class AutomationHealthService
{
    /**
     * Inspect watched inbox, processed, and rejected folders for unattended automation pipelines.
     *
     * @return array{
     *   channels: array<int, array{key: string, label: string, pending_count: int, rejected_count: int, inbox_path: string}>,
     *   total_pending: int,
     *   total_rejected: int,
     *   recent_errors: array<int, array{channel: string, filename: string, message: string, modified_at: string}>
     * }
     */
    public function inspect(): array
    {
        $channels = [];
        $recentErrors = [];
        $totalPending = 0;
        $totalRejected = 0;

        $specs = [
            [
                'key' => 'cash_flow',
                'label' => 'Job Cash Flow Inbox',
                'inboxes' => [config('bankfiles.cash_flow.inbox', 'app/cash_flow/inbox')],
                'rejected' => config('bankfiles.cash_flow.rejected', 'app/cash_flow/rejected'),
            ],
            [
                'key' => 'bank_payouts',
                'label' => 'ICICI / SBI Payout Auto-Import',
                'inboxes' => [
                    config('bankfiles.auto_import.icici_inbox', 'app/bank_files/auto/icici/inbox'),
                    config('bankfiles.auto_import.sbi_inbox', 'app/bank_files/auto/sbi/inbox'),
                ],
                'rejected' => config('bankfiles.auto_import.rejected', 'app/bank_files/auto/rejected'),
            ],
            [
                'key' => 'auto_brs',
                'label' => 'Auto-BRS Statement Inbox',
                'inboxes' => [
                    config('bankfiles.statements.icici_inbox', 'app/bank_statements/icici/inbox'),
                    config('bankfiles.statements.sbi_inbox', 'app/bank_statements/sbi/inbox'),
                ],
                'rejected' => config('bankfiles.statements.rejected', 'app/bank_statements/rejected'),
            ],
        ];

        foreach ($specs as $spec) {
            $pendingCount = 0;
            foreach ($spec['inboxes'] as $dirSpec) {
                $abs = $this->resolvePath((string) $dirSpec);
                $pendingCount += count($this->scanFiles($abs, excludeErrorLogs: true, recursive: false));
            }

            $rejectedAbs = $this->resolvePath((string) $spec['rejected']);
            $rejectedErrorLogs = $this->scanFiles($rejectedAbs, onlyErrorLogs: true, recursive: true);
            $rejectedSourceFiles = $this->scanFiles($rejectedAbs, excludeErrorLogs: true, recursive: true);
            $rejectedCount = count($rejectedSourceFiles);

            foreach ($rejectedErrorLogs as $errPath) {
                $rawMsg = trim((string) @file_get_contents($errPath, false, null, 0, 512));
                $mtime = @filemtime($errPath) ?: time();
                $recentErrors[] = [
                    'channel' => $spec['label'],
                    'filename' => preg_replace('/\.error\.txt$/i', '', basename($errPath)),
                    'message' => $rawMsg !== '' ? Str::limit(preg_replace('/\s+/', ' ', $rawMsg), 180) : 'Validation failed (inspect server rejected folder).',
                    'timestamp' => $mtime,
                    'modified_at' => date('d M Y H:i', $mtime),
                ];
            }

            $totalPending += $pendingCount;
            $totalRejected += $rejectedCount;
            $channels[] = [
                'key' => $spec['key'],
                'label' => $spec['label'],
                'pending_count' => $pendingCount,
                'rejected_count' => $rejectedCount,
                'inbox_path' => implode(' · ', array_map('strval', $spec['inboxes'])),
            ];
        }

        usort($recentErrors, fn ($a, $b) => $b['timestamp'] <=> $a['timestamp']);
        $recentErrors = array_slice(array_map(function ($e) {
            unset($e['timestamp']);

            return $e;
        }, $recentErrors), 0, 8);

        return [
            'channels' => $channels,
            'total_pending' => $totalPending,
            'total_rejected' => $totalRejected,
            'recent_errors' => $recentErrors,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function scanFiles(string $dir, bool $excludeErrorLogs = false, bool $onlyErrorLogs = false, bool $recursive = false): array
    {
        if (! is_dir($dir) || ! is_readable($dir)) {
            return [];
        }

        $out = [];
        $entries = @scandir($dir) ?: [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.') || str_starts_with($entry, '~$')) {
                continue;
            }
            $full = $dir.DIRECTORY_SEPARATOR.$entry;
            if (is_link($full)) {
                continue;
            }
            if (is_dir($full)) {
                if ($recursive) {
                    foreach ($this->scanFiles($full, $excludeErrorLogs, $onlyErrorLogs, true) as $sub) {
                        $out[] = $sub;
                    }
                }

                continue;
            }
            if (! is_file($full)) {
                continue;
            }

            $isErr = str_ends_with(strtolower($entry), '.error.txt');
            if ($excludeErrorLogs && $isErr) {
                continue;
            }
            if ($onlyErrorLogs && ! $isErr) {
                continue;
            }
            $out[] = $full;
        }

        return $out;
    }

    private function resolvePath(string $path): string
    {
        if (Str::startsWith($path, DIRECTORY_SEPARATOR) || preg_match('/^[A-Za-z]:[\\\\\/]/', $path)) {
            return $path;
        }

        return storage_path($path);
    }
}
