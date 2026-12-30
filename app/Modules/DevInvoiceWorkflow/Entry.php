<?php

namespace App\Modules\DevInvoiceWorkflow;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;

final class Entry
{
    const TYPES = ['STANDARD', 'CREDIT', 'DEBIT', 'PREPAYMENT'];

    const PO = ['NON_PO', 'PO_2WAY', 'PO_3WAY', 'PO_4WAY'];

    const LINES = ['ITEM', 'TAX', 'MISCELLANEOUS', 'FREIGHT'];

    const OPTIONAL = ['token', 'terms_id', 'terms_name', 'pay_group', 'payment_method', 'liability_gl', 'po_number', 'gstin', 'place_of_supply', 'hsn_sac', 'tds_section', 'tds_applicable', 'irn', 'ack_no', 'description', 'remarks'];

    const DETAILS = ['po_number', 'po_line', 'po_shipment', 'receipt', 'tax_classification', 'hsn_sac', 'tds_code', 'wht'];

    public static function check($ok, $message, $key = 'invoice'): void
    {
        if (! $ok) {
            throw ValidationException::withMessages([$key => $message]);
        }
    }

    public static function lookup($table)
    {
        return DB::table('dev_inv_'.$table)->where('active', true)->where('mock', config('devInvoice.mode') === 'MOCK');
    }

    public static function uploadKB(): int
    {
        $server = ini_parse_quantity(ini_get('upload_max_filesize'));

        return min((int) config('devInvoice.maxKB'), $server > 0 ? intdiv($server, 1024) : PHP_INT_MAX);
    }

