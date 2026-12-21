<?php

namespace Tests\Feature;

use App\Models\BankFile;
use App\Models\BankTransaction;
use App\Models\User;
use App\Modules\JobCashFlow\Models\CashFlowDeltaLog;
use App\Modules\JobCashFlow\Models\CashFlowJobProfile;
use App\Modules\JobCashFlow\Models\CashFlowReport;
use App\Modules\JobCashFlow\Models\CashFlowSyncState;
use App\Modules\JobCashFlow\Models\JobSbuMapping;
use App\Modules\JobCashFlow\Services\CashFlowImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class IncrementalCashFlowSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $uploader;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->uploader = User::factory()->create(['role' => 'UPLOADER', 'is_active' => true]);
    }

    private function baseReportFile(string $jobCode, string $jobName = 'Bridge Project', string $sbu = 'RAW SBU'): UploadedFile
    {
        $rows = [
            ['BNR Cash Flow Report'],
            ['From Date: 01-APR-26'],
            ['To Date: 30-APR-26'],
            ['Job Code: '.$jobCode.'-'.$jobName],
            ['Opening Balance: 0.00'],
            [],
            ['Summary of Cash Flow Report'],
            ['SBU', 'JOB CODE', 'Period', 'Amount Received from HO', 'Fund Transfer from HO to Zone', 'Site Expense'],
            [$sbu, $jobCode, '2026-04-01', 2000, 1000, 600],
            [null, null, null, 2000, 1000, 600],
            [],
            ['BNR Corporate Fund Collection'],
            ['Invoice Number', 'Invoice Date', 'Customer Name', 'Job Code', 'SBU', 'Received Amount'],
            ['C1', '2026-04-02', 'Client Corp', $jobCode, $sbu, 2000],
            [null, null, null, null, null, 2000],
            ['Fund Transfer from HO to Zone'],
            ['Invoice Number', 'Invoice Date', 'Vendor Name', 'Job Code', 'Zone Bank Code', 'Transfer Amount'],
            ['T1', '2026-04-03', 'HO Treasury', $jobCode, 'Z01', 1000],
            [null, null, null, null, null, 1000],
            ['Site Expenses against Fund'],
            ['Invoice Number', 'Invoice Date', 'Vendor Name', 'Invoice Amount', 'Cheque Number', 'Cheque Date', 'Cheque Amount'],
            ['E1', '2026-04-05', 'Supplier A', 600, 'CHQ100', '2026-04-06', 600],
            [null, null, null, 600, null, null, 600],
            ['Closing Balance : 400.00'],
        ];

        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray($rows, null, 'A1', true);
        $tmp = tempnam(sys_get_temp_dir(), 'inc-cf-');
        try {
            (new Xlsx($book))->save($tmp);

            return UploadedFile::fake()->createWithContent('cf-'.$jobCode.'.xlsx', file_get_contents($tmp));
        } finally {
            $book->disconnectWorksheets();
            @unlink($tmp);
        }
    }

    public function test_incremental_delta_upload_is_idempotent_recalculates_exact_paise_and_resolves_sbu(): void
    {
        app(CashFlowImport::class)->import($this->uploader, $this->baseReportFile('51251', 'Bageshwar Bridge'));

        JobSbuMapping::create([
            'job_code' => '94001',
            'sbu_name' => 'GGM (EAST)/HEAD (SBU-I)',
            'location' => 'Kolkata Site',
            'client_name' => 'Metro Rail',
            'updated_by' => $this->uploader->id,
        ]);

        // 1st delta: adds expense to 51251 + bootstraps mapped brand-new job 94001
        $delta1 = implode("\n", [
            'job_code,section,invoice_number,invoice_date,party_name,invoice_amount,cheque_number,zone_bank_code,cash_date,amount,erp_line_id',
            '51251,expense,E2,2026-05-09,Steel Vendor,250.00,CHQ202,,2026-05-10,250.00,ERP-501',
            '94001,collection,C94-1,2026-05-11,Metro Rail,,,,2026-05-11,3000.00,ERP-941',
        ]);

        $this->actingAs($this->uploader)->post(route('cash-flow.incremental.delta'), [
            'file' => UploadedFile::fake()->createWithContent('delta_day1.csv', $delta1),
        ])->assertRedirect()->assertSessionHas('success')->assertSessionHasNoErrors();

        $r1 = CashFlowReport::where('job_code', '51251')->firstOrFail();
        $this->assertSame('150.00', $r1->reported_closing);
        $this->assertSame(4, $r1->line_count);
        $this->assertSame('2026-05-10', $r1->period_to->toDateString());
        $this->assertCount(2, $r1->months()->orderBy('month')->get());

        $rNew = CashFlowReport::where('job_code', '94001')->firstOrFail();
        $this->assertSame('GGM (EAST)/HEAD (SBU-I)', $rNew->sbu);
        $this->assertSame('3000.00', $rNew->reported_closing);

        // 2nd overlapping 3-day window: repeats ERP-501 + existing E1 (no erp_line_id, caught by fingerprint) + adds new ERP-502
        $delta2 = implode("\n", [
            'job_code,section,invoice_number,invoice_date,party_name,invoice_amount,cheque_number,zone_bank_code,cash_date,amount,erp_line_id',
            '51251,expense,E2,2026-05-09,Steel Vendor,250.00,CHQ202,,2026-05-10,250.00,ERP-501',
            '51251,expense,E1,2026-04-05,Supplier A,600.00,CHQ100,,2026-04-06,600.00,',
            '51251,collection,C2,2026-05-12,Client Corp,,,,2026-05-12,1000.00,ERP-502',
        ]);

        $this->post(route('cash-flow.incremental.delta'), [
            'file' => UploadedFile::fake()->createWithContent('delta_day2.csv', $delta2),
        ])->assertRedirect()->assertSessionHas('success')->assertSessionHasNoErrors();

        $r1->refresh();
        $this->assertSame('1150.00', $r1->reported_closing);
        $this->assertSame(5, $r1->line_count);

        $latestLog = CashFlowDeltaLog::where('source_type', 'delta_file')->latest('id')->firstOrFail();
        $this->assertSame(1, $latestLog->rows_inserted);
        $this->assertSame(2, $latestLog->rows_skipped_duplicate);
        $this->assertSame(1, $latestLog->jobs_updated);
    }

    public function test_priority_tier_classification_exports_high_priority_and_detects_dormant_jobs(): void
    {
        // High job via recent 14d bank payout
        app(CashFlowImport::class)->import($this->uploader, $this->baseReportFile('61001', 'Active Bank Job'));
        $bankFile = BankFile::create([
            'original_filename' => 'payouts.xlsx',
            'stored_path' => 'bank/payouts.xlsx',
            'bank_type' => 'ICICI',
            'source_type' => 'MANUAL',
            'file_hash' => hash('sha256', 'payouts'),
            'received_at' => now(),
            'created_by' => $this->uploader->id,
        ]);
        BankTransaction::create([
            'bank_file_id' => $bankFile->id,
            'row_number' => 1,
            'import_status' => 'OK',
            'job_code' => '61001',
            'amount' => '500.00',
            'debit_account_no' => '000123456789',
            'beneficiary_name' => 'Vendor 61001',
            'bank_status' => 'PAID',
            'liquidation_date' => now()->subDays(2)->toDateString(),
            'transaction_date' => now()->subDays(2)->toDateString(),
            'payment_identity' => hash('sha256', 'payout-61001'),
        ]);

        // Dormant completed job via profile actual_end_date
        app(CashFlowImport::class)->import($this->uploader, $this->baseReportFile('61002', 'Closed Bridge Job'));
        CashFlowJobProfile::create([
            'user_id' => $this->uploader->id,
            'job_code' => '61002',
            'actual_end_date' => '2025-12-31',
            'updated_by' => $this->uploader->id,
        ]);

        // Normal job mapped in SBU awaiting initial feed
        JobSbuMapping::create([
            'job_code' => '61003',
            'sbu_name' => 'SBU-II',
            'updated_by' => $this->uploader->id,
        ]);

        $this->actingAs($this->uploader)
            ->post(route('cash-flow.incremental.recompute'))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('high', CashFlowSyncState::where('job_code', '61001')->firstOrFail()->priority_tier);
        $this->assertSame('dormant', CashFlowSyncState::where('job_code', '61002')->firstOrFail()->priority_tier);
        $this->assertSame('normal', CashFlowSyncState::where('job_code', '61003')->firstOrFail()->priority_tier);

        $this->get(route('cash-flow.incremental.index'))
            ->assertOk()
            ->assertSee('61001')
            ->assertSee('61002');

        $csvResponse = $this->get(route('cash-flow.incremental.priorities', ['tier' => 'high']))->assertOk();
        $content = $csvResponse->streamedContent();
        $this->assertStringContainsString('61001', $content);
        $this->assertStringNotContainsString('61002', $content);
    }

    public function test_inbox_auto_detects_delta_csv_and_command_pulls_oracle_rest_endpoint(): void
    {
        app(CashFlowImport::class)->import($this->uploader, $this->baseReportFile('71001', 'Rest Sync Job'));

        // 1. Watched inbox auto-detects delta CSV cleanly
        $suffix = uniqid('inc-inbox-');
        $inbox = storage_path('app/'.$suffix.'/inbox');
        $processed = storage_path('app/'.$suffix.'/processed');
        $rejected = storage_path('app/'.$suffix.'/rejected');
        mkdir($inbox, 0755, true);

        config()->set('bankfiles.cash_flow.inbox', 'app/'.$suffix.'/inbox');
        config()->set('bankfiles.cash_flow.processed', 'app/'.$suffix.'/processed');
        config()->set('bankfiles.cash_flow.rejected', 'app/'.$suffix.'/rejected');

        $deltaCsv = implode("\n", [
            'job_code,section,invoice_number,invoice_date,party_name,invoice_amount,cheque_number,zone_bank_code,cash_date,amount,erp_line_id',
            '71001,transfer,T71-2,2026-05-02,HO,,,,2026-05-02,150.00,INBOX-71001-1',
        ]);
        file_put_contents($inbox.'/daily_delta.csv', $deltaCsv);

        try {
            $exit = Artisan::call('cash-flow:process-inbox', ['--user' => $this->uploader->email]);
            $this->assertSame(0, $exit);
            $this->assertStringContainsString('1 succeeded, 0 rejected', Artisan::output());
            $this->assertSame('250.00', CashFlowReport::where('job_code', '71001')->firstOrFail()->reported_closing);
            $this->assertNotEmpty(glob($processed.'/*daily_delta.csv'));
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

        // 2. CLI command pulls REST JSON deltas and remains idempotent on re-run
        config()->set('bankfiles.oracle_sync.endpoint', 'https://ebs.example.test/ords/cashflow/deltas');
        config()->set('bankfiles.oracle_sync.token', 'secret-token');

        Http::fake([
            'https://ebs.example.test/*' => Http::response([
                'rows' => [
                    [
                        'job_code' => '71001',
                        'section' => 'collection',
                        'invoice_number' => 'CL-REST-1',
                        'invoice_date' => '2026-05-03',
                        'party_name' => 'Client Corp',
                        'invoice_amount' => '',
                        'cheque_number' => '',
                        'zone_bank_code' => '',
                        'cash_date' => '2026-05-03',
                        'amount' => '500.00',
                        'erp_line_id' => 'ORDS-LINE-1',
                    ],
                ],
            ], 200),
        ]);

        $exitSync = Artisan::call('cash-flow:sync-incremental', [
            '--user' => $this->uploader->email,
            '--skip-inbox' => true,
        ]);
        $this->assertSame(0, $exitSync);
        $this->assertSame('750.00', CashFlowReport::where('job_code', '71001')->firstOrFail()->reported_closing);

        // Repeat pull with exact same ORDS-LINE-1 row must not double-count
        Artisan::call('cash-flow:sync-incremental', [
            '--user' => $this->uploader->email,
            '--skip-inbox' => true,
        ]);
        $this->assertSame('750.00', CashFlowReport::where('job_code', '71001')->firstOrFail()->reported_closing);
    }

    public function test_viewer_cannot_mutate_incremental_sync_and_delta_templates_download(): void
    {
        $this->actingAs($this->uploader)
            ->get(route('cash-flow.template', ['kind' => 'delta', 'format' => 'csv']))
            ->assertOk();
        $this->get(route('cash-flow.template', ['kind' => 'delta', 'format' => 'xlsx']))
            ->assertOk();

        $viewer = User::factory()->create(['role' => 'VIEWER', 'is_active' => true]);
        $this->actingAs($viewer)->get(route('cash-flow.incremental.index'))->assertOk();
        $this->actingAs($viewer)->post(route('cash-flow.incremental.recompute'))->assertForbidden();
        $this->actingAs($viewer)->post(route('cash-flow.incremental.sync-now'))->assertForbidden();
        $this->actingAs($viewer)->post(route('cash-flow.incremental.delta'), [
            'file' => UploadedFile::fake()->createWithContent('delta.csv', "job_code,section,invoice_number,invoice_date,party_name,invoice_amount,cheque_number,zone_bank_code,cash_date,amount\n51251,expense,E1,2026-05-01,Vendor,100,C1,,2026-05-01,100\n"),
        ])->assertForbidden();
    }

    public function test_updates_endpoint_redirects_browser_html_navigation_and_bnr_workbooks_auto_route_across_upload_boxes(): void
    {
        $report = $this->baseReportFile('88001', 'Auto Routed Bridge');

        // Dropping standard BNR report into Consolidated box auto-detects and imports cleanly
        $this->actingAs($this->uploader)
            ->post(route('cash-flow.consolidated'), ['file' => $report])
            ->assertRedirect(route('cash-flow.job', '88001'))
            ->assertSessionHas('success')
            ->assertSessionHasNoErrors();

        $this->assertTrue(CashFlowReport::where('job_code', '88001')->exists());

        // Browser document navigation (Sec-Fetch-Dest: document / navigate) to updates routes redirects cleanly instead of exposing raw JSON
        $this->get(route('cash-flow.updates'), ['Accept' => 'text/html', 'Sec-Fetch-Dest' => 'document', 'Sec-Fetch-Mode' => 'navigate'])
            ->assertRedirect(route('cash-flow.index'));
        $this->get(route('cash-flow.job.updates', '88001'), ['Accept' => 'text/html', 'Sec-Fetch-Dest' => 'document', 'Sec-Fetch-Mode' => 'navigate'])
            ->assertRedirect(route('cash-flow.job', '88001'));

        // Explicit JSON polling still returns live version string cleanly
        $this->getJson(route('cash-flow.updates'))
            ->assertOk()
            ->assertJsonStructure(['version']);
    }

    public function test_background_priority_refresh_avoids_delta_log_spam_and_incremental_filters_work(): void
    {
        app(CashFlowImport::class)->import($this->uploader, $this->baseReportFile('99001', 'Alpha Water', 'SBU-ALPHA'));
        app(CashFlowImport::class)->import($this->uploader, $this->baseReportFile('99002', 'Beta Power', 'SBU-BETA'));

        $sync = app(\App\Modules\JobCashFlow\Services\IncrementalSyncService::class);
        $sync->recomputePriorities($this->uploader, false);
        $this->assertSame(2, CashFlowSyncState::where('user_id', $this->uploader->id)->count());
        $this->assertSame(0, CashFlowDeltaLog::where('source_type', 'priority_scan')->count());

        $this->actingAs($this->uploader)->get(route('cash-flow.incremental.index', ['q' => '99001']))
            ->assertOk()
            ->assertSee('99001')
            ->assertDontSee('99002');

        $badDelta = UploadedFile::fake()->createWithContent('bad.jpg', 'not-csv');
        $this->post(route('cash-flow.incremental.delta'), ['file' => $badDelta])
            ->assertSessionHasErrors('delta_file');
    }

    public function test_mapped_job_first_report(): void
    {
        JobSbuMapping::create(['job_code' => '99001', 'sbu_name' => 'SBU', 'updated_by' => $this->uploader->id]);
        $sync = app(\App\Modules\JobCashFlow\Services\IncrementalSyncService::class);
        $sync->recomputePriorities($this->uploader, false);
        $this->assertSame('awaiting_feed', CashFlowSyncState::sole()->sync_status);
        app(CashFlowImport::class)->import($this->uploader, $this->baseReportFile('99001'));
        $this->assertSame('synced', CashFlowSyncState::sole()->sync_status);
        CashFlowSyncState::sole()->update(['sync_status' => 'awaiting_feed', 'last_synced_at' => null]);
        $sync->recomputePriorities($this->uploader, false);
        $this->assertNotNull(CashFlowSyncState::sole()->last_synced_at);
        $this->assertSame('synced', CashFlowSyncState::sole()->sync_status);
        CashFlowSyncState::sole()->update(['sync_status' => 'failed', 'last_error' => 'feed rejected']);
        $sync->recomputePriorities($this->uploader, false);
        $this->assertSame('failed', CashFlowSyncState::sole()->sync_status);
    }
}
