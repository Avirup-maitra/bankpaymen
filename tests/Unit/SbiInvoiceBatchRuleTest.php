<?php

namespace Tests\Unit;

use App\Services\SbiReconciliationRules;
use PHPUnit\Framework\TestCase;

class SbiInvoiceBatchRuleTest extends TestCase
{
    public function test_recognizes_branch_suffixed_bridge_and_roof_vendor_names(): void
    {
        $this->assertTrue(SbiReconciliationRules::isBridgeAndRoofVendor('BRIDGE ROOF CO LTD', 'BRIDGE & ROOF CO ( INDIA ) LTD.'));
        $this->assertTrue(SbiReconciliationRules::isBridgeAndRoofVendor('CHENNAI', 'BRIDGE AND ROOF CO. ( I ) LTD./ CHENNAI'));
        $this->assertFalse(SbiReconciliationRules::isBridgeAndRoofVendor('NUMALIGARH REFINERY LTD', 'NUMALIGARH REFINERY LIMITED'));
        $this->assertFalse(SbiReconciliationRules::isBridgeAndRoofVendor('BRIDGE ELECTRICALS', 'BRIDGE ELECTRICALS PVT LTD'));
    }

    public function test_recognizes_only_icici_to_sbi_rtgs_credit_narration(): void
    {
        $this->assertTrue(SbiReconciliationRules::isIciciToSbiRtgsCredit('BY TRANSFER-RTGS UTR NO: ICICR42026112300573875--'));
        $this->assertTrue(SbiReconciliationRules::isIciciToSbiRtgsCredit('BY TRANSFER-RTGS UTR NO: ICICR22026110519898162--'));

        // Reject other banks, debits, and non-RTGS narrations
        $this->assertFalse(SbiReconciliationRules::isIciciToSbiRtgsCredit('BY TRANSFER-RTGS UTR NO: HDFCR52026110481787962--'));
        $this->assertFalse(SbiReconciliationRules::isIciciToSbiRtgsCredit('TO TRANSFER-INB RTGS UTR NO: SBINR12026112551797171--'));
        $this->assertFalse(SbiReconciliationRules::isIciciToSbiRtgsCredit('BY TRANSFER-CMP BRIDGE AND ROOF COMPANY INDIA LTD--'));
        $this->assertFalse(SbiReconciliationRules::isIciciToSbiRtgsCredit(''));
    }

    public function test_sbi_invoice_batch_rule_conserves_exact_paise_and_rejects_unsafe_cases(): void
    {
        $rules = new class extends SbiReconciliationRules
        {
            public function __construct()
            {
                $this->amountTolerance = 0;
                $this->toleranceText = '0.00';
            }

            public array $proposed = [];

            public function runBatchTest(array $batches, array $byBankDirAmt, array $blockedBankIds = []): array
            {
                $this->claimedErp = [];
                $this->claimedBank = [];
                $this->blockedBankReasons = array_fill_keys($blockedBankIds, 'source_balance_break');
                $this->proposed = [];
                $dummy = collect();
                $er = [];
                $this->allocateInvoiceBatchRtgs($batches, $byBankDirAmt, $dummy, $dummy, [], $er);

                return $this->proposed;
            }

            protected function propose(array $eIds, array $bIds, string $rule, \Illuminate\Support\Collection $erp, \Illuminate\Support\Collection $bank, array $bridge, array $er, array $extra = []): void
            {
                $this->proposed[] = ['erp_ids' => $eIds, 'bank_ids' => $bIds, 'rule' => $rule];
            }

            protected function hasAnyErpTypedRefConflict(array $erpList, array $bm): bool
            {
                return false;
            }
        };

        $erpRow = fn (int $id, int $paise, int $day) => [
            'id' => $id, 'paise' => $paise, 'day' => $day, 'dir' => 'CR',
            'failed_h2h' => false, 'unpaid_h2h' => false,
        ];
        $bankRow = fn (int $id, int $paise, int $day, string $nar) => [
            'id' => $id, 'paise' => $paise, 'day' => $day, 'dir' => 'CR', 'nar' => $nar,
        ];

        // 1. Valid exact 3-row batch matching unique same-day ICICR credit
        $batches = ['g1' => [$erpRow(1, 33696700, 100), $erpRow(2, 106746600, 100), $erpRow(3, 82283800, 100)]];
        $bank = ['CR|222727100' => [$bankRow(52, 222727100, 100, 'BY TRANSFER-RTGS UTR NO: ICICR22026110519898162--')]];
        $this->assertSame([], $rules->runBatchTest($batches, $bank), 'Anonymous credit cannot establish remitter');
        $bank['CR|222727100'][0]['nar'] .= ' BRIDGE AND ROOF CO LTD';
        $res = $rules->runBatchTest($batches, $bank);
        $this->assertCount(1, $res);
        $this->assertSame([1, 2, 3], $res[0]['erp_ids']);
        $this->assertSame([52], $res[0]['bank_ids']);
        $this->assertSame('sbi_invoice_batch_rtgs_cr', $res[0]['rule']);

        // 2. Rejected when bank line is adjacent to source_balance_break
        $this->assertCount(0, $rules->runBatchTest($batches, $bank, [52]));

        // 3. Rejected when lag > 1 day or negative (bank before ERP)
        $bankLate = ['CR|222727100' => [$bankRow(52, 222727100, 102, 'BY TRANSFER-RTGS UTR NO: ICICR22026110519898162--')]];
        $bankEarly = ['CR|222727100' => [$bankRow(52, 222727100, 99, 'BY TRANSFER-RTGS UTR NO: ICICR22026110519898162--')]];
        $this->assertCount(0, $rules->runBatchTest($batches, $bankLate));
        $this->assertCount(0, $rules->runBatchTest($batches, $bankEarly));

        // 4. Rejected when two bank lines share exact sum (ambiguous)
        $bankAmbig = ['CR|222727100' => [
            $bankRow(52, 222727100, 100, 'BY TRANSFER-RTGS UTR NO: ICICR22026110519898162--'),
            $bankRow(53, 222727100, 101, 'BY TRANSFER-RTGS UTR NO: ICICR22026110619898199--'),
        ]];
        $this->assertCount(0, $rules->runBatchTest($batches, $bankAmbig));

        // 5. Rejected when single ERP row (not a batch)
        $single = ['g1' => [$erpRow(1, 222727100, 100)]];
        $this->assertCount(0, $rules->runBatchTest($single, $bank));

        // 6. Rejected on 1-paisa mismatch
        $bankMismatch = ['CR|222727101' => [$bankRow(52, 222727101, 100, 'BY TRANSFER-RTGS UTR NO: ICICR22026110519898162--')]];
        $this->assertCount(0, $rules->runBatchTest($batches, $bankMismatch));
    }
}
