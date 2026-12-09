<?php

namespace App\Modules\JobCashFlow\Services;

use App\Services\BankStatementParser as Currency;
use App\Services\ErpWorkbook;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\RichText\RichText;

class CashFlowParser
{
    public const VERSION = 1;

    private const HEADERS = [
        'summary' => ['SBU', 'JOB CODE', 'Period', 'Amount Received from HO', 'Fund Transfer from HO to Zone', 'Site Expense'],
        'collection' => ['Invoice Number', 'Invoice Date', 'Customer Name', 'Job Code', 'SBU', 'Received Amount'],
        'transfer' => ['Invoice Number', 'Invoice Date', 'Vendor Name', 'Job Code', 'Zone Bank Code', 'Transfer Amount'],
        'expense' => ['Invoice Number', 'Invoice Date', 'Vendor Name', 'Invoice Amount', 'Cheque Number', 'Cheque Date', 'Cheque Amount'],
    ];

    public function parse(UploadedFile $file): array
    {
        $path = $file->getRealPath();
        $prefix = (string) file_get_contents($path, false, null, 0, 4096);
        $isHtml = preg_match('/<(?:!doctype\s+html|html|table)\b/i', $prefix) === 1;
        $type = $isHtml ? 'Html' : IOFactory::identify($path, ['Xlsx', 'Xls', 'Html']);
        if ($type === 'Xlsx') {
            $zip = new \ZipArchive;
            if ($zip->open($path) !== true) {
                throw new \RuntimeException('Cannot open the workbook.');
            }
            try {
                $bytes = 0;
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $bytes += $zip->statIndex($i)['size'];
                }
                if ($bytes > 64 * 1024 * 1024) {
                    throw new \RuntimeException('Workbook expands beyond the 64 MB processing limit.');
                }
            } finally {
                $zip->close();
            }
        }
        $reader = IOFactory::createReader($type);
        if (! $isHtml) {
            $info = $reader->listWorksheetInfo($path);
            if (count($info) !== 1) {
                throw new \RuntimeException('Upload one report worksheet per file.');
            }
            if ($info[0]['totalRows'] > 10050) {
                throw new \RuntimeException('Limit: 10,000 detail rows.');
            }
        }
        $reader->setReadDataOnly(false); // Merge ranges define invoice ownership across cheque rows.
        $reader->setReadEmptyCells(false);
        $reader->setReadFilter(new class implements IReadFilter
        {
            public function readCell($columnAddress, $row, $worksheetName = '')
            {
                return $row <= 10050 && strlen($columnAddress) === 1 && $columnAddress <= 'L';
            }
        });
        $book = $reader->load($path);
        try {
            $sheet = $book->getSheet(0);
            $maxRow = $isHtml ? min(10050, max(1, (int) $sheet->getHighestRow())) : max(1, (int) $info[0]['totalRows']);
            $maxColIdx = min(12, Coordinate::columnIndexFromString($isHtml ? $sheet->getHighestColumn() : $info[0]['lastColumnLetter']));
            $maxCol = Coordinate::stringFromColumnIndex(max(1, $maxColIdx));
            $rows = $sheet->rangeToArray('A1:'.$maxCol.$maxRow, null, false, false, false);
            $anchors = [];
            foreach ($sheet->getMergeCells() as $range) {
                [$start,$end] = Coordinate::rangeBoundaries($range);
                if ((int) $end[1] > 10050) {
                    throw new \RuntimeException('Merged range exceeds the report row limit.');
                }
                if ($start[0] <= 4 && $end[1] > $start[1]) {
                    for ($r = $start[1] + 1; $r <= $end[1]; $r++) {
                        for ($col = $start[0]; $col <= min(4, $end[0]); $col++) {
                            $anchors[$r][$col - 1] = (int) $start[1];
                        }
                    }
                }
            }

            return $this->parseRows($rows, $anchors, $sheet->getTitle());
        } finally {
            $book->disconnectWorksheets();
        }
    }

    private static function text($value, int $max = 255): string
    {
        if ($value instanceof RichText) {
            $value = $value->getPlainText();
        }
        if (! is_string($value) && ! is_int($value) && ! is_float($value) && $value !== null) {
            throw new \RuntimeException('Invalid cell value.');
        }
        $text = trim(preg_replace('/[\s\x{00a0}]+/u', ' ', (string) $value));
        if (mb_strlen($text) > $max) {
            throw new \RuntimeException('Text exceeds '.$max.' characters.');
        }

        return $text;
    }

    private static function key($value): string
    {
        return strtolower(self::text($value));
    }

    private static function required($value, string $label, int $max = 255): string
    {
        $value = self::text($value, $max);
        if ($value === '') {
            throw new \RuntimeException($label.' is missing.');
        }

        return $value;
    }

    public function parseRows(array $rows, array $anchors = [], string $sheet = 'Report'): array
    {
        $meta = [];
        $sections = [];
        $headers = [];
        $totals = [];
        $months = [];
        $lines = [];
        $kind = null;
        $sbu = null;
        $collectionSbuRows = [];
        $titles = ['summary of cash flow report' => 'summary', 'bnr corporate fund collection' => 'collection', 'fund transfer from ho to zone' => 'transfer', 'site expenses against fund' => 'expense'];
        foreach ($rows as $i => $raw) {
            $rowNo = $i + 1;
            try {
                foreach ($raw as &$value) {
                    if ($value instanceof RichText) {
                        $value = $value->getPlainText();
                    }
                    if (is_bool($value)) {
                        throw new \RuntimeException('Boolean cells are not valid report values.');
                    }
                    if (is_string($value) && (str_starts_with(ltrim($value), '=') || preg_match('/^#(?:REF!|VALUE!|DIV\/0!|N\/A|NAME\?|NUM!|NULL!)/', $value))) {
                        throw new \RuntimeException('Formula or Excel error cell detected. Export source values from ERP; formulas are not evaluated.');
                    }
                }
                unset($value);
                $r = array_pad($raw, 7, null);
                if (! array_filter($r, fn ($v) => $v !== null && trim((string) $v) !== '')) {
                    continue;
                }
                if (array_filter(array_slice($r, 7), fn ($v) => $v !== null && trim((string) $v) !== '')) {
                    throw new \RuntimeException('Unexpected populated columns after G.');
                }
                $first = self::text($r[0]);
                foreach (['from date' => 'period_from', 'to date' => 'period_to', 'job code' => 'job', 'opening balance' => 'opening_balance', 'closing balance' => 'reported_closing'] as $label => $field) {
                    if (preg_match('/^'.preg_quote($label, '/').'\s*:\s*(.+)$/i', $first, $match)) {
                        if (isset($meta[$field])) {
                            throw new \RuntimeException('Repeated '.$label.' header.');
                        }
                        $meta[$field] = $match[1];
                        $meta[$field.'_row'] = $rowNo;

                        continue 2;
                    }
                }
                if (self::key($first) === 'bnr cash flow report') {
                    continue;
                }
                if (isset($titles[self::key($first)])) {
                    $kind = $titles[self::key($first)];
                    if (isset($sections[$kind])) {
                        throw new \RuntimeException('Repeated '.$kind.' section.');
                    }
                    $sections[$kind] = $rowNo;

                    continue;
                }
                if (! $kind) {
                    throw new \RuntimeException('Unrecognised row before the cash-flow sections.');
                }
                if ($kind !== 'expense' && self::text($r[6]) !== '') {
                    throw new \RuntimeException('Unexpected populated column G in the '.$kind.' section.');
                }
                if (! isset($headers[$kind])) {
                    $expected = array_map([self::class, 'key'], self::HEADERS[$kind]);
                    if (array_map([self::class, 'key'], array_slice($r, 0, count($expected))) !== $expected) {
                        throw new \RuntimeException('Unexpected '.$kind.' column header. Use the original ERP export.');
                    }
                    $headers[$kind] = $rowNo;

                    continue;
                }
                // All footer columns must match the known total-row shape. Blank identities are never silently carried forward.
                $colAText = self::text($r[0]);
                $colAIsTotalLabel = $colAText === '' || preg_match('/^(?:grand\s+|sub\s+)?total\s*:?$/i', $colAText) === 1;
                $footer = match ($kind) {
                    'summary' => $colAIsTotalLabel && self::text($r[1]) === '' && self::text($r[2]) === '' && $r[3] !== null && $r[4] !== null && $r[5] !== null,
                    'collection','transfer' => $colAIsTotalLabel && count(array_filter(array_slice($r, 1, 4), fn ($v) => self::text($v) !== '')) === 0 && $r[5] !== null,
                    'expense' => $colAIsTotalLabel && count(array_filter([$r[1], $r[2], $r[4], $r[5]], fn ($v) => self::text($v) !== '')) === 0 && $r[3] !== null && $r[6] !== null,
                };
                if ($footer) {
                    if (isset($totals[$kind])) {
                        throw new \RuntimeException('Repeated section total.');
                    }
                    $cols = match ($kind) {
                        'summary' => [3, 4, 5],'expense' => [3, 6],default => [5]
                    };
                    $totals[$kind] = ['row' => $rowNo, 'values' => array_map(fn ($c) => Currency::money($r[$c]), $cols)];

                    continue;
                }
                if (isset($totals[$kind])) {
                    throw new \RuntimeException('Unexpected data after section total.');
                }
                if ($kind === 'summary') {
                    $month = ErpWorkbook::date($r[2]);
                    if (substr($month, 8) !== '01') {
                        throw new \RuntimeException('Summary Period must identify the first day of its month.');
                    }
                    if (isset($months[$month])) {
                        throw new \RuntimeException('Duplicate monthly summary period.');
                    }
                    $rowSbu = self::required($r[0], 'SBU');
                    $sbu ??= $rowSbu;
                    if ($sbu !== $rowSbu) {
                        throw new \RuntimeException('Use one SBU per report.');
                    }
                    $months[$month] = ['source_row' => $rowNo, 'month' => $month, 'collections' => Currency::money($r[3]), 'transfers' => Currency::money($r[4]), 'expenses' => Currency::money($r[5]), 'job_code' => self::required($r[1], 'Job code', 60)];

                    continue;
                }
                $invoiceSource = $rowNo;
                if ($kind === 'expense') {
                    $invoiceSource = $anchors[$rowNo][0] ?? $rowNo;
                    for ($c = 0; $c < 4; $c++) {
                        if (isset($anchors[$rowNo][$c])) {
                            if ($anchors[$rowNo][$c] !== $invoiceSource || $invoiceSource <= $headers[$kind]) {
                                throw new \RuntimeException('Inconsistent merged invoice cells.');
                            }
                            if (self::text($r[$c]) !== '') {
                                throw new \RuntimeException('Unexpected value inside a merged invoice group.');
                            }
                            $r[$c] = $rows[$invoiceSource - 1][$c] ?? null;
                        } elseif ($invoiceSource !== $rowNo) {
                            throw new \RuntimeException('Merged invoice fields A:D must cover the same rows.');
                        }
                    }
                }
                $invoice = self::required($r[0], 'Invoice number');
                $invoiceDate = ErpWorkbook::date($r[1]);
                $party = self::required($r[2], 'Customer / vendor');
                $amount = Currency::money($r[$kind === 'expense' ? 6 : 5]);
                $line = ['kind' => $kind, 'source_row' => $rowNo, 'invoice_source_row' => $invoiceSource, 'invoice_number' => $invoice, 'invoice_date' => $invoiceDate, 'party_name' => $party,
                    'invoice_amount' => $kind === 'expense' && $invoiceSource === $rowNo ? Currency::money($r[3]) : null,
                    'cheque_number' => $kind === 'expense' ? self::required($r[4], 'Cheque number') : null,
                    'zone_bank_code' => $kind === 'transfer' ? self::required($r[4], 'Zone bank code', 60) : null,
                    'flow_date' => $kind === 'expense' ? ErpWorkbook::date($r[5]) : $invoiceDate, 'amount' => $amount];
                if ($kind !== 'expense') {
                    $line['job_code'] = self::required($r[3], 'Job code', 60);
                    if ($kind === 'collection') {
                        $collectionSbuRows[] = ['row' => $rowNo, 'sbu' => self::required($r[4], 'SBU')];
                    }
                }
                $lines[] = $line;
                if (count($lines) > 10000) {
                    throw new \RuntimeException('Limit: 10,000 detail entries per report.');
                }
            } catch (\Throwable $e) {
                throw new \RuntimeException('Row '.$rowNo.': '.$e->getMessage(), 0, $e);
            }
        }
        foreach (['period_from', 'period_to', 'job', 'opening_balance', 'reported_closing'] as $key) {
            if (! isset($meta[$key])) {
                throw new \RuntimeException('Missing report metadata: '.$key.'.');
            }
        }
        foreach (array_keys(self::HEADERS) as $section) {
            if (! isset($sections[$section],$headers[$section],$totals[$section])) {
                throw new \RuntimeException('Missing section, header or total: '.$section.'.');
            }
        }
        if (! $months || ! $lines) {
            throw new \RuntimeException('The report contains no summary or detail data.');
        }
        foreach ($collectionSbuRows as $csRow) {
            if ($csRow['sbu'] !== $sbu) {
                throw new \RuntimeException('Row '.$csRow['row'].': Collection SBU differs from the summary.');
            }
        }
        if (! preg_match('/^([A-Za-z0-9_-]{1,60})\s+-\s+(.+)$/u', $meta['job'], $job)
            && ! preg_match('/^([A-Za-z0-9_]{1,60})\s*-\s*(.+)$/u', $meta['job'], $job)) {
            throw new \RuntimeException('Job Code header must include code and description.');
        }
        $from = ErpWorkbook::date($meta['period_from']);
        $to = ErpWorkbook::date($meta['period_to']);
        if ($from > $to) {
            throw new \RuntimeException('Report From Date is after To Date.');
        }
        foreach ($months as &$month) {
            if ($month['job_code'] !== $job[1]) {
                throw new \RuntimeException('Row '.$month['source_row'].': job code differs from report header.');
            }
            unset($month['job_code']);
        } unset($month);
        foreach ($lines as &$line) {
            if (isset($line['job_code']) && $line['job_code'] !== $job[1]) {
                throw new \RuntimeException('Row '.$line['source_row'].': job code differs from report header.');
            }
            unset($line['job_code']);
        } unset($line);
        $dates = array_column($lines, 'flow_date');
        $first = min(array_merge([$from], $dates));
        $last = max(array_merge([$to], $dates, array_keys($months)));
        if ((new \DateTimeImmutable($first))->diff(new \DateTimeImmutable($last))->y > 30) {
            throw new \RuntimeException('Report date span exceeds 30 years. Verify the source dates.');
        }
        $opening = Currency::money($meta['opening_balance']);
        $closing = Currency::money($meta['reported_closing']);
        $controls = $this->controls($lines, $months, $totals, $opening, $closing);
        $warnings = [];
        $outside = array_values(array_filter($lines, fn ($l) => $l['flow_date'] < $from || $l['flow_date'] > $to));
        if ($outside) {
            $warnings[] = ['code' => 'outside_period', 'count' => count($outside), 'rows' => array_column($outside, 'source_row'), 'message' => count($outside).' cash-activity entries fall outside the stated report period. All are retained.'];
        }
        $negative = array_values(array_filter($lines, fn ($l) => $l['kind'] === 'expense' && Currency::paise($l['amount']) < 0));
        if ($negative) {
            $warnings[] = ['code' => 'negative_expenses', 'count' => count($negative), 'rows' => array_column($negative, 'source_row'), 'message' => count($negative).' negative site-expense entries are shown as signed adjustments; they are not assumed to be refunds.'];
        }
        $early = array_values(array_filter($lines, fn ($l) => $l['flow_date'] < $l['invoice_date']));
        if ($early) {
            $warnings[] = ['code' => 'cheque_before_invoice', 'count' => count($early), 'rows' => array_column($early, 'source_row'), 'message' => count($early).' cheque dates precede their invoice dates.'];
        }
        $failed = count(array_filter($controls, fn ($c) => ! $c['passed']));

        return ['sheet_name' => $sheet, 'job_code' => self::required($job[1], 'Job code', 60), 'job_name' => self::required($job[2], 'Job name'), 'sbu' => $sbu,
            'period_from' => $from, 'period_to' => $to, 'activity_from' => min($dates), 'activity_to' => max($dates), 'opening_balance' => $opening, 'reported_closing' => $closing,
            'status' => $failed || $outside || $early ? 'needs_review' : 'validated', 'line_count' => count($lines), 'controls' => $controls, 'warnings' => $warnings, 'parser_version' => self::VERSION,
            'lines' => $lines, 'months' => array_values($months)];
    }

    private function controls(array $lines, array $months, array $totals, string $opening, string $closing): array
    {
        $sum = ['collection' => 0, 'transfer' => 0, 'expense' => 0];
        $invoice = 0;
        $byMonth = [];
        foreach ($lines as $line) {
            $value = Currency::paise($line['amount']);
            $sum[$line['kind']] += $value;
            if ($line['invoice_amount'] !== null) {
                $invoice += Currency::paise($line['invoice_amount']);
            }
            $month = substr($line['flow_date'], 0, 7).'-01';
            $byMonth[$month] ??= ['collections' => 0, 'transfers' => 0, 'expenses' => 0];
            $field = ['collection' => 'collections', 'transfer' => 'transfers', 'expense' => 'expenses'][$line['kind']];
            $byMonth[$month][$field] += $value;
        }
        $checks = [];
        $add = function ($label, $reported, $calculated, $sourceRow) use (&$checks) {
            $difference = $reported === null ? null : Currency::decimal($calculated - Currency::paise($reported));
            $checks[] = ['label' => $label, 'reported' => $reported, 'calculated' => Currency::decimal($calculated), 'difference' => $difference, 'source_row' => $sourceRow, 'passed' => $difference === '0.00'];
        };
        $add('Corporate collections total', $totals['collection']['values'][0], $sum['collection'], $totals['collection']['row']);
        $add('HO to zone transfers total', $totals['transfer']['values'][0], $sum['transfer'], $totals['transfer']['row']);
        $add('Invoice amount total (once per merged group)', $totals['expense']['values'][0], $invoice, $totals['expense']['row']);
        $add('Signed cheque amount total', $totals['expense']['values'][1], $sum['expense'], $totals['expense']['row']);
        foreach (['collections', 'transfers', 'expenses'] as $i => $field) {
            $value = array_sum(array_map(fn ($m) => Currency::paise($m[$field]), $months));
            $add('Summary column total: '.$field, $totals['summary']['values'][$i], $value, $totals['summary']['row']);
        }
        foreach (array_unique(array_merge(array_keys($months), array_keys($byMonth))) as $month) {
            foreach (['collections', 'transfers', 'expenses'] as $field) {
                $add(substr($month, 0, 7).' '.$field, $months[$month][$field] ?? null, $byMonth[$month][$field] ?? 0, $months[$month]['source_row'] ?? null);
            }
        }
        $add('Closing = opening + collections - transfers - signed site expenses', $closing, Currency::paise($opening) + $sum['collection'] - $sum['transfer'] - $sum['expense'], null);

        return $checks;
    }
}
