<?php

namespace App\Modules\DevInvoiceWorkflow;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class BulkInvoices
{
    public const CORE = ['vendor_id', 'vendor_site_id', 'invoice_num', 'invoice_date', 'gl_date', 'invoice_type', 'amount', 'line_no', 'line_type', 'line_description', 'line_amount', 'distribution_no', 'ccid', 'distribution_amount', 'gst_rate_code', 'hsn_code', 'sac_code'];

    public const OPTIONAL = [
        'currency', 'po_match_type', 'po_number', 'exchange_rate', 'rate_type', 'rate_date', 'terms_id', 'liability_gl', 'pay_group', 'payment_method', 'terms_date', 'description', 'remarks', 'token',
        'cgst', 'sgst', 'igst', 'utgst', 'cess', 'taxable_value', 'gstin', 'recipient_gstin', 'attribute_category', 'place_of_supply', 'supply_type', 'itc_eligible', 'reverse_charge', 'hsn_sac', 'irn', 'ack_no', 'ack_date', 'eway_bill',
        'registration_type', 'supplier_state', 'gst_category', 'dff_voucher_number', 'dff_voucher_date', 'bank_name', 'check_number', 'check_date', 'remittance_flag', 'dff_po_number', 'dff_po_value',
        'original_invoice_tds', 'original_invoice_num', 'original_invoice_date', 'invoice_received_date', 'goods_received_date', 'payment_currency_code', 'pay_alone_flag', 'payment_priority', 'voucher_num', 'doc_category_code', 'legal_entity_id', 'source_reference', 'awt_group_id',
        'pan', 'tds_applicable', 'tds_section', 'tds_base', 'tds_rate', 'tds_amount', 'tds_category', 'tds_certificate', 'gst_tds_section', 'gst_tds_base', 'gst_tds_rate', 'gst_tds_amount',
        'line_gst_component', 'line_gst_base', 'line_gst_rate', 'line_tax_category', 'line_itc_eligible', 'line_reverse_charge', 'line_wht', 'line_tds_section', 'line_tds_base', 'line_tds_rate', 'line_tds_amount',
        'line_po_number', 'line_po_line', 'line_po_shipment', 'line_receipt', 'line_tax_classification', 'line_hsn_sac', 'line_tds_code',
        'assets_tracking_flag', 'distribution_date', 'distribution_description', 'distribution_supplier', 'project_number', 'task_number', 'expenditure_type', 'expenditure_org', 'expenditure_date', 'tax_code', 'tds_code', 'asset_book', 'asset_category', 'po_distribution_id',
    ];

    private const DISTRIBUTION_OPTIONAL = ['assets_tracking_flag', 'distribution_date', 'distribution_description', 'distribution_supplier', 'project_number', 'task_number', 'expenditure_type', 'expenditure_org', 'expenditure_date', 'tax_code', 'tds_code', 'asset_book', 'asset_category', 'po_distribution_id'];

    private static function check(bool $ok, string $message): void
    {
        Entry::check($ok, $message, 'csv');
    }

    private static function parse($file): array
    {
        $stream = fopen($file->getRealPath(), 'rb');
        try {
            $columns = fgetcsv($stream, 0, ',', '"', '');
            self::check(is_array($columns), 'Empty CSV.');
            $columns[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $columns[0]);
            $columns = array_map(fn ($s) => strtolower(trim((string) $s)), $columns);
            self::check(! array_diff(self::CORE, $columns) && ! array_diff($columns, [...self::CORE, ...self::OPTIONAL]) && count($columns) === count(array_unique($columns)), 'Use the template column names once each. Optional columns may be omitted.');
            $invoices = [];
            $ids = [];
            $n = 1;
            while (($values = fgetcsv($stream, 0, ',', '"', '')) !== false) {
                $n++;
                if ($values === [null]) {
                    continue;
                }
                self::check($n <= 1001 && count($values) === count($columns), "Record $n has the wrong column count or exceeds 1,000 distributions.");
                $row = array_combine($columns, array_map(fn ($s) => trim((string) $s), $values));
                self::check(mb_check_encoding($row, 'UTF-8') && ! str_contains(implode('', $row), "\0"), "Record $n must be UTF-8 text.");
                foreach (self::CORE as $k) {
                    self::check($row[$k] !== '', "Record $n requires $k.");
                }
                foreach (['vendor_id', 'vendor_site_id', 'ccid', 'line_no', 'distribution_no'] as $k) {
                    self::check((bool) preg_match('/^[1-9][0-9]{0,14}$/D', $row[$k]), "Record $n requires a positive integer $k.");
                }
                $header = array_intersect_key($row, array_flip(array_slice(self::CORE, 0, 7)));
                $header['invoice_num'] = strtoupper($header['invoice_num']);
                $line = ['type' => $row['line_type'], 'manual_amount' => $row['line_amount'], 'description' => $row['line_description'], 'allocation' => 'AMOUNT'];
                $dist = ['amount' => $row['distribution_amount'], 'ccid' => $row['ccid']] + array_intersect_key($row, array_flip(['gst_rate_code', 'hsn_code', 'sac_code']));
                foreach (self::OPTIONAL as $field) {
                    if (($row[$field] ?? '') === '') {
                        continue;
                    }
                    if (str_starts_with($field, 'line_')) {
                        $line[substr($field, 5)] = $row[$field];
                    } elseif (in_array($field, self::DISTRIBUTION_OPTIONAL, true)) {
                        $dist[match ($field) {
                            'distribution_date' => 'gl_date','distribution_description' => 'description',default => $field
                        }] = $row[$field];
                    } else {
                        $header[$field] = $row[$field];
                    }
                }
                $key = $header['vendor_id'].'|'.$header['invoice_num'];
                $ln = (int) $row['line_no'];
                $dn = (int) $row['distribution_no'];
                $invoices[$key] ??= ['record' => $n, 'header' => $header, 'lines' => []];
                $doc = &$invoices[$key];
                self::check($doc['header'] === $header, "Record $n conflicts with invoice header at record ".$doc['record'].'.');
                $doc['lines'][$ln] ??= ['fields' => $line, 'distributions' => []];
                $item = &$doc['lines'][$ln];
                self::check($item['fields'] === $line, "Record $n conflicts with line $ln.");
                self::check(! isset($item['distributions'][$dn]), "Record $n repeats line $ln distribution $dn.");
                $item['distributions'][$dn] = $dist;
                $ids[$row['ccid']] = true;
                unset($doc,$item);
            }
            self::check(count($invoices) > 0 && count($invoices) <= 200, 'Include 1 to 200 invoices.');

            return [$invoices, array_keys($ids)];
        } finally {
            fclose($stream);
        }
    }

