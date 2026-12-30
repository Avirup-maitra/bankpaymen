<?php

namespace App\Modules\DevInvoiceWorkflow;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class SupplierMaster
{
    const COLUMNS = ['vendor_id', 'vendor_num', 'vendor_name', 'pan', 'supplier_active', 'org_id', 'vendor_site_id', 'vendor_site_code', 'address', 'city', 'state', 'pin', 'gstin', 'pay_site', 'site_active'];

    public const SITE_COLUMNS = ['vendor_id', 'org_id', 'vendor_site_id', 'vendor_site_code', 'address', 'city', 'state', 'pin', 'gstin', 'pay_site', 'site_active'];

    // OU 105 can have multiple Oracle sites at one address. A site ID is mandatory for this key.
    public static function addressKey(array $data, bool $oracleSite = false): string
    {
        $address = mb_strtoupper(implode(' ', [$data['address'], $data['city'], $data['state'], $data['pin']]));
        $key = $data['vendor_id'].'|'.$data['org_id'].'|'.preg_replace('/[^\pL\pN]/u', '', $address);
        if ($oracleSite) {
            Entry::check((int) $data['org_id'] === 105 && ! empty($data['vendor_site_id']), 'An OU 105 site ID is required.');
            $key .= '|oracle-site|'.$data['vendor_site_id'];
        }

        return hash('sha256', $key);
    }

    public static function available($table)
    {
        $sites = DB::table('dev_inv_sites as s')->join('dev_inv_suppliers as v', 's.vendor_id', '=', 'v.vendor_id')
            ->where('s.active', 1)->where('v.active', 1)->where('s.pay_site', 1)->whereNotNull('s.vendor_site_id');
        $legacy = Entry::lookup($table)->select('id', 'label', 'org_id', 'vendor_id');
        if ($table === 'vendors') {
            $sites->select('v.vendor_id as id', 'v.vendor_name as label', 's.org_id', 'v.vendor_id', 'v.vendor_num')->distinct();
            $legacy->selectRaw('NULL as vendor_num');
        } else {
            $sites->select('s.vendor_site_id as id', 's.vendor_site_code as label', 's.org_id', 's.vendor_id', 's.gstin', 'v.pan', 's.address', 's.city', 's.state', 's.pin');
            $legacy->selectRaw('NULL as gstin,NULL as pan,NULL as address,NULL as city,NULL as state,NULL as pin');
        }

        return DB::query()->fromSub($legacy->unionAll($sites), 'available')->whereIn('org_id', Scope::units()->select('org_id'));
    }

    public static function import($file, bool $preview = false): array
    {
        return self::apply(self::read($file->getRealPath()), false, $preview);
    }

