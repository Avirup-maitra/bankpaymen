<?php

namespace App\Modules\DevInvoiceWorkflow;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class Distributions
{
    const FIELDS = ['gst_rate_code', 'hsn_code', 'sac_code', 'distribution_supplier', 'assets_tracking_flag', 'description', 'project_number', 'task_number', 'expenditure_type', 'expenditure_org', 'expenditure_date', 'tax_code', 'tds_code', 'asset_book', 'asset_category', 'po_distribution_id'];

    public static function accounts($org, $unitId)
    {
        $units = Scope::units()->where('id', $unitId)->where('org_id', $org)->get();

        return JobMaster::accounts($units)->groupBy('label');
    }

    public static function account($row, $accounts, $where, &$resolved = null)
    {
        $segments = [];
        foreach (config('devInvoice.segments') as $key) {
            Entry::check(is_string($row[$key] ?? null) && preg_match('/^[A-Z0-9]{1,25}$/D', $row[$key]), "$where requires a valid $key segment.");
            $segments[$key] = $row[$key];
        }
        $matches = $accounts->get(implode('-', $segments));
        Entry::check($matches && $matches->count() === 1, "$where requires an active GL account with a job mapped to this SBU.");

        $resolved = $matches->first();

        return $segments + ['ccid' => (int) $resolved->id];
    }

    // Largest-remainder allocation in integer paise. arsort is stable for equal remainders.
    public static function allocate(string $amount, array $weights): array
    {
        $cents = bcmul(ltrim($amount, '-'), '100', 0);
        $denominator = array_reduce($weights, fn ($a, $b) => bcadd($a, $b, 0), '0');
        Entry::check(bccomp($denominator, '0', 0) > 0, 'Allocation weights must be positive.');
        $left = $cents;
        $parts = [];
        $remainders = [];
        foreach ($weights as $k => $weight) {
            $product = bcmul($cents, $weight, 0);
            $parts[$k] = bcdiv($product, $denominator, 0);
            $remainders[$k] = bcmod($product, $denominator, 0);
            $left = bcsub($left, $parts[$k], 0);
        }
        uasort($remainders, fn ($a, $b) => bccomp($b, $a, 0));
        foreach (array_slice(array_keys($remainders), 0, (int) $left) as $key) {
            $parts[$key] = bcadd($parts[$key], '1', 0);
        }

        return array_map(fn ($part) => bcdiv($part, str_starts_with($amount, '-') ? '-100' : '100', 2), $parts);
    }

    public static function percentage($value, $where): string
    {
        Entry::check(is_scalar($value) && preg_match('/^\d{1,3}(\.\d{1,4})?$/D', (string) $value) && bccomp($value, '0', 4) > 0 && bccomp($value, '100', 4) <= 0, "$where needs a percentage above 0 and at most 100.");

        return bcadd($value, '0', 4);
    }

