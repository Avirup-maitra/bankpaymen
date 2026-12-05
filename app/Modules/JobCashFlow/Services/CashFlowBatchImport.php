<?php

namespace App\Modules\JobCashFlow\Services;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\JobModuleLinkService;
use Illuminate\Http\UploadedFile;

class CashFlowBatchImport
{
    public const MAX_FILES = 200;

    public const MAX_UNZIPPED_BYTES = 104857600; // 100 MB safety ceiling per ZIP

    public function __construct(
        private readonly CashFlowImport $singleImporter,
        private readonly JobModuleLinkService $linker
    ) {}

    /**
     * Import multiple .xlsx/.xls workbooks and/or .zip archives of single-job workbooks.
     * Each workbook is validated independently; valid workbooks commit cleanly and failed ones are reported.
     *
     * @param  array<int, UploadedFile>  $files
     * @return array{imported: int, reused: int, failed: int, jobs: array<int, string>, errors: array<int, array{file: string, message: string}>}
     */
    public function importFiles(User $user, array $files, bool $syncLinks = true): array
    {
        abort_unless($user->hasAccess('cash-flow.import'), 403);

        $result = [
            'imported' => 0,
            'reused' => 0,
            'failed' => 0,
            'jobs' => [],
            'errors' => [],
        ];

        $processedCount = 0;

        foreach ($files as $file) {
            if (! $file instanceof UploadedFile) {
                continue;
            }
            $ext = strtolower($file->getClientOriginalExtension() ?: pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION));
            if ($ext === 'zip') {
                $this->processZip($user, $file, $result, $processedCount);

                continue;
            }
            if (! in_array($ext, ['xlsx', 'xls'], true)) {
                $result['failed']++;
                $result['errors'][] = ['file' => basename($file->getClientOriginalName()), 'message' => 'Unsupported file type; upload .xlsx, .xls or .zip.'];

                continue;
            }
            if (++$processedCount > self::MAX_FILES) {
                $result['failed']++;
                $result['errors'][] = ['file' => basename($file->getClientOriginalName()), 'message' => 'Maximum '.self::MAX_FILES.' workbooks per batch exceeded.'];
                break;
            }
            $this->importSingle($user, $file, basename($file->getClientOriginalName()), $result);
        }

        if ($syncLinks && ($result['imported'] > 0 || $result['reused'] > 0)) {
            $this->linker->syncOwner($user->id);
        }

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'cash_flow_batch_imported',
            'metadata' => [
                'imported' => $result['imported'],
                'reused' => $result['reused'],
                'failed' => $result['failed'],
                'job_count' => count($result['jobs']),
            ],
        ]);

        return $result;
    }

    private function processZip(User $user, UploadedFile $zipFile, array &$result, int &$processedCount): void
    {
        $zip = new \ZipArchive;
        if ($zip->open($zipFile->getRealPath()) !== true) {
            $result['failed']++;
            $result['errors'][] = ['file' => basename($zipFile->getClientOriginalName()), 'message' => 'Could not open ZIP archive.'];

            return;
        }

        $totalUnzipped = 0;
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (! is_array($stat)) {
                    continue;
                }
                $entryName = (string) ($stat['name'] ?? '');
                if (str_ends_with($entryName, '/') || str_starts_with($entryName, '__MACOSX/')) {
                    continue;
                }
                $base = basename(str_replace('\\', '/', $entryName));
                if ($base === '' || str_starts_with($base, '._') || str_starts_with($base, '~$')) {
                    continue;
                }
                $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
                if (! in_array($ext, ['xlsx', 'xls'], true)) {
                    continue;
                }
                if (++$processedCount > self::MAX_FILES) {
                    $result['failed']++;
                    $result['errors'][] = ['file' => $base, 'message' => 'Maximum '.self::MAX_FILES.' workbooks per batch exceeded.'];
                    break;
                }

                $entrySize = (int) ($stat['size'] ?? 0);
                if ($entrySize <= 0 || $entrySize > 15 * 1024 * 1024) {
                    $result['failed']++;
                    $result['errors'][] = ['file' => $base, 'message' => 'Workbook inside ZIP exceeds 15 MB or is empty.'];

                    continue;
                }
                $totalUnzipped += $entrySize;
                if ($totalUnzipped > self::MAX_UNZIPPED_BYTES) {
                    $result['failed']++;
                    $result['errors'][] = ['file' => basename($zipFile->getClientOriginalName()), 'message' => 'ZIP expanded size exceeds safety ceiling (100 MB).'];
                    break;
                }

                $stream = $zip->getStream($entryName);
                if (! $stream) {
                    $result['failed']++;
                    $result['errors'][] = ['file' => $base, 'message' => 'Unable to stream workbook from ZIP.'];

                    continue;
                }

                $tmpPath = tempnam(sys_get_temp_dir(), 'cfz-');
                $tmpWorkbook = $tmpPath.'.'.$ext;
                @rename($tmpPath, $tmpWorkbook);
                try {
                    $out = fopen($tmpWorkbook, 'wb');
                    $copied = 0;
                    try {
                        while (! feof($stream)) {
                            $chunk = fread($stream, 65536);
                            if ($chunk === false) {
                                break;
                            }
                            $copied += strlen($chunk);
                            if ($copied > 15 * 1024 * 1024) {
                                throw new \RuntimeException('Entry stream exceeded 15 MB limit.');
                            }
                            fwrite($out, $chunk);
                        }
                    } finally {
                        fclose($out);
                    }
                    $innerFile = new UploadedFile($tmpWorkbook, $base, null, null, true);
                    $this->importSingle($user, $innerFile, $base, $result);
                } catch (\Throwable $e) {
                    $result['failed']++;
                    $result['errors'][] = ['file' => $base, 'message' => $e->getMessage()];
                } finally {
                    fclose($stream);
                    @unlink($tmpWorkbook);
                    @unlink($tmpPath);
                }
            }
        } finally {
            $zip->close();
        }
    }

    private function importSingle(User $user, UploadedFile $file, string $displayName, array &$result): void
    {
        try {
            $report = $this->singleImporter->import($user, $file, null, false);
            if ($report->wasRecentlyCreated) {
                $result['imported']++;
            } else {
                $result['reused']++;
            }
            if (! in_array($report->job_code, $result['jobs'], true)) {
                $result['jobs'][] = $report->job_code;
            }
        } catch (\Throwable $e) {
            $result['failed']++;
            $result['errors'][] = ['file' => $displayName, 'message' => $e->getMessage()];
        }
    }
}
