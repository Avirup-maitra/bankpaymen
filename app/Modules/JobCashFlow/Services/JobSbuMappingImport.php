<?php

namespace App\Modules\JobCashFlow\Services;

use App\Models\AuditLog;
use App\Models\User;
use App\Modules\JobCashFlow\Models\JobSbuMapping;
use App\Services\ErpWorkbook;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class JobSbuMappingImport
{
    public const TEMPLATE_HEADERS = ['job_code', 'sbu_name', 'location', 'client_name'];

    public function __construct(private readonly ErpWorkbook $workbookReader) {}

    /**
     * @return array{upserted: int, sbu_count: int, duplicates_skipped: int}
     */
    public function importUploaded(User $user, UploadedFile $file): array
    {
        abort_unless($user->hasAccess('cash-flow.import'), 403);
        $rows = $this->workbookReader->rows($file);

        return $this->commitRows($rows, $user->id, basename($file->getClientOriginalName()));
    }

    /**
     * @return array{upserted: int, sbu_count: int, duplicates_skipped: int}
     */
    public function importFromPath(?User $user, string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new \RuntimeException("Job-SBU mapping file is not readable: {$path}");
        }
        $uploaded = new UploadedFile($path, basename($path), null, null, true);
        $rows = $this->workbookReader->rows($uploaded);

        return $this->commitRows($rows, $user?->id, basename($path));
    }

    private static function normalizeHeader($value): string
    {
        return trim((string) preg_replace('/[\s\-\x{00a0}]+/u', '_', strtolower(trim((string) $value))), '_');
    }

    public static function matchesHeaders(array $headerRow): bool
    {
        $normalized = array_map([self::class, 'normalizeHeader'], $headerRow);
        $hasJob = in_array('job', $normalized, true) || in_array('job_code', $normalized, true);
        $hasSbu = in_array('sbu', $normalized, true) || in_array('sbu_name', $normalized, true);

        return $hasJob && $hasSbu && ! in_array('cash_date', $normalized, true) && ! in_array('contract_value', $normalized, true);
    }

    /**
     * @param  array<int, array<int, mixed>>  $rows
     * @return array{upserted: int, sbu_count: int, duplicates_skipped: int}
     */
    private function commitRows(array $rows, ?int $userId, string $sourceName): array
    {
        if (count($rows) < 2) {
            throw new \RuntimeException('Job & SBU workbook contains no data rows.');
        }

        $headerIndex = null;
        $rawHeaders = [];
        $colJob = $colSbu = $colLoc = $colClient = null;
        $nonEmptyChecked = 0;

        foreach ($rows as $idx => $candidate) {
            if (! array_filter($candidate, fn ($v) => $v !== null && trim((string) $v) !== '')) {
                continue;
            }
            $nonEmptyChecked++;
            $norm = array_map([self::class, 'normalizeHeader'], $candidate);
            $j = $this->findColumn($norm, ['job_code', 'job']);
            $s = $this->findColumn($norm, ['sbu_name', 'sbu']);
            if ($j !== null && $s !== null) {
                $headerIndex = $idx;
                $rawHeaders = $norm;
                $colJob = $j;
                $colSbu = $s;
                $colLoc = $this->findColumn($norm, ['location', 'site']);
                $colClient = $this->findColumn($norm, ['client_name', 'client', 'customer']);
                break;
            }
            if ($nonEmptyChecked >= 10) {
                break;
            }
        }

        if ($headerIndex === null || $colJob === null || $colSbu === null) {
            throw new \RuntimeException('Missing required columns: JOB (or job_code) and SBU (or sbu_name).');
        }

        $parsed = [];
        $sbus = [];
        $duplicates = 0;
        $line = $headerIndex + 1;

        foreach (array_slice($rows, $headerIndex + 1) as $row) {
            $line++;
            if (! array_filter($row, fn ($v) => $v !== null && trim((string) $v) !== '')) {
                continue;
            }

            $rawJob = trim((string) ($row[$colJob] ?? ''));
            $sbuRaw = (string) ($row[$colSbu] ?? '');
            $sbu = $this->cleanText($sbuRaw, 190);
            $locRaw = $colLoc !== null ? (string) ($row[$colLoc] ?? '') : '';
            $clientRaw = $colClient !== null ? (string) ($row[$colClient] ?? '') : '';
            $location = $colLoc !== null ? $this->cleanText($locRaw, 255) : null;
            $client = $colClient !== null ? $this->cleanText($clientRaw, 255) : null;

            if ($rawJob === '' || $sbu === '' || $sbu === null) {
                throw new \RuntimeException("Row {$line}: both Job Code and SBU are required.");
            }
            foreach ([$rawJob, ltrim($sbuRaw), ltrim($locRaw), ltrim($clientRaw)] as $cellVal) {
                if ($cellVal !== '' && preg_match('/^[=\t\r]/', $cellVal)) {
                    throw new \RuntimeException("Row {$line}: formula values are not allowed in Job/SBU master.");
                }
            }

            foreach ($this->expandJobCodes($rawJob, $line) as $code) {
                if (isset($parsed[$code])) {
                    if (mb_strtoupper($parsed[$code]['sbu_name']) === mb_strtoupper($sbu)) {
                        $duplicates++;
                        if ($parsed[$code]['location'] === null && $location !== null) {
                            $parsed[$code]['location'] = $location;
                        }
                        if ($parsed[$code]['client_name'] === null && $client !== null) {
                            $parsed[$code]['client_name'] = $client;
                        }

                        continue;
                    }
                    throw new \RuntimeException("Row {$line}: conflicting SBU '{$sbu}' for job {$code} (previously '{$parsed[$code]['sbu_name']}').");
                }

                $parsed[$code] = [
                    'job_code' => $code,
                    'sbu_name' => $sbu,
                    'location' => $location ?: null,
                    'client_name' => $client ?: null,
                ];
                $sbus[mb_strtoupper($sbu)] = true;
            }
        }

        if ($parsed === []) {
            throw new \RuntimeException('No valid Job & SBU mappings found in file.');
        }

        return DB::transaction(function () use ($parsed, $sbus, $duplicates, $userId, $sourceName) {
            $now = now();
            $payload = [];
            foreach ($parsed as $row) {
                $payload[] = $row + [
                    'updated_by' => $userId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($payload, 500) as $chunk) {
                JobSbuMapping::upsert(
                    $chunk,
                    ['job_code'],
                    ['sbu_name', 'location', 'client_name', 'updated_by', 'updated_at']
                );
            }

            AuditLog::create([
                'user_id' => $userId,
                'action' => 'job_sbu_mappings_imported',
                'metadata' => [
                    'source' => $sourceName,
                    'upserted' => count($parsed),
                    'sbu_count' => count($sbus),
                    'duplicates_skipped' => $duplicates,
                ],
            ]);

            return [
                'upserted' => count($parsed),
                'sbu_count' => count($sbus),
                'duplicates_skipped' => $duplicates,
            ];
        });
    }

    private function findColumn(array $headers, array $candidates): ?int
    {
        foreach ($candidates as $candidate) {
            $idx = array_search($candidate, $headers, true);
            if ($idx !== false) {
                return (int) $idx;
            }
        }

        return null;
    }

    private function cleanText(string $value, int $max): ?string
    {
        $cleaned = trim((string) preg_replace('/\s+/u', ' ', $value));
        if ($cleaned === '') {
            return null;
        }

        return mb_substr($cleaned, 0, $max);
    }

    /**
     * Split multi-job cells such as "51251 & 51252" into individual job codes while rejecting invalid identifiers.
     *
     * @return array<int, string>
     */
    private function expandJobCodes(string $rawJob, int $line): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,60}$/D', $rawJob)) {
            return [$rawJob];
        }

        $parts = preg_split('/\s*(?:&|,|\/|;|\band\b)\s*/i', $rawJob) ?: [];
        $codes = array_values(array_filter(array_map('trim', $parts), fn ($v) => $v !== ''));
        if ($codes !== []) {
            foreach ($codes as $code) {
                if (! preg_match('/^[A-Za-z0-9_-]{1,60}$/D', $code)) {
                    $codes = [];
                    break;
                }
            }
            if ($codes !== []) {
                return $codes;
            }
        }

        throw new \RuntimeException("Row {$line}: invalid Job Code '{$rawJob}'.");
    }
}
