<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\JobCashFlow\Models\CashFlowJobProfile;
use App\Modules\JobCashFlow\Models\CashFlowReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class CashFlowBulkAutomationTest extends TestCase
{
    use RefreshDatabase;

    private User $uploader;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->uploader = User::factory()->create(['role' => 'UPLOADER', 'is_active' => true]);
    }

    private function workbookBytes(string $jobCode, string $jobName): string
    {
        $rows = [
            ['BNR Cash Flow Report'],
            ['From Date: 01-APR-26'],
            ['To Date: 30-NOV-26'],
            ['Job Code: '.$jobCode.'-'.$jobName],
            ['Opening Balance: 0.00'],
            [],
            ['Summary of Cash Flow Report'],
            ['SBU', 'JOB CODE', 'Period', 'Amount Received from HO', 'Fund Transfer from HO to Zone', 'Site Expense'],
            ['Bridge SBU', $jobCode, '2026-04-01', 1000, 600, 300],
            [null, null, null, 1000, 600, 300],
            [],
            ['BNR Corporate Fund Collection'],
            ['Invoice Number', 'Invoice Date', 'Customer Name', 'Job Code', 'SBU', 'Received Amount'],
            ['C'.$jobCode, '2026-04-02', 'Client '.$jobCode, $jobCode, 'Bridge SBU', 1000],
            [null, null, null, null, null, 1000],
            ['Fund Transfer from HO to Zone'],
            ['Invoice Number', 'Invoice Date', 'Vendor Name', 'Job Code', 'Zone Bank Code', 'Transfer Amount'],
            ['T'.$jobCode, '2026-04-03', 'HO', $jobCode, 'Z01', 600],
            [null, null, null, null, null, 600],
            ['Site Expenses against Fund'],
            ['Invoice Number', 'Invoice Date', 'Vendor Name', 'Invoice Amount', 'Cheque Number', 'Cheque Date', 'Cheque Amount'],
            ['E'.$jobCode, '2026-04-05', 'Supplier X', 300, 'CHQ'.$jobCode, '2026-04-06', 300],
            [null, null, null, 300, null, null, 300],
            ['Closing Balance : 100.00'],
        ];

        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray($rows, null, 'A1', true);
        $tmp = tempnam(sys_get_temp_dir(), 'cf-bulk-');
        try {
            (new Xlsx($book))->save($tmp);

            return (string) file_get_contents($tmp);
        } finally {
            $book->disconnectWorksheets();
            @unlink($tmp);
        }
    }

    public function test_zip_batch_imports_multiple_jobs_and_tolerates_individual_bad_entries(): void
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'cf-zip-').'.zip';
        $zip = new \ZipArchive;
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('91001.xlsx', $this->workbookBytes('91001', 'Alpha Job'));
        $zip->addFromString('nested/91002.xlsx', $this->workbookBytes('91002', 'Beta Job'));
        $zip->addFromString('__MACOSX/._junk.xlsx', 'ignored');
        $zip->addFromString('corrupt.xlsx', 'not-a-valid-spreadsheet');
        $zip->close();

        try {
            $zipUpload = UploadedFile::fake()->createWithContent('batch.zip', file_get_contents($zipPath));

            $this->actingAs($this->uploader)->post(route('cash-flow.batch'), ['files' => [$zipUpload]])
                ->assertRedirect()
                ->assertSessionHas('success')
                ->assertSessionHasErrors('batch_files');

            $this->assertSame(2, CashFlowReport::count());
            $this->assertTrue(CashFlowReport::where('job_code', '91001')->exists());
            $this->assertTrue(CashFlowReport::where('job_code', '91002')->exists());
            $this->assertDatabaseHas('audit_logs', ['action' => 'cash_flow_batch_imported', 'user_id' => $this->uploader->id]);
        } finally {
            @unlink($zipPath);
        }
    }

    public function test_consolidated_multi_job_feed_and_master_baselines_import_atomically(): void
    {
        $csv = implode("\n", [
            'job_code,job_name,sbu,period_from,period_to,opening_balance,section,invoice_number,invoice_date,party_name,invoice_amount,cheque_number,zone_bank_code,cash_date,amount',
            '92001,Chennai Terminal,Ports SBU,2026-04-01,2026-11-30,0.00,collection,CL-01,2026-04-10,Port Auth,, , ,2026-04-12,5000.00',
            '92001,Chennai Terminal,Ports SBU,2026-04-01,2026-11-30,0.00,transfer,TR-01,2026-04-14,HO Treasury,,,Z05,2026-04-14,2500.00',
            '92001,Chennai Terminal,Ports SBU,2026-04-01,2026-11-30,0.00,expense,EX-01,2026-04-18,Concrete Ltd,1500.00,CHQ9201,,2026-04-20,1500.00',
            '92002,Pune Depot,Rail SBU,2026-04-01,2026-11-30,100.00,collection,CL-02,2026-05-01,Rail Corp,, , ,2026-05-02,3000.00',
            '92002,Pune Depot,Rail SBU,2026-04-01,2026-11-30,100.00,expense,EX-02,2026-05-05,Steel Co,4000.00,CHQ9202,,2026-05-06,4000.00',
        ]);
        $file = UploadedFile::fake()->createWithContent('oracle_all_jobs.csv', $csv);

        $this->actingAs($this->uploader)->post(route('cash-flow.consolidated'), ['file' => $file])
            ->assertRedirect()
            ->assertSessionHas('success')
            ->assertSessionHasNoErrors();

        $this->assertSame(2, CashFlowReport::count());
        $j1 = CashFlowReport::where('job_code', '92001')->firstOrFail();
        $j2 = CashFlowReport::where('job_code', '92002')->firstOrFail();
        $this->assertSame('1000.00', $j1->reported_closing);
        $this->assertSame('-900.00', $j2->reported_closing);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'cash_flow_consolidated_imported')->count());

        // Master Baselines bulk import
        $baseCsv = implode("\n", [
            'job_code,contract_value,budgeted_cost,planned_start_date,planned_end_date,forecast_end_date,actual_end_date,progress_percent,recoverable_claims,notes',
            '92001,8000.00,5000.00,2026-04-01,2026-12-31,2026-12-31,,50.00,200.00,On schedule',
            '92002,5000.00,4500.00,2022-01-01,2023-06-30,2027-03-31,,50.00,100.00,Cost overrun',
        ]);
        $baseFile = UploadedFile::fake()->createWithContent('baselines.csv', $baseCsv);

        $this->post(route('cash-flow.baselines'), ['file' => $baseFile])
            ->assertRedirect()
            ->assertSessionHas('success')
            ->assertSessionHasNoErrors();

        $this->assertSame('8000.00', CashFlowJobProfile::where('job_code', '92001')->firstOrFail()->contract_value);
        $this->assertSame('Cost overrun', CashFlowJobProfile::where('job_code', '92002')->firstOrFail()->notes);

        // Template endpoints & viewer authorization checks
        $this->get(route('cash-flow.template', ['kind' => 'consolidated', 'format' => 'csv']))->assertOk();
        $this->get(route('cash-flow.template', ['kind' => 'baseline', 'format' => 'xlsx']))->assertOk();

        $viewer = User::factory()->create(['role' => 'VIEWER', 'is_active' => true]);
        $this->actingAs($viewer)->post(route('cash-flow.batch'), ['files' => [$file]])->assertForbidden();
        $this->actingAs($viewer)->post(route('cash-flow.consolidated'), ['file' => $file])->assertForbidden();
        $this->actingAs($viewer)->post(route('cash-flow.baselines'), ['file' => $baseFile])->assertForbidden();
    }

    public function test_watched_inbox_command_processes_valid_files_and_quarantines_bad_ones(): void
    {
        $suffix = uniqid('test-cf-');
        $inbox = storage_path('app/'.$suffix.'/inbox');
        $processed = storage_path('app/'.$suffix.'/processed');
        $rejected = storage_path('app/'.$suffix.'/rejected');
        mkdir($inbox, 0755, true);

        config()->set('bankfiles.cash_flow.inbox', 'app/'.$suffix.'/inbox');
        config()->set('bankfiles.cash_flow.processed', 'app/'.$suffix.'/processed');
        config()->set('bankfiles.cash_flow.rejected', 'app/'.$suffix.'/rejected');

        file_put_contents($inbox.'/93001.xlsx', $this->workbookBytes('93001', 'Automated Job'));
        file_put_contents($inbox.'/bad_feed.csv', "wrong,headers\n1,2\n");

        try {
            $exit = Artisan::call('cash-flow:process-inbox', ['--user' => $this->uploader->email]);
            $this->assertSame(0, $exit);
            $this->assertStringContainsString('1 succeeded, 1 rejected', Artisan::output());
            $this->assertTrue(CashFlowReport::where('job_code', '93001')->exists());
            $this->assertEmpty(glob($inbox.'/*'));
            $this->assertNotEmpty(glob($processed.'/*93001.xlsx'));
            $this->assertNotEmpty(glob($rejected.'/*bad_feed.csv.error.txt'));
        } finally {
            foreach ([$inbox, $processed, $rejected, storage_path('app/'.$suffix)] as $dir) {
                if (is_dir($dir)) {
                    foreach (glob($dir.'/*') ?: [] as $f) {
                        @unlink($f);
                    }
                    @rmdir($dir);
                }
            }
        }
    }
}
