<?php

// Read-only inventory; emits format counts and header labels, never payment values.
require dirname(__DIR__).'/vendor/autoload.php';
$counts = [];
$samples = [];
$sbiColumns = [];
$sbiStatuses = [];
$tabSchemas = [];
foreach (['storage/app', 'sample files'] as $directory) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__).'/'.$directory, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        $ext = strtolower($file->getExtension());
        if (!in_array($ext, ['xls', 'xlsx', 'txt', 'csv'])) continue;
        $head = file_get_contents($file->getPathname(), false, null, 0, 4096);
        $format = match (true) {
            str_starts_with($head, "PK\x03\x04") => 'ZIP spreadsheet',
            str_starts_with($head, "\xD0\xCF\x11\xE0") => 'OLE spreadsheet',
            stripos($head, '<html') !== false || stripos($head, '<table') !== false => 'HTML table',
            str_contains($head, '~') => 'tilde text',
            str_contains($head, "\t") => 'tab text',
            default => 'other text',
        };
        $key = $ext.' / '.$format;
        $counts[$key] = ($counts[$key] ?? 0) + 1;
        $samples[$key] ??= $file->getPathname();
        if ($format === 'tab text') {
            foreach (array_slice(explode("\n", $head), 0, 5) as $line) {
                $cells = array_map('trim', str_getcsv($line, "\t"));
                $normalized = array_map(fn ($cell) => trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($cell))), $cells);
                if (in_array('status', $normalized) && (in_array('amount', $normalized) || in_array('data string', $normalized))) {
                    $schema = implode(' | ', $cells);
                    $tabSchemas[$schema] = ($tabSchemas[$schema] ?? 0) + 1;
                    break;
                }
            }
        }
        if ($ext === 'txt' && $format === 'tilde text') {
            $handle = fopen($file->getPathname(), 'r');
            while (($row = fgetcsv($handle, 0, '~')) !== false) {
                if (count($row) < 2) continue;
                $sbiColumns[count($row)] = ($sbiColumns[count($row)] ?? 0) + 1;
                // Only report known payment statuses, never arbitrary free text.
                $status = strtoupper(trim($row[18] ?? ''));
                $status = in_array($status, ['SUCCESS', 'FAILED', 'REJECTED', 'PENDING', 'PAID', 'RETURNED']) ? $status : 'OTHER';
                $sbiStatuses[$status] = ($sbiStatuses[$status] ?? 0) + 1;
            }
            fclose($handle);
        }
    }
}
ksort($counts);
echo json_encode(['files' => $counts, 'tab_schemas' => $tabSchemas, 'sbi_column_counts' => $sbiColumns, 'sbi_status_counts' => $sbiStatuses], JSON_PRETTY_PRINT).PHP_EOL;
foreach ($samples as $kind => $path) {
    if (!str_contains($kind, 'spreadsheet')) continue;
    try {
        $reader = PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $reader->setReadFilter(new class implements PhpOffice\PhpSpreadsheet\Reader\IReadFilter {
            public function readCell($columnAddress, $row, $worksheetName = '') { return $row <= 4; }
        });
        $book = $reader->load($path);
        $headers = [];
        foreach ($book->getActiveSheet()->toArray() as $row) {
            foreach ($row as $cell) {
                $value = trim((string) $cell);
                if (preg_match('/^(Transaction[ _](type|date|id)|Amount|Debit Account no|IFSC|Beneficiary (Account No|Name)|Remarks for (Client|Beneficiary)|Invoice Id|Invoice Id [& ]*Advice Date|Token Id|Email Id|Phone|Source File Name|File Name|Payment Ref No|Status|Liquidation Date|Customer Ref No|Instrument No|UTR Bank Remarks|Maker Id|First Approver|Second Approver|Data String|Rejection Reason)$/i', $value)) $headers[] = $value;
            }
        }
        echo $kind.': '.json_encode($headers).PHP_EOL;
        $book->disconnectWorksheets();
    } catch (Throwable $e) {
        echo $kind.': header inspection failed ('.get_class($e).')'.PHP_EOL;
    }
}