    public static function validateFile(Request $request, $batch, $unit): array
    {
        [$docs,$ids] = self::parse($request->file('csv'));
        self::check(count($docs) == $batch->control_count, 'Invoice count must equal the selected batch control count.');
        $lookup = TestMaster::read($unit->org_id, ['action' => 'segments', 'ids' => $ids])['segments'];
        $ready = [];
        $results = [];
        $errors = [];
        $total = '0.00';
        $versions = [];
        foreach ($docs as $doc) {
            $h = $doc['header'] + ['erp' => $unit->org_id, 'unit_id' => $unit->id, 'batch_id' => $batch->id, 'currency' => $batch->currency, 'po_match_type' => 'NON_PO', 'cgst' => '0', 'sgst' => '0', 'igst' => '0'];
            $first = $doc['record'];
            try {
                self::check($h['currency'] === $batch->currency, 'Batch SBU or currency mismatch.');
                self::check($h['po_match_type'] === 'NON_PO', 'Bulk CSV supports NON_PO invoices only.');
                ksort($doc['lines']);
                self::check(array_keys($doc['lines']) === range(1, count($doc['lines'])), 'Line numbers must start at 1 and be consecutive.');
                foreach ($doc['lines'] as $ln => $item) {
                    $line = $item['fields'];
                    ksort($item['distributions']);
                    self::check(array_keys($item['distributions']) === range(1, count($item['distributions'])), "Line $ln distribution numbers must start at 1 and be consecutive.");
                    foreach ($item['distributions'] as $dn => $dist) {
                        $id = $dist['ccid'];
                        unset($dist['ccid']);
                        self::check(isset($lookup[$id]), "Line $ln distribution $dn has an unknown CCID.");
                        $line['distributions'][] = $dist + array_combine(config('devInvoice.segments'), $lookup[$id]);
                    }
                    $h['lines'][] = $line;
                }
                $r = Request::create('/', 'POST', $h);
                $r->setUserResolver($request->getUserResolver());
                [$header,$lines] = Entry::validate($r);
                foreach ($lines as $i => $l) {
                    foreach ($l['distributions'] as $j => $d) {
                        self::check($d['ccid'] == $doc['lines'][$i + 1]['distributions'][$j + 1]['ccid'], 'Account changed during validation. Preview the file again.');
                    }
                }
                $versions[$header['test_master_at'].'|'.$header['test_chart_at']] = true;
                $fy = (int) substr($h['invoice_date'], 0, 4) - ((int) substr($h['invoice_date'], 5, 2) < 4 ? 1 : 0);
                self::check(! DB::table('dev_inv_invoices')->where(['org_id' => $unit->org_id, 'vendor_id' => $h['vendor_id'], 'invoice_num' => $h['invoice_num'], 'fy' => $fy])->exists(), 'Duplicate portal invoice for this vendor, OU and fiscal year.');
                $ready[] = [$r, hash('sha256', Ledger::json([$header, $lines])), $header, $lines];
                $total = bcadd($total, $header['amount'], 2);
                $results[] = ['record' => $first, 'number' => $header['invoice_num'], 'supplier' => $header['vendors'], 'site' => $header['vendor_sites'], 'amount' => $header['amount'], 'net' => $header['net_payable'], 'lines' => count($lines), 'splits' => array_sum(array_map(fn ($l) => count($l['distributions']), $lines))];
            } catch (ValidationException $e) {
                $errors[] = "Record $first · ".$h['invoice_num'].' · '.implode(' ', array_slice(array_merge(...array_values($e->errors())), 0, 4));
            }
        }
        if (count($versions) > 1) {
            $errors[] = 'TEST data changed during validation. Preview again.';
        }
        if (! $errors && bccomp($batch->control_total, $total, 2) !== 0) {
            $errors[] = "File total $total differs from the batch control total.";
        }

        return compact('ready', 'results', 'total', 'errors');
    }
}
