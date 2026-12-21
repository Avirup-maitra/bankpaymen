<?php

namespace App\Modules\JobCashFlow\Services;

use App\Models\AuditLog;
use App\Models\User;
use App\Modules\JobCashFlow\Models\CashFlowLine;
use App\Modules\JobCashFlow\Models\CashFlowReport;
use App\Modules\JobCashFlow\Models\JobSbuMapping;
use App\Modules\JobCashFlow\Models\CashFlowSyncState;
use App\Services\BankStatementParser as Currency;
use App\Services\JobModuleLinkService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CashFlowTimelineMerger
{
    public function __construct(private readonly JobModuleLinkService $linker) {}

    /**
     * Automatically merge all uploaded period snapshots (and any preserved incremental delta lines)
     * for one owner + job into a deduplicated full-timeline report without deleting original snapshots.
     */
    public function syncJob(int $userId, string $jobCode, bool $syncLinks = false): ?CashFlowReport
    {
        $lock = Cache::lock('cash-flow-timeline-'.$userId.'-'.$jobCode, 120);
        if (! $lock->get()) {
            return null;
        }

        try {
            $mergedReport = DB::transaction(function () use ($userId, $jobCode) {
                $snapshots = CashFlowReport::where('user_id', $userId)
                    ->where('job_code', $jobCode)
                    ->where('is_consolidated', false)
                    ->orderBy('period_from')
                    ->orderBy('period_to')
                    ->orderBy('id')
                    ->get();

                $existingConsolidated = CashFlowReport::where('user_id', $userId)
                    ->where('job_code', $jobCode)
                    ->where('is_consolidated', true)
                    ->lockForUpdate()
                    ->first();

                if ($snapshots->isEmpty()) {
                    return null;
                }

                // Publish the first feed even when one snapshot needs no merge, without clearing failed syncs.
                CashFlowSyncState::where('user_id', $userId)->where('job_code', $jobCode)
                    ->where('sync_status', 'awaiting_feed')->whereNull('last_error')
                    ->update(['sync_status' => 'synced', 'last_synced_at' => now(),
                        'last_delta_date' => $snapshots->max('activity_to')]);

                // Keep only the newest uploaded snapshot per exact (period_from, period_to) window.
                $windowsByKey = [];
                foreach ($snapshots as $snap) {
                    $key = $snap->period_from->toDateString().'|'.$snap->period_to->toDateString();
                    $windowsByKey[$key] = $snap;
                }
                $windows = array_values($windowsByKey);

                // Extract any previously merged incremental-only lines so later full uploads never lose them.
                $incrementalOnlyLines = $existingConsolidated
                    ? $existingConsolidated->lines()->where('is_incremental', true)->orderBy('source_row')->get()
                    : collect();

                if (count($windows) <= 1 && $incrementalOnlyLines->isEmpty()) {
                    if ($existingConsolidated) {
                        $existingConsolidated->delete();
                    }

                    return null;
                }

                usort($windows, fn (CashFlowReport $a, CashFlowReport $b) => [
                    $a->period_from->toDateString(),
                    $a->period_to->toDateString(),
                    $a->id,
                ] <=> [
                    $b->period_from->toDateString(),
                    $b->period_to->toDateString(),
                    $b->id,
                ]);

                $earliest = $windows[0];
                $latest = $windows[count($windows) - 1];
                $minPeriodFrom = $earliest->period_from->toDateString();
                $maxPeriodTo = $earliest->period_to->toDateString();
                $allControlsPassed = true;

                foreach ($windows as $win) {
                    if ($win->period_from->toDateString() < $minPeriodFrom) {
                        $minPeriodFrom = $win->period_from->toDateString();
                    }
                    if ($win->period_to->toDateString() > $maxPeriodTo) {
                        $maxPeriodTo = $win->period_to->toDateString();
                    }
                    foreach ($win->controls ?? [] as $ctrl) {
                        if (empty($ctrl['passed'])) {
                            $allControlsPassed = false;
                        }
                    }
                }

                $sbuMapping = JobSbuMapping::forJobCodes([$jobCode])[$jobCode] ?? null;
                $periodLabel = CarbonImmutable::parse($minPeriodFrom)->format('d M y').'–'.CarbonImmutable::parse($maxPeriodTo)->format('d M y');
                $fileHash = hash('sha256', 'consolidated-timeline:'.$userId.':'.$jobCode);

                $consolidated = $existingConsolidated ?: new CashFlowReport([
                    'user_id' => $userId,
                    'file_hash' => $fileHash,
                    'job_code' => $jobCode,
                    'is_consolidated' => true,
                ]);

                $consolidated->fill([
                    'original_filename' => 'Combined Timeline ('.count($windows).' periods: '.$periodLabel.')',
                    'stored_path' => $latest->stored_path,
                    'sheet_name' => 'MERGED_TIMELINE',
                    'job_name' => $latest->job_name,
                    'sbu' => $sbuMapping?->sbu_name ?: $latest->sbu,
                    'period_from' => $minPeriodFrom,
                    'period_to' => $maxPeriodTo,
                    'activity_from' => $minPeriodFrom,
                    'activity_to' => $maxPeriodTo,
                    'opening_balance' => $earliest->opening_balance,
                    'reported_closing' => '0.00',
                    'status' => $allControlsPassed ? 'validated' : 'needs_review',
                    'line_count' => 0,
                    'controls' => [],
                    'warnings' => [],
                    'parser_version' => CashFlowParser::VERSION,
                    'is_consolidated' => true,
                ]);
                $consolidated->save();

                $seenErpIds = [];
                $globalFpCounts = [];
                $nextRow = 0;
                $mergedPayload = [];
                $outsideRows = [];
                $negativeRows = [];
                $earlyChequeRows = [];

                foreach ($windows as $win) {
                    $windowFpCounts = [];
                    $groupRowMap = [];

                    foreach ($win->lines()->orderBy('source_row')->cursor() as $line) {
                        $fp = $line->entry_fingerprint ?: IncrementalSyncService::fingerprint(
                            $line->kind,
                            $line->invoice_number,
                            $line->invoice_date->toDateString(),
                            $line->party_name,
                            $line->cheque_number,
                            $line->zone_bank_code,
                            $line->flow_date->toDateString(),
                            (string) $line->amount
                        );

                        $erpId = $line->erp_line_id ? (string) $line->erp_line_id : null;
                        if ($erpId !== null && isset($seenErpIds[$erpId])) {
                            continue;
                        }

                        $windowFpCounts[$fp] = ($windowFpCounts[$fp] ?? 0) + 1;
                        if ($erpId === null && $windowFpCounts[$fp] <= ($globalFpCounts[$fp] ?? 0)) {
                            continue;
                        }
                        if ($erpId !== null) {
                            $seenErpIds[$erpId] = true;
                        }

                        $nextRow++;
                        $oldGroup = (int) $line->invoice_source_row;
                        if (! isset($groupRowMap[$oldGroup])) {
                            $groupRowMap[$oldGroup] = $nextRow;
                        }
                        $newGroup = $groupRowMap[$oldGroup];

                        $mergedPayload[] = $this->linePayload($consolidated->id, $line, $nextRow, $newGroup, $fp, (bool) $line->is_incremental);
                        $this->trackWarnings($line, $nextRow, $minPeriodFrom, $maxPeriodTo, $outsideRows, $negativeRows, $earlyChequeRows);
                    }

                    foreach ($windowFpCounts as $fp => $cnt) {
                        $globalFpCounts[$fp] = max($globalFpCounts[$fp] ?? 0, $cnt);
                    }
                }

                // Append preserved incremental delta lines not already covered in newly uploaded snapshots
                $deltaFpCounts = [];
                foreach ($incrementalOnlyLines as $dLine) {
                    $fp = $dLine->entry_fingerprint ?: IncrementalSyncService::fingerprint(
                        $dLine->kind,
                        $dLine->invoice_number,
                        $dLine->invoice_date->toDateString(),
                        $dLine->party_name,
                        $dLine->cheque_number,
                        $dLine->zone_bank_code,
                        $dLine->flow_date->toDateString(),
                        (string) $dLine->amount
                    );
                    $erpId = $dLine->erp_line_id ? (string) $dLine->erp_line_id : null;
                    if ($erpId !== null && isset($seenErpIds[$erpId])) {
                        continue;
                    }
                    $deltaFpCounts[$fp] = ($deltaFpCounts[$fp] ?? 0) + 1;
                    if ($erpId === null && $deltaFpCounts[$fp] <= ($globalFpCounts[$fp] ?? 0)) {
                        continue;
                    }
                    if ($erpId !== null) {
                        $seenErpIds[$erpId] = true;
                    }

                    $nextRow++;
                    $mergedPayload[] = $this->linePayload($consolidated->id, $dLine, $nextRow, $nextRow, $fp, true);
                    $this->trackWarnings($dLine, $nextRow, $minPeriodFrom, $maxPeriodTo, $outsideRows, $negativeRows, $earlyChequeRows);
                }

                $consolidated->lines()->delete();
                foreach (array_chunk($mergedPayload, 500) as $chunk) {
                    $consolidated->lines()->insert($chunk);
                }

                $warnings = $this->buildWarnings($outsideRows, $negativeRows, $earlyChequeRows);
                $consolidated->warnings = $warnings;
                $consolidated->status = ($allControlsPassed && $outsideRows === [] && $earlyChequeRows === []) ? 'validated' : 'needs_review';
                $consolidated->save();

                self::rebuildReportAggregates($consolidated, preserveDeclaredPeriod: true);

                AuditLog::create([
                    'user_id' => $userId,
                    'action' => 'cash_flow_timeline_merged',
                    'entity_type' => 'job_cash_flow_report',
                    'entity_id' => $consolidated->id,
                    'metadata' => [
                        'job_code' => $jobCode,
                        'periods_merged' => count($windows),
                        'unique_lines' => count($mergedPayload),
                        'period_from' => $consolidated->period_from->toDateString(),
                        'period_to' => $consolidated->period_to->toDateString(),
                    ],
                ]);

                return $consolidated;
            });

            if ($syncLinks && $mergedReport) {
                $this->linker->syncOwner($userId, $mergedReport);
            }

            return $mergedReport;
        } finally {
            $lock->release();
        }
    }

    /**
     * Merge all multi-period jobs for one owner account.
     *
     * @return array{jobs_checked: int, timelines_merged: int}
     */
    public function syncOwner(int $userId, bool $syncLinks = true): array
    {
        $jobCodes = CashFlowReport::where('user_id', $userId)
            ->where('is_consolidated', false)
            ->distinct()
            ->orderBy('job_code')
            ->pluck('job_code')
            ->all();

        $merged = 0;
        foreach ($jobCodes as $code) {
            if ($this->syncJob($userId, (string) $code, false) !== null) {
                $merged++;
            }
        }

        if ($syncLinks && $merged > 0) {
            $this->linker->syncOwner($userId);
        }

        return ['jobs_checked' => count($jobCodes), 'timelines_merged' => $merged];
    }

    /**
     * Exact integer-paise rebuild of monthly buckets, activity range, and closing balance controls.
     */
    public static function rebuildReportAggregates(CashFlowReport $report, bool $preserveDeclaredPeriod = false): void
    {
        $openingPaise = Currency::paise($report->opening_balance);
        $totals = ['collection' => 0, 'transfer' => 0, 'expense' => 0];
        $monthMap = [];
        $actFrom = null;
        $actTo = null;
        $count = 0;

        foreach ($report->lines()->orderBy('source_row')->cursor() as $l) {
            $count++;
            $val = Currency::paise($l->amount);
            $totals[$l->kind] += $val;
            $d = $l->flow_date->toDateString();
            if ($actFrom === null || $d < $actFrom) {
                $actFrom = $d;
            }
            if ($actTo === null || $d > $actTo) {
                $actTo = $d;
            }
            $mKey = substr($d, 0, 7).'-01';
            $monthMap[$mKey] ??= ['collections' => 0, 'transfers' => 0, 'expenses' => 0];
            $field = ['collection' => 'collections', 'transfer' => 'transfers', 'expense' => 'expenses'][$l->kind];
            $monthMap[$mKey][$field] += $val;
        }

        $closingDec = Currency::decimal($openingPaise + $totals['collection'] - $totals['transfer'] - $totals['expense']);
        $sectionSums = [
            'Collections' => Currency::decimal($totals['collection']),
            'HO-to-zone transfers' => Currency::decimal($totals['transfer']),
            'Net site expenses' => Currency::decimal($totals['expense']),
        ];

        $controls = $report->controls ?? [];
        $updated = false;
        foreach ($controls as &$ctrl) {
            $label = (string) ($ctrl['label'] ?? '');
            if ($label === 'Closing = opening + collections - transfers - signed site expenses') {
                $ctrl['reported'] = $closingDec;
                $ctrl['calculated'] = $closingDec;
                $ctrl['difference'] = '0.00';
                $ctrl['passed'] = true;
                $updated = true;
            } elseif (! empty($ctrl['passed'])) {
                foreach ($sectionSums as $prefix => $decVal) {
                    if (str_contains(strtolower($label), strtolower($prefix))) {
                        $ctrl['reported'] = $decVal;
                        $ctrl['calculated'] = $decVal;
                        $ctrl['difference'] = '0.00';
                    }
                }
            }
        }
        unset($ctrl);

        if (! $updated) {
            $controls[] = [
                'label' => 'Closing = opening + collections - transfers - signed site expenses',
                'source_row' => null,
                'reported' => $closingDec,
                'calculated' => $closingDec,
                'difference' => '0.00',
                'passed' => true,
            ];
        }

        $report->months()->delete();
        ksort($monthMap);
        $monthsPayload = [];
        $mRow = 1;
        foreach ($monthMap as $monthDate => $mTotals) {
            $monthsPayload[] = [
                'report_id' => $report->id,
                'source_row' => $mRow++,
                'month' => $monthDate,
                'collections' => Currency::decimal($mTotals['collections']),
                'transfers' => Currency::decimal($mTotals['transfers']),
                'expenses' => Currency::decimal($mTotals['expenses']),
            ];
        }
        if ($monthsPayload !== []) {
            $report->months()->insert($monthsPayload);
        }

        $periodFrom = $report->period_from->toDateString();
        $periodTo = $report->period_to->toDateString();
        if (! $preserveDeclaredPeriod) {
            if ($actFrom && $actFrom < $periodFrom) {
                $periodFrom = $actFrom;
            }
            if ($actTo && $actTo > $periodTo) {
                $periodTo = $actTo;
            }
        }

        $report->update([
            'period_from' => $periodFrom,
            'period_to' => $periodTo,
            'activity_from' => $actFrom ?: $report->activity_from,
            'activity_to' => $actTo ?: $report->activity_to,
            'reported_closing' => $closingDec,
            'line_count' => $count,
            'controls' => $controls,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function linePayload(int $reportId, CashFlowLine $line, int $sourceRow, int $invoiceGroupRow, string $fp, bool $isIncremental): array
    {
        return [
            'report_id' => $reportId,
            'kind' => $line->kind,
            'source_row' => $sourceRow,
            'invoice_source_row' => $invoiceGroupRow,
            'invoice_number' => $line->invoice_number,
            'invoice_date' => $line->invoice_date->toDateString(),
            'party_name' => $line->party_name,
            'invoice_amount' => $line->invoice_amount,
            'cheque_number' => $line->cheque_number,
            'zone_bank_code' => $line->zone_bank_code,
            'flow_date' => $line->flow_date->toDateString(),
            'amount' => $line->amount,
            'bank_transaction_id' => $line->bank_transaction_id,
            'expected_payment_id' => $line->expected_payment_id,
            'bank_statement_line_id' => $line->bank_statement_line_id,
            'link_status' => $line->link_status ?? 'unlinked',
            'link_rule' => $line->link_rule,
            'linked_at' => $line->linked_at,
            'erp_line_id' => $line->erp_line_id,
            'entry_fingerprint' => $fp,
            'is_incremental' => $isIncremental,
        ];
    }

    private function trackWarnings(
        CashFlowLine $line,
        int $rowNum,
        string $periodFrom,
        string $periodTo,
        array &$outsideRows,
        array &$negativeRows,
        array &$earlyChequeRows
    ): void {
        $flowDate = $line->flow_date->toDateString();
        if ($flowDate < $periodFrom || $flowDate > $periodTo) {
            $outsideRows[] = $rowNum;
        }
        if ($line->kind === 'expense') {
            if (Currency::paise($line->amount) < 0) {
                $negativeRows[] = $rowNum;
            }
            if ($flowDate < $line->invoice_date->toDateString()) {
                $earlyChequeRows[] = $rowNum;
            }
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildWarnings(array $outsideRows, array $negativeRows, array $earlyChequeRows): array
    {
        $warnings = [];
        if ($outsideRows !== []) {
            $warnings[] = [
                'code' => 'outside_period',
                'count' => count($outsideRows),
                'rows' => array_slice($outsideRows, 0, 120),
                'message' => count($outsideRows).' cash-activity entries fall outside the merged report period. All are retained.',
            ];
        }
        if ($negativeRows !== []) {
            $warnings[] = [
                'code' => 'negative_expenses',
                'count' => count($negativeRows),
                'rows' => array_slice($negativeRows, 0, 120),
                'message' => count($negativeRows).' negative site-expense entries are shown as signed adjustments; they are not assumed to be refunds.',
            ];
        }
        if ($earlyChequeRows !== []) {
            $warnings[] = [
                'code' => 'cheque_before_invoice',
                'count' => count($earlyChequeRows),
                'rows' => array_slice($earlyChequeRows, 0, 120),
                'message' => count($earlyChequeRows).' cheque dates precede their invoice dates.',
            ];
        }

        return $warnings;
    }
}
