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
        if (preg_match('/<(?:!doctype\s+html|html|table)\b/i', $prefix)) {
            return $this->htmlRows($file->getRealPath());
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

    public static function name($value): string
    {
        return mb_strtoupper(preg_replace('/\s+/u', ' ', trim((string) $value)));
    }

    public static function account($value): string
    {
        if (! is_string($value) || ! preg_match('/^[0-9]{5,50}$/D', trim($value))) {
            throw new \RuntimeException('Account numbers must be text containing 5–50 digits. Preserve leading zeros; numeric Excel cells and scientific notation are not accepted.');
        }

        return trim($value);
    }

    public static function date($value): string
    {
        if (is_numeric($value) && (float) $value > 20000 && (float) $value < 100000) {
            return Date::excelToDateTimeObject((float) $value)->format('Y-m-d');
        }
        $raw = trim((string) $value);
        $raw = preg_replace('/\s+\d{1,2}:\d{2}(?::\d{2})?(?:\s*[AP]M)?$/i', '', $raw);
        foreach (['Y-m-d', 'j-M-y', 'j-M-Y', 'd/m/Y', 'd-m-Y', 'd/m/y', 'd-m-y', 'Y/m/d'] as $format) {
            $date = \DateTimeImmutable::createFromFormat('!'.$format, $raw);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($date && (! $errors || (! $errors['warning_count'] && ! $errors['error_count']))) {
                return $date->format('Y-m-d');
            }
        }
        throw new \RuntimeException('Invalid date; use YYYY-MM-DD or an Excel date cell.');
    }
}
