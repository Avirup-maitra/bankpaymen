<?php

namespace Tests\Feature;

use App\Models\BankFile;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\BankTransaction;
use App\Models\ExpectedPayment;
use App\Models\User;
use App\Modules\JobCashFlow\Models\CashFlowJobProfile;
use App\Modules\JobCashFlow\Models\CashFlowLine;
use App\Modules\JobCashFlow\Models\CashFlowReport;
use App\Modules\JobCashFlow\Services\CashFlowImport;
use App\Services\JobModuleLinkService;
use App\Services\StatementReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class CrossModuleCeoIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->owner = User::factory()->create(['role' => 'UPLOADER', 'is_active' => true]);
    }

    private function cashFlowWorkbook(string $jobCode, string $jobName, float $collection = 1000, float $transfer = 600, float $invAmt = 600, float $chq1 = 400, float $chq2 = 200): UploadedFile
    {
        $rows = [
            ['BNR Cash Flow Report'],
            ['From Date: 01-APR-22'],
            ['To Date: 31-MAR-23'],
            ['Job Code: '.$jobCode.'-'.$jobName],
            ['Opening Balance: 100.00'],
            [],
            ['Summary of Cash Flow Report'],
            ['SBU', 'JOB CODE', 'Period', 'Amount Received from HO', 'Fund Transfer from HO to Zone', 'Site Expense'],
            ['Bridge SBU', $jobCode, '2022-04-01', $collection, $transfer, $chq1],
            ['Bridge SBU', $jobCode, '2023-04-01', 0, 0, $chq2],
            [null, null, null, $collection, $transfer, $chq1 + $chq2],
            [],
            ['BNR Corporate Fund Collection'],
            ['Invoice Number', 'Invoice Date', 'Customer Name', 'Job Code', 'SBU', 'Received Amount'],
            ['COL'.$jobCode, '2022-04-02', 'Client '.$jobCode, $jobCode, 'Bridge SBU', $collection],
            [null, null, null, null, null, $collection],
            ['Fund Transfer from HO to Zone'],
            ['Invoice Number', 'Invoice Date', 'Vendor Name', 'Job Code', 'Zone Bank Code', 'Transfer Amount'],
            ['TR'.$jobCode, '2022-04-03', 'Zonal HO', $jobCode, '003', $transfer],
            [null, null, null, null, null, $transfer],
            ['Site Expenses against Fund'],
            ['Invoice Number', 'Invoice Date', 'Vendor Name', 'Invoice Amount', 'Cheque Number', 'Cheque Date', 'Cheque Amount'],
            ['INV'.$jobCode, '2022-04-04', 'Vendor Alpha', $invAmt, 'CHQ'.$jobCode.'1', '2022-04-04', $chq1],
            [null, null, null, null, 'CHQ'.$jobCode.'2', '2022-04-10', $chq2],
            [null, null, null, $invAmt, null, null, $chq1 + $chq2],
            ['Closing Balance : '.number_format(100 + $collection - $transfer - ($chq1 + $chq2), 2, '.', '')],
        ];

        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->fromArray($rows, null, 'A1', true);
        foreach (['A', 'B', 'C', 'D'] as $col) {
            $sheet->mergeCells($col.'23:'.$col.'24');
        }
        $path = tempnam(sys_get_temp_dir(), 'ceo-cf-');
        try {
            (new Xlsx($book))->save($path);

            return UploadedFile::fake()->createWithContent('cf-'.$jobCode.'.xlsx', file_get_contents($path));
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }

    public function test_vendor_payout_interconnects_cash_flow_expected_register_bank_transactions_and_auto_brs(): void
    {
        $report = app(CashFlowImport::class)->import($this->owner, $this->cashFlowWorkbook('71001', 'Mega Bridge', 1000, 600, 600, 400, 200));

        $bankFile = BankFile::create([
            'original_filename' => 'icici_resp.xlsx',
            'stored_path' => 'bank_uploads/icici.xlsx',
            'bank_type' => 'ICICI',
            'source_type' => 'MANUAL',
            'created_by' => $this->owner->id,
            'received_at' => now(),
            'file_hash' => hash('sha256', 'icici_resp'),
        ]);

        $paidTxn = BankTransaction::create([
            'bank_file_id' => $bankFile->id,
            'row_number' => 1,
            'import_status' => 'OK',
            'amount' => '400.00',
            'debit_account_no' => '000123456789',
            'beneficiary_name' => 'Vendor Alpha',
            'instrument_no' => 'CHQ710011',
            'payment_ref_no' => 'CMS710011',
            'transaction_id' => 'TXN710011',
            'invoice_id' => 'INV71001',
            'bank_status' => 'PAID',
            'transaction_date' => '2022-04-04',
            'liquidation_date' => '2022-04-05',
            'payment_identity' => hash('sha256', 'paid-1'),
        ]);

        $rejectedTxn = BankTransaction::create([
            'bank_file_id' => $bankFile->id,
            'row_number' => 2,
            'import_status' => 'OK',
            'amount' => '200.00',
            'debit_account_no' => '000123456789',
            'beneficiary_name' => 'Vendor Alpha',
            'instrument_no' => 'CHQ710012',
            'payment_ref_no' => 'CMS710012',
            'transaction_id' => 'TXN710012',
            'bank_status' => 'REJECTED',
            'transaction_date' => '2022-04-10',
            'payment_identity' => hash('sha256', 'rej-2'),
        ]);

        // Ensure synthetic DEMO transactions are never linked across owners/modules
        $demoFile = BankFile::create([
            'original_filename' => 'demo_resp.xlsx',
            'stored_path' => 'bank_uploads/demo.xlsx',
            'bank_type' => 'ICICI',
            'source_type' => 'DEMO',
            'created_by' => $this->owner->id,
            'received_at' => now(),
            'file_hash' => hash('sha256', 'demo_resp'),
        ]);
        BankTransaction::create([
            'bank_file_id' => $demoFile->id,
            'row_number' => 1,
            'import_status' => 'OK',
            'amount' => '600.00',
            'debit_account_no' => '000123456789',
            'transaction_id' => 'TR71001',
            'bank_status' => 'PAID',
            'transaction_date' => '2022-04-03',
        ]);

        $expected = ExpectedPayment::create([
            'user_id' => $this->owner->id,
            'batch_id' => 'batch-1',
            'reference' => 'CHQ710011',
            'bank_type' => 'ICICI',
            'amount' => '400.00',
            'debit_account_no' => '000123456789',
            'beneficiary_account_no' => '999888777',
            'beneficiary_name' => 'Vendor Alpha',
            'expected_date' => '2022-04-04',
            'status' => 'matched',
            'bank_transaction_id' => $paidTxn->id,
        ]);

        $statement = BankStatement::create([
            'user_id' => $this->owner->id,
            'bank_type' => 'ICICI',
            'account_number' => '000123456789',
            'original_filename' => 'icici_stmt.csv',
            'stored_path' => 'statements/icici_stmt.csv',
            'file_hash' => hash('sha256', 'icici_stmt'),
            'date_from' => '2022-04-01',
            'date_to' => '2022-04-30',
            'row_count' => 1,
            'debit_total' => '400.00',
            'credit_total' => '0.00',
            'controls' => ['balance_checks' => 0, 'balance_break_rows' => [], 'account_source' => 'manual'],
            'status' => 'imported',
        ]);

        $stmtLine = BankStatementLine::create([
            'bank_statement_id' => $statement->id,
            'source_row' => 2,
            'statement_transaction_id' => 'STMT-1',
            'value_date' => '2022-04-05',
            'narration' => 'CMS/CMS710011/Vendor Alpha',
            'direction' => 'DR',
            'amount' => '400.00',
            'balance' => '5000.00',
            'references' => [['type' => 'CMS', 'value' => 'CMS710011']],
            'identity_hash' => hash('sha256', 'stmt-line-1'),
            'status' => 'ready',
        ]);

        // Auto-BRS run triggers JobModuleLinkService automatically
        app(StatementReconciliationService::class)->run($statement, $this->owner, 3);

        $line1 = CashFlowLine::where('report_id', $report->id)->where('cheque_number', 'CHQ710011')->firstOrFail();
        $line2 = CashFlowLine::where('report_id', $report->id)->where('cheque_number', 'CHQ710012')->firstOrFail();
        $transferLine = CashFlowLine::where('report_id', $report->id)->where('kind', 'transfer')->firstOrFail();

        $this->assertSame('brs_cleared', $line1->link_status);
        $this->assertSame($paidTxn->id, $line1->bank_transaction_id);
        $this->assertSame($expected->id, $line1->expected_payment_id);
        $this->assertSame($stmtLine->id, $line1->bank_statement_line_id);

        $this->assertSame('bank_rejected', $line2->link_status);
        $this->assertSame($rejectedTxn->id, $line2->bank_transaction_id);

        // Demo file should never be linked
        $this->assertSame('unlinked', $transferLine->link_status);
        $this->assertNull($transferLine->bank_transaction_id);

        // Job code should be backfilled onto BankTransaction and ExpectedPayment
        $this->assertSame('71001', $paidTxn->fresh()->job_code);
        $this->assertSame('71001', $rejectedTxn->fresh()->job_code);
        $this->assertSame('71001', $expected->fresh()->job_code);

        // Cash Flow job page reflects live cross-module metrics and links to transaction & statement
        $this->actingAs($this->owner)->get(route('cash-flow.job', '71001'))
            ->assertOk()
            ->assertViewHas('data', function ($d) {
                $xm = $d['cross_module'];

                return $xm['erp_disbursed'] === '1200.00'
                    && $xm['bank_paid'] === '400.00'
                    && $xm['bank_rejected'] === '200.00'
                    && $xm['brs_cleared'] === '400.00'
                    && $xm['brs_float'] === '600.00';
            })
            ->assertSee('icici_stmt.csv')
            ->assertSee('Bank #'.$paidTxn->id);

        // Transactions index filters cleanly by job_code and displays BRS link
        $this->get(route('transactions.index', ['job_code' => '71001']))
            ->assertOk()
            ->assertSee('CMS710011')
            ->assertSee('BRS: Cleared');

        // Transaction detail displays interconnected Job, ERP register, and Auto-BRS statement
        $this->get(route('transactions.show', $paidTxn))
            ->assertOk()
            ->assertSee('Open Job 71001 Cash Flow')
            ->assertSee('CHQ710011')
            ->assertSee('icici_stmt.csv');
    }

    public function test_ceo_portfolio_surfaces_profit_leaders_loss_makers_old_jobs_and_completion_resources(): void
    {
        $import = app(CashFlowImport::class);
        $import->import($this->owner, $this->cashFlowWorkbook('71001', 'Profitable Flyover', 2000, 1000, 900, 500, 400));
        $import->import($this->owner, $this->cashFlowWorkbook('72002', 'Aged Tunnel', 500, 900, 1200, 700, 500));

        // Profitable job baseline
        CashFlowJobProfile::create([
            'user_id' => $this->owner->id,
            'job_code' => '71001',
            'contract_value' => '2500.00',
            'budgeted_cost' => '1500.00',
            'planned_start_date' => now()->subDays(120)->toDateString(),
            'planned_end_date' => now()->addDays(120)->toDateString(),
            'progress_percent' => '60.00',
            'recoverable_claims' => '100.00',
        ]);

        // Old / delayed / loss job baseline
        CashFlowJobProfile::create([
            'user_id' => $this->owner->id,
            'job_code' => '72002',
            'contract_value' => '1400.00',
            'budgeted_cost' => '1100.00',
            'planned_start_date' => '2021-01-01',
            'planned_end_date' => '2023-01-01',
            'forecast_end_date' => '2027-06-30',
            'progress_percent' => '50.00',
            'recoverable_claims' => '50.00',
        ]);

        $this->actingAs($this->owner)->get(route('cash-flow.index'))
            ->assertOk()
            ->assertViewHas('ceoPortfolio', function ($ceo) {
                if (! $ceo || $ceo['job_count'] !== 2) {
                    return false;
                }

                return $ceo['totals']['profit_jobs_count'] === 1
                    && $ceo['totals']['loss_jobs_count'] === 1
                    && $ceo['totals']['old_jobs_count'] >= 1
                    && $ceo['profit_leaders'][0]['job_code'] === '71001'
                    && $ceo['loss_makers'][0]['job_code'] === '72002'
                    && ! empty($ceo['loss_makers'][0]['loss_drivers'])
                    && $ceo['old_jobs'][0]['job_code'] === '72002'
                    && $ceo['old_jobs'][0]['remaining_cost_to_complete'] === '1200.00';
            })
            ->assertSee('cf-portfolio-pnl')
            ->assertSee('Profitable Flyover')
            ->assertSee('Aged Tunnel')
            ->assertSee('Budget cost overrun');

        // Overview dashboard also shows Management Cross-Module Intelligence strip for authorized user
        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('MANAGEMENT CROSS-MODULE INTELLIGENCE')
            ->assertSee('Auto-BRS Statement Cleared');
    }

    public function test_manual_job_tagging_and_sync_routes_enforce_permissions_and_owner_scope(): void
    {
        $report = app(CashFlowImport::class)->import($this->owner, $this->cashFlowWorkbook('71001', 'Scoped Job'));
        $file = BankFile::create([
            'original_filename' => 'sbi_resp.txt',
            'stored_path' => 'bank_uploads/sbi.txt',
            'bank_type' => 'SBI',
            'source_type' => 'MANUAL',
            'created_by' => $this->owner->id,
            'received_at' => now(),
            'file_hash' => hash('sha256', 'sbi_resp'),
        ]);
        $txn = BankTransaction::create([
            'bank_file_id' => $file->id,
            'row_number' => 1,
            'import_status' => 'OK',
            'amount' => '150.00',
            'beneficiary_name' => 'Manual Vendor',
            'bank_status' => 'PAID',
            'transaction_date' => '2022-04-08',
        ]);

        $viewer = User::factory()->create(['role' => 'VIEWER', 'is_active' => true, 'permission_overrides' => ['data.all' => true]]);
        $this->actingAs($viewer)->post(route('transactions.job', $txn), ['job_code' => '71001'])->assertForbidden();
        $this->actingAs($viewer)->post(route('cash-flow.sync-links'))->assertForbidden();

        $other = User::factory()->create(['role' => 'UPLOADER', 'is_active' => true]);
        $this->actingAs($other)->post(route('transactions.job', $txn), ['job_code' => '71001'])->assertForbidden();

        $this->actingAs($this->owner)->post(route('transactions.job', $txn), ['job_code' => '71001'])->assertRedirect();
        $this->assertSame('71001', $txn->fresh()->job_code);
        $this->assertDatabaseHas('audit_logs', ['action' => 'transaction_job_assigned', 'entity_id' => $txn->id]);

        $this->actingAs($this->owner)->post(route('cash-flow.sync-links'))->assertRedirect();
        $this->assertDatabaseHas('audit_logs', ['action' => 'job_module_links_synced', 'user_id' => $this->owner->id]);
    }

    public function test_two_book_auto_brs_clearance_links_cash_flow_and_ceo_filters_update_kpis(): void
    {
        $report = app(CashFlowImport::class)->import($this->owner, $this->cashFlowWorkbook('71001', 'Brs Linked Job', 1000, 600, 600, 400, 200));
        $otherReport = app(CashFlowImport::class)->import($this->owner, $this->cashFlowWorkbook('72002', 'Other SBU Job', 500, 700, 900, 500, 400));

        // Create Two-Book ERP Cash Book & Bank Statement (no legacy BankTransaction or StatementReconciliationService run)
        \App\Models\BankAccountMapping::create([
            'user_id' => $this->owner->id,
            'erp_bank_name' => 'ICICI BANK (CC A/C)-104',
            'bank_type' => 'ICICI',
            'account_number' => '000651000129',
        ]);

        $cashBook = \App\Models\ErpCashBook::create([
            'user_id' => $this->owner->id,
            'batch_id' => 'batch-71001',
            'erp_bank_name' => 'ICICI BANK (CC A/C)-104',
            'bank_type' => 'ICICI',
            'account_number' => '000651000129',
            'original_filename' => 'cb.xls',
            'file_hash' => hash('sha256', 'cb-71001'),
            'source_type' => 'MANUAL',
            'date_from' => '2022-04-01',
            'date_to' => '2022-04-30',
            'payment_side' => 'credit',
            'opening_balance' => '10000.00',
            'closing_balance' => '9600.00',
            'debit_total' => '0.00',
            'credit_total' => '400.00',
            'row_count' => 1,
            'controls' => ['balance_checks' => 0, 'erp_balance_check_cr_adds' => '0.00'],
            'status' => 'imported',
        ]);
        \App\Models\ErpCashBookEntry::create([
            'erp_cash_book_id' => $cashBook->id,
            'user_id' => $this->owner->id,
            'source_row' => 2,
            'entry_date' => '2022-04-04',
            'invoice_num' => 'INV71001',
            'vendor_name' => 'VENDOR ALPHA',
            'reference' => 'CHQ710011',
            'erp_direction' => 'CR',
            'bank_direction' => 'DR',
            'amount' => '400.00',
            'description' => 'Cheque CHQ710011 VENDOR ALPHA',
            'job_code' => '71001',
            'references' => [['type' => 'CHECK', 'value' => 'CHQ710011']],
            'brs_status' => 'ready',
        ]);

        $statement = BankStatement::create([
            'user_id' => $this->owner->id,
            'bank_type' => 'ICICI',
            'account_number' => '000651000129',
            'original_filename' => 'stmt_auto.csv',
            'stored_path' => 'statements/stmt_auto.csv',
            'file_hash' => hash('sha256', 'stmt-auto'),
            'date_from' => '2022-04-01',
            'date_to' => '2022-04-30',
            'row_count' => 1,
            'debit_total' => '400.00',
            'credit_total' => '0.00',
            'controls' => [
                'balance_checks' => 0,
                'balance_break_rows' => [],
                'account_source' => 'manual',
                'opening_balance' => '10000.00',
                'closing_balance' => '9600.00',
            ],
            'status' => 'imported',
        ]);
        $stmtLine = BankStatementLine::create([
            'bank_statement_id' => $statement->id,
            'source_row' => 2,
            'statement_transaction_id' => 'S999',
            'value_date' => '2022-04-05',
            'narration' => 'CLG/CHQ710011/VENDOR ALPHA',
            'direction' => 'DR',
            'amount' => '400.00',
            'balance' => '9600.00',
            'references' => [['type' => 'CHECK', 'value' => 'CHQ710011']],
            'identity_hash' => hash('sha256', 'st-auto-1'),
            'status' => 'ready',
        ]);

        $session = app(\App\Services\DirectBrsReconciliationService::class)->reconcile($cashBook, $statement, $this->owner, 3);
        $this->assertSame(1, $session->matched_count);

        $cfLine = CashFlowLine::where('report_id', $report->id)->where('cheque_number', 'CHQ710011')->firstOrFail();
        $this->assertSame('brs_cleared', $cfLine->link_status);
        $this->assertSame($stmtLine->id, $cfLine->bank_statement_line_id);
        $this->assertSame('direct_brs_erp_match', $cfLine->link_rule);

        // Management Dashboard filters recompute totals across matched subset & accept >100-char SBU strings
        $longSbu = str_repeat('SBU-', 30).'REGION';
        \App\Modules\JobCashFlow\Models\JobSbuMapping::create([
            'job_code' => '72002',
            'sbu_name' => $longSbu,
            'updated_by' => $this->owner->id,
        ]);

        $overrides = array_fill_keys(\App\Support\AccessRights::keys(), false);
        $overrides['ceo.view'] = true;
        $overrides['data.all'] = true;
        $ceo = User::factory()->create(['role' => 'VIEWER', 'is_active' => true, 'permission_overrides' => $overrides]);

        $this->actingAs($ceo)->get(route('ceo.index', ['filter' => 'loss']))
            ->assertOk()
            ->assertViewHas('brief', fn ($b) => $b['job_count'] === 1 && $b['totals']['collections'] === '500.00');

        $this->get(route('ceo.index', ['sbu' => $longSbu]))
            ->assertOk()
            ->assertViewHas('brief', fn ($b) => $b['job_count'] === 1 && $b['filtered_jobs'][0]['job_code'] === '72002');
    }
}
