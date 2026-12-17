<?php

namespace App\Services;

use App\Models\DirectBrsSession;
use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Generates a management-ready native Excel (.xlsx) 1-Page Traditional BRS Statement
 * with live SUM/reconciliation formulas from BrsSessionSummaryService::buildTraditionalSheet().
 */
class BrsSheetExcelExporter
{
    private const INR_FMT = '#,##0.00;-#,##0.00;"0.00"';

    public function build(DirectBrsSession $session, array $sheet): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;
        $ws = $spreadsheet->getActiveSheet();
        $ws->setTitle('BRS Statement');

        $asOn = Carbon::parse($sheet['period_to'])->format('d.m.Y');
        $periodFrom = Carbon::parse($sheet['period_from'])->format('d.m.Y');
        $tp = $sheet['totals_paise'];

        $toRs = static fn (?int $p): float => $p !== null ? round($p / 100, 2) : 0.0;
        $decRs = static fn (?string $v): float => $v !== null ? round((float) $v, 2) : 0.0;

        // Column widths sized generously so crore amounts never display ### in Excel
        $widths = ['A' => 9, 'B' => 48, 'C' => 24, 'D' => 13, 'E' => 20, 'F' => 22];
        foreach ($widths as $col => $w) {
            $ws->getColumnDimension($col)->setWidth($w);
        }

        // Corporate Header
        $ws->mergeCells('A1:F1');
        $ws->setCellValue('A1', 'BRIDGE & ROOF CO. (I) LTD.');
        $ws->getStyle('A1')->getFont()->setBold(true)->setSize(15)->getColor()->setARGB('FF102A46');
        $ws->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $ws->getRowDimension(1)->setRowHeight(24);

