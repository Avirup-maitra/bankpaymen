<?php

namespace App\Modules\DevInvoiceWorkflow;

final class Tax
{
    const AP = ['invoice_received_date', 'goods_received_date', 'terms_date', 'payment_currency_code', 'pay_alone_flag', 'payment_priority', 'voucher_num', 'doc_category_code', 'legal_entity_id', 'source_reference', 'awt_group_id'];

    const GST = ['attribute_category', 'dff_voucher_number', 'dff_voucher_date', 'bank_name', 'check_number', 'check_date', 'remittance_flag', 'dff_po_number', 'dff_po_value', 'original_invoice_tds', 'recipient_gstin', 'registration_type', 'supply_type', 'supplier_state', 'reverse_charge', 'itc_eligible', 'gst_category', 'taxable_value', 'utgst', 'cess', 'ack_date', 'eway_bill', 'original_invoice_num', 'original_invoice_date'];

    const TDS = ['pan', 'tds_category', 'tds_base', 'tds_rate', 'tds_amount', 'tds_certificate', 'gst_tds_section', 'gst_tds_base', 'gst_tds_rate', 'gst_tds_amount'];

    const LINE = ['gst_component', 'gst_base', 'gst_rate', 'tax_category', 'itc_eligible', 'reverse_charge', 'tds_section', 'tds_base', 'tds_rate', 'tds_amount'];

    public static function rules($money): array
    {
        $rules = ['batch_id' => 'nullable|integer|min:1'];
        foreach ([...self::AP, ...self::GST, ...self::TDS] as $field) {
            $rules[$field] = 'nullable|string|max:100';
        }
        foreach (self::LINE as $field) {
            $rules['lines.*.'.$field] = 'nullable|string|max:60';
        }
        foreach (['dff_voucher_date', 'check_date', 'invoice_received_date', 'goods_received_date', 'terms_date', 'ack_date', 'original_invoice_date'] as $k) {
            $rules[$k] = 'nullable|date_format:Y-m-d';
        }
        foreach (['taxable_value', 'utgst', 'cess', 'tds_base', 'tds_amount', 'gst_tds_base', 'gst_tds_amount', 'lines.*.gst_base', 'lines.*.tds_base', 'lines.*.tds_amount'] as $field) {
            $rules[$field] = ['nullable', $money[1]];
        }
        foreach (['tds_rate', 'gst_tds_rate', 'lines.*.gst_rate', 'lines.*.tds_rate'] as $k) {
            $rules[$k] = ['nullable', 'numeric', 'between:0,100', 'regex:/^\d{1,3}(\.\d{1,4})?$/D'];
        }
        foreach (['pay_alone_flag', 'reverse_charge', 'itc_eligible', 'lines.*.itc_eligible', 'lines.*.reverse_charge'] as $k) {
            $rules[$k] = 'nullable|in:Y,N';
        }
        foreach (['awt_group_id', 'legal_entity_id'] as $k) {
            $rules[$k] = 'nullable|integer|min:1';
        }
        $rules['attribute_category'] = 'nullable|in:India VAT,India Original Invoice for TDS';
        $rules['original_invoice_tds'] = 'required_if:attribute_category,India Original Invoice for TDS|nullable|string|max:100';
        $rules['payment_priority'] = 'nullable|integer|between:1,99';
        $rules['payment_currency_code'] = 'nullable|regex:/^[A-Z]{3}$/D';
        $rules['pan'] = 'nullable|regex:/^[A-Z]{5}[0-9]{4}[A-Z]$/D';
        $rules['recipient_gstin'] = 'nullable|regex:/^[0-9]{2}[A-Z0-9]{13}$/D';
        $rules['lines.*.gst_component'] = 'nullable|in:CGST,SGST,IGST,UTGST,CESS';

        return $rules;
    }

    private static function rate(&$data, $prefix, $amount)
    {
        foreach (['base', 'rate', $amount] as $key) {
            $field = $key === $amount ? $key : $prefix.$key;
            Entry::check(isset($data[$field]), "Enter $field for this tax.");
            $data[$field] = bcadd($data[$field], '0', $key === 'rate' ? 4 : 2);
        }
        $value = bcdiv(bcmul($data[$prefix.'base'], $data[$prefix.'rate'], 6), '100', 8);
        $expected = bcadd($value, str_starts_with($value, '-') ? '-0.005' : '0.005', 2);
        Entry::check($expected === $data[$amount], "$amount must equal base × rate / 100, rounded to two decimals.");
    }

