<?php

namespace App\Modules\DevInvoiceWorkflow\Database;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class MockSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing') || config('devInvoice.mode') !== 'MOCK') {
            throw new \LogicException('Local MOCK only');
        }
        self::insertFixtures();
    }

    /** Called only by the local seeder or an explicitly authorized fresh MOCK installation. */
    public static function insertFixtures(): void
    {
        if (! app()->runningInConsole() || config('devInvoice.mode') !== 'MOCK' || DB::table('dev_inv_invoices')->exists()) {
            throw new \LogicException('Requires an empty MOCK module.');
        }
        foreach (['operating_units' => 'EAST', 'vendors' => 'V100 • Demo Supplier', 'vendor_sites' => 'KOL', 'gl_combinations' => '1-100-0-1-2-20-5010-00000'] as $name => $label) {
            DB::table('dev_inv_'.$name)->insert(['id' => 1, 'label' => $label, 'org_id' => 1, 'vendor_id' => 1, 'mock' => true]);
        }
        foreach (['STANDARD', 'CREDIT', 'DEBIT', 'PREPAYMENT'] as $type) {
            foreach (['NON_PO', 'PO_2WAY', 'PO_3WAY', 'PO_4WAY'] as $po) {
                DB::table('dev_inv_approval_matrix')->insert(['sbu_code' => 'EAST', 'invoice_type' => $type, 'po_match_type' => $po, 'min_amount' => '0.01', 'max_amount' => '9999999999999999.99', 'roles' => '["REVIEWER","FINANCE_CHECKER","FINAL_APPROVER"]']);
            }
        }
    }
}
