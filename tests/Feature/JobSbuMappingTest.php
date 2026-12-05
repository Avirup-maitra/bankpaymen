<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\JobCashFlow\Models\JobSbuMapping;
use App\Modules\JobCashFlow\Services\CashFlowImport;
use App\Support\AccessRights;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class JobSbuMappingTest extends TestCase
{
    use RefreshDatabase;

    private User $uploader;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->uploader = User::factory()->create(['role' => 'UPLOADER', 'is_active' => true]);
    }

    private function cashFlowFile(string $jobCode, string $jobName, string $rawSbu): UploadedFile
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
            [$rawSbu, $jobCode, '2026-04-01', 2000, 1000, 600],
            [null, null, null, 2000, 1000, 600],
            [],
            ['BNR Corporate Fund Collection'],
            ['Invoice Number', 'Invoice Date', 'Customer Name', 'Job Code', 'SBU', 'Received Amount'],
            ['C1', '2026-04-02', 'Client', $jobCode, $rawSbu, 2000],
            [null, null, null, null, null, 2000],
            ['Fund Transfer from HO to Zone'],
            ['Invoice Number', 'Invoice Date', 'Vendor Name', 'Job Code', 'Zone Bank Code', 'Transfer Amount'],
            ['T1', '2026-04-03', 'HO', $jobCode, 'Z01', 1000],
            [null, null, null, null, null, 1000],
            ['Site Expenses against Fund'],
            ['Invoice Number', 'Invoice Date', 'Vendor Name', 'Invoice Amount', 'Cheque Number', 'Cheque Date', 'Cheque Amount'],
            ['E1', '2026-04-05', 'Supplier', 600, 'CHQ1', '2026-04-06', 600],
            [null, null, null, 600, null, null, 600],
            ['Closing Balance : 400.00'],
        ];

        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray($rows, null, 'A1', true);
        $tmp = tempnam(sys_get_temp_dir(), 'sbu-cf-');
        try {
            (new Xlsx($book))->save($tmp);

            return UploadedFile::fake()->createWithContent('cf-'.$jobCode.'.xlsx', file_get_contents($tmp));
        } finally {
            $book->disconnectWorksheets();
            @unlink($tmp);
        }
    }

    public function test_job_sbu_excel_upload_single_add_and_management_rollup(): void
    {
        app(CashFlowImport::class)->import($this->uploader, $this->cashFlowFile('51251', 'Bageshwar Pkg 1', 'LEGACY RAW SBU'));
        app(CashFlowImport::class)->import($this->uploader, $this->cashFlowFile('30648', 'Katwa FOB', 'LEGACY RAW SBU 2'));

        // Excel master upload with combined job cell ("51251 & 51252") & duplicate
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray([
            ['JOB', 'SBU', 'LOCATION', 'CLIENT'],
            ['51251 & 51252', 'GGM (NORTH)/HEAD (SBU-X)', 'Uttarakhand', 'Government of Uttarakhand'],
            ['51251', 'GGM (NORTH)/HEAD (SBU-X)', 'Uttarakhand', 'Government of Uttarakhand'],
            ['30648', 'Addl. GM(WORKS) / HEAD (SBU-III)', 'E.Rly/Katwa (SB)', 'Eastern Railway'],
        ], null, 'A1', true);
        $tmp = tempnam(sys_get_temp_dir(), 'sbu-mst-');
        try {
            (new Xlsx($book))->save($tmp);
            $excel = UploadedFile::fake()->createWithContent('JOB_SBU.xlsx', file_get_contents($tmp));
        } finally {
            $book->disconnectWorksheets();
            @unlink($tmp);
        }

        $this->actingAs($this->uploader)->post(route('cash-flow.sbu.import'), ['file' => $excel])
            ->assertRedirect()
            ->assertSessionHas('success')
            ->assertSessionHasNoErrors();

        $this->assertSame(3, JobSbuMapping::count());
        $this->assertSame('GGM (NORTH)/HEAD (SBU-X)', JobSbuMapping::where('job_code', '51251')->firstOrFail()->sbu_name);
        $this->assertSame('GGM (NORTH)/HEAD (SBU-X)', JobSbuMapping::where('job_code', '51252')->firstOrFail()->sbu_name);

        // Manual single job -> SBU add
        $this->post(route('cash-flow.sbu.store'), [
            'job_code' => '71136',
            'sbu_name' => 'GGM(SOUTH) / HEAD (SBU-VIII)',
            'location' => 'Vallur',
            'client_name' => 'NTPC',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(4, JobSbuMapping::count());

        // Management Dashboard groups jobs by authoritative mapped SBU (ignoring legacy raw SBU)
        $overrides = array_fill_keys(AccessRights::keys(), false);
        $overrides['ceo.view'] = true;
        $overrides['data.all'] = true;
        $mgmt = User::factory()->create(['role' => 'VIEWER', 'is_active' => true, 'permission_overrides' => $overrides]);

        $this->actingAs($mgmt)->get(route('ceo.index'))
            ->assertOk()
            ->assertViewHas('brief', function ($b) {
                $sbus = collect($b['sbu_summary'])->pluck('sbu')->all();

                return in_array('GGM (NORTH)/HEAD (SBU-X)', $sbus, true)
                    && in_array('Addl. GM(WORKS) / HEAD (SBU-III)', $sbus, true)
                    && ! in_array('LEGACY RAW SBU', $sbus, true);
            });

        $this->get(route('ceo.job', '30648'))
            ->assertOk()
            ->assertSee('Addl. GM(WORKS) / HEAD (SBU-III)')
            ->assertSee('Eastern Railway')
            ->assertSee('E.Rly/Katwa (SB)');

        // Cash flow search finds job by mapped SBU / client
        $this->actingAs($this->uploader)->get(route('cash-flow.search', ['q' => 'Eastern Railway']))
            ->assertOk()
            ->assertJsonCount(1, 'jobs')
            ->assertJsonPath('jobs.0.job_code', '30648')
            ->assertJsonPath('jobs.0.sbu', 'Addl. GM(WORKS) / HEAD (SBU-III)');
    }

    public function test_conflicting_sbu_in_same_file_fails_atomically_and_viewer_cannot_modify_sbu(): void
    {
        $badCsv = UploadedFile::fake()->createWithContent('bad_sbu.csv', "JOB,SBU,LOCATION,CLIENT\n30648,SBU-A,Loc1,C1\n30648,SBU-B,Loc1,C1\n");
        $this->actingAs($this->uploader)->post(route('cash-flow.sbu.import'), ['file' => $badCsv])
            ->assertSessionHasErrors('sbu_file');
        $this->assertSame(0, JobSbuMapping::count());

        $viewer = User::factory()->create(['role' => 'VIEWER', 'is_active' => true]);
        $this->actingAs($viewer)->get(route('cash-flow.sbu.index'))->assertOk();
        $this->post(route('cash-flow.sbu.store'), ['job_code' => '30648', 'sbu_name' => 'SBU-A'])->assertForbidden();
        $this->post(route('cash-flow.sbu.import'), ['file' => $badCsv])->assertForbidden();
    }
}
