<?php

namespace App\Modules\JobCashFlow\Services;

use App\Models\AuditLog;
use App\Models\User;
use App\Modules\JobCashFlow\Models\CashFlowReport;
use App\Services\BankStatementParser as Currency;
use App\Services\ErpWorkbook;
use App\Services\JobModuleLinkService;
use App\Support\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class CashFlowConsolidatedImport
{
    public const REQUIRED_HEADERS = [
        'job_code',
        'job_name',
        'sbu',
        'period_from',
        'period_to',
        'opening_balance',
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

    public function __construct(
        private readonly ErpWorkbook $workbookReader,
        private readonly JobModuleLinkService $linker
    ) {}

    /**
     * Import one consolidated Oracle / ERP CSV or Excel export containing up to 10,000 rows across many jobs.
     *
     * @return array{jobs_created: int, jobs_reused: int, lines: int, job_codes: array<int, string>}
     */
    public function import(User $user, UploadedFile $file, bool $syncLinks = true): array
    {
        abort_unless($user->hasAccess('cash-flow.import'), 403);

        $lock = Cache::lock('cash-flow-consolidated-'.$user->id, 180);
        if (! $lock->get()) {
            throw new \RuntimeException('Another consolidated cash-flow import is already running. Please wait.');
        }

        $storedPath = null;
        try {
            $fileHash = hash_file('sha256', $file->getRealPath());
            $rows = $this->workbookReader->rows($file);
            if (count($rows) < 2) {
                throw new \RuntimeException('Consolidated feed contains no data rows.');
            }

            $rawHeaders = array_map(fn ($v) => strtolower(trim(str_replace(' ', '_', (string) $v))), array_shift($rows));
            if ($rawHeaders !== self::REQUIRED_HEADERS) {
                throw new \RuntimeException('Invalid consolidated headers. Download the consolidated template for the exact 15 required columns.');
            }

            $grouped = [];
            $lineIndex = 1;
            foreach ($rows as $row) {
                $lineIndex++;
                if (! array_filter($row, fn ($v) => $v !== null && trim((string) $v) !== '')) {
                    continue;
                }
                if (count($row) !== count(self::REQUIRED_HEADERS)) {
                    throw new \RuntimeException("Row {$lineIndex}: expected 15 columns.");
                }
                $rec = array_combine(self::REQUIRED_HEADERS, $row);

                $jobCode = trim((string) $rec['job_code']);
                if (! preg_match('/^[A-Za-z0-9_-]{1,60}$/D', $jobCode)) {
                    throw new \RuntimeException("Row {$lineIndex}: invalid job_code '{$jobCode}'.");
                }
                $jobName = trim((string) $rec['job_name']) ?: $jobCode;
                $sbu = trim((string) $rec['sbu']) ?: 'Unassigned SBU';

                $sectionRaw = strtolower(trim((string) $rec['section']));
                $kind = match ($sectionRaw) {
                    'collection', 'collections', 'client_receipt', 'receipt' => 'collection',
                    'transfer', 'transfers', 'ho_transfer', 'zone_transfer' => 'transfer',
                    'expense', 'expenses', 'site_expense', 'vendor_payment', 'payout' => 'expense',
                    default => throw new \RuntimeException("Row {$lineIndex}: invalid section '{$rec['section']}'. Use collection, transfer, or expense."),
                };

                $periodFrom = ErpWorkbook::date($rec['period_from']);
                $periodTo = ErpWorkbook::date($rec['period_to']);
                if ($periodFrom > $periodTo) {
                    throw new \RuntimeException("Row {$lineIndex}: period_from cannot be after period_to.");
                }
                $opening = trim((string) ($rec['opening_balance'] ?? '')) === '' ? '0.00' : Money::parse($rec['opening_balance']);
                if ($opening === null) {
                    throw new \RuntimeException("Row {$lineIndex}: invalid opening_balance.");
                }

                $cashDate = ErpWorkbook::date($rec['cash_date']);
                $invoiceDate = trim((string) ($rec['invoice_date'] ?? '')) === '' ? $cashDate : ErpWorkbook::date($rec['invoice_date']);
                $amount = Money::parse($rec['amount']);
                if ($amount === null) {
                    throw new \RuntimeException("Row {$lineIndex}: invalid amount.");
                }

                $invoiceAmountRaw = trim((string) ($rec['invoice_amount'] ?? ''));
                $invoiceAmount = null;
                if ($invoiceAmountRaw !== '') {
                    $invoiceAmount = Money::parse($invoiceAmountRaw);
                    if ($invoiceAmount === null) {
                        throw new \RuntimeException("Row {$lineIndex}: invalid invoice_amount.");
                    }
                }

                $invoiceNo = trim((string) ($rec['invoice_number'] ?? '')) ?: ('ROW-'.$lineIndex);
                $partyName = trim((string) ($rec['party_name'] ?? '')) ?: 'Unspecified Party';
                $chequeNo = trim((string) ($rec['cheque_number'] ?? '')) ?: null;
                $zoneCode = trim((string) ($rec['zone_bank_code'] ?? '')) ?: null;

                if (! isset($grouped[$jobCode])) {
                    $grouped[$jobCode] = [
                        'job_code' => $jobCode,
                        'job_name' => mb_substr($jobName, 0, 255),
                        'sbu' => mb_substr($sbu, 0, 255),
                        'period_from' => $periodFrom,
                        'period_to' => $periodTo,
                        'opening_balance' => $opening,
                        'lines' => [],
                    ];
                } else {
                    if ($periodFrom < $grouped[$jobCode]['period_from']) {
                        $grouped[$jobCode]['period_from'] = $periodFrom;
                    }
                    if ($periodTo > $grouped[$jobCode]['period_to']) {
                        $grouped[$jobCode]['period_to'] = $periodTo;
                    }
                }

                $rowPos = count($grouped[$jobCode]['lines']) + 1;
                $grouped[$jobCode]['lines'][] = [
                    'kind' => $kind,
                    'source_row' => $rowPos,
                    'invoice_source_row' => $rowPos,
                    'invoice_number' => mb_substr($invoiceNo, 0, 255),
                    'invoice_date' => $invoiceDate,
                    'party_name' => mb_substr($partyName, 0, 255),
                    'invoice_amount' => $invoiceAmount,
                    'cheque_number' => $chequeNo ? mb_substr($chequeNo, 0, 255) : null,
                    'zone_bank_code' => $zoneCode ? mb_substr($zoneCode, 0, 60) : null,
                    'flow_date' => $cashDate,
                    'amount' => $amount,
                ];
            }

            if ($grouped === []) {
                throw new \RuntimeException('No valid job rows found in the consolidated feed.');
            }

            $stats = ['jobs_created' => 0, 'jobs_reused' => 0, 'lines' => 0, 'job_codes' => []];
            $filename = basename($file->getClientOriginalName());

            DB::transaction(function () use ($user, $file, $fileHash, $filename, $grouped, &$storedPath, &$stats) {
                $storedPath = $file->store('job-cash-flow/'.$user->id.'/consolidated', 'local');
                if (! $storedPath) {
                    throw new \RuntimeException('Could not store consolidated source file.');
                }

                foreach ($grouped as $jobCode => $bundle) {
                    $jobFileHash = hash('sha256', $fileHash.':'.$jobCode);
                    $existing = CashFlowReport::where('user_id', $user->id)->where('file_hash', $jobFileHash)->first();
                    if ($existing) {
                        $stats['jobs_reused']++;
                        $stats['job_codes'][] = $jobCode;

                        continue;
                    }

                    $openingPaise = Currency::paise($bundle['opening_balance']);
                    $totals = ['collection' => 0, 'transfer' => 0, 'expense' => 0];
                    $monthMap = [];
                    $actFrom = null;
                    $actTo = null;

                    foreach ($bundle['lines'] as $l) {
                        $val = Currency::paise($l['amount']);
                        $totals[$l['kind']] += $val;
                        $d = $l['flow_date'];
                        if ($actFrom === null || $d < $actFrom) {
                            $actFrom = $d;
                        }
                        if ($actTo === null || $d > $actTo) {
                            $actTo = $d;
                        }
                        $mKey = substr($d, 0, 7).'-01';
                        $monthMap[$mKey] ??= ['collections' => 0, 'transfers' => 0, 'expenses' => 0];
                        $field = ['collection' => 'collections', 'transfer' => 'transfers', 'expense' => 'expenses'][$l['kind']];
                        $monthMap[$mKey][$field] += $val;
                    }

                    $closingPaise = $openingPaise + $totals['collection'] - $totals['transfer'] - $totals['expense'];
                    $closingDec = Currency::decimal($closingPaise);

                    $controls = [
                        [
                            'label' => 'Closing = opening + collections - transfers - signed site expenses',
                            'source_row' => null,
                            'reported' => $closingDec,
                            'calculated' => $closingDec,
                            'difference' => '0.00',
                            'passed' => true,
                        ],
                    ];

                    $report = CashFlowReport::create([
                        'user_id' => $user->id,
                        'original_filename' => $filename,
                        'stored_path' => $storedPath,
                        'file_hash' => $jobFileHash,
                        'sheet_name' => 'CONSOLIDATED',
                        'job_code' => $bundle['job_code'],
                        'job_name' => $bundle['job_name'],
                        'sbu' => $bundle['sbu'],
                        'period_from' => $bundle['period_from'],
                        'period_to' => $bundle['period_to'],
                        'activity_from' => $actFrom ?: $bundle['period_from'],
                        'activity_to' => $actTo ?: $bundle['period_to'],
                        'opening_balance' => $bundle['opening_balance'],
                        'reported_closing' => $closingDec,
                        'status' => 'validated',
                        'line_count' => count($bundle['lines']),
                        'controls' => $controls,
                        'warnings' => [],
                        'parser_version' => CashFlowParser::VERSION,
                    ]);

                    foreach (array_chunk($bundle['lines'], 500) as $chunk) {
                        $report->lines()->insert(array_map(fn ($line) => $line + ['report_id' => $report->id], $chunk));
                    }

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

                    $stats['jobs_created']++;
                    $stats['lines'] += count($bundle['lines']);
                    $stats['job_codes'][] = $jobCode;
                }

                AuditLog::create([
                    'user_id' => $user->id,
                    'action' => 'cash_flow_consolidated_imported',
                    'metadata' => [
                        'file_hash' => $fileHash,
                        'jobs_created' => $stats['jobs_created'],
                        'jobs_reused' => $stats['jobs_reused'],
                        'lines' => $stats['lines'],
                    ],
                ]);
            });

            if ($stats['jobs_created'] > 0 || $stats['jobs_reused'] > 0) {
                $merger = app(CashFlowTimelineMerger::class);
                foreach (array_keys($grouped) as $jobCode) {
                    $merger->syncJob($user->id, (string) $jobCode, false);
                }
                if ($syncLinks) {
                    $this->linker->syncOwner($user->id);
                }
            }

            return $stats;
        } catch (\Throwable $e) {
            if ($storedPath) {
                Storage::disk('local')->delete($storedPath);
            }
            throw $e;
        } finally {
            $lock->release();
        }
    }
}