    public static function build(&$lines, $header, ?array $verified = null): void
    {
        $accounts = $verified[0] ?? self::accounts($header['org_id'], $header['unit_id']);
        $count = 0;
        foreach ($lines as $index => &$line) {
            $number = $index + 1;
            $mode = $line['allocation'] ?? 'PERCENT';
            $legacy = ! array_key_exists('distributions', $line);
            $rows = $legacy ? [array_intersect_key($line, array_flip(config('devInvoice.segments'))) + ['percentage' => '100']] : $line['distributions'];
            Entry::check(is_array($rows) && array_is_list($rows) && count($rows) >= 1 && count($rows) <= 100, "Line $number needs 1–100 distributions.");
            Entry::check(($count += count($rows)) <= 1000, 'Limit an invoice to 1,000 distributions.');
            $total = '0';
            $out = [];
            $weights = [];
            foreach ($rows as $j => $row) {
                $where = 'Line '.$number.', distribution '.($j + 1);
                Entry::check(is_array($row), "$where is invalid.");
                $data = self::account($row, $accounts, $where, $account);
                if (isset($account->account_description)) {
                    $data['account_description'] = $account->account_description;
                    if ($line['type'] === 'ITEM' && isset($account->item_role)) {
                        $data['item_role'] = $account->item_role;
                    }
                }
                $rules = array_fill_keys(self::FIELDS, 'nullable|string|max:100');
                $rules['assets_tracking_flag'] = 'nullable|in:Y,N';
                if (isset(Chart::UNITS[$header['org_id']])) {
                    foreach (['gst_rate_code', 'hsn_code', 'sac_code'] as $key) {
                        $rules[$key] = 'required|string|max:100';
                    }
                }
                $rules['expenditure_date'] = 'nullable|date_format:Y-m-d';
                $rules['po_distribution_id'] = 'nullable|integer|min:1';
                $rules['gl_date'] = 'required|date_format:Y-m-d'.(config('devInvoice.future') ? '' : '|before_or_equal:today');
                $row['gl_date'] ??= $header['gl_date'];
                $v = Validator::make($row, $rules);
                Entry::check(! $v->fails(), $where.' — '.$v->errors()->first());
                $data += $v->validated();
                $data['line_type_lookup_code'] = $line['type'];
                if (isset($header['set_of_books_id'])) {
                    $data['period_snapshot'] = $verified[1][$data['gl_date']] ?? Chart::period($header, $data['gl_date']);
                }
                if ($mode === 'PERCENT') {
                    $value = self::percentage($row['percentage'] ?? null, $where);
                    $data['percentage'] = $value;
                    $weights[] = bcmul($value, '10000', 0);
                } else {
                    $value = $row['amount'] ?? null;
                    Entry::check(is_scalar($value) && preg_match('/^-?\d{1,16}(\.\d{1,2})?$/D', (string) $value), "$where needs an amount with at most two decimals.");
                    $data['amount'] = bcadd($value, '0', 2);
                    $weights[] = bcmul(ltrim($data['amount'], '-'), '100', 0);
                }
                $total = bcadd($total, $value, 4);
                $out[] = $data;
            }
            $expected = $mode === 'PERCENT' ? '100.0000' : $line['amount'];
            Entry::check(bccomp($total, $expected, 4) === 0, "Line $number distributions total $total. Expected $expected".($mode === 'PERCENT' ? '%.' : '.'));
            $amounts = $mode === 'PERCENT' ? self::allocate($line['amount'], $weights) : array_column($out, 'amount');
            $tds = isset($line['tds_amount']) ? self::allocate($line['tds_amount'], $weights) : [];
            foreach ($out as $j => &$d) {
                $d['amount'] = $amounts[$j];
                Entry::check($d['amount'] !== '0.00', "Line $number has a zero distribution.");
                if (str_starts_with($d['amount'], '-') !== str_starts_with($line['amount'], '-')) {
                    Entry::check($mode === 'AMOUNT' && $line['type'] === 'ITEM' && bccomp($line['amount'], '0', 2) > 0 && bccomp($line['tds_amount'] ?? '0', '0', 2) === 0 && bccomp($header['tds_amount'] ?? '0', '0', 2) === 0 && bccomp($header['gst_tds_amount'] ?? '0', '0', 2) === 0, "Line $number requires a positive ITEM with fixed amounts and no additional withholding for mixed signs.");
                }
                if (isset($tds[$j])) {
                    $d['tds_amount'] = $tds[$j];
                }
                if (isset($line['gst_component'])) {
                    $d['gst_component'] = $line['gst_component'];
                }
            }
            unset($d);
            foreach (config('devInvoice.segments') as $key) {
                unset($line[$key]);
            }
            $line['allocation'] = $mode;
            $line['distributions'] = $out;
            if (count($out) === 1) {
                $line['ccid'] = $out[0]['ccid'];
            }
        }
    }

    public static function store(string $ref, array &$lines): void
    {
        DB::table('dev_inv_distributions')->where('ref', $ref)->delete();
        $records = [];
        foreach ($lines as $n => &$line) {
            foreach ($line['distributions'] as $j => $d) {
                $record = ['ref' => $ref, 'line_no' => $n + 1, 'distribution_no' => $j + 1];
                foreach (['amount', 'ccid', 'gl_date'] as $field) {
                    $record[$field] = $d[$field];
                    unset($d[$field]);
                }
                $records[] = $record + ['details' => Ledger::json($d)];
            }
            unset($line['distributions']);
        }
        foreach (array_chunk($records, 80) as $chunk) {
            DB::table('dev_inv_distributions')->insert($chunk);
        }
    }

    public static function attach(string $ref, array $lines): array
    {
        foreach (DB::table('dev_inv_distributions')->where('ref', $ref)->orderBy('line_no')->orderBy('distribution_no')->get() as $d) {
            $details = json_decode($d->details, true, 512, JSON_THROW_ON_ERROR);
            $lines[$d->line_no - 1]['distributions'][] = ['number' => (int) $d->distribution_no, 'ccid' => (int) $d->ccid, 'amount' => bcadd($d->amount, '0', 2), 'gl_date' => $d->gl_date] + $details;
        }

        return $lines;
    }
}
