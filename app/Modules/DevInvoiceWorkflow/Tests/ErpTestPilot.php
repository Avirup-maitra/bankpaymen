<?php

namespace App\Modules\DevInvoiceWorkflow\Tests;

use App\Modules\DevInvoiceWorkflow\SupplierMaster;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ErpTestPilot
{
    private const COLUMNS = ['db_unique_name', 'container_name', 'service_name', 'vendor_id', 'vendor_num', 'vendor_name', 'supplier_active', 'org_id', 'vendor_site_id', 'vendor_site_code', 'address', 'city', 'state', 'pin', 'pay_site', 'site_active', 'expected_rows'];

    private static function check(bool $ok, string $reason): void
    {
        if (! $ok) {
            throw new RuntimeException($reason);
        }
    }

    public static function run($stream): array
    {
        self::check(app()->environment('testing') && config('devInvoice.mode') === 'MOCK' && DB::getDriverName() === 'sqlite' && DB::connection()->getDatabaseName() === ':memory:', 'Requires isolated in-memory test database.');
        $identity = ['CDBDEV', 'DEV', 'dev'];
        $columns = fgetcsv($stream, 0, ',', '"', '');
        self::check(is_array($columns) && array_map(fn ($s) => strtolower(trim((string) $s, " \t\r\n\xEF\xBB\xBF")), $columns) === self::COLUMNS, 'Expected script 15 TEST columns.');
        $header = null;
        $sites = [];
        $eligible = [];
        while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
            if ($row === [null]) {
                continue;
            }
            self::check(count($row) === count(self::COLUMNS) && array_slice($row, 0, 3) === $identity, 'Unexpected TEST source or CSV shape.');
            $data = array_combine(self::COLUMNS, $row);
            self::check($data['vendor_num'] === '87701' && $data['org_id'] === '105', 'Outside pilot scope.');
            $supplier = array_slice($data, 3, 4, true);
            $header ??= $supplier;
            self::check($header === $supplier && ! isset($sites[$data['vendor_site_id']]), 'Mixed headers or duplicate site.');
            $sites[$data['vendor_site_id']] = ['vendor_id' => $header['vendor_id']] + array_slice($data, 7, 9, true);
            self::check(ctype_digit($data['expected_rows']) && ($total ??= $data['expected_rows']) === $data['expected_rows'] && count($sites) <= 1000, 'Unexpected row count.');
            if ($header['supplier_active'] === 'Y' && $data['site_active'] === 'Y' && $data['pay_site'] === 'Y') {
                $eligible[(int) $data['vendor_site_id']] = $data['vendor_site_code'];
            }
        }
        self::check($header && count($sites) === (int) $total, 'Empty or incomplete TEST export.');
        ksort($eligible);
        DB::beginTransaction();
        try {
            foreach ([1, 2] as $pass) {
                foreach ([[$header], array_values($sites)] as $batch) {
                    $preview = SupplierMaster::apply($batch, false, true);
                    self::check($preview['errors'] === 0, 'Portal validation failed.');
                    $result = SupplierMaster::apply($batch, false);
                    self::check($pass === 1 || $result['unchanged'] === count($batch), 'Replay changed records.');
                }
            }
            $query = DB::table('dev_inv_sites')->where(['vendor_id' => $header['vendor_id'], 'org_id' => 105]);
            $stored = $query->get()->keyBy('vendor_site_id');
            self::check($stored->count() === count($sites), 'Site count mismatch.');
            foreach ($sites as $id => $site) {
                $record = $stored->get($id);
                self::check($record && $record->vendor_site_code === $site['vendor_site_code']
                    && (bool) $record->active === ($site['site_active'] === 'Y')
                    && (bool) $record->pay_site === ($site['pay_site'] === 'Y'), 'Site identity or flag mismatch.');
                foreach (['address', 'city', 'state', 'pin'] as $column) {
                    self::check((string) $record->$column === trim($site[$column]), 'Site address mismatch.');
                }
            }
            $visible = SupplierMaster::available('vendor_sites')->where('vendor_id', $header['vendor_id'])
                ->where('org_id', 105)->orderBy('id')->get();
            self::check($visible->count() === count($eligible) && $visible->pluck('label', 'id')->all() === $eligible, 'Invoice site lookup mismatch.');

            return ['sites' => count($sites), 'payable' => count($eligible), 'eligible_sites' => $eligible];
        } finally {
            DB::rollBack();
        }
    }
}