    public static function validate($request): array
    {
        // Multipart forms carry one JSON field to avoid PHP truncating large distributions.
        if ($request->has('line_data')) {
            $payload = $request->input('line_data');
            self::check(! $request->has('lines') && is_string($payload), 'Invalid line data.');
            $items = json_decode($payload, true, 8);
            self::check(is_array($items) && array_is_list($items) && count($items) <= 200, 'Enter up to 200 lines.');
            array_walk_recursive($items, static function (&$value) {
                self::check(is_string($value) || is_null($value), 'Invalid line field.');
                $value = is_string($value) && trim($value) !== '' ? trim($value) : null;
            });
            $request->merge(['lines' => $items]);
            $request->request->remove('line_data');
        }
        $date = 'required|date_format:Y-m-d'.(config('devInvoice.future') ? '' : '|before_or_equal:today');
        $money = ['required', 'regex:/^-?\d{1,16}(\.\d{1,2})?$/D'];
        $rules = ['erp' => 'sometimes|required|integer|in:103,104,105', 'invoice_num' => 'required|string|max:50|regex:/^[ -~]+$/', 'invoice_date' => $date, 'gl_date' => $date, 'amount' => $money, 'currency' => 'required|regex:/^[A-Z]{3}$/D', 'invoice_type' => 'required|in:'.implode(',', self::TYPES), 'po_match_type' => 'required|in:'.implode(',', self::PO),
            'unit_id' => 'required|integer', 'vendor_id' => 'required|integer', 'vendor_site_id' => 'required|integer',
            'lines' => 'required|array|list|min:1|max:200', 'lines.*' => 'array:'.implode(',', ['description', 'type', 'quantity', 'price', 'manual_amount', 'allocation', 'distributions', ...self::DETAILS, ...Tax::LINE, ...config('devInvoice.segments')]),
            'lines.*.allocation' => 'sometimes|required|in:AMOUNT,PERCENT', 'lines.*.distributions' => 'sometimes|required|array|list|min:1|max:100', 'lines.*.description' => 'required|string|max:240', 'lines.*.type' => 'required|in:'.implode(',', self::LINES),
            'lines.*.manual_amount' => ['nullable', $money[1]], 'lines.*.quantity' => ['nullable', 'regex:/^\d{1,12}(\.\d{1,6})?$/D'], 'lines.*.price' => ['nullable', 'regex:/^-?\d{1,14}(\.\d{1,6})?$/D'],
            'uploads' => 'sometimes|array|max:10', 'uploads.*' => 'file|max:'.self::uploadKB().'|mimetypes:application/pdf,image/jpeg,image/png|extensions:pdf,png,jpg,jpeg'];
        foreach (self::OPTIONAL as $k) {
            $rules[$k] = 'nullable|string|max:240';
        }
        foreach (self::DETAILS as $k) {
            $rules["lines.*.$k"] = 'nullable|string|max:60';
        }
        foreach (config('devInvoice.segments') as $k) {
            $rules["lines.*.$k"] = 'sometimes|regex:/^[A-Z0-9]{1,25}$/D';
        }
        foreach (['cgst', 'sgst', 'igst'] as $k) {
            $rules[$k] = $money;
        }
        foreach (['po_line', 'po_shipment'] as $field) {
            $rules["lines.*.$field"] = 'nullable|integer|min:1';
        }
        $rules['lines.*.wht'] = 'nullable|in:Y,N';
        if ($request->input('currency') !== 'INR') {
            $rules += ['exchange_rate' => ['required', 'regex:/^\d{1,8}(\.\d{1,10})?$/D', 'numeric', 'gt:0'], 'rate_date' => $date, 'rate_type' => 'required|string|max:30'];
        }
        if ($request->input('po_match_type') !== 'NON_PO') {
            $rules['po_number'] = 'required|string|max:50';
        }
        $rules['terms_id'] = 'nullable|integer|min:1';
        $rules['gstin'] = 'nullable|regex:/^[0-9]{2}[A-Z0-9]{13}$/D';
        $rules['irn'] = 'nullable|regex:/^[a-fA-F0-9]{64}$/D';
        $rules['tds_applicable'] = 'nullable|in:Y,N';
        $rules['tds_section'] = 'required_if:tds_applicable,Y|nullable|string|max:30';
        if ($request->input('attribute_category') === 'India VAT') {
            foreach (['itc_eligible', 'reverse_charge'] as $field) {
                $flag = $request->input($field);
                if (in_array($flag, ['Yes', 'No'], true)) {
                    $request->merge([$field => $flag === 'Yes' ? 'Y' : 'N']);
                }
            }
        }
        $h = $request->validate($rules + Tax::rules($money));
        foreach (config('devInvoice.statutoryRequired.'.$h['invoice_type'], []) as $field) {
            self::check(filled($h[$field] ?? null), 'Required statutory field missing: '.$field);
        }
        $lines = $h['lines'];
        unset($h['lines'],$h['uploads']);
        $unit = Scope::units()->find($h['unit_id']);
        self::check($unit, 'Inactive operating unit.');
        self::check(config('devInvoice.mode') === 'MOCK' || in_array((int) $unit->org_id, [103, 104, 105], true), 'Operating unit outside supported EBS scope.');
        $h['org_id'] = $unit->org_id;
        Chart::header($h);
        $h['sbu'] = $unit->label;
        $verified = null;
        if (isset($h['erp'])) {
            $verified = TestMaster::resolve($h, $lines);
        } else {
            foreach (['vendors' => 'vendor_id', 'vendor_sites' => 'vendor_site_id'] as $table => $key) {
                $row = SupplierMaster::available($table)->where('org_id', $unit->org_id)->find($h[$key]);
                self::check($row && ($table === 'vendors' || $row->vendor_id == $h['vendor_id']), 'Invalid vendor, site or operating unit.');
                $h[$table] = $row->label;
                if ($table === 'vendors') {
                    $h['vendor_num'] = $row->vendor_num;
                } else {
                    foreach (['gstin', 'pan', 'address', 'city', 'state', 'pin'] as $field) {
                        if (filled($row->$field)) {
                            self::check(! isset($h[$field]) || $h[$field] === $row->$field, "Supplier $field differs from the master.");
                            $h[$field] = $row->$field;
                        }
                    }
                }
            }
        }
        if (($h['attribute_category'] ?? null) === 'India VAT') {
            self::check(filled($h['gstin'] ?? null) && filled($h['recipient_gstin'] ?? null), 'India VAT requires supplier GSTIN and BNR recipient GSTIN.');
        }
        $h['invoice_num'] = strtoupper(trim($h['invoice_num']));
        if (isset($h['exchange_rate'])) {
            $h['exchange_rate'] = bcadd($h['exchange_rate'], '0', 10);
        }
        $sum = '0.00';

        foreach (['amount', 'cgst', 'sgst', 'igst'] as $k) {
            $h[$k] = bcadd($h[$k], '0', 2);
        }

        $taxLines = '0.00';
        foreach ($lines as $n => &$line) {
            if (isset($line['manual_amount'])) {
                self::check(! isset($line['quantity']) && ! isset($line['price']), 'Enter either a manual amount or quantity and unit price.');
                $line['amount'] = bcadd($line['manual_amount'], '0', 2);
            } else {
                self::check(isset($line['quantity'],$line['price']), 'Enter a manual amount or both quantity and unit price.');
                $line['quantity'] = bcadd($line['quantity'], '0', 6);
                $line['price'] = bcadd($line['price'], '0', 6);
                self::check(bccomp($line['quantity'], '0', 6) > 0, 'Quantity must be positive.');
                $raw = bcmul($line['quantity'], $line['price'], 12);
                $line['amount'] = bcadd($raw, str_starts_with($raw, '-') ? '-0.005' : '0.005', 2);
            }
            self::check(strlen(ltrim($line['amount'], '-')) <= 19, 'Line amount exceeds precision.');
            $sum = bcadd($sum, $line['amount'], 2);
            if ($line['type'] === 'TAX') {
                $taxLines = bcadd($taxLines, $line['amount'], 2);
            }
        }
        unset($line);
        Tax::check($h, $lines, $taxLines);
        self::check($sum === $h['amount'] && $sum !== '0.00', 'Invoice amount must equal total lines including tax.');
        self::check(str_starts_with($sum, '-') === in_array($h['invoice_type'], ['CREDIT', 'DEBIT']), 'Use negative amounts for credit and debit memos only.');

        Distributions::build($lines, $h, $verified);
        Tax::summarizeItems($h, $lines);

        return [$h, $lines];
    }

    public static function store($file, $ref): string
    {
        $mime = $file->getMimeType();
        $path = $file->getRealPath();
        self::check(match ($mime) {
            'application/pdf' => file_get_contents($path, false, null, 0, 5) === '%PDF-' && strtolower($file->getClientOriginalExtension()) === 'pdf',
            'image/png','image/jpeg' => (@getimagesize($path)['mime'] ?? null) === $mime && in_array(strtolower($file->getClientOriginalExtension()), $mime === 'image/png' ? ['png'] : ['jpg', 'jpeg']),
            default => false
        }, 'Invalid document signature.');
        $name = bin2hex(random_bytes(24));
        $dest = Ledger::path($name);
        if (! is_dir(dirname($dest))) {
            File::ensureDirectoryExists(dirname($dest), 0700);
        }
        $file->move(dirname($dest), $name);
        chmod($dest, 0600);

        return Ledger::json(['name' => $name, 'mime' => $mime, 'digest' => hash_file('sha256', $dest)]);
    }
}
