<?php

namespace App\Modules\JobCashFlow\Services;

use App\Models\AuditLog;
use App\Models\User;
use App\Modules\JobCashFlow\Models\CashFlowJobProfile;
use App\Modules\JobCashFlow\Models\CashFlowReport;
use App\Services\ErpWorkbook;
use App\Support\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class CashFlowBaselineImport
{
    public const HEADERS = [
        'job_code',
        'contract_value',
        'budgeted_cost',
        'planned_start_date',
        'planned_end_date',
        'forecast_end_date',
        'actual_end_date',
        'progress_percent',
        'recoverable_claims',
        'notes',
    ];

    public function __construct(private readonly ErpWorkbook $workbookReader) {}

    /**
     * Atomically import or update contract/budget/schedule/recovery baselines across many jobs.
     *
     * @return array{updated: int, job_codes: array<int, string>}
     */
    public function import(User $user, UploadedFile $file): array
    {
        abort_unless($user->hasAccess('cash-flow.import'), 403);

        $rows = $this->workbookReader->rows($file);
        if (count($rows) < 2) {
            throw new \RuntimeException('Baseline file contains no data rows.');
        }

        $headers = array_map(fn ($v) => strtolower(trim(str_replace(' ', '_', (string) $v))), array_shift($rows));
        if ($headers !== self::HEADERS) {
            throw new \RuntimeException('Invalid baseline columns. Download the baseline template for the exact 10 columns.');
        }

        $parsed = [];
        $line = 1;
        foreach ($rows as $row) {
            $line++;
            if (! array_filter($row, fn ($v) => $v !== null && trim((string) $v) !== '')) {
                continue;
            }
            if (count($row) !== count(self::HEADERS)) {
                throw new \RuntimeException("Row {$line}: expected 10 columns.");
            }
            $rec = array_combine(self::HEADERS, $row);
            $jobCode = trim((string) $rec['job_code']);
            if (! preg_match('/^[A-Za-z0-9_-]{1,60}$/D', $jobCode)) {
                throw new \RuntimeException("Row {$line}: invalid job_code '{$jobCode}'.");
            }

            $contract = trim((string) ($rec['contract_value'] ?? '')) === '' ? null : Money::parse($rec['contract_value']);
            $budget = trim((string) ($rec['budgeted_cost'] ?? '')) === '' ? null : Money::parse($rec['budgeted_cost']);
            $claims = trim((string) ($rec['recoverable_claims'] ?? '')) === '' ? null : Money::parse($rec['recoverable_claims']);
            foreach (['contract_value' => $contract, 'budgeted_cost' => $budget, 'recoverable_claims' => $claims] as $col => $parsedMoney) {
                if (trim((string) ($rec[$col] ?? '')) !== '' && ($parsedMoney === null || str_starts_with($parsedMoney, '-'))) {
                    throw new \RuntimeException("Row {$line}: {$col} must be a non-negative number.");
                }
            }

            $startDate = trim((string) ($rec['planned_start_date'] ?? '')) === '' ? null : ErpWorkbook::date($rec['planned_start_date']);
            $endDate = trim((string) ($rec['planned_end_date'] ?? '')) === '' ? null : ErpWorkbook::date($rec['planned_end_date']);
            $forecastDate = trim((string) ($rec['forecast_end_date'] ?? '')) === '' ? null : ErpWorkbook::date($rec['forecast_end_date']);
            $actualDate = trim((string) ($rec['actual_end_date'] ?? '')) === '' ? null : ErpWorkbook::date($rec['actual_end_date']);
            if ($startDate && $endDate && $endDate < $startDate) {
                throw new \RuntimeException("Row {$line}: planned_end_date cannot precede planned_start_date.");
            }

            $progressRaw = trim((string) ($rec['progress_percent'] ?? ''));
            $progress = null;
            if ($progressRaw !== '') {
                if (! is_numeric($progressRaw) || (float) $progressRaw < 0 || (float) $progressRaw > 100) {
                    throw new \RuntimeException("Row {$line}: progress_percent must be between 0 and 100.");
                }
                $progress = number_format((float) $progressRaw, 2, '.', '');
            }

            $notes = trim((string) ($rec['notes'] ?? ''));
            $parsed[$jobCode] = [
                'contract_value' => $contract,
                'budgeted_cost' => $budget,
                'planned_start_date' => $startDate,
                'planned_end_date' => $endDate,
                'forecast_end_date' => $forecastDate,
                'actual_end_date' => $actualDate,
                'progress_percent' => $progress,
                'recoverable_claims' => $claims,
                'notes' => $notes !== '' ? mb_substr($notes, 0, 2000) : null,
            ];
        }

        if ($parsed === []) {
            throw new \RuntimeException('No baseline rows found to import.');
        }

        // Preserve owner scoping: find authoritative report owners for visible job codes when ADMIN/all-data is importing
        $visibleReports = CashFlowReport::visible($user)
            ->whereIn('job_code', array_keys($parsed))
            ->orderByDesc('period_to')
            ->orderByDesc('id')
            ->get(['user_id', 'job_code'])
            ->keyBy('job_code');

        return DB::transaction(function () use ($user, $parsed, $visibleReports) {
            $codes = [];
            foreach ($parsed as $jobCode => $attrs) {
                $targetOwnerId = $visibleReports->get($jobCode)?->user_id ?? $user->id;
                CashFlowJobProfile::updateOrCreate(
                    ['user_id' => $targetOwnerId, 'job_code' => $jobCode],
                    array_merge($attrs, ['updated_by' => $user->id])
                );
                $codes[] = $jobCode;
            }

            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'cash_flow_baselines_imported',
                'metadata' => ['count' => count($codes), 'jobs' => array_slice($codes, 0, 25)],
            ]);

            return ['updated' => count($codes), 'job_codes' => $codes];
        });
    }
}
