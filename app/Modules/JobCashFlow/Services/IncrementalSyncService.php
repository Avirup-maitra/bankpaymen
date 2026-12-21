<?php

namespace App\Modules\JobCashFlow\Services;

use App\Models\AuditLog;
use App\Models\BankTransaction;
use App\Models\User;
use App\Modules\JobCashFlow\Models\CashFlowDeltaLog;
use App\Modules\JobCashFlow\Models\CashFlowJobProfile;
use App\Modules\JobCashFlow\Models\CashFlowLine;
use App\Modules\JobCashFlow\Models\CashFlowReport;
use App\Modules\JobCashFlow\Models\CashFlowSyncState;
use App\Modules\JobCashFlow\Models\JobSbuMapping;
use App\Services\BankStatementParser as Currency;
use App\Services\ErpWorkbook;
use App\Services\JobModuleLinkService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class IncrementalSyncService
{
    public const DELTA_HEADERS = [
        'job_code',
        'section',
        'invoice_number',
        'invoice_date',
        'party_name',
        'invoice_amount',
        'cheque_number',
        'zone_bank_code',
        'cash_date',
        'amount',
    ];

    public const OPTIONAL_HEADERS = [
        'erp_line_id',
        'job_name',
        'sbu',
        'opening_balance',
        'watermark_cursor',
    ];

    public function __construct(
        private readonly ErpWorkbook $workbookReader,
        private readonly CashFlowAnalytics $analytics,
        private readonly JobModuleLinkService $linker
    ) {}

    public static function matchesDeltaHeaders(array $headerRow): bool
    {
        $normalized = array_map(fn ($v) => strtolower(trim(str_replace(' ', '_', (string) $v))), $headerRow);
        foreach (['job_code', 'section', 'cash_date', 'amount'] as $req) {
            if (! in_array($req, $normalized, true)) {
                return false;
            }
        }

        return ! in_array('period_from', $normalized, true);
    }

    public static function fingerprint(
        string $kind,
        string $invoiceNumber,
        string $invoiceDate,
        string $partyName,
        ?string $chequeNumber,
        ?string $zoneBankCode,
        string $flowDate,
        string $amount
    ): string {
        $payload = implode('|', [
            strtolower(trim($kind)),
            strtoupper(trim($invoiceNumber)),
            trim($invoiceDate),
            mb_strtoupper(trim($partyName)),
            strtoupper(trim(ltrim((string) $chequeNumber, '`'))),
            strtoupper(trim((string) $zoneBankCode)),
            trim($flowDate),
            trim($amount),
        ]);

        return hash('sha256', $payload);
    }

    /**
     * Recompute refresh priority tiers across all active reports and mapped SBU jobs.
     *
     * @return array{high: int, normal: int, dormant: int, total: int}
     */
    public function recomputePriorities(User $user, bool $recordLog = true): array
    {
        $startedAt = now();
        $today = CarbonImmutable::today();
        $cutoffRecentBank = $today->subDays(14)->toDateString();

        $reports = CashFlowReport::currentJobs($user)->orderBy('job_code')->get();
        $reportsByJob = $reports->keyBy('job_code');

        $profiles = CashFlowJobProfile::whereIn('job_code', $reports->pluck('job_code')->unique())
            ->where('user_id', $user->id)
            ->get()
            ->keyBy('job_code');

        $recentBankJobs = [];
        $bankQuery = BankTransaction::query()
            ->whereNotNull('job_code')
            ->where('job_code', '<>', '')
            ->whereHas('file', function ($q) use ($user) {
                $q->where(fn ($s) => $s->whereNull('source_type')->orWhere('source_type', '<>', 'DEMO'));
                if (! $user->canViewAllData()) {
                    $q->where('created_by', $user->id);
                }
            })
            ->whereRaw('DATE(COALESCE(liquidation_date, transaction_date, bank_transactions.created_at)) >= ?', [$cutoffRecentBank])
            ->select('job_code')
            ->distinct();
        foreach ($bankQuery->cursor() as $t) {
            $recentBankJobs[(string) $t->job_code] = true;
        }

        $ceoPortfolio = $reports->isNotEmpty()
            ? $this->analytics->buildCeoPortfolioExecutive($user, $reports)
            : ['jobs' => []];
        $ceoByJob = collect($ceoPortfolio['jobs'])->keyBy('job_code');

        $mappedCodes = JobSbuMapping::orderBy('job_code')->pluck('job_code')->all();
        $allCodes = array_values(array_unique(array_merge(
            $reports->pluck('job_code')->all(),
            array_keys($recentBankJobs),
            $mappedCodes
        )));

        $existingStates = CashFlowSyncState::where('user_id', $user->id)
            ->get()
            ->keyBy('job_code');

        $counts = ['high' => 0, 'normal' => 0, 'dormant' => 0, 'total' => count($allCodes)];
        $now = now();

        DB::transaction(function () use ($user, $allCodes, $reportsByJob, $profiles, $recentBankJobs, $ceoByJob, $existingStates, $today, $now, $startedAt, $recordLog, &$counts) {
            $batch = [];
            foreach ($allCodes as $jobCode) {
                $report = $reportsByJob->get($jobCode);
                $profile = $profiles->get($jobCode);
                $ceo = $ceoByJob->get($jobCode);
                $state = $existingStates->get($jobCode);

                [$tier, $reason] = $this->classifyJob($jobCode, $report, $profile, $ceo, isset($recentBankJobs[$jobCode]), $state, $today);
                $counts[$tier]++;

                $status = $state?->sync_status ?? 'awaiting_feed';
                if ($report && $status === 'awaiting_feed' && !$state?->last_error) {
                    $status = 'synced';
                }

                $batch[] = [
                    'user_id' => $user->id,
                    'job_code' => $jobCode,
                    'priority_tier' => $tier,
                    'priority_reason' => $reason,
                    'sync_mode' => $state?->sync_mode ?? 'incremental',
                    'sync_status' => $status,
                    'last_synced_at' => $state?->last_synced_at ?? $report?->created_at,
                    'last_delta_date' => $state?->last_delta_date ?? $report?->activity_to,
                    'last_watermark_cursor' => $state?->last_watermark_cursor,
                    'delta_lines_applied' => $state?->delta_lines_applied ?? 0,
                    'last_error' => $state?->last_error,
                    'created_at' => $state?->created_at ?? $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($batch, 400) as $chunk) {
                CashFlowSyncState::upsert(
                    $chunk,
                    ['user_id', 'job_code'],
                    ['priority_tier', 'priority_reason', 'sync_status', 'last_synced_at', 'last_delta_date', 'updated_at']
                );
            }

            if ($recordLog) {
                CashFlowDeltaLog::create([
                    'user_id' => $user->id,
                    'source_type' => 'priority_scan',
                    'source_name' => 'Priority Refresh Evaluation',
                    'jobs_updated' => $counts['total'],
                    'rows_inserted' => 0,
                    'rows_skipped_duplicate' => 0,
                    'status' => 'completed',
                    'metadata' => $counts,
                    'started_at' => $startedAt,
                    'finished_at' => now(),
                ]);
            }
        });

        return $counts;
    }

    /**
     * Import an incremental delta CSV / XLSX / XLS file safely with fingerprint deduplication.
     *
     * @return array{jobs_updated: int, rows_inserted: int, rows_skipped_duplicate: int, job_codes: array<int, string>}
     */
    public function importDeltaFile(User $user, UploadedFile $file, string $sourceType = 'delta_file', bool $syncLinks = true): array
    {
        abort_unless($user->hasAccess('cash-flow.import'), 403);

        $rows = $this->workbookReader->rows($file);
        if (count($rows) < 2) {
            throw new \RuntimeException('Incremental delta file contains no data rows.');
        }

        $headers = array_map(fn ($v) => strtolower(trim(str_replace(' ', '_', (string) $v))), array_shift($rows));
        foreach (self::DELTA_HEADERS as $req) {
            if (! in_array($req, $headers, true)) {
                throw new \RuntimeException("Missing required incremental column: {$req}. Download the delta template for the expected layout.");
            }
        }

        $parsedRecords = [];
        $line = 1;
        foreach ($rows as $row) {
            $line++;
            if (! array_filter($row, fn ($v) => $v !== null && trim((string) $v) !== '')) {
                continue;
            }
            if (count($row) !== count($headers)) {
                throw new \RuntimeException("Row {$line}: column count mismatch.");
            }
            $rec = array_combine($headers, $row);
            $parsedRecords[] = $this->normalizeRecord($rec, $line);
        }

        if ($parsedRecords === []) {
            throw new \RuntimeException('Incremental file has no non-empty delta records.');
        }

        $fileHash = hash_file('sha256', $file->getRealPath());
        $storedPath = $file->store('job-cash-flow/'.$user->id.'/deltas', 'local');
        if (! $storedPath) {
            throw new \RuntimeException('Could not save incremental source file.');
        }

        try {
            return $this->applyDeltaRecords(
                $user,
                $parsedRecords,
                $sourceType,
                basename($file->getClientOriginalName()),
                $fileHash,
                $storedPath,
                $syncLinks
            );
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($storedPath);
            throw $e;
        }
    }

    /**
     * Pull incremental cash-flow delta rows from an optional Oracle ORDS / EBS REST endpoint.
     *
     * @return array{configured: bool, jobs_updated: int, rows_inserted: int, rows_skipped_duplicate: int}
     */
    public function pullFromConfiguredEndpoint(User $user): array
    {
        $endpoint = trim((string) config('bankfiles.oracle_sync.endpoint', ''));
        if ($endpoint === '') {
            return ['configured' => false, 'jobs_updated' => 0, 'rows_inserted' => 0, 'rows_skipped_duplicate' => 0];
        }

        if (! filter_var($endpoint, FILTER_VALIDATE_URL)) {
            throw new \RuntimeException('Invalid ORACLE_CASH_FLOW_ENDPOINT URL.');
        }
        if (app()->environment('production') && ! str_starts_with(strtolower($endpoint), 'https://')) {
            throw new \RuntimeException('Production Oracle sync endpoint must use HTTPS.');
        }

        $lookbackDays = max(1, min(30, (int) config('bankfiles.oracle_sync.lookback_days', 3)));
        $latestSynced = CashFlowSyncState::where('user_id', $user->id)
            ->whereNotNull('last_delta_date')
            ->max('last_delta_date');
        $since = $latestSynced
            ? CarbonImmutable::parse((string) $latestSynced)->subDays($lookbackDays)->toDateString()
            : CarbonImmutable::today()->subDays(30)->toDateString();

        $token = (string) config('bankfiles.oracle_sync.token', '');
        $request = Http::timeout(30)->acceptJson();
        if ($token !== '') {
            $request = $request->withToken($token);
        }

        $highPriorityCodes = CashFlowSyncState::where('user_id', $user->id)
            ->where('priority_tier', 'high')
            ->orderBy('job_code')
            ->limit(200)
            ->pluck('job_code')
            ->all();

        $query = [
            'since' => $since,
            'tiers' => 'high,normal',
        ];
        if ($highPriorityCodes !== []) {
            $query['job_codes'] = implode(',', $highPriorityCodes);
        }

        $response = $request->get($endpoint, $query);
        if (! $response->successful()) {
            throw new \RuntimeException("Oracle REST sync failed with HTTP {$response->status()}.");
        }

        $json = $response->json();
        $rawRows = is_array($json) && isset($json['rows']) && is_array($json['rows'])
            ? $json['rows']
            : (is_array($json) && array_is_list($json) ? $json : []);

        if ($rawRows === []) {
            CashFlowDeltaLog::create([
                'user_id' => $user->id,
                'source_type' => 'oracle_rest',
                'source_name' => $endpoint,
                'jobs_updated' => 0,
                'rows_inserted' => 0,
                'rows_skipped_duplicate' => 0,
                'status' => 'completed',
                'metadata' => ['since' => $since, 'empty' => true],
                'started_at' => now(),
                'finished_at' => now(),
            ]);

            return ['configured' => true, 'jobs_updated' => 0, 'rows_inserted' => 0, 'rows_skipped_duplicate' => 0];
        }

        $normalized = [];
        foreach ($rawRows as $idx => $rec) {
            if (is_array($rec)) {
                $normalized[] = $this->normalizeRecord(array_change_key_case($rec, CASE_LOWER), $idx + 1);
            }
        }

        $res = $this->applyDeltaRecords(
            $user,
            $normalized,
            'oracle_rest',
            $endpoint,
            hash('sha256', json_encode($rawRows)),
            null,
            true
        );

        return ['configured' => true] + $res;
    }

    /**
     * Atomically merge normalized incremental records into each job's active report snapshot.
     *
     * @param  array<int, array<string, mixed>>  $records
     * @return array{jobs_updated: int, rows_inserted: int, rows_skipped_duplicate: int, job_codes: array<int, string>}
     */
    public function applyDeltaRecords(
        User $user,
        array $records,
        string $sourceType,
        string $sourceName,
        ?string $fileHash = null,
        ?string $storedPath = null,
        bool $syncLinks = true
    ): array {
        $startedAt = now();
        $lock = Cache::lock('cash-flow-incremental-'.$user->id, 180);
        if (! $lock->get()) {
            throw new \RuntimeException('Another incremental cash-flow sync is running. Please wait.');
        }

        try {
            $grouped = [];
            foreach ($records as $rec) {
                $grouped[$rec['job_code']][] = $rec;
            }

            $sbuMap = JobSbuMapping::forJobCodes(array_keys($grouped));

            $stats = [
                'jobs_updated' => 0,
                'rows_inserted' => 0,
                'rows_skipped_duplicate' => 0,
                'job_codes' => [],
            ];

            DB::transaction(function () use ($user, $grouped, $sbuMap, $sourceType, $sourceName, $fileHash, $storedPath, $startedAt, &$stats) {
                $now = now();

                foreach ($grouped as $jobCode => $jobRows) {
                    $report = CashFlowReport::where('user_id', $user->id)
                        ->where('job_code', $jobCode)
                        ->latestPeriod()
                        ->lockForUpdate()
                        ->first();

                    $sbuMeta = $sbuMap[$jobCode] ?? null;
                    $firstRow = $jobRows[0];

                    if (! $report) {
                        $minDate = min(array_column($jobRows, 'flow_date'));
                        $maxDate = max(array_column($jobRows, 'flow_date'));
                        $report = CashFlowReport::create([
                            'user_id' => $user->id,
                            'original_filename' => $sourceName,
                            'stored_path' => $storedPath ?: 'incremental/'.$user->id.'/'.$jobCode,
                            'file_hash' => hash('sha256', ($fileHash ?: uniqid('delta-', true)).':'.$jobCode),
                            'sheet_name' => 'INCREMENTAL',
                            'job_code' => $jobCode,
                            'job_name' => $firstRow['job_name'] ?: ($sbuMeta?->location ?: 'Job '.$jobCode),
                            'sbu' => $sbuMeta?->sbu_name ?: ($firstRow['sbu'] ?: 'Unassigned SBU'),
                            'period_from' => $minDate,
                            'period_to' => $maxDate,
                            'activity_from' => $minDate,
                            'activity_to' => $maxDate,
                            'opening_balance' => $firstRow['opening_balance'] ?? '0.00',
                            'reported_closing' => '0.00',
                            'status' => 'validated',
                            'line_count' => 0,
                            'controls' => [],
                            'warnings' => [],
                            'parser_version' => CashFlowParser::VERSION,
                        ]);
                    }

                    // Index existing lines safely to prevent double-counting overlapping ERP delta windows
                    $existingErpIds = [];
                    $existingFpCounts = [];
                    $maxSourceRow = 0;

                    foreach ($report->lines()->orderBy('source_row')->cursor() as $existingLine) {
                        if ($existingLine->source_row > $maxSourceRow) {
                            $maxSourceRow = (int) $existingLine->source_row;
                        }
                        if ($existingLine->erp_line_id) {
                            $existingErpIds[(string) $existingLine->erp_line_id] = true;
                        }
                        $fp = $existingLine->entry_fingerprint ?: self::fingerprint(
                            $existingLine->kind,
                            $existingLine->invoice_number,
                            $existingLine->invoice_date->toDateString(),
                            $existingLine->party_name,
                            $existingLine->cheque_number,
                            $existingLine->zone_bank_code,
                            $existingLine->flow_date->toDateString(),
                            (string) $existingLine->amount
                        );
                        $existingFpCounts[$fp] = ($existingFpCounts[$fp] ?? 0) + 1;
                    }

                    $toInsert = [];
                    $batchFpCounts = [];
                    $maxDeltaDate = null;
                    $maxWatermark = null;
                    $skippedForJob = 0;

                    foreach ($jobRows as $rec) {
                        $erpId = $rec['erp_line_id'];
                        $fp = self::fingerprint(
                            $rec['kind'],
                            $rec['invoice_number'],
                            $rec['invoice_date'],
                            $rec['party_name'],
                            $rec['cheque_number'],
                            $rec['zone_bank_code'],
                            $rec['flow_date'],
                            $rec['amount']
                        );

                        if ($erpId !== null && isset($existingErpIds[$erpId])) {
                            $skippedForJob++;

                            continue;
                        }
                        if ($erpId === null) {
                            $batchFpCounts[$fp] = ($batchFpCounts[$fp] ?? 0) + 1;
                            if ($batchFpCounts[$fp] <= ($existingFpCounts[$fp] ?? 0)) {
                                $skippedForJob++;

                                continue;
                            }
                        } else {
                            $existingErpIds[$erpId] = true;
                        }

                        $maxSourceRow++;
                        $toInsert[] = [
                            'report_id' => $report->id,
                            'kind' => $rec['kind'],
                            'source_row' => $maxSourceRow,
                            'invoice_source_row' => $maxSourceRow,
                            'invoice_number' => $rec['invoice_number'],
                            'invoice_date' => $rec['invoice_date'],
                            'party_name' => $rec['party_name'],
                            'invoice_amount' => $rec['invoice_amount'],
                            'cheque_number' => $rec['cheque_number'],
                            'zone_bank_code' => $rec['zone_bank_code'],
                            'flow_date' => $rec['flow_date'],
                            'amount' => $rec['amount'],
                            'erp_line_id' => $erpId,
                            'entry_fingerprint' => $fp,
                            'is_incremental' => true,
                        ];

                        if ($maxDeltaDate === null || $rec['flow_date'] > $maxDeltaDate) {
                            $maxDeltaDate = $rec['flow_date'];
                        }
                        if ($rec['watermark_cursor'] !== null) {
                            $maxWatermark = $rec['watermark_cursor'];
                        }
                    }

                    if ($toInsert !== []) {
                        foreach (array_chunk($toInsert, 500) as $chunk) {
                            $report->lines()->insert($chunk);
                        }
                        CashFlowTimelineMerger::rebuildReportAggregates($report);
                    }

                    $stats['rows_inserted'] += count($toInsert);
                    $stats['rows_skipped_duplicate'] += $skippedForJob;
                    $stats['jobs_updated']++;
                    $stats['job_codes'][] = $jobCode;

                    $existingState = CashFlowSyncState::where('user_id', $user->id)
                        ->where('job_code', $jobCode)
                        ->first();

                    CashFlowSyncState::updateOrCreate(
                        ['user_id' => $user->id, 'job_code' => $jobCode],
                        [
                            'priority_tier' => $existingState?->priority_tier ?? 'high',
                            'priority_reason' => $existingState?->priority_reason ?? 'Updated via incremental feed',
                            'sync_mode' => 'incremental',
                            'sync_status' => 'synced',
                            'last_synced_at' => $now,
                            'last_delta_date' => $maxDeltaDate ?: ($existingState?->last_delta_date ?? $report->activity_to),
                            'last_watermark_cursor' => $maxWatermark ?: $existingState?->last_watermark_cursor,
                            'delta_lines_applied' => ($existingState?->delta_lines_applied ?? 0) + count($toInsert),
                            'last_error' => null,
                        ]
                    );
                }

                CashFlowDeltaLog::create([
                    'user_id' => $user->id,
                    'source_type' => $sourceType,
                    'source_name' => $sourceName,
                    'file_hash' => $fileHash,
                    'jobs_updated' => $stats['jobs_updated'],
                    'rows_inserted' => $stats['rows_inserted'],
                    'rows_skipped_duplicate' => $stats['rows_skipped_duplicate'],
                    'status' => 'completed',
                    'metadata' => ['job_codes' => array_slice($stats['job_codes'], 0, 50)],
                    'started_at' => $startedAt,
                    'finished_at' => now(),
                ]);

                AuditLog::create([
                    'user_id' => $user->id,
                    'action' => 'cash_flow_incremental_synced',
                    'metadata' => [
                        'source_type' => $sourceType,
                        'jobs_updated' => $stats['jobs_updated'],
                        'rows_inserted' => $stats['rows_inserted'],
                        'rows_skipped_duplicate' => $stats['rows_skipped_duplicate'],
                    ],
                ]);
            });

            if ($syncLinks && $stats['rows_inserted'] > 0) {
                $this->linker->syncOwner($user->id);
            }

            if ($stats['jobs_updated'] > 0) {
                $this->recomputePriorities($user, false);
            }

            return $stats;
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeRecord(array $rec, int $line): array
    {
        $jobCode = trim((string) ($rec['job_code'] ?? ''));
        if (! preg_match('/^[A-Za-z0-9_-]{1,60}$/D', $jobCode)) {
            throw new \RuntimeException("Row {$line}: invalid job_code '{$jobCode}'.");
        }

        $sectionRaw = strtolower(trim((string) ($rec['section'] ?? '')));
        $kind = match ($sectionRaw) {
            'collection', 'collections', 'client_receipt', 'receipt' => 'collection',
            'transfer', 'transfers', 'ho_transfer', 'zone_transfer' => 'transfer',
            'expense', 'expenses', 'site_expense', 'vendor_payment', 'payout' => 'expense',
            default => throw new \RuntimeException("Row {$line}: invalid section '{$sectionRaw}'. Use collection, transfer, or expense."),
        };

        $cashDate = ErpWorkbook::date($rec['cash_date'] ?? '');
        $invoiceDate = trim((string) ($rec['invoice_date'] ?? '')) === '' ? $cashDate : ErpWorkbook::date($rec['invoice_date']);
        $amount = Money::parse($rec['amount'] ?? '');
        if ($amount === null) {
            throw new \RuntimeException("Row {$line}: invalid amount.");
        }

        $invoiceAmount = null;
        if (trim((string) ($rec['invoice_amount'] ?? '')) !== '') {
            $invoiceAmount = Money::parse($rec['invoice_amount']);
            if ($invoiceAmount === null) {
                throw new \RuntimeException("Row {$line}: invalid invoice_amount.");
            }
        }

        $opening = null;
        if (trim((string) ($rec['opening_balance'] ?? '')) !== '') {
            $opening = Money::parse($rec['opening_balance']);
            if ($opening === null) {
                throw new \RuntimeException("Row {$line}: invalid opening_balance.");
            }
        }

        $chequeNo = trim((string) ($rec['cheque_number'] ?? ''));
        $zoneCode = trim((string) ($rec['zone_bank_code'] ?? ''));
        $erpLineId = trim((string) ($rec['erp_line_id'] ?? ''));
        $watermark = trim((string) ($rec['watermark_cursor'] ?? ''));

        return [
            'job_code' => $jobCode,
            'job_name' => trim((string) ($rec['job_name'] ?? '')) !== '' ? mb_substr(trim((string) $rec['job_name']), 0, 255) : null,
            'sbu' => trim((string) ($rec['sbu'] ?? '')) !== '' ? mb_substr(trim((string) $rec['sbu']), 0, 255) : null,
            'opening_balance' => $opening,
            'kind' => $kind,
            'invoice_number' => mb_substr(trim((string) ($rec['invoice_number'] ?? '')) ?: ('DELTA-'.$line), 0, 255),
            'invoice_date' => $invoiceDate,
            'party_name' => mb_substr(trim((string) ($rec['party_name'] ?? '')) ?: 'Unspecified Party', 0, 255),
            'invoice_amount' => $invoiceAmount,
            'cheque_number' => $chequeNo !== '' ? mb_substr($chequeNo, 0, 255) : null,
            'zone_bank_code' => $zoneCode !== '' ? mb_substr($zoneCode, 0, 60) : null,
            'flow_date' => $cashDate,
            'amount' => $amount,
            'erp_line_id' => $erpLineId !== '' ? mb_substr($erpLineId, 0, 120) : null,
            'watermark_cursor' => $watermark !== '' ? mb_substr($watermark, 0, 120) : null,
        ];
    }

    /**
     * Classify each job into high (daily), normal (weekly), or dormant (monthly/closed) refresh priority.
     *
     * @return array{0: string, 1: string}
     */
    private function classifyJob(
        string $jobCode,
        ?CashFlowReport $report,
        ?CashFlowJobProfile $profile,
        ?array $ceo,
        bool $hasRecentBank,
        ?CashFlowSyncState $state,
        CarbonImmutable $today
    ): array {
        if ($profile?->actual_end_date !== null) {
            return ['dormant', 'Completed on '.$profile->actual_end_date->toDateString()];
        }

        if ($hasRecentBank) {
            return ['high', $report ? 'Recent bank payout activity (14d)' : 'Recent bank payout · missing Cash Flow report'];
        }

        if ($ceo) {
            $hasOverrun = $ceo['projected_extra_cost'] !== null && Currency::paise($ceo['projected_extra_cost']) > 0;
            if ($ceo['is_loss'] || $ceo['is_old_job'] || $hasOverrun) {
                $reasons = [];
                if ($ceo['is_loss']) {
                    $reasons[] = 'Loss watch';
                }
                if ($hasOverrun) {
                    $reasons[] = 'Cost overrun';
                }
                if ($ceo['is_old_job']) {
                    $reasons[] = 'Old/overdue';
                }

                return ['high', implode(' · ', $reasons)];
            }
        }

        if (! $report) {
            return ['normal', 'Mapped in SBU master · awaiting initial feed'];
        }

        $daysSinceActivity = max(0, (int) $report->activity_to->diffInDays($today, false));
        $lastSynced = $state?->last_synced_at ? CarbonImmutable::parse($state->last_synced_at) : CarbonImmutable::parse($report->created_at);
        $daysSinceSync = max(0, (int) $lastSynced->diffInDays($today, false));

        if ($daysSinceActivity > 120) {
            return ['dormant', 'No activity for '.$daysSinceActivity.' days'];
        }

        if ($daysSinceSync > 7) {
            return ['high', 'Active job · '.$daysSinceSync.'d since last sync'];
        }

        return ['normal', 'Active & recently synced ('.$daysSinceSync.'d ago)'];
    }
}