    public static function read(string $path): \Generator
    {
        $handle = fopen($path, 'rb');
        try {
            if (fread($handle, 3) !== "\xEF\xBB\xBF") {
                rewind($handle);
            }
            $header = fgetcsv($handle, 0, ',', '"', '');
            Entry::check(is_array($header), 'Empty supplier file.');
            $header = array_map(fn ($v) => strtolower(trim((string) $v, " \t\n\r\xEF\xBB\xBF")), $header);
            $sitesOnly = ! array_diff($header, self::SITE_COLUMNS) && ! array_diff(array_diff(self::SITE_COLUMNS, ['gstin']), $header);
            $suppliers = ! array_diff(['vendor_id', 'vendor_num', 'vendor_name', 'supplier_active'], $header) && ! array_diff($header, self::COLUMNS);
            Entry::check(($sitesOnly || $suppliers) && count(array_unique($header)) === count($header), 'Use the supplier or site template. Site files must include VENDOR_ID, OU, site identifiers, address and flags.');
            $count = 0;
            while (($values = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                if ($values === [null]) {
                    continue;
                }
                Entry::check(count($values) === count($header), 'Column count differs on CSV row '.($count + 2).'. Export the file as comma-separated UTF-8 with quoted text.');
                Entry::check(++$count <= SupplierUpload::MAX_ROWS, 'File exceeds the supplier row limit.');
                yield array_combine($header, $values);
            }
            Entry::check($count > 0, 'No data rows.');
        } finally {
            fclose($handle);
        }
    }

    public static function apply(iterable $rows, bool $manual, bool $preview = false, ?callable $progress = null): array
    {
        return DB::transaction(function () use ($rows, $manual, $preview, $progress) {
            $stats = ['suppliers_added' => 0, 'sites_added' => 0, 'updated' => 0, 'unchanged' => 0];
            $stats += ['rows' => 0, 'pay_sites' => 0, 'missing_pan' => 0, 'missing_gstin' => 0, 'duplicates' => 0, 'units' => []];
            $claims = [];
            $issues = [];
            $errors = 0;
            $units = Scope::units()->pluck('org_id')->map(fn ($id) => (string) $id)->all();
            $digest = hash_init('sha256');
            $seen = [];
            $siteKeys = [];
            foreach ($rows as $index => $row) {
                if ($progress && $index % 500 === 0) {
                    $progress($index);
                }
                $stats['rows']++;
                if (! $preview) {
                    hash_update($digest, serialize($row));
                }
                try {
                    foreach ($row as $k => $v) {
                        Entry::check(is_scalar($v) || $v === null, 'Invalid cell.');
                        $v = trim((string) $v);
                        Entry::check(mb_check_encoding($v, 'UTF-8') && ! str_contains($v, "\0"), 'Use UTF-8 CSV.');
                        $row[$k] = $v === '' ? null : (in_array($k, ['vendor_name', 'address', 'city', 'state']) ? $v : mb_strtoupper($v));
                    }
                    $id = 'required|integer|min:1|max:999999999999999';
                    $base = Validator::make($row, ['vendor_id' => $id])->validate();
                    $idKey = $base['vendor_id'];
                    $vendor = isset($seen[$idKey]) ? (object) ['pan' => $seen[$idKey][1]] : DB::table('dev_inv_suppliers')->where($base)->when(! $preview, fn ($q) => $q->lockForUpdate())->first();
                    $sitesOnly = ! $manual && ! array_key_exists('vendor_num', $row);
                    if ($sitesOnly) {
                        Entry::check($vendor && isset($vendor->vendor_id), "VENDOR_ID $idKey is missing from the imported supplier master. Resolve the supplier first.");
                    } elseif (! $manual) {
                        $d = Validator::make($row, ['vendor_num' => 'required|string|max:30', 'vendor_name' => 'required|string|max:240', 'pan' => 'nullable|regex:/^[A-Z]{5}[0-9]{4}[A-Z]$/D', 'supplier_active' => 'required|in:Y,N'])->validate();
                        $data = $base + ['vendor_num' => $d['vendor_num'], 'vendor_name' => $d['vendor_name'], 'pan' => $d['pan'] ?? ($vendor->pan ?? null), 'active' => (int) ($d['supplier_active'] === 'Y')];
                        $supplierHash = hash('sha256', serialize($data), true);
                        Entry::check(! isset($seen[$idKey]) || $seen[$idKey][0] === $supplierHash, 'Inconsistent supplier values in file.');
                        if (! isset($seen[$idKey])) {
                            Entry::check(! DB::table('dev_inv_vendors')->where('id', $base['vendor_id'])->exists(), 'ID reserved by a pre-existing lookup.');
                            Entry::check(! $vendor || ($vendor->vendor_num === $data['vendor_num'] && (! $vendor->pan || $vendor->pan === $data['pan'])), 'Supplier number or PAN conflicts with existing ERP identity.');
                            foreach (['vendor_num', 'pan'] as $column) {
                                if ($data[$column] === null) {
                                    continue;
                                }
                                self::claim($claims, $column, $data[$column], (string) $idKey);
                                if (! $vendor || $data[$column] !== $vendor->$column) {
                                    Entry::check(! DB::table('dev_inv_suppliers')->where($column, $data[$column])->where('vendor_id', '<>', $idKey)->exists(), "Conflicting $column in supplier master.");
                                }
                            }
                            if ($data['pan'] && empty($vendor->pan)) {
                                Entry::check(! DB::table('dev_inv_sites')->where('vendor_id', $idKey)->whereNotNull('gstin')->whereRaw('substr(gstin,3,10) <> ?', [$data['pan']])->exists(), 'PAN conflicts with a registered site GSTIN.');
                            }
                            self::persist('suppliers', $vendor, $data, $stats, $preview);
                            $stats['missing_pan'] += (int) ($data['pan'] === null);
                            $seen[$idKey] = [$supplierHash, $data['pan']];
                        }
                        $vendor = (object) $data;
                    } else {
                        Entry::check($vendor && $vendor->active, 'Select an active imported supplier.');
                    }
                    if (! $manual && ! $sitesOnly && ! array_filter(array_intersect_key($row, array_flip(array_slice(self::COLUMNS, 5))), fn ($x) => $x !== null)) {
                        continue;
                    }
                    $oracleSite = $sitesOnly && ($row['org_id'] ?? null) === '105';
                    $required = $oracleSite ? 'nullable' : 'required';
                    $d = Validator::make($row, ['org_id' => $id, 'vendor_site_id' => $manual ? 'nullable|integer|min:1|max:999999999999999' : $id, 'vendor_site_code' => 'required|string|max:15', 'address' => 'required|string|max:240', 'city' => $required.'|string|max:60', 'state' => $required.'|string|max:60', 'pin' => $required.'|string|max:20', 'gstin' => 'nullable|regex:/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][A-Z0-9]{3}$/D', 'pay_site' => 'required|in:Y,N', 'site_active' => 'required|in:Y,N'])->validate();
                    Entry::check(in_array((string) $d['org_id'], $units, true), 'Configure the operating unit first.');
                    $siteId = $d['vendor_site_id'] ?? null;
                    Entry::check(! $siteId || ! DB::table('dev_inv_vendor_sites')->where('id', $siteId)->exists(), 'Site ID reserved by a pre-existing lookup.');
                    $key = $base + ['org_id' => $d['org_id'], 'vendor_site_code' => $d['vendor_site_code']];
                    $existing = DB::table('dev_inv_sites')->where($key)->when(! $preview, fn ($q) => $q->lockForUpdate())->first();
                    Entry::check(! $existing || (! $manual && (! $existing->vendor_site_id || $existing->vendor_site_id == $siteId)), 'Duplicate site code or conflicting site ID.');
                    $gst = $d['gstin'] ?? ($existing->gstin ?? null);
                    Entry::check(! $gst || ! $vendor->pan || substr($gst, 2, 10) === $vendor->pan, 'GSTIN does not match supplier PAN.');
                    Entry::check(! $gst || ! DB::table('dev_inv_sites')->where('gstin', $gst)->where('vendor_id', '<>', $vendor->vendor_id)->exists(), 'GSTIN already belongs to another supplier.');
                    foreach (['city', 'state', 'pin'] as $field) {
                        $d[$field] ??= $existing->$field ?? '';
                    }
                    $data = $key + ['vendor_site_id' => $siteId, 'gstin' => $gst, 'pay_site' => (int) ($d['pay_site'] === 'Y'), 'active' => (int) ($d['site_active'] === 'Y')] + array_intersect_key($d, array_flip(['address', 'city', 'state', 'pin']));
                    $data['address_key'] = self::addressKey($data, $oracleSite);
                    if (! $oracleSite && (int) $d['org_id'] === 105) {
                        $others = DB::table('dev_inv_sites')->where($base)->where('org_id', 105)->when($existing, fn ($q) => $q->where('id', '<>', $existing->id))->get();
                        foreach ($others as $other) {
                            Entry::check(self::addressKey((array) $other) !== $data['address_key'], 'Duplicate supplier site address.');
                        }
                    }
                    $signature = hash('sha256', Ledger::json($key), true);
                    $siteHash = hash('sha256', serialize($data), true);
                    Entry::check(! isset($siteKeys[$signature]) || $siteKeys[$signature] === $siteHash, 'Inconsistent site details in file.');
                    if (isset($siteKeys[$signature])) {
                        $stats['duplicates']++;

                        continue;
                    }
                    if ($gst) {
                        self::claim($claims, 'gstin', $gst, (string) $idKey);
                    }
                    foreach (['vendor_site_id', 'address_key'] as $column) {
                        if ($data[$column] === null) {
                            continue;
                        }
                        self::claim($claims, $column, $data[$column], $signature);
                        if (! $existing || (string) $existing->$column !== (string) $data[$column]) {
                            Entry::check(! DB::table('dev_inv_sites')->where($column, $data[$column])->when($existing, fn ($q) => $q->where('id', '<>', $existing->id))->exists(), $column === 'vendor_site_id' ? 'Site ID already assigned.' : 'Duplicate supplier site address.');
                        }
                    }
                    $siteKeys[$signature] = $siteHash;
                    $stats['units'][$d['org_id']] = ($stats['units'][$d['org_id']] ?? 0) + 1;
                    $stats['missing_gstin'] += (int) ($gst === null);
                    $stats['pay_sites'] += (int) ($siteId && $vendor->active && $data['active'] && $data['pay_site']);
                    self::persist('sites', $existing, $data, $stats, $preview);
                } catch (ValidationException $e) {
                    $issue = ($manual ? 'Site' : 'CSV row '.($index + 2)).' — '.collect($e->errors())->flatten()->first();
                    if (! $preview) {
                        Entry::check(false, $issue);
                    }
                    $errors++;
                    if (count($issues) < 30) {
                        $issues[] = $issue;
                    }
                } catch (UniqueConstraintViolationException) {
                    Entry::check(false, ($manual ? 'Site' : 'CSV row '.($index + 2)).' — duplicate supplier number, PAN, site ID or address. No changes saved.');
                }
            }
            if ($preview) {
                return $stats + ['issues' => $issues, 'errors' => $errors];
            }
            Scope::record($manual ? 'site' : 'supplier_import', $stats + ['digest' => hash_final($digest)]);

            return $stats;
        });
    }

    private static function claim(array &$claims, string $column, string $value, string $owner): void
    {
        $key = $column.'|'.$value;
        Entry::check(! isset($claims[$key]) || $claims[$key] === $owner, 'Conflicting '.($column === 'address_key' ? 'site address' : $column).' in this file.');
        $claims[$key] = $owner;
    }

    private static function mirror(string $table, array $d): void
    {
        if ($table === 'suppliers') {
            DB::table('dev_inv_ap_suppliers')->updateOrInsert(['vendor_id' => $d['vendor_id']], ['vendor_name' => $d['vendor_name'], 'segment1' => $d['vendor_num']]);
        } elseif ($d['vendor_site_id']) {
            DB::table('dev_inv_ap_supplier_sites_all')->updateOrInsert(['vendor_site_id' => $d['vendor_site_id']], [
                'vendor_id' => $d['vendor_id'], 'org_id' => $d['org_id'], 'vendor_site_code' => $d['vendor_site_code'], 'address_line1' => $d['address'], 'city' => $d['city'] !== '' ? $d['city'] : null, 'state' => $d['state'] !== '' ? $d['state'] : null, 'zip' => $d['pin'] !== '' ? $d['pin'] : null, 'pay_site_flag' => $d['pay_site'] ? 'Y' : 'N',
            ]);
        }
    }

    private static function persist($table, $existing, $data, &$stats, bool $preview)
    {
        $q = DB::table('dev_inv_'.$table);
        if (! $existing) {
            if (! $preview) {
                $q->insert($data + ['created_at' => now(), 'updated_at' => now()]);
                self::mirror($table, $data);
            }
            $stats[$table.'_added']++;

            return;
        }
        foreach ($data as $k => $v) {
            if ((string) $existing->$k !== (string) $v) {
                $pk = $table === 'sites' ? 'id' : 'vendor_id';
                if (! $preview) {
                    $q->where($pk, $existing->$pk)->update($data + ['updated_at' => now()]);
                    self::mirror($table, $data);
                }
                $stats['updated']++;

                return;
            }
        }
        $stats['unchanged']++;
    }
}