        $ws->mergeCells('A2:F2');
        $ws->setCellValue('A2', (string) ($session->cashBook->erp_bank_name ?? $session->statement->bank_type));
        $ws->getStyle('A2')->getFont()->setBold(true)->setSize(11)->getColor()->setARGB('FF1D5FA7');
        $ws->getStyle('A2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $ws->mergeCells('A3:C3');
        $ws->setCellValue('A3', 'ACCOUNT NO.: '.$session->statement->account_number.' ('.$session->statement->bank_type.')');
        $ws->mergeCells('D3:F3');
        $ws->setCellValue('D3', 'DATE: '.now()->timezone('Asia/Kolkata')->format('d.m.Y').'   |   SESSION: #'.$session->id);
        $ws->getStyle('D3')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $ws->getStyle('A3:F3')->getFont()->setBold(true)->setSize(9.5)->getColor()->setARGB('FF243B53');

        $ws->mergeCells('A4:C4');
        $ws->setCellValue('A4', 'PERIOD: '.$periodFrom.' to '.$asOn);
        $ws->mergeCells('D4:F4');
        $ws->setCellValue('D4', 'STATUS: '.($session->close_status ?: 'OPEN'));
        $ws->getStyle('D4')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $ws->getStyle('A4:F4')->getFont()->setSize(9.5)->getColor()->setARGB('FF334E68');

        // Banner
        $ws->mergeCells('A5:F5');
        $ws->setCellValue('A5', 'BANK RECONCILIATION STATEMENT AS ON '.$asOn);
        $ws->getStyle('A5:F5')->applyFromArray([
            'font' => ['bold' => true, 'size' => 11.5, 'color' => ['argb' => 'FFFFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF16385C']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $ws->getRowDimension(5)->setRowHeight(24);

        // Table Header Row 6
        $headers = ['OP', 'Description / Name of the Party', 'Cheque / Ref / Row', 'Date', 'Amount (Rs.)', 'Total (Rs.)'];
        foreach ($headers as $i => $h) {
            $col = Coordinate::stringFromColumnIndex($i + 1);
            $ws->setCellValue($col.'6', $h);
        }
        $ws->getStyle('A6:F6')->applyFromArray([
            'font' => ['bold' => true, 'size' => 9.5, 'color' => ['argb' => 'FF16385C']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFEDF3F9']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $ws->getStyle('A6')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $ws->getStyle('D6')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $ws->getStyle('E6:F6')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $ws->getRowDimension(6)->setRowHeight(20);

        $r = 7;
        $adjRows = [];

        // Bank closing balance
        $ws->setCellValue("A{$r}", '—');
        $ws->mergeCells("B{$r}:E{$r}");
        $ws->setCellValue("B{$r}", "BANK Balance as per the Bank Pass Book as on {$asOn}");
        $ws->setCellValue("F{$r}", $toRs($tp['bank_closing']));
        $ws->getStyle("A{$r}:F{$r}")->getFont()->setBold(true);
        $ws->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $adjRows[] = $r;
        $r++;

        // Period SISO sweeps (subtract CR-DR net to remove pool inflow from bank balance)
        $sisoSigned = -$toRs($tp['siso_net']);
        $ws->setCellValue("A{$r}", $tp['siso_net'] >= 0 ? 'LESS' : 'ADD');
        $ws->mergeCells("B{$r}:E{$r}");
        $ws->setCellValue("B{$r}", 'POOLING OF FUND / SISO SWEEPS ('.number_format((int) $sheet['siso_count']).' sweep rows)');
        $ws->setCellValue("F{$r}", $sisoSigned);
        $ws->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $adjRows[] = $r;
        $r++;

        if ($tp['opening_diff'] !== null && $tp['opening_diff'] !== 0) {
            $ws->setCellValue("A{$r}", $tp['opening_diff'] > 0 ? 'LESS' : 'ADD');
            $ws->mergeCells("B{$r}:E{$r}");
            $ws->setCellValue("B{$r}", 'Prior-Period Opening Difference / Pooling Carry-Forward');
            $ws->setCellValue("F{$r}", -$toRs($tp['opening_diff']));
            $ws->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $adjRows[] = $r;
            $r++;
        }

        if ($tp['breaks_total'] !== 0) {
            $ws->setCellValue("A{$r}", $tp['breaks_total'] > 0 ? 'LESS' : 'ADD');
            $ws->mergeCells("B{$r}:E{$r}");
            $ws->setCellValue("B{$r}", 'Bank Statement Running-Balance Breaks ('.(int) $sheet['breaks_count'].' break(s))');
            $ws->setCellValue("F{$r}", -$toRs($tp['breaks_total']));
            $ws->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $adjRows[] = $r;
            $r++;
        }

        // Adjusted Operational Bank Balance = live Excel formula
        $adjTotalRow = $r;
        $ws->setCellValueExplicit("A{$r}", '=', DataType::TYPE_STRING);
        $ws->mergeCells("B{$r}:E{$r}");
        $ws->setCellValue("B{$r}", "Adjusted Operational Bank Balance as on {$asOn}");
        $ws->setCellValue("F{$r}", '=SUM(F'.$adjRows[0].':F'.end($adjRows).')');
        $ws->getStyle("A{$r}:F{$r}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 10.5, 'color' => ['argb' => 'FF102A46']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFE8F0F9']],
        ]);
        $ws->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $r++;

        $sectionTotalRows = [];
        foreach (['A', 'B', 'C', 'D'] as $key) {
            $sec = $sheet['sections'][$key];
            $isLess = $sec['op'] === 'LESS';

            // Section header
            $ws->setCellValue("A{$r}", $sec['op']);
            $ws->mergeCells("B{$r}:F{$r}");
            $ws->setCellValue("B{$r}", $sec['code'].' '.strtoupper($sec['title']).' ('.$sec['item_count'].' item'.($sec['item_count'] === 1 ? '' : 's').')');
            $ws->getStyle("A{$r}:F{$r}")->applyFromArray([
                'font' => ['bold' => true, 'size' => 9.8, 'color' => ['argb' => 'FF102A46']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFF1F6FC']],
            ]);
            $ws->getStyle("A{$r}")->applyFromArray([
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                'font' => ['bold' => true, 'color' => ['argb' => $isLess ? 'FF7F1D1D' : 'FF14532D']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => $isLess ? 'FFFEE2E2' : 'FFDCFCE7']],
            ]);
            $r++;

            $firstDataRow = $r;
            if (empty($sec['rows'])) {
                $ws->setCellValue("A{$r}", '—');
                $ws->setCellValue("B{$r}", 'Nil');
                $ws->setCellValue("E{$r}", 0);
                $ws->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $ws->getStyle("B{$r}")->getFont()->setItalic(true)->getColor()->setARGB('FF64748B');
                $r++;
            } else {
                foreach ($sec['rows'] as $idx => $row) {
                    $ws->setCellValue("A{$r}", $idx + 1);
                    $ws->setCellValue("B{$r}", (string) $row['party']);
                    $ws->setCellValue("C{$r}", ($sec['collapsed'] && ! $sheet['full']) ? 'Category total' : (string) $row['ref']);
                    $ws->setCellValue("D{$r}", (string) $row['date']);
                    $ws->setCellValue("E{$r}", $decRs((string) $row['amount']));
                    $ws->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $ws->getStyle("D{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    if ($sec['collapsed'] && ! $sheet['full']) {
                        $ws->getStyle("C{$r}")->getFont()->setItalic(true)->getColor()->setARGB('FF627D98');
                    }
                    $r++;
                }
            }
            $lastDataRow = $r - 1;

            // Section total row with live SUM formula
            $ws->setCellValue("A{$r}", $sec['op']);
            $ws->mergeCells("B{$r}:D{$r}");
            $ws->setCellValue("B{$r}", 'TOTAL '.$sec['code']);
            $ws->getStyle("B{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $ws->setCellValue("E{$r}", "=SUM(E{$firstDataRow}:E{$lastDataRow})");
            $ws->setCellValue("F{$r}", $isLess ? "=-E{$r}" : "=E{$r}");
            $ws->getStyle("A{$r}:F{$r}")->applyFromArray([
                'font' => ['bold' => true, 'color' => ['argb' => 'FF102A46']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFF8FAFC']],
            ]);
            $ws->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sectionTotalRows[] = $r;
            $r++;
        }

        $roundingRow = null;
        if ($tp['total_adj_net'] !== 0) {
            $roundingRow = $r;
            $ws->setCellValue("A{$r}", $tp['total_adj_net'] >= 0 ? 'ADD' : 'LESS');
            $ws->mergeCells("B{$r}:E{$r}");
            $ws->setCellValue("B{$r}", 'Authorized Rounding / Manual Variance Adjustments (Net)');
            $ws->setCellValue("F{$r}", $toRs($tp['total_adj_net']));
            $ws->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $r++;
        }

        // Final Book Balance row = live reconciliation formula
        $finalRow = $r;
        $terms = ["F{$adjTotalRow}"];
        foreach ($sectionTotalRows as $sr) {
            $terms[] = "F{$sr}";
        }
        if ($roundingRow !== null) {
            $terms[] = "F{$roundingRow}";
        }
        $ws->setCellValueExplicit("A{$r}", '=', DataType::TYPE_STRING);
        $ws->mergeCells("B{$r}:E{$r}");
        $ws->setCellValue("B{$r}", "BANK BALANCE AS PER ERP BANK BOOK AS ON {$asOn}");
        $ws->setCellValue("F{$r}", '='.implode('+', $terms));
        $ws->getStyle("A{$r}:F{$r}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 11, 'color' => ['argb' => 'FF0B2540']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFDCE8F6']],
            'borders' => [
                'top' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['argb' => 'FF16385C']],
                'bottom' => ['borderStyle' => Border::BORDER_DOUBLE, 'color' => ['argb' => 'FF16385C']],
            ],
        ]);
        $ws->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $ws->getRowDimension($r)->setRowHeight(22);

        // Apply borders & INR format across the grid
        $ws->getStyle("A6:F{$finalRow}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setARGB('FFCBD7E3');
        $ws->getStyle("A6:F{$finalRow}")->getBorders()->getOutline()->setBorderStyle(Border::BORDER_MEDIUM)->getColor()->setARGB('FF16385C');
        $ws->getStyle("E7:F{$finalRow}")->getNumberFormat()->setFormatCode(self::INR_FMT);
        $ws->getStyle("E7:F{$finalRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $ws->getStyle("B7:B{$finalRow}")->getAlignment()->setWrapText(true);

        // Verification memo rows
        $r += 2;
        $ws->mergeCells("A{$r}:E{$r}");
        $ws->setCellValue("A{$r}", 'ERP Bank Book Closing Balance (Printed/Derived)');
        $ws->setCellValue("F{$r}", $toRs($tp['erp_closing']));
        $ws->getStyle("F{$r}")->getNumberFormat()->setFormatCode(self::INR_FMT);
        $ws->getStyle("A{$r}:F{$r}")->getFont()->setSize(9.5)->setBold(true);

        $r++;
        $ws->mergeCells("A{$r}:E{$r}");
        $ws->setCellValue("A{$r}", 'Reconciliation Check Difference (Must be 0.00)');
        $ws->setCellValue("F{$r}", "=ROUND(F{$finalRow}-F".($r - 1).',2)');
        $ws->getStyle("F{$r}")->getNumberFormat()->setFormatCode(self::INR_FMT);
        $ws->getStyle("A{$r}:F{$r}")->getFont()->setSize(9.5)->setBold(true)->getColor()->setARGB($tp['check_diff'] === 0 ? 'FF14532D' : 'FF7F1D1D');

        // Signature row
        $r += 3;
        $ws->mergeCells("A{$r}:B{$r}");
        $ws->setCellValue("A{$r}", 'Prepared By (Accounts / BRS Operator)');
        $ws->mergeCells("C{$r}:D{$r}");
        $ws->setCellValue("C{$r}", 'Verified By (Finance Reviewer)');
        $ws->mergeCells("E{$r}:F{$r}");
        $ws->setCellValue("E{$r}", 'Approved By (Authorized Signatory)');
        $ws->getStyle("A{$r}:F{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $ws->getStyle("A{$r}:F{$r}")->getBorders()->getTop()->setBorderStyle(Border::BORDER_DASHED)->getColor()->setARGB('FF627D98');
        $ws->getStyle("A{$r}:F{$r}")->getFont()->setSize(9.5)->setBold(true)->getColor()->setARGB('FF334E68');

        $ws->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);
        $ws->getPageMargins()->setTop(0.4)->setBottom(0.4)->setLeft(0.35)->setRight(0.35);

        return $spreadsheet;
    }

    public function download(DirectBrsSession $session, array $sheet, bool $full): StreamedResponse
    {
        $spreadsheet = $this->build($session, $sheet);
        $asOn = Carbon::parse($sheet['period_to'])->format('Y-m-d');
        $bankSlug = preg_replace('/[^A-Za-z0-9]+/', '-', (string) $session->statement->bank_type);
        $filename = "brs-sheet-{$bankSlug}-session-{$session->id}-{$asOn}".($full ? '-full' : '').'.xlsx';

        return response()->streamDownload(function () use ($spreadsheet) {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}
