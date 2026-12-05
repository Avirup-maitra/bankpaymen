<?php

namespace Tests\Feature;

use App\Models\BankFile;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\BankTransaction;
use App\Models\User;
use App\Modules\JobCashFlow\Models\CashFlowJobProfile;
use App\Modules\JobCashFlow\Services\CashFlowImport;
use App\Services\StatementReconciliationService;
use App\Support\AccessRights;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class CeoExecutiveModuleTest extends TestCase
{
    use RefreshDatabase;

    private User $uploader;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->uploader = User::factory()->create(['role' => 'UPLOADER', 'is_active' => true]);
    }

    private function workbook(
        string $jobCode,
        string $jobName,
        string $sbu = 'Bridge SBU',
        float $collection = 1500,
        float $transfer = 900,
        float $invoice = 700,
        float $cheque = 700
    ): UploadedFile {
        $rows = [
            ['BNR Cash Flow Report'],
            ['From Date: 01-APR-22'],
            ['To Date: 31-MAR-23'],
            ['Job Code: '.$jobCode.'-'.$jobName],
            ['Opening Balance: 0.00'],
            [],
            ['Summary of Cash Flow Report'],
            ['SBU', 'JOB CODE', 'Period', 'Amount Received from HO', 'Fund Transfer from HO to Zone', 'Site Expense'],
            [$sbu, $jobCode, '2022-04-01', $collection, $transfer, $cheque],
            [null, null, null, $collection, $transfer, $cheque],
            [],
            ['BNR Corporate Fund Collection'],
            ['Invoice Number', 'Invoice Date', 'Customer Name', 'Job Code', 'SBU', 'Received Amount'],
            ['CL-'.$jobCode, '2022-04-02', 'Client '.$jobName, $jobCode, $sbu, $collection],
            [null, null, null, null, null, $collection],
            ['Fund Transfer from HO to Zone'],
            ['Invoice Number', 'Invoice Date', 'Vendor Name', 'Job Code', 'Zone Bank Code', 'Transfer Amount'],
            ['ZN-'.$jobCode, '2022-04-03', 'Zonal HO', $jobCode, 'Z09', $transfer],
            [null, null, null, null, null, $transfer],
            ['Site Expenses against Fund'],
            ['Invoice Number', 'Invoice Date', 'Vendor Name', 'Invoice Amount', 'Cheque Number', 'Cheque Date', 'Cheque Amount'],
            ['INV-'.$jobCode, '2022-04-05', 'Steel Supplier Ltd', $invoice, 'CHQ'.$jobCode, '2022-04-06', $cheque],
            [null, null, null, $invoice, null, null, $cheque],
            ['Closing Balance : '.number_format($collection - $transfer - $cheque, 2, '.', '')],
        ];

        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->fromArray($rows, null, 'A1', true);
        $path = tempnam(sys_get_temp_dir(), 'ceo-mod-');
        try {
            (new Xlsx($book))->save($path);

            return UploadedFile::fake()->createWithContent('ceo-'.$jobCode.'.xlsx', file_get_contents($path));
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }

    public function test_ceo_only_user_lands_on_ceo_module_and_is_isolated_from_technical_modules(): void
    {
        app(CashFlowImport::class)->import($this->uploader, $this->workbook('81001', 'Noida Flyover'));

        // Explicit CEO-only overrides: ONLY ceo.view + data.all enabled, all operational modules disabled
        $overrides = array_fill_keys(AccessRights::keys(), false);
        $overrides['ceo.view'] = true;
        $overrides['data.all'] = true;

        $ceo = User::factory()->create([
            'role' => 'VIEWER',
            'is_active' => true,
            'permission_overrides' => $overrides,
        ]);

        $this->assertSame('ceo.index', AccessRights::landing($ceo));

        // Management user opens /management cleanly with zero upload inputs and sees only Management Dashboard menu
        $this->actingAs($ceo)->get(route('ceo.index'))
            ->assertOk()
            ->assertSee('MANAGEMENT DASHBOARD')
            ->assertSee('81001')
            ->assertSee('Noida Flyover')
            ->assertSee('title="Management Dashboard"', false)
            ->assertDontSee('title="Job cash flow"', false)
            ->assertDontSee('title="Transactions"', false)
            ->assertDontSee('type="file"', false);

        // Operational routes remain strictly forbidden for CEO-only access
        foreach (['/dashboard', '/cash-flow', '/transactions', '/reconciliation', '/bank-files'] as $blocked) {
            $this->get($blocked)->assertForbidden();
        }
        $this->get(route('ceo.export', '81001'))->assertForbidden();

        // Standard uploader/viewer without ceo.view cannot access CEO Executive module
        $this->actingAs($this->uploader)->get(route('ceo.index'))->assertForbidden();
        $this->get(route('ceo.job', '81001'))->assertForbidden();
        $this->get(route('ceo.search', ['q' => '81001']))->assertForbidden();
    }

    public function test_ceo_module_shows_exact_date_wise_client_receipts_zonal_transfers_vendor_payouts_scenarios_and_export(): void
    {
        app(CashFlowImport::class)->import($this->uploader, $this->workbook('81001', 'Profit Corridor', 'Metro SBU', 2000, 1200, 800, 800));
        app(CashFlowImport::class)->import($this->uploader, $this->workbook('82002', 'Loss Viaduct', 'Highway SBU', 500, 900, 1100, 1100));

        CashFlowJobProfile::create([
            'user_id' => $this->uploader->id,
            'job_code' => '81001',
            'contract_value' => '3000.00',
            'budgeted_cost' => '1800.00',
            'planned_start_date' => now()->subDays(90)->toDateString(),
            'planned_end_date' => now()->addDays(120)->toDateString(),
            'progress_percent' => '50.00',
            'recoverable_claims' => '250.00',
        ]);

        CashFlowJobProfile::create([
            'user_id' => $this->uploader->id,
            'job_code' => '82002',
            'contract_value' => '1500.00',
            'budgeted_cost' => '1200.00',
            'planned_start_date' => '2021-01-01',
            'planned_end_date' => '2022-12-31',
            'forecast_end_date' => '2027-03-31',
            'progress_percent' => '50.00',
            'recoverable_claims' => '100.00',
        ]);

        // Add live Bank Transaction & Auto-BRS clearance on 81001 vendor cheque
        $bankFile = BankFile::create([
            'original_filename' => 'ceo_icici.xlsx',
            'stored_path' => 'bank_uploads/ceo_icici.xlsx',
            'bank_type' => 'ICICI',
            'source_type' => 'MANUAL',
            'created_by' => $this->uploader->id,
            'received_at' => now(),
            'file_hash' => hash('sha256', 'ceo_icici'),
        ]);
        BankTransaction::create([
            'bank_file_id' => $bankFile->id,
            'row_number' => 1,
            'import_status' => 'OK',
            'amount' => '800.00',
            'debit_account_no' => '000555666',
            'beneficiary_name' => 'Steel Supplier Ltd',
            'instrument_no' => 'CHQ81001',
            'payment_ref_no' => 'CMS81001',
            'invoice_id' => 'INV-81001',
            'bank_status' => 'PAID',
            'transaction_date' => '2022-04-06',
            'liquidation_date' => '2022-04-06',
            'payment_identity' => hash('sha256', 'ceo-81001'),
        ]);
        $statement = BankStatement::create([
            'user_id' => $this->uploader->id,
            'bank_type' => 'ICICI',
            'account_number' => '000555666',
            'original_filename' => 'ceo_stmt.csv',
            'stored_path' => 'statements/ceo_stmt.csv',
            'file_hash' => hash('sha256', 'ceo_stmt'),
            'date_from' => '2022-04-01',
            'date_to' => '2022-04-30',
            'row_count' => 1,
            'debit_total' => '800.00',
            'credit_total' => '0.00',
            'controls' => ['balance_checks' => 0, 'balance_break_rows' => [], 'account_source' => 'manual'],
            'status' => 'imported',
        ]);
        BankStatementLine::create([
            'bank_statement_id' => $statement->id,
            'source_row' => 2,
            'statement_transaction_id' => 'ST-81001',
            'value_date' => '2022-04-06',
            'narration' => 'CMS/CMS81001/Steel Supplier',
            'direction' => 'DR',
            'amount' => '800.00',
            'balance' => '2000.00',
            'references' => [['type' => 'CMS', 'value' => 'CMS81001']],
            'identity_hash' => hash('sha256', 'st-line-81001'),
            'status' => 'ready',
        ]);
        app(StatementReconciliationService::class)->run($statement, $this->uploader, 3);

        $admin = User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);

        // Search endpoint reflects exact CEO metrics
        $this->actingAs($admin)->get(route('ceo.search', ['q' => '81001']))
            ->assertOk()
            ->assertJsonCount(1, 'jobs')
            ->assertJsonPath('jobs.0.job_code', '81001')
            ->assertJsonPath('jobs.0.collections', '2000.00')
            ->assertJsonPath('jobs.0.transfers', '1200.00')
            ->assertJsonPath('jobs.0.paid_vendors', '800.00')
            ->assertJsonPath('jobs.0.verdict', 'Profitable');

        // Portfolio filters cleanly distinguish profit vs loss jobs
        $this->get(route('ceo.index', ['filter' => 'loss']))
            ->assertOk()
            ->assertViewHas('brief', fn ($b) => count($b['filtered_jobs']) === 1 && $b['filtered_jobs'][0]['job_code'] === '82002')
            ->assertSee('Loss Viaduct');

        // Single-job CEO brief shows exact date-wise Client Receipts, Zone Transfers, Vendor Payouts, Scenarios & BRS
        $this->get(route('ceo.job', '81001'))
            ->assertOk()
            ->assertViewHas('brief', function ($b) {
                return $b['client_receipts'][0]['date'] === '2022-04-02'
                    && $b['client_receipts'][0]['amount'] === '2000.00'
                    && $b['ho_transfers'][0]['date'] === '2022-04-03'
                    && $b['ho_transfers'][0]['zone_bank_code'] === 'Z09'
                    && $b['ho_transfers'][0]['amount'] === '1200.00'
                    && $b['vendor_leaderboard'][0]['name'] === 'Steel Supplier Ltd'
                    && $b['vendor_leaderboard'][0]['brs_cleared'] === '800.00'
                    && $b['decision']['pnl_without_claims'] === '1400.00'
                    && $b['decision']['pnl_with_claims'] === '1650.00'
                    && $b['decision']['headline_verdict'] === 'ON TRACK · PROFITABLE';
            })
            ->assertSee('02 Apr 2022')
            ->assertSee('03 Apr 2022')
            ->assertSee('Zone Z09')
            ->assertSee('Steel Supplier Ltd');

        // Brief CSV export neutralizes formulas and writes audit log
        $csv = $this->get(route('ceo.export', '81001'))->assertOk()->streamedContent();
        $this->assertStringContainsString('MANAGEMENT DASHBOARD JOB BRIEF', $csv);
        $this->assertStringContainsString('2000.00', $csv);
        $this->assertStringContainsString('Z09', $csv);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'ceo_job_brief_exported')->count());
    }
}
