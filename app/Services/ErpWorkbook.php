<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;

class ErpWorkbook
{
    /** Bounded imports; never execute spreadsheet formulas or follow external links. */
    public function rows(UploadedFile $file): array
    {
        if (strtolower($file->getClientOriginalExtension()) === 'csv') {
            $handle = fopen($file->getRealPath(), 'rb');
            $rows = [];
            try {
                while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
                    if (count($rows) >= 10050 || count($row) > 50) {
                        throw new \RuntimeException('Limit: 10,000 data rows and 50 columns per file.');
                    }
                    $rows[] = $row;
                }
            } finally {
                fclose($handle);
            }
            if ($rows) {
                $rows[0][0] = preg_replace('/^\xEF\xBB\xBF/', '', $rows[0][0] ?? '');
            }

            return $rows;
        }
        $prefix = file_get_contents($file->getRealPath(), false, null, 0, 4096);
        if (is_string($prefix) && str_starts_with(ltrim($prefix), '{\rtf')) {
            return $this->rtfRows($file->getRealPath());
        }
        if (preg_match('/<(?:!doctype\s+html|html|table)\b/i', $prefix)) {
            return $this->htmlRows($file->getRealPath());
        }
        if ($this->looksLikeDelimitedText($prefix)) {
            return $this->delimitedRows($file->getRealPath(), "\t");
        }
        $type = IOFactory::identify($file->getRealPath(), ['Xls', 'Xlsx']);
        $reader = IOFactory::createReader($type);
        $info = $reader->listWorksheetInfo($file->getRealPath());
        if (count($info) !== 1) {
            throw new \RuntimeException('Use one worksheet per file; upload additional worksheets as separate files.');
        }
        if ($info[0]['totalRows'] > 10050 || $info[0]['totalColumns'] > 50) {
            throw new \RuntimeException('Limit: 10,000 data rows and 50 columns per file.');
        }
        $reader->setReadDataOnly(true);
        $reader->setReadEmptyCells(false);
        $book = $reader->load($file->getRealPath());
        try {
            // Column formatting may extend to XFD despite a small actual data range.
            $range = 'A1:'.$info[0]['lastColumnLetter'].max(1, $info[0]['totalRows']);
            return $book->getActiveSheet()->rangeToArray($range, null, false, false, false);
        } finally {
            $book->disconnectWorksheets();
        }
    }

    /** Oracle BI Publisher exports HTML tables under an .xls filename. Read text only. */
    private function htmlRows(string $path): array
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new \DOMDocument;
            $document->loadHTML('<?xml encoding="UTF-8">'.file_get_contents($path), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new \DOMXPath($document);
            foreach ($xpath->query('//script|//style') as $node) $node->parentNode->removeChild($node);
            $rows = [];
            foreach ($xpath->query('//tr') as $tr) {
                $row = [];
                foreach ($xpath->query('./td|./th', $tr) as $cell) {
                    // Nested layout tables have their own rows; do not duplicate their text.
                    $text = $xpath->query('.//table', $cell)->length ? '' : $cell->textContent;
                    $text = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $text));
                    $span = max(1, (int) $cell->getAttribute('colspan'));
                    if ($span > 50 || count($row) + $span > 50) throw new \RuntimeException('ERP table exceeds 50 columns.');
                    $row[] = $text;
                    for ($i = 1; $i < $span; $i++) $row[] = null;
                }
                if ($row) $rows[] = $row;
                if (count($rows) > 10050) throw new \RuntimeException('ERP report exceeds 10,000 data rows.');
            }
            if (!$rows) throw new \RuntimeException('No tables found in the ERP export.');
            return $rows;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** Oracle BI Publisher exports RTF tables (.rtf / .rtf.doc). Extract text rows safely without external links or scripts. */
    private function rtfRows(string $path): array
    {
        $raw = file_get_contents($path);
        if ($raw === false || ! str_contains($raw, '\trowd')) {
            throw new \RuntimeException('No tables found in the RTF export.');
        }
        $parts = explode('\trowd', $raw);
        array_shift($parts);
        $rows = [];
        foreach ($parts as $part) {
            $end = strpos($part, '\row');
            $rowSlice = $end !== false ? substr($part, 0, $end) : $part;
            $cells = preg_split('/\\\\cell(?!x)\b/', $rowSlice);
            if (! $cells || count($cells) < 2) {
                continue;
            }
            array_pop($cells);
            if (count($cells) > 50) {
                throw new \RuntimeException('ERP table exceeds 50 columns.');
            }
            $row = [];
            foreach ($cells as $cell) {
                $clean = preg_replace('/\{\\\\pict\b.*?\}/s', '', $cell);
                $clean = preg_replace_callback("/\\\\'([0-9a-fA-F]{2})/", function ($m) {
                    $byte = chr(hexdec($m[1]));

                    return @mb_convert_encoding($byte, 'UTF-8', 'Windows-1252') ?: $byte;
                }, $clean);
                $clean = preg_replace('/\\\\(?:par|line|tab)\b/', ' ', $clean);
                $clean = preg_replace('/\{\\\\\*[^{}]*\}/', '', $clean);
                $clean = preg_replace('/\\\\[a-zA-Z]+-?\d*\s?/', '', $clean);
                $clean = str_replace(['{', '}', "\r", "\n"], ['', '', ' ', ' '], $clean);
                $row[] = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $clean));
            }
            if (array_filter($row, fn ($v) => $v !== '')) {
                $rows[] = $row;
                if (count($rows) > 10050) {
                    throw new \RuntimeException('ERP report exceeds 10,000 data rows.');
                }
            }
        }
        if (! $rows) {
            throw new \RuntimeException('No tables found in the RTF export.');
        }

        return $rows;
    }

    private function looksLikeDelimitedText(string $prefix): bool
    {
        if (str_starts_with($prefix, "\xD0\xCF\x11\xE0") || str_starts_with($prefix, "PK\x03\x04")) {
            return false;
        }

        return str_contains($prefix, "\t") && (str_contains($prefix, "\n") || str_contains($prefix, "\r"));
    }

    /** SBI CINB / corporate bank portals export tab-delimited text under an .xls filename. */
    private function delimitedRows(string $path, string $delimiter): array
    {
        $handle = fopen($path, 'rb');
        $rows = [];
        try {
            while (($row = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
                while (count($row) > 8 && trim((string) end($row)) === '') {
                    array_pop($row);
                }
                if (count($rows) >= 10050 || count($row) > 50) {
                    throw new \RuntimeException('Limit: 10,000 data rows and 50 columns per file.');
                }
                $rows[] = $row;
            }
        } finally {
            fclose($handle);
        }
        if ($rows) {
            $rows[0][0] = preg_replace('/^\xEF\xBB\xBF/', '', $rows[0][0] ?? '');
        }

        return $rows;
    }

    public static function name($value): string
    {
        return mb_strtoupper(preg_replace('/[\s\x{00A0}]+/u', ' ', trim((string) $value)));
    }

    /**
     * Find the next non-empty cell value on the same row (handles merged Excel header cells).
     *
     * @param  array<int, mixed>  $row
     */
    public static function nextNonEmptyCell(array $row, int $afterIndex, int $maxOffset = 4): string
    {
        for ($k = $afterIndex + 1; $k <= $afterIndex + $maxOffset; $k++) {
            $val = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', (string) ($row[$k] ?? '')));
            if ($val !== '' && $val !== ':') {
                return ltrim($val, ': ');
            }
        }

        return '';
    }

    /**
     * Single shared ERP Cash Book header BANK NAME extractor used by preflight, upload, and importer.
     *
     * @param  array<int, array<int, mixed>>  $rows
     */
    public static function extractBankName(array $rows, int $maxRows = 50): string
    {
        foreach (array_slice($rows, 0, $maxRows, true) as $row) {
            $names = array_map(fn ($v) => strtolower(trim(preg_replace('/[\s\x{00A0}]+/u', ' ', (string) $v))), $row);
            if ((in_array('erp_bank_name', $names, true) && in_array('reference', $names, true))
                || (in_array('invoice num', $names, true) && in_array('check number', $names, true))) {
                break;
            }
            $cells = array_values($row);
            foreach ($cells as $j => $cell) {
                $text = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', (string) $cell));
                if (preg_match('/^BANK\s+NAME\s*:?\s*(.*)$/i', $text, $m)) {
                    $val = trim($m[1]) !== '' ? trim($m[1]) : self::nextNonEmptyCell($cells, $j);
                    $clean = self::name($val);
                    if ($clean !== '') {
                        return $clean;
                    }
                }
            }
        }

        return '';
    }

    public static function cleanAccountPrefix(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $cleaned = preg_replace("/^[\\s'\"_\x{00A0}]+/u", '', trim($value));
        $cleaned = preg_replace("/[\\s\x{00A0}]+$/u", '', (string) $cleaned);

        return $cleaned === '' ? null : $cleaned;
    }

    public static function account($value): string
    {
        $cleaned = is_string($value) ? (self::cleanAccountPrefix($value) ?? '') : '';
        if ($cleaned === '' || ! preg_match('/^[0-9]{5,50}$/D', $cleaned)) {
            throw new \RuntimeException('Account numbers must be text containing 5–50 digits. Preserve leading zeros; numeric Excel cells and scientific notation are not accepted.');
        }

        return $cleaned;
    }

    public static function date($value): string
    {
        if (is_numeric($value) && (float) $value > 20000 && (float) $value < 100000) {
            return Date::excelToDateTimeObject((float) $value)->format('Y-m-d');
        }
        $raw = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', (string) $value));
        $raw = preg_replace('/\s+\d{1,2}:\d{2}(?::\d{2})?(?:\s*[AP]M)?$/i', '', $raw);
        foreach (['Y-m-d', 'j-M-y', 'j-M-Y', 'd/m/Y', 'd-m-Y', 'd/m/y', 'd-m-y', 'Y/m/d', 'd.m.Y', 'j.n.Y', 'd.m.y', 'j M Y', 'j M y', 'j F Y', 'j M, Y'] as $format) {
            $date = \DateTimeImmutable::createFromFormat('!'.$format, $raw);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($date && (! $errors || (! $errors['warning_count'] && ! $errors['error_count']))) {
                return $date->format('Y-m-d');
            }
        }
        throw new \RuntimeException('Invalid date; use YYYY-MM-DD or an Excel date cell.');
    }
}
