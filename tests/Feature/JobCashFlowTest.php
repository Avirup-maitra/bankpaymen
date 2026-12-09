<?php

namespace Tests\Feature;

use App\Models\BankTransaction;
use App\Models\User;
use App\Modules\JobCashFlow\Models\CashFlowLine;
use App\Modules\JobCashFlow\Models\CashFlowReport;
use App\Modules\JobCashFlow\Services\CashFlowAnalytics;
use App\Modules\JobCashFlow\Services\CashFlowImport;
use App\Modules\JobCashFlow\Services\CashFlowParser;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class JobCashFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->owner = User::factory()->create(['role' => 'UPLOADER', 'is_active' => true]);
    }

    private function rows(): array
    {
        return [
            ['BNR Cash Flow Report'], ['From Date: 01-APR-22'], ['To Date: 31-MAR-23'], ['Job Code: 71001-Example Project'], ['Opening Balance: 100.00'], [],
            ['Summary of Cash Flow Report'], ['SBU', 'JOB CODE', 'Period', 'Amount Received from HO', 'Fund Transfer from HO to Zone', 'Site Expense'],
            ['Example SBU', 71001, '2022-04-01', 1000, 600, 300], ['Example SBU', 71001, '2023-04-01', 0, 0, 200], [null, null, null, 1000, 600, 500], [],
            ['BNR Corporate Fund Collection'], ['Invoice Number', 'Invoice Date', 'Customer Name', 'Job Code', 'SBU', 'Received Amount'],
            ['COL001', '2022-04-02', 'Example Customer', 71001, 'Example SBU', 1000], [null, null, null, null, null, 1000],
            ['Fund Transfer from HO to Zone'], ['Invoice Number', 'Invoice Date', 'Vendor Name', 'Job Code', 'Zone Bank Code', 'Transfer Amount'],
            ['TR001', '2022-04-03', 'Example HO', 71001, '003', 600], [null, null, null, null, null, 600],
            ['Site Expenses against Fund'], ['Invoice Number', 'Invoice Date', 'Vendor Name', 'Invoice Amount', 'Cheque Number', 'Cheque Date', 'Cheque Amount'],
            ['EX001', '2022-04-04', 'Supplier A', 600, '00001', '2022-04-04', 400],
            [null, null, null, null, '00002', '2023-04-05', 200],
            ['EX002', '2022-04-06', 'Supplier B', -100, '00003', '2022-04-06', -100],
            [null, null, null, 500, null, null, 500], ['Closing Balance : 0.00'],
        ];
    }

    private function anchors(): array
    {
        return [24 => [0 => 23, 1 => 23, 2 => 23, 3 => 23]];
    }

    private function file(?array $rows = null, bool $merge = true): UploadedFile
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->fromArray($rows ?? $this->rows(), null, 'A1', true);
        if ($merge) {
            foreach (['A', 'B', 'C', 'D'] as $col) {
                $sheet->mergeCells($col.'23:'.$col.'24');
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'cash-flow-test-');
        try {
            (new Xlsx($book))->save($path);

            return UploadedFile::fake()->createWithContent('cash-flow.xlsx', file_get_contents($path));
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }

    private function report(): CashFlowReport
    {
        return app(CashFlowImport::class)->import($this->owner, $this->file());
    }

    public function test_merged_invoice_amount_is_counted_once_and_cash_dates_drive_months(): void
    {
        $parsed = app(CashFlowParser::class)->parse($this->file());
        $this->assertCount(5, $parsed['lines']);
        $this->assertCount(2, $parsed['months']);
        $this->assertSame('600.00', $parsed['lines'][2]['invoice_amount']);
        $this->assertNull($parsed['lines'][3]['invoice_amount']);
        $this->assertSame(23, $parsed['lines'][3]['invoice_source_row']);
        $this->assertSame('EX001', $parsed['lines'][3]['invoice_number']);
        $this->assertSame('00002', $parsed['lines'][3]['cheque_number']);
        $this->assertSame('2023-04-05', $parsed['activity_to']);
        $this->assertEmpty(array_filter($parsed['controls'], fn ($c) => ! $c['passed']));
        $this->assertSame('needs_review', $parsed['status']);
        $this->assertSame(1, $parsed['warnings'][0]['count']);
    }

    public function test_missing_invoice_cells_are_not_blindly_filled_down(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Row 24');
        app(CashFlowParser::class)->parse($this->file(null, false));
    }

    public function test_inconsistent_merged_fields_are_rejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Merged invoice fields');
        app(CashFlowParser::class)->parseRows($this->rows(), [24 => [0 => 23, 1 => 23, 2 => 23]]);
    }

    public function test_invalid_amount_formula_and_wrong_job_fail_without_partial_import(): void
    {
        foreach ([[22, 6, '12.345'], [22, 6, '=SUM(G1:G2)'], [14, 3, '99999'], [8, 3, null], [8, 6, 123], [22, 6, true]] as [$r,$c,$value]) {
            $rows = $this->rows();
            $rows[$r][$c] = $value;
            try {
                app(CashFlowImport::class)->import($this->owner, $this->file($rows));
                $this->fail('Invalid report must fail.');
            } catch (\RuntimeException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
            $this->assertSame(0, CashFlowReport::count());
            $this->assertSame(0, CashFlowLine::count());
        }
        $this->assertEmpty(Storage::disk('local')->allFiles());
    }

    public function test_bad_totals_are_preserved_and_flagged_not_silently_corrected(): void
    {
        $rows = $this->rows();
        $rows[15][5] = 999;
        $rows[8][5] = 301;
        $rows[26][0] = 'Closing Balance : 1.00';
        $data = app(CashFlowParser::class)->parseRows($rows, $this->anchors());
        $this->assertSame('needs_review', $data['status']);
        $failed = array_values(array_filter($data['controls'], fn ($c) => ! $c['passed']));
        $this->assertCount(4, $failed);
        $this->assertSame('999.00', $failed[0]['reported']);
        $this->assertSame('1000.00', $failed[0]['calculated']);
        $this->assertSame('1.00', $data['reported_closing']);
    }

    public function test_duplicate_summary_period_and_missing_section_fail(): void
    {
        $rows = $this->rows();
        $rows[9][2] = '2022-04-01';
        try {
            app(CashFlowParser::class)->parseRows($rows, $this->anchors());
            $this->fail('Duplicate month accepted');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Duplicate monthly', $e->getMessage());
        }
        $rows = $this->rows();
        $rows[16] = [];
        $this->expectException(\RuntimeException::class);
        app(CashFlowParser::class)->parseRows($rows, $this->anchors());
    }

    public function test_exact_duplicate_upload_reuses_report_and_does_not_touch_payments(): void
    {
        $file = $this->file();
        $count = BankTransaction::count();
        $one = app(CashFlowImport::class)->import($this->owner, $file);
        $two = app(CashFlowImport::class)->import($this->owner, $file);
        $this->assertSame($one->id, $two->id);
        $this->assertSame(1, CashFlowReport::count());
        $this->assertSame(5, CashFlowLine::count());
        $this->assertSame($count, BankTransaction::count());
        Storage::disk('local')->assertExists($one->stored_path);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'cash_flow_imported')->count());
    }

    public function test_analytics_reconciles_signed_totals_and_filter_carries_opening_balance(): void
    {
        $report = $this->report();
        $service = app(CashFlowAnalytics::class);
        $all = $service->build($report, '2022-04-01', '2023-04-05');
        $this->assertSame(['collections' => '1000.00', 'transfers' => '600.00', 'expenses' => '500.00', 'positive_expenses' => '600.00', 'negative_expenses' => '-100.00'], $all['totals']);
        $this->assertSame('0.00', $all['closing']);
        $this->assertSame(2, $all['invoice_groups']);
        $this->assertSame(2, array_sum($all['lag']));
        $this->assertSame('300.00', $all['months'][0]['expenses']);
        $this->assertSame('0.00', $all['months'][1]['expenses']);
        $this->assertSame(0, $all['months'][1]['entries']);
        $selected = $service->build($report, '2023-04-05', '2023-04-05');
        $this->assertSame('200.00', $selected['opening']);
        $this->assertSame('0.00', $selected['closing']);
        $this->assertSame('200.00', $selected['totals']['expenses']);
        $this->assertSame(1, $selected['invoice_groups']);
        $this->assertSame('200.00', $selected['vendors'][0]['positive']);
    }

    public function test_monthly_chart_cutoffs_follow_partial_windows_and_carry_earlier_activity(): void
    {
        $report = $this->report();
        $data = app(CashFlowAnalytics::class)->build($report, '2022-04-05', '2023-04-05');
        $this->assertSame('100.00', $data['opening']);
        $this->assertSame('0.00', $data['closing']);
        $this->assertSame('2022-04-05', $data['months'][0]['from']);
        $this->assertSame('2022-04-30', $data['months'][0]['to']);
        $this->assertTrue($data['months'][0]['partial']);
        $this->assertSame('2022-05-01', $data['months'][1]['from']);
        $this->assertSame('2022-05-31', $data['months'][1]['to']);
        $this->assertFalse($data['months'][1]['partial']);
        $this->assertSame('200.00', $data['months'][1]['closing']);
        $last = $data['months'][array_key_last($data['months'])];
        $this->assertSame('2023-04-01', $last['from']);
        $this->assertSame('2023-04-05', $last['to']);
        $this->assertTrue($last['partial']);
        $this->assertSame('0.00', $last['closing']);
        $empty = app(CashFlowAnalytics::class)->build($report, '2022-05-10', '2022-05-10');
        $this->assertSame('2022-05-10', $empty['months'][0]['from']);
        $this->assertSame('2022-05-10', $empty['months'][0]['to']);
        $this->assertSame(0, $empty['months'][0]['entries']);
        $this->assertSame('200.00', $empty['opening']);
        $this->assertSame('200.00', $empty['closing']);
        $this->actingAs($this->owner)->get(route('cash-flow.show', [$report, 'date_from' => '2022-04-05', 'date_to' => '2023-04-05']))
            ->assertOk()->assertSee('01 Apr 2023 – 05 Apr 2023')->assertDontSee('Calculated month-end report balance');
    }

    public function test_menu_actions_and_owner_scope_are_enforced_on_direct_urls(): void
    {
        $report = $this->report();
        $other = User::factory()->create(['role' => 'UPLOADER', 'is_active' => true]);
        foreach (['cash-flow.show', 'cash-flow.export', 'cash-flow.download'] as $route) {
            $this->actingAs($other)->get(route($route, $report))->assertForbidden();
        }
        $this->actingAs($other)->get(route('cash-flow.index'))->assertOk()->assertDontSee('Example Project');
        $this->owner->forceFill(['permission_overrides' => ['cash-flow.view' => false]])->save();
        $this->actingAs($this->owner)->get(route('cash-flow.index'))->assertForbidden();
        $this->post(route('cash-flow.store'), ['file' => $this->file()])->assertForbidden();
    }

    public function test_viewer_cannot_import_or_download_private_source_without_grants(): void
    {
        $viewer = User::factory()->create(['role' => 'VIEWER', 'is_active' => true]);
        $report = $this->report();
        $this->actingAs($viewer)->post(route('cash-flow.store'), ['file' => $this->file()])->assertForbidden();
        $viewer->forceFill(['permission_overrides' => ['data.all' => true]])->save();
        $this->actingAs($viewer)->get(route('cash-flow.show', $report))->assertOk()->assertDontSee('Original workbook');
        $this->get(route('cash-flow.download', $report))->assertForbidden();
        $this->get(route('cash-flow.export', $report))->assertOk();
    }

    public function test_filtered_export_keeps_source_rows_signs_and_safe_text(): void
    {
        $report = $this->report();
        $report->lines()->where('invoice_number', 'EX002')->update(['party_name' => '=TEST(1)']);
        $csv = $this->actingAs($this->owner)->get(route('cash-flow.export', [$report, 'kind' => 'expense', 'sign' => 'negative']))->assertOk()->streamedContent();
        $this->assertStringContainsString('EX002', $csv);
        $this->assertStringNotContainsString('EX001', $csv);
        $this->assertStringContainsString("'=TEST(1)", $csv);
        $this->assertStringContainsString('-100.00', $csv);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'cash_flow_exported')->count());
    }

    public function test_chart_payload_and_table_share_date_scope_and_bad_filters_are_rejected(): void
    {
        $report = $this->report();
        $this->actingAs($this->owner)->get(route('cash-flow.show', [$report, 'date_from' => '2023-04-05', 'date_to' => '2023-04-05']))
            ->assertOk()->assertViewHas('data', fn ($d) => $d['totals']['expenses'] === '200.00' && $d['opening'] === '200.00')
            ->assertViewHas('entries', fn ($e) => $e->total() === 1);
        $this->get(route('cash-flow.show', [$report, 'date_from' => '2023-03-01', 'date_to' => '2022-04-01']))->assertSessionHasErrors('date_to');
        $this->get(route('cash-flow.show', [$report, 'date_from' => '2000-01-01']))->assertSessionHasErrors('date_from');
        $this->get(route('cash-flow.show', [$report, 'sort' => 'bad-column']))->assertSessionHasErrors('sort');
        $this->get(route('cash-flow.show', [$report, 'sort' => '', 'direction' => '']))->assertOk();
    }

    public function test_same_period_reports_remain_independent_snapshots(): void
    {
        $first = $this->report();
        $rows = $this->rows();
        $rows[22][2] = 'Supplier changed';
        $second = app(CashFlowImport::class)->import($this->owner, $this->file($rows));
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(2, CashFlowReport::count());
        $data = app(CashFlowAnalytics::class)->build($second, '2022-04-01', '2023-04-05');
        $this->assertSame('1000.00', $data['totals']['collections']);
        $this->actingAs($this->owner)->get(route('cash-flow.show', $second))->assertOk()->assertSee('other report snapshot');
    }

    public function test_import_chunks_preserve_exact_paise_and_do_not_add_floats(): void
    {
        $rows = $this->rows();
        $rows[8][5] = '6.01';
        $rows[9][5] = 0;
        $rows[10][5] = '6.01';
        $rows = array_slice($rows, 0, 22);
        for ($i = 0; $i < 601; $i++) {
            $rows[] = ['BULK-'.$i, '2022-04-04', 'Supplier A', '0.01', 'C'.$i, '2022-04-04', '0.01'];
        }
        $rows[] = [null, null, null, '6.01', null, null, '6.01'];
        $rows[] = ['Closing Balance : 493.99'];
        $report = app(CashFlowImport::class)->import($this->owner, $this->file($rows, false));
        $this->assertSame(603, $report->lines()->count());
        $this->assertEmpty(array_filter($report->controls, fn ($c) => ! $c['passed']));
        $data = app(CashFlowAnalytics::class)->build($report, '2022-04-01', '2023-04-05');
        $this->assertSame('6.01', $data['totals']['expenses']);
        $this->assertSame('493.99', $data['closing']);
        $this->assertSame(601, $data['invoice_groups']);
    }

    private function jobFile(string $code, string $name, int $yearShift = 0, string $revision = ''): UploadedFile
    {
        $rows = $this->rows();
        $rows[1][0] = 'From Date: 01-APR-'.(22 + $yearShift);
        $rows[2][0] = 'To Date: 31-MAR-'.(23 + $yearShift);
        $rows[3][0] = 'Job Code: '.$code.'-'.$name;
        foreach ([8, 9] as $row) {
            $rows[$row][1] = $code;
        }
        foreach ([14, 18] as $row) {
            $rows[$row][3] = $code;
        }
        foreach ($rows as &$row) {
            foreach ($row as &$value) {
                if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
                    $value = CarbonImmutable::parse($value)->addYears($yearShift)->toDateString();
                }
            }
            unset($value);
        }
        unset($row);
        $rows[22][2] = $name.' Supplier '.$revision;

        return $this->file($rows);
    }

    public function test_each_job_has_an_independent_dashboard_and_merges_multi_period_uploads(): void
    {
        $import = app(CashFlowImport::class);
        $old = $import->import($this->owner, $this->jobFile('71001', 'First Job'));
        $otherJob = $import->import($this->owner, $this->jobFile('72002', 'Second Job'));
        $new = $import->import($this->owner, $this->jobFile('71001', 'First Job', 1));
        $lateOld = $import->import($this->owner, $this->jobFile('71001', 'First Job', 0, 'late old period'));
        $this->actingAs($this->owner)->get(route('cash-flow.job', '71001'))->assertOk()
            ->assertViewHas('report', fn ($r) => $r->is_consolidated === true && $r->period_from->toDateString() === '2022-04-01' && $r->period_to->toDateString() === '2024-03-31')
            ->assertViewHas('jobReports', fn ($r) => $r->total() === 3)
            ->assertViewHas('data', fn ($d) => $d['totals']['collections'] === '2000.00' && $d['totals']['transfers'] === '1200.00')
            ->assertSee('First Job')->assertDontSee('Second Job');
        $revision = $import->import($this->owner, $this->jobFile('71001', 'First Job', 1, 'corrected'));
        $this->get(route('cash-flow.index'))->assertOk()->assertViewHas('jobs', fn ($jobs) => $jobs->total() === 2 && $jobs->where('job_code', '71001')->first()?->is_consolidated === true && $jobs->where('job_code', '72002')->first()?->id === $otherJob->id);
        $this->get(route('cash-flow.job', '71001'))->assertOk()
            ->assertViewHas('report', fn ($r) => $r->is_consolidated === true && str_contains($r->original_filename, 'Combined Timeline'))
            ->assertViewHas('jobReports', fn ($history) => $history->total() === 4);
        $this->get(route('cash-flow.job', '72002'))->assertOk()
            ->assertViewHas('report', fn ($r) => $r->id === $otherJob->id)
            ->assertViewHas('data', fn ($d) => $d['counts']['expense'] === 3);
        foreach ([$old, $lateOld, $new, $revision] as $snapshot) {
            $this->get(route('cash-flow.show', $snapshot))->assertOk()
                ->assertViewHas('report', fn ($r) => $r->id === $snapshot->id);
        }
    }

    public function test_job_upload_rejects_a_different_job_before_saving_and_also_on_duplicate_files(): void
    {
        $first = $this->report();
        $wrong = $this->jobFile('72002', 'Other Job');
        $this->actingAs($this->owner)->from(route('cash-flow.job', $first->job_code))
            ->post(route('cash-flow.job.store', $first->job_code), ['file' => $wrong])
            ->assertSessionHasErrors('file');
        $this->assertSame(1, CashFlowReport::count());
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $other = app(CashFlowImport::class)->import($this->owner, $wrong);
        $this->post(route('cash-flow.job.store', $first->job_code), ['file' => $wrong])
            ->assertSessionHasErrors('file');
        $this->assertSame(2, CashFlowReport::count());
        $this->assertCount(2, Storage::disk('local')->allFiles());
        $this->assertSame('72002', $other->job_code);
    }

    public function test_upload_creates_a_job_and_merges_late_older_period_while_preserving_history(): void
    {
        $this->actingAs($this->owner)->post(route('cash-flow.store'), ['file' => $this->jobFile('00999', 'New Job', 1)])
            ->assertRedirect(route('cash-flow.job', '00999'));
        $oldFile = $this->jobFile('00999', 'New Job');
        $this->post(route('cash-flow.job.store', '00999'), ['file' => $oldFile])
            ->assertRedirect(route('cash-flow.job', '00999'))->assertSessionHas('uploaded_cash_flow_report');
        $this->get(route('cash-flow.job', '00999'))->assertOk()->assertSee('Uploaded report merged into the combined timeline')
            ->assertViewHas('report', fn ($r) => $r->is_consolidated === true && $r->period_from->toDateString() === '2022-04-01' && $r->period_to->toDateString() === '2024-03-31')
            ->assertViewHas('jobReports', fn ($history) => $history->total() === 2);
        $this->post(route('cash-flow.job.store', '00999'), ['file' => $oldFile])
            ->assertRedirect(route('cash-flow.job', '00999'));
        $this->assertSame(2, CashFlowReport::snapshots()->count());
    }

    public function test_overlapping_multi_year_periods_deduplicate_clashing_rows_and_preserve_exact_opening(): void
    {
        $makeWorkbook = function (string $from, string $to, string $opening, array $collections, array $expenses, string $closing) {
            $rows = [
                ['BNR Cash Flow Report'],
                ['From Date: '.$from],
                ['To Date: '.$to],
                ['Job Code: 75001-Multi Period Highway'],
                ['Opening Balance: '.$opening],
                [],
                ['Summary of Cash Flow Report'],
                ['SBU', 'JOB CODE', 'Period', 'Amount Received from HO', 'Fund Transfer from HO to Zone', 'Site Expense'],
                ['Bridge SBU', '75001', '2023-04-01', 1000, 0, 400],
                [null, null, null, 1000, 0, 400],
                [],
                ['BNR Corporate Fund Collection'],
                ['Invoice Number', 'Invoice Date', 'Customer Name', 'Job Code', 'SBU', 'Received Amount'],
            ];
            $cSum = 0;
            foreach ($collections as $c) {
                $rows[] = [$c[0], $c[1], $c[2], '75001', 'Bridge SBU', $c[3]];
                $cSum += $c[3];
            }
            $rows[] = [null, null, null, null, null, $cSum];
            $rows[] = ['Fund Transfer from HO to Zone'];
            $rows[] = ['Invoice Number', 'Invoice Date', 'Vendor Name', 'Job Code', 'Zone Bank Code', 'Transfer Amount'];
            $rows[] = [null, null, null, null, null, 0];
            $rows[] = ['Site Expenses against Fund'];
            $rows[] = ['Invoice Number', 'Invoice Date', 'Vendor Name', 'Invoice Amount', 'Cheque Number', 'Cheque Date', 'Cheque Amount'];
            $eSum = 0;
            foreach ($expenses as $e) {
                $rows[] = [$e[0], $e[1], $e[2], $e[3], $e[4], $e[5], $e[6]];
                $eSum += $e[6];
            }
            $rows[] = [null, null, null, $eSum, null, null, $eSum];
            $rows[] = ['Closing Balance : '.$closing];

            return $this->file($rows, false);
        };

        // Upload Apr-23..Mar-26 FIRST (overlaps Apr-23..Mar-25)
        $r2326 = $makeWorkbook(
            '01-APR-23', '31-MAR-26', '600.00',
            [
                ['C-2024', '2024-05-10', 'NHAI', 2000],
                ['C-2025', '2025-11-15', 'NHAI', 3000],
            ],
            [
                ['E-2024', '2024-06-01', 'Cement Ltd', 500, 'CHQ-24', '2024-06-02', 500],
                ['E-2025', '2025-12-01', 'Steel Ltd', 1200, 'CHQ-25', '2025-12-03', 1200],
            ],
            '3900.00'
        );

        // Upload Apr-22..Mar-25 SECOND (has opening 0.00, 2022 row, plus OVERLAPPING 2024 rows)
        $r2225 = $makeWorkbook(
            '01-APR-22', '31-MAR-25', '0.00',
            [
                ['C-2022', '2022-08-10', 'NHAI', 1000],
                ['C-2024', '2024-05-10', 'NHAI', 2000],
            ],
            [
                ['E-2022', '2022-09-01', 'Aggregate Co', 400, 'CHQ-22', '2022-09-02', 400],
                ['E-2024', '2024-06-01', 'Cement Ltd', 500, 'CHQ-24', '2024-06-02', 500],
            ],
            '2100.00'
        );

        $importer = app(CashFlowImport::class);
        $importer->import($this->owner, $r2326);
        $importer->import($this->owner, $r2225);

        $active = CashFlowReport::currentJobs($this->owner)->where('job_code', '75001')->firstOrFail();
        $this->assertTrue($active->is_consolidated);
        $this->assertSame('2022-04-01', $active->period_from->toDateString());
        $this->assertSame('2026-03-31', $active->period_to->toDateString());
        $this->assertSame('0.00', (string) $active->opening_balance);
        // Unique rows: 3 collections (C-2022, C-2024, C-2025) + 3 expenses (E-2022, E-2024, E-2025) = 6 lines (zero duplicates!)
        $this->assertSame(6, $active->line_count);
        $this->assertSame(6, $active->lines()->count());
        // Net = 0 + (1000 + 2000 + 3000) - (400 + 500 + 1200) = 3900.00!
        $this->assertSame('3900.00', (string) $active->reported_closing);
        $this->assertSame('3900.00', $active->calculated_closing);
    }

    public function test_job_heads_history_and_update_versions_respect_owner_scope(): void
    {
        $mine = $this->report();
        $other = User::factory()->create(['role' => 'UPLOADER', 'is_active' => true]);
        $hidden = app(CashFlowImport::class)->import($other, $this->jobFile('71001', 'Hidden revision', 1));
        $hiddenJob = app(CashFlowImport::class)->import($other, $this->jobFile('99999', 'Hidden Job'));
        $this->actingAs($this->owner)->get(route('cash-flow.index'))->assertOk()
            ->assertViewHas('jobs', fn ($jobs) => $jobs->pluck('id')->all() === [$mine->id])->assertDontSee('Hidden');
        $this->get(route('cash-flow.job', '71001'))->assertOk()
            ->assertViewHas('report', fn ($r) => $r->id === $mine->id)
            ->assertViewHas('jobReports', fn ($r) => $r->total() === 1);
        $this->get(route('cash-flow.updates'))->assertOk()->assertExactJson(['version' => '1:'.$mine->id]);
        $this->get(route('cash-flow.job.updates', '71001'))->assertOk()->assertExactJson(['version' => '1:'.$mine->id]);
        $this->get(route('cash-flow.job', '99999'))->assertNotFound();
        $this->get(route('cash-flow.job.updates', '99999'))->assertNotFound();
        $this->post(route('cash-flow.job.store', '99999'), ['file' => $this->jobFile('99999', 'Hidden Job')])->assertNotFound();
        $this->owner->forceFill(['permission_overrides' => ['data.all' => true]])->save();
        $this->get(route('cash-flow.index'))->assertOk()
            ->assertViewHas('jobs', fn ($jobs) => $jobs->pluck('id')->all() === [$hidden->id, $hiddenJob->id]);
        $this->get(route('cash-flow.job', '71001'))->assertOk()->assertViewHas('report', fn ($r) => $r->id === $hidden->id);
    }

    public function test_job_refresh_versions_change_only_for_visible_relevant_uploads(): void
    {
        $one = $this->report();
        $this->actingAs($this->owner)->get(route('cash-flow.job.updates', $one->job_code))
            ->assertExactJson(['version' => '1:'.$one->id]);
        $two = app(CashFlowImport::class)->import($this->owner, $this->jobFile('72002', 'Second Job'));
        $this->get(route('cash-flow.updates'))->assertExactJson(['version' => '2:'.$two->id]);
        $this->get(route('cash-flow.job.updates', $one->job_code))->assertExactJson(['version' => '1:'.$one->id]);
        $three = app(CashFlowImport::class)->import($this->owner, $this->jobFile('71001', 'Example Project', 0, 'revision'));
        $this->get(route('cash-flow.job.updates', $one->job_code))->assertExactJson(['version' => '2:'.$three->id]);
    }

    public function test_job_overview_search_and_calculated_balance_do_not_use_an_incorrect_reported_closing(): void
    {
        $rows = $this->rows();
        $rows[26][0] = 'Closing Balance : 999.00';
        $report = app(CashFlowImport::class)->import($this->owner, $this->file($rows));
        $this->assertSame('0.00', $report->calculated_closing);
        $this->actingAs($this->owner)->get(route('cash-flow.index', ['q' => 'Example']))->assertOk()
            ->assertViewHas('jobs', fn ($jobs) => $jobs->total() === 1)->assertSee('data-money="0.00"', false);
        $this->get(route('cash-flow.index', ['q' => '%']))->assertOk()
            ->assertViewHas('jobs', fn ($jobs) => $jobs->total() === 0);
    }

    public function test_job_routes_enforce_menu_and_import_rights(): void
    {
        $report = $this->report();
        $viewer = User::factory()->create(['role' => 'VIEWER', 'is_active' => true, 'permission_overrides' => ['data.all' => true]]);
        $this->actingAs($viewer)->get(route('cash-flow.job', $report->job_code))->assertOk()->assertDontSee('Upload and refresh job');
        $this->post(route('cash-flow.job.store', $report->job_code), ['file' => $this->file()])->assertForbidden();
        $viewer->forceFill(['permission_overrides' => ['cash-flow.view' => false, 'data.all' => true]])->save();
        foreach (['cash-flow.job', 'cash-flow.job.updates'] as $route) {
            $this->get(route($route, $report->job_code))->assertForbidden();
        }
        $this->get(route('cash-flow.updates'))->assertForbidden();
    }

    public function test_analytics_computes_receiving_payables_settlement_and_customer_zone_breakdowns(): void
    {
        $report = $this->report();
        $data = app(CashFlowAnalytics::class)->build($report, '2022-04-01', '2023-04-05');

        $this->assertSame('1000.00', $data['receiving']['collections']);
        $this->assertSame('600.00', $data['receiving']['transfers']);
        $this->assertSame('400.00', $data['receiving']['retained_at_ho']);
        $this->assertSame(60.0, $data['receiving']['transfer_coverage_pct']);
        $this->assertSame('Example Customer', $data['receiving']['customers'][0]['name']);
        $this->assertSame('003', $data['receiving']['zones'][0]['zone_bank_code']);

        $this->assertSame('600.00', $data['payables']['invoiced_gross']);
        $this->assertSame('-100.00', $data['payables']['invoiced_credits']);
        $this->assertSame('500.00', $data['payables']['invoiced_net']);
        $this->assertSame('600.00', $data['payables']['paid_positive']);
        $this->assertSame('-100.00', $data['payables']['paid_adjustments']);
        $this->assertSame('500.00', $data['payables']['paid_net']);
        $this->assertSame(2, $data['payables']['settlement']['matched_count']);
        $this->assertSame(1, $data['payables']['settlement']['multi_cheque_count']);
        $this->assertSame(0, $data['payables']['settlement']['underpaid_count']);
    }

    public function test_search_bar_reflects_job_receiving_payables_and_graphs_while_respecting_scope(): void
    {
        $import = app(CashFlowImport::class);
        $first = $import->import($this->owner, $this->jobFile('71001', 'IOCL Vallur'));
        $second = $import->import($this->owner, $this->jobFile('72002', 'CPCL Manali'));

        $other = User::factory()->create(['role' => 'UPLOADER', 'is_active' => true]);
        $import->import($other, $this->jobFile('99999', 'Private Other Job'));

        $this->actingAs($this->owner)->get(route('cash-flow.index'))
            ->assertOk()
            ->assertViewHas('portfolioData', fn ($p) => $p !== null && $p['job_count'] === 2 && $p['totals']['collections'] === '2000.00')
            ->assertSee('cf-portfolio-rp')
            ->assertDontSee('Private Other Job');

        $this->get(route('cash-flow.index', ['q' => 'Vallur']))
            ->assertOk()
            ->assertViewHas('selectedReport', fn ($r) => $r !== null && $r->id === $first->id)
            ->assertViewHas('selectedData', fn ($d) => $d['receiving']['collections'] === '1000.00' && $d['payables']['invoiced_net'] === '500.00')
            ->assertSee('cf-rp-status')
            ->assertSee('job-cash-flow-data');

        $this->get(route('cash-flow.search', ['q' => '72002']))
            ->assertOk()
            ->assertJsonCount(1, 'jobs')
            ->assertJsonPath('jobs.0.job_code', '72002')
            ->assertJsonPath('jobs.0.collections', '1000.00')
            ->assertJsonPath('jobs.0.positive_expenses', '600.00');

        $this->get(route('cash-flow.search', ['q' => 'Private']))
            ->assertOk()
            ->assertJsonCount(0, 'jobs');

        $this->owner->forceFill(['permission_overrides' => ['cash-flow.view' => false]])->save();
        $this->get(route('cash-flow.search', ['q' => '71001']))->assertForbidden();
    }

    public function test_executive_profile_computes_profit_loss_overrun_completion_forecast_and_recovery(): void
    {
        $report = $this->report();
        $viewer = User::factory()->create(['role' => 'VIEWER', 'is_active' => true, 'permission_overrides' => ['data.all' => true]]);
        $this->actingAs($viewer)->post(route('cash-flow.job.profile', '71001'), ['contract_value' => 1500])->assertForbidden();

        $other = User::factory()->create(['role' => 'UPLOADER', 'is_active' => true]);
        $this->actingAs($other)->post(route('cash-flow.job.profile', '71001'), ['contract_value' => 1500])->assertNotFound();

        $this->actingAs($this->owner)->post(route('cash-flow.job.profile', '71001'), [
            'contract_value' => '1500.00',
            'budgeted_cost' => '800.00',
            'planned_start_date' => '2022-04-01',
            'planned_end_date' => '2023-03-31',
            'progress_percent' => '50.00',
            'recoverable_claims' => '150.00',
            'notes' => 'Pending client variation approval',
        ])->assertRedirect();

        // Actual invoiced net = 500.00 at 50% progress => EAC = 1000.00 => extra cost overrun = 200.00, profit = 500.00
        // Remaining contract receivable = 1500 - 1000 = 500.00 + 150.00 claims = 650.00 total recoverable
        // Activity to = 2023-04-05 (369 days after 2022-04-01) at 50% => 738 total days => 2024-04-08 (> 2023-03-31 planned end)
        $this->get(route('cash-flow.job', '71001'))
            ->assertOk()
            ->assertViewHas('data', function ($d) {
                $ex = $d['executive'];

                return $ex['configured'] === true
                    && $ex['eac'] === '1000.00'
                    && $ex['projected_extra_cost'] === '200.00'
                    && $ex['projected_pnl'] === '500.00'
                    && $ex['pnl_label'] === 'Running in Profit'
                    && $ex['remaining_receivable'] === '500.00'
                    && $ex['total_recoverable'] === '650.00'
                    && $ex['schedule_variance_days'] > 0;
            })
            ->assertSee('Running in Profit')
            ->assertSee('cf-exec-pnl')
            ->assertSee('cf-exec-recovery');

        $this->get(route('cash-flow.index', ['job' => '71001']))
            ->assertOk()
            ->assertSee('Running in Profit')
            ->assertSee('cf-exec-pnl');
    }

    public function test_parser_handles_richtext_hyphen_job_codes_total_footer_styled_cols_and_form_validation(): void
    {
        $rows = $this->rows();
        $rows[3][0] = 'Job Code: JOB-001 - Hyphen RichText Project';
        $rows[8][1] = 'JOB-001';
        $rows[9][1] = 'JOB-001';
        $rows[14][3] = 'JOB-001';
        $rows[18][3] = 'JOB-001';
        $rows[10][0] = 'Grand Total';
        $rows[15][0] = 'Total';
        $rows[19][0] = 'Total';
        $rows[25][0] = 'Sub Total';

        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->fromArray($rows, null, 'A1', true);
        $rt = new \PhpOffice\PhpSpreadsheet\RichText\RichText;
        $rt->createTextRun('Supplier A Rich')->getFont()->setBold(true);
        $sheet->setCellValue('C23', $rt);
        $sheet->getStyle('N1')->getFont()->setBold(true); // Empty styled col past L
        foreach (['A', 'B', 'C', 'D'] as $col) {
            $sheet->mergeCells($col.'23:'.$col.'24');
        }
        $path = tempnam(sys_get_temp_dir(), 'cf-rt-');
        try {
            (new Xlsx($book))->save($path);
            $uploaded = UploadedFile::fake()->createWithContent('rich-job.xlsx', file_get_contents($path));
        } finally {
            $book->disconnectWorksheets();
            @unlink($path);
        }

        $report = app(CashFlowImport::class)->import($this->owner, $uploaded);
        $this->assertSame('JOB-001', $report->job_code);
        $this->assertSame('Supplier A Rich', CashFlowLine::where('report_id', $report->id)->where('invoice_number', 'EX001')->firstOrFail()->party_name);

        // {job} routes support hyphens & underscores and portfolio summary includes job_url
        $this->actingAs($this->owner)->get(route('cash-flow.job', 'JOB-001'))->assertOk()->assertSee('JOB-001');
        $summary = app(CashFlowAnalytics::class)->buildPortfolioSummary(
            collect([$report]),
            app(CashFlowAnalytics::class)->summarizeReports(collect([$report]))
        );
        $this->assertSame(route('cash-flow.job', 'JOB-001'), $summary['jobs'][0]['job_url']);

        // saveProfile validates forecast/actual dates >= planned_start_date
        $this->post(route('cash-flow.job.profile', 'JOB-001'), [
            'planned_start_date' => '2026-05-01',
            'forecast_end_date' => '2026-04-01',
        ])->assertSessionHasErrors('forecast_end_date');

        // Upload form validation errors route to form-specific error keys cleanly
        $badTxt = UploadedFile::fake()->createWithContent('bad.png', 'invalid');
        $this->post(route('cash-flow.consolidated'), ['file' => $badTxt])->assertSessionHasErrors('consolidated_file');
        $this->post(route('cash-flow.baselines'), ['file' => $badTxt])->assertSessionHasErrors('baseline_file');
    }
}