    // Signed ITEM postings already form part of AP invoice_amount. Never net them again.
    public static function summarizeItems(array &$h, array $lines): void
    {
        foreach ($lines as $line) {
            foreach ($line['distributions'] as $d) {
                if (! isset($d['item_role'])) {
                    continue;
                }
                $role = $d['item_role'];
                $key = 'item_'.$role;
                $h[$key] = bcadd($h[$key] ?? '0', $d['amount'], 2);
                if ($h['invoice_type'] === 'STANDARD' && bccomp($line['amount'], '0', 2) > 0) {
                    $deduction = in_array($role, ['igst_tds', 'purchase_tds'], true);
                    Entry::check($deduction === str_starts_with($d['amount'], '-'), $d['account_description'].($deduction ? ' requires a negative ITEM distribution.' : ' requires a positive ITEM distribution.'));
                }
            }
        }
    }

    public static function check(&$h, &$lines, $taxLines)
    {
        $tax = '0.00';
        $components = [];
        $lineTds = '0.00';
        $hasTds = false;
        foreach (['cgst', 'sgst', 'igst', 'utgst', 'cess'] as $k) {
            $h[$k] = bcadd($h[$k] ?? '0', '0', 2);
            $tax = bcadd($tax, $h[$k], 2);
            if ($h[$k] !== '0.00') {
                Entry::check(str_starts_with($h[$k], '-') === str_starts_with($h['amount'], '-'), 'GST component sign must match the invoice.');
            }
        }
        if (isset($h['taxable_value'])) {
            $h['taxable_value'] = bcadd($h['taxable_value'], '0', 2);
        }
        Entry::check($tax === '0.00' || $tax === $taxLines, 'GST breakup must equal explicit TAX lines.');
        foreach ($lines as &$line) {
            if (isset($line['gst_component']) || isset($line['gst_base']) || isset($line['gst_rate'])) {
                Entry::check($line['type'] === 'TAX' && isset($line['gst_component']), 'Specify a GST component on a TAX line.');
                $k = strtolower($line['gst_component']);
                if (isset($line['gst_base']) || isset($line['gst_rate'])) {
                    self::rate($line, 'gst_', 'amount');
                }
                $components[$k] = bcadd($components[$k] ?? '0', $line['amount'], 2);
            }
            if (isset($line['tds_base']) || isset($line['tds_amount']) || isset($line['tds_rate'])) {
                Entry::check(($line['wht'] ?? null) === 'Y' && filled($line['tds_section'] ?? $h['tds_section'] ?? null), 'Specify WHT and a TDS section for line withholding.');
                self::rate($line, 'tds_', 'tds_amount');
                $lineTds = bcadd($lineTds, $line['tds_amount'], 2);
                $hasTds = true;
            }
        }
        if ($components) {
            foreach (['cgst', 'sgst', 'igst', 'utgst', 'cess'] as $k) {
                Entry::check(($components[$k] ?? '0.00') === $h[$k], "Check $k line distribution.");
            }
        }
        $net = $h['amount'];
        foreach (['tds_', 'gst_tds_'] as $p) {
            $enabled = $p === 'tds_' ? ($h['tds_applicable'] ?? null) === 'Y' : filled($h['gst_tds_section'] ?? null);
            if (! $enabled) {
                Entry::check(! isset($h[$p.'base']) && ! isset($h[$p.'rate']) && ! isset($h[$p.'amount']), "Confirm applicability and section for $p withholding.");

                continue;
            }
            self::rate($h, $p, $p.'amount');
            $amount = $h[$p.'amount'];
            Entry::check($amount === '0.00' || str_starts_with($amount, '-') === str_starts_with($net, '-'), 'Withholding direction differs from gross amount.');
            $net = bcsub($net, $amount, 2);
        }
        Entry::check(! $hasTds || $lineTds === ($h['tds_amount'] ?? null), 'Line withholding differs from header TDS.');
        Entry::check($net === '0.00' || str_starts_with($net, '-') === str_starts_with($h['amount'], '-'), 'Withholding exceeds invoice amount.');
        $h['net_payable'] = $net;
    }
}
