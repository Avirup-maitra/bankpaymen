<?php

namespace Tests\Feature;

use App\Models\BankFile;
use App\Models\BankTransaction;
use App\Models\User;
use App\Modules\JobCashFlow\Models\CashFlowReport;
use App\Modules\JobCashFlow\Models\JobSbuMapping;
use App\Modules\JobCashFlow\Services\CashFlowImport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ManagementEnhancementsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->admin = User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);
    }

    private function cashFlowFile(string $jobCode, string $jobName, int $yearShift = 0): UploadedFile
    {
        $colDate = CarbonImmutable::parse('2022-04-02')->addYears($yearShift)->toDateString();
        $trDate = CarbonImmutable::parse('2022-04-03')->addYears($yearShift)->toDateString();
        $exDate = CarbonImmutable::parse('2022-04-05')->addYears($yearShift)->toDateString();
        $mDate = CarbonImmutable::parse('2022-04-01')->addYears($yearShift)->toDateString();

        $rows = [
            ['BNR Cash Flow Report'],
            ['From Date: 01-APR-'.(22 + $yearShift)],
            ['To Date: 31-MAR-'.(23 + $yearShift)],
            ['Job Code: '.$jobCode.'-'.$jobName],
            ['Opening Balance: 0.00'],
            [],
            ['Summary of Cash Flow Report'],
            ['SBU', 'JOB CODE', 'Period', 'Amount Received from HO', 'Fund Transfer from HO to Zone', 'Site Expense'],
            ['RAW SBU', $jobCode, $mDate, 2000, 1000, 500],
            [null, null, null, 2000, 1000, 500],
            [],
            ['BNR Corporate Fund Collection'],
            ['Invoice Number', 'Invoice Date', 'Customer Name', 'Job Code', 'SBU', 'Received Amount'],
            ['CL-'.$yearShift, $colDate, 'Client Corp', $jobCode, 'RAW SBU', 2000],
            [null, null, null, null, null, 2000],
            ['Fund Transfer from HO to Zone'],
            ['Invoice Number', 'Invoice Date', 'Vendor Name', 'Job Code', 'Zone Bank Code', 'Transfer Amount'],
            ['TR-'.$yearShift, $trDate, 'HO Treasury', $jobCode, 'Z01', 1000],
            [null, null, null, null, null, 1000],
            ['Site Expenses against Fund'],
            ['Invoice Number', 'Invoice Date', 'Vendor Name', 'Invoice Amount', 'Cheque Number', 'Cheque Date', 'Cheque Amount'],
            ['EX-'.$yearShift, $exDate, 'Steel Vendor', 500, 'CHQ-'.$yearShift, $exDate, 500],
            [null, null, null, 500, null, null, 500],
            ['Closing Balance : 500.00'],
        ];

        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray($rows, null, 'A1', true);
        $tmp = tempnam(sys_get_temp_dir(), 'mgmt-cf-');
        try {
            (new Xlsx($book))->save($tmp);

            return UploadedFile::fake()->createWithContent('cf-'.$jobCode.'-'.$yearShift.'.xlsx', file_get_contents($tmp));
        } finally {
            $book->disconnectWorksheets();
            @unlink($tmp);
        }
    }

    public function test_portfolio_export_sbu_matrix_bank_rejection_alerts_and_monthly_table(): void
    {
        JobSbuMapping::create([
            'job_code' => '71001',
            'sbu_name' => 'GGM (NORTH)/HEAD (SBU-X)',
            'location' => 'Uttarakhand',
            'client_name' => 'Rail Corp',
            'updated_by' => $this->admin->id,
        ]);

        app(CashFlowImport::class)->import($this->admin, $this->cashFlowFile('71001', 'Hill Tunnel', 0));

        $bankFile = BankFile::create([
            'original_filename' => 'rej.xlsx',
            'stored_path' => 'bank/rej.xlsx',
            'bank_type' => 'ICICI',
            'source_type' => 'MANUAL',
            'file_hash' => hash('sha256', 'rej'),
            'received_at' => now(),
            'created_by' => $this->admin->id,
        ]);
        BankTransaction::create([
            'bank_file_id' => $bankFile->id,
            'row_number' => 1,
            'import_status' => 'OK',
            'job_code' => '71001',
            'amount' => '350.00',
            'debit_account_no' => '000123456789',
            'beneficiary_name' => 'Steel Vendor',
            'bank_status' => 'REJECTED',
            'transaction_date' => '2022-04-06',
            'payment_identity' => hash('sha256', 'rej-71001'),
        ]);

        // Management index surfaces SBU matrix, utilization ratios & bank rejection exception alert
        $this->actingAs($this->admin)->get(route('ceo.index'))
            ->assertOk()
            ->assertSee('GGM (NORTH)/HEAD (SBU-X)')
            ->assertSee('HO → Zonal Release Ratio')
            ->assertSee('Zonal Fund Utilization')
            ->assertSee('50.0%')
            ->assertSee('Bank-Rejected / Returned Vendor Disbursements')
            ->assertSee('350.00')
            ->assertSee('Export Portfolio CSV');

        // Job brief renders month-by-month cash flow breakdown table & job gauges
        $this->get(route('ceo.job', '71001'))
            ->assertOk()
            ->assertSee('Funding Release, Site Spend Ratio & Reconciliation Coverage')
            ->assertSee('Month-by-Month Cash Flow Breakdown');

        // Portfolio CSV export streams BOM UTF-8 summary with SBU & rejected metrics
        $csv = $this->get(route('ceo.export-portfolio'))->assertOk()->streamedContent();
        $this->assertStringContainsString('SBU / BUSINESS UNIT PERFORMANCE', $csv);
        $this->assertStringContainsString('GGM (NORTH)/HEAD (SBU-X)', $csv);
        $this->assertStringContainsString('71001', $csv);
        $this->assertStringContainsString('350.00', $csv);

        // Unauthorized viewer without ceo.export gets 403
        $ceoViewOnly = User::factory()->create([
            'role' => 'VIEWER',
            'is_active' => true,
            'permission_overrides' => ['ceo.view' => true, 'ceo.export' => false],
        ]);
        $this->actingAs($ceoViewOnly)->get(route('ceo.export-portfolio'))->assertForbidden();
    }

    public function test_automation_health_surfaces_rejected_files_and_snapshot_deletion_rebuilds_timeline(): void
    {
        $suffix = uniqid('health-');
        $rejected = storage_path('app/'.$suffix.'/rejected');
        mkdir($rejected, 0755, true);
        config()->set('bankfiles.cash_flow.rejected', 'app/'.$suffix.'/rejected');

        file_put_contents($rejected.'/bad_feed.csv', 'bad');
        file_put_contents($rejected.'/bad_feed.csv.error.txt', 'Missing required header job_code.');

        try {
            $this->actingAs($this->admin)->get(route('cash-flow.incremental.index'))
                ->assertOk()
                ->assertSee('Unattended Inbox & Quarantine Health')
                ->assertSee('Missing required header job_code.');
        } finally {
            foreach (glob($rejected.'/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($rejected);
            @rmdir(storage_path('app/'.$suffix));
        }

        // Multi-period snapshot deletion rebuilds/cleans consolidated timeline cleanly
        $s1 = app(CashFlowImport::class)->import($this->admin, $this->cashFlowFile('82001', 'Metro Viaduct', 0));
        $s2 = app(CashFlowImport::class)->import($this->admin, $this->cashFlowFile('82001', 'Metro Viaduct', 1));

        $merged = CashFlowReport::currentJobs($this->admin)->where('job_code', '82001')->firstOrFail();
        $this->assertTrue($merged->is_consolidated);

        // Trying to delete consolidated synthetic wrapper directly is blocked
        $this->actingAs($this->admin)->delete(route('cash-flow.destroy', $merged))
            ->assertRedirect()
            ->assertSessionHasErrors('file');

        // Viewer cannot delete snapshot
        $viewer = User::factory()->create(['role' => 'VIEWER', 'is_active' => true]);
        $this->actingAs($viewer)->delete(route('cash-flow.destroy', $s1))->assertForbidden();

        // Removing s1 cleans consolidated wrapper and keeps s2 active cleanly
        $this->actingAs($this->admin)->delete(route('cash-flow.destroy', $s1))
            ->assertRedirect(route('cash-flow.job', '82001'))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('job_cash_flow_reports', ['id' => $s1->id]);
        $this->assertDatabaseMissing('job_cash_flow_reports', ['id' => $merged->id]);
        $remaining = CashFlowReport::currentJobs($this->admin)->where('job_code', '82001')->firstOrFail();
        $this->assertSame($s2->id, $remaining->id);
        $this->assertFalse($remaining->is_consolidated);
    }
}
