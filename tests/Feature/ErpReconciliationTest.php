<?php

namespace Tests\Feature;

use App\Jobs\ReconcilePayments;
use App\Models\BankAccountMapping;
use App\Models\BankFile;
use App\Models\BankTransaction;
use App\Models\ExpectedPayment;
use App\Models\User;
use App\Services\ReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ErpReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        return User::factory()->create(['role' => 'UPLOADER', 'is_active' => true]);
    }

    private function expected(User $u, array $extra = []): ExpectedPayment
    {
        return ExpectedPayment::create(array_merge(['user_id' => $u->id, 'batch_id' => 'test', 'reference' => 'CHECK-1', 'bank_type' => 'SBI', 'debit_account_no' => '00012345', 'beneficiary_account_no' => '', 'beneficiary_name' => 'Example Supplier', 'amount' => '1250.00', 'expected_date' => '2026-11-05'], $extra));
    }

    private function responseRow(User $u, array $extra = []): BankTransaction
    {
        $file = BankFile::create(['created_by' => $u->id, 'original_filename' => 'response.csv', 'stored_path' => 'test', 'source_type' => 'MANUAL', 'bank_type' => 'SBI', 'received_at' => now(), 'file_hash' => bin2hex(random_bytes(32))]);

        return BankTransaction::create(array_merge(['bank_file_id' => $file->id, 'row_number' => 1, 'debit_account_no' => '00012345', 'beneficiary_account_no' => '00987654', 'beneficiary_name' => 'Example Supplier', 'transaction_id' => 'OTHER-ID', 'payment_ref_no' => 'CHECK-1', 'amount' => '1250.00', 'transaction_date' => '2026-11-07', 'bank_status' => 'Paid', 'import_status' => 'OK'], $extra));
    }

    private function upload(string $kind, string $text)
    {
        return $this->post('/reconciliation/import/'.$kind, ['files' => [UploadedFile::fake()->createWithContent('input.csv', $text)]]);
    }

    public function test_mapping_gate_and_tolerant_reference_match(): void
    {
        $u = User::factory()->create(['role'=>'SUPERUSER','is_active'=>true]);
        $this->actingAs($u);
        $this->upload('cashbook', "erp_bank_name,reference,expected_date,amount,beneficiary_name,beneficiary_account_no\n88887- SBI NAVI MUMBAI,CHECK-1,2026-11-05,1250.00,Example Supplier,\n")->assertSessionHasNoErrors();
        $p = ExpectedPayment::first();
        $this->assertSame('missing_mapping', $p->status);
        $t = $this->responseRow($u);
        app(ReconciliationService::class)->run($u);
        $this->assertSame('missing_mapping', $p->fresh()->status);
        $this->upload('mapping', "erp_bank_name,bank_type,account_number\n88887- SBI NAVI MUMBAI,SBI,00012345\n")->assertSessionHasNoErrors();
        app(ReconciliationService::class)->run($u, 1);
        $this->assertSame('unmatched', $p->fresh()->status);
        app(ReconciliationService::class)->run($u, 2);
        $this->assertSame('matched', $p->fresh()->status);
        $this->assertSame($t->id, $p->fresh()->bank_transaction_id);
        $this->assertSame('00012345', $p->fresh()->debit_account_no);
    }

    public function test_wrong_debit_account_cannot_match_even_with_exact_reference_and_amount(): void
    {
        $u = $this->owner();
        $p = $this->expected($u);
        $this->responseRow($u, ['debit_account_no' => '99912345']);
        app(ReconciliationService::class)->run($u);
        $this->assertSame('account_mismatch', $p->fresh()->status);
        $this->assertNull($p->fresh()->bank_transaction_id);
    }

    public function test_fuzzy_name_only_suggests_review_and_one_response_cannot_be_reused(): void
    {
        $u = $this->owner();
        $p = $this->expected($u);
        $t = $this->responseRow($u);
        $other = $this->expected($u, ['reference' => 'NO-REF']);
        app(ReconciliationService::class)->run($u);
        $this->assertSame('matched', $p->fresh()->status);
        $this->assertSame('ambiguous', $other->fresh()->status);
        $p->delete();
        app(ReconciliationService::class)->run($u);
        $this->assertSame('review', $other->fresh()->status);
        $this->assertSame($t->id, $other->fresh()->bank_transaction_id);
    }

    public function test_admin_cannot_match_an_instruction_to_another_owners_response(): void
    {
        $u = $this->owner();
        $p = $this->expected($u);
        $this->responseRow($this->owner());
        app(ReconciliationService::class)->run(User::factory()->create(['role' => 'ADMIN', 'is_active' => true]));
        $this->assertSame('unmatched', $p->fresh()->status);
    }

    public function test_conflicting_master_multifile_upload_rolls_back_every_file(): void
    {
        $this->actingAs(User::factory()->create(['role'=>'SUPERUSER','is_active'=>true]));
        $this->post('/reconciliation/import/mapping', ['files' => [
            UploadedFile::fake()->createWithContent('one.csv', "erp_bank_name,bank_type,account_number\nERP SBI,SBI,00012345\n"),
            UploadedFile::fake()->createWithContent('two.csv', "erp_bank_name,bank_type,account_number\nERP SBI,SBI,99912345\n"),
        ]])->assertSessionHasErrors('files');
        $this->assertSame(0, BankAccountMapping::count());
    }

    public function test_screenshot_style_excel_report_detects_bank_and_header_and_ignores_total(): void
    {
        $u = $this->owner();
        $this->actingAs($u);
        BankAccountMapping::create(['user_id' => $u->id, 'erp_bank_name' => '88887- SBI, NAVI MUMBAI', 'bank_type' => 'SBI', 'account_number' => '00012345']);
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->fromArray([
            ['CASH/ BANK BOOK REPORT'],
            ['OPENING BALANCE:', -1000, 'BANK NAME: 88887- SBI, NAVI MUMBAI'],
            ['Invoice Num', 'Invoice Date', 'Vendor Name', 'Check Number', 'Debit', 'Credit', 'Description'],
            ['INV-1', '5-Nov-26', 'Example Supplier', 'CHECK-1', 1250, null, 'Services'],
            ['CLOSING BALANCE:', -2250, null, null, 1250],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'erp-');
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();
        try {
            $this->post('/reconciliation/import/cashbook', ['amount_column' => 'debit', 'files' => [new UploadedFile($path, 'cashbook.xlsx', null, null, true)]])->assertSessionHasNoErrors();
            $this->assertSame(1, ExpectedPayment::count());
            $p = ExpectedPayment::first();
            $this->assertSame('00012345', $p->debit_account_no);
            $this->assertSame('1250.00', $p->amount);
            $this->assertSame(4, $p->source_row);
        } finally {
            @unlink($path);
        }
    }

    public function test_templates_and_upload_access_controls(): void
    {
        $this->actingAs($this->owner())->get('/reconciliation/sample/mapping?format=csv')->assertOk()->assertDownload('mapping_sample.csv');
        $this->get('/reconciliation/sample/cashbook?format=xlsx')->assertOk()->assertDownload('cashbook_sample.xlsx');
        $this->actingAs(User::factory()->create(['role' => 'VIEWER']))->post('/reconciliation/import/mapping')->assertForbidden();
        $this->get('/reconciliation')->assertOk()->assertSee('Mapped bank account');
    }

    public function test_utr_credit_suffix_matches_but_amount_difference_does_not(): void
    {
        $u = $this->owner();
        $p = $this->expected($u, ['reference' => 'UTR123456']);
        $t = $this->responseRow($u, ['utr_bank_remarks' => 'UTR123456-Credited on 2026-11-07 10.00.00']);
        app(ReconciliationService::class)->run($u);
        $this->assertSame('matched', $p->fresh()->status);
        $t->update(['amount' => '1250.01']);
        app(ReconciliationService::class)->run($u);
        $this->assertSame('amount_mismatch', $p->fresh()->status);
    }

    public function test_large_run_is_queued_with_requested_date_tolerance(): void
    {
        $u = $this->owner();
        $rows = [];
        for ($i = 0; $i < 201; $i++) {
            $rows[] = ['user_id' => $u->id, 'batch_id' => 'batch', 'reference' => 'R'.$i, 'bank_type' => 'SBI', 'debit_account_no' => '00012345', 'beneficiary_account_no' => '', 'amount' => '100.00', 'expected_date' => '2026-11-05', 'created_at' => now(), 'updated_at' => now()];
        }
        ExpectedPayment::insert($rows);
        Queue::fake();
        $this->actingAs($u)->post('/reconciliation/run', ['date_tolerance' => 5])->assertRedirect();
        Queue::assertPushed(ReconcilePayments::class,fn ($job) => $job->userId === $u->id && $job->tolerance === 5);
    }

    public function test_oracle_html_disguised_as_xls_preserves_references_and_skips_balances(): void
    {
        $html='<html><head><meta charset="UTF-8"></head><body><table>'
            .'<tr><td>OPENING&nbsp; BALANCE:</td><td colspan="2">-1000</td><td colspan="4">BANK NAME:&nbsp; ERP SBI</td></tr>'
            .'<tr><td>Invoice Num</td><td>Invoice Date</td><td>Vendor Name</td><td>Check Number</td><td>Debit</td><td>Credit</td><td>Description</td></tr>'
            .'<tr><td>INV-1</td><td>05-NOV-26</td><td>Example Supplier</td><td>000123</td><td>1250</td><td></td><td>Services</td></tr>'
            .'<tr><td>CLOSING BALANCE:</td><td colspan="2">-2250</td><td>TOTAL</td><td>1250</td><td></td><td></td></tr>'
            .'</table><script>throw new Error("must not run");</script></body></html>';
        $this->actingAs($this->owner())->post('/reconciliation/import/cashbook',[
            'files'=>[UploadedFile::fake()->createWithContent('oracle.xls',$html)],'amount_column'=>'debit',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1,ExpectedPayment::count());
        $this->assertDatabaseHas('expected_payments',['reference'=>'000123','erp_bank_name'=>'ERP SBI','amount'=>1250,'status'=>'missing_mapping']);
    }

    public function test_null_source_type_and_liquidation_date_match_in_erp_reconciliation(): void
    {
        $u = $this->owner();
        $p = $this->expected($u, ['expected_date' => '2026-11-10']);
        $file = BankFile::create([
            'created_by' => $u->id,
            'original_filename' => 'auto-source.csv',
            'stored_path' => 'test',
            'source_type' => 'AUTO',
            'bank_type' => 'SBI',
            'received_at' => now(),
            'file_hash' => bin2hex(random_bytes(32)),
        ]);
        $t = BankTransaction::create([
            'bank_file_id' => $file->id,
            'row_number' => 1,
            'debit_account_no' => '00012345',
            'beneficiary_account_no' => '00987654',
            'beneficiary_name' => 'Example Supplier',
            'transaction_id' => 'TXN-LIQ',
            'payment_ref_no' => 'CHECK-1',
            'amount' => '1250.00',
            'transaction_date' => '2026-11-01',
            'liquidation_date' => '2026-11-10',
            'bank_status' => 'Paid',
            'import_status' => 'OK',
        ]);

        app(ReconciliationService::class)->run($u, 1);
        $this->assertSame('matched', $p->fresh()->status);
        $this->assertSame($t->id, $p->fresh()->bank_transaction_id);
    }

    public function test_rejected_and_scientific_account_rows_are_not_counted_as_paid(): void
    {
        $owner = $this->owner();
        $this->responseRow($owner, ['bank_status' => ' fail ']);
        $this->responseRow($owner, ['beneficiary_account_no' => '1.23E+11']);
        $this->responseRow($owner, ['debit_account_no' => '9.766E+12']);
        $this->responseRow($owner);
        $outcomes = BankTransaction::orderBy('id')
            ->selectRaw(\App\Services\PaymentReport::outcomeSql().' as outcome')->get()->pluck('outcome')->all();
        $this->assertSame(['rejected', 'invalid', 'invalid', 'paid'], $outcomes);
    }

    public function test_dashboard_prefers_a_closed_quarter_over_overlapping_monthly_reruns(): void
    {
        $period = static fn ($from, $to, $id, $status) => [
            'has_session' => true, 'period_from' => $from, 'period_to' => $to,
            'session' => (object) ['id' => $id, 'close_status' => $status],
        ];
        $rows = \App\Services\BrsBankDashboardService::markCoverage([
            $period('2026-04-01', '2026-04-30', 2, 'OPEN'),
            $period('2026-04-01', '2026-06-30', 1, 'APPROVED'),
            $period('2026-07-01', '2026-07-31', 3, 'OPEN'),
        ]);
        $this->assertSame([1, 3], collect($rows)->where('included', true)->pluck('session.id')->values()->all());
        $this->assertSame(1, collect($rows)->firstWhere('included', false)['overlap_run']);
    }

    public function test_same_file_siblings_are_distinct_for_exact_references_but_ambiguous_for_shared_ids(): void
    {
        $owner = $this->owner();
        $first = $this->responseRow($owner, ['invoice_id' => 'INV-1', 'payment_ref_no' => 'SBIN123456789001']);
        $second = $first->replicate();
        $second->fill(['row_number' => 2, 'invoice_id' => 'INV-2', 'payment_ref_no' => 'SBINR12026100299999999'])->save();
        \App\Services\PaymentHistory::indexFile($first->file);
        $one = $this->expected($owner, ['reference' => $first->payment_ref_no]);
        $two = $this->expected($owner, ['reference' => $second->payment_ref_no]);
        $shared = $this->expected($owner, ['reference' => 'OTHER-ID']);
        app(ReconciliationService::class)->run($owner);
        $this->assertSame('matched', $one->fresh()->status);
        $this->assertSame('matched', $two->fresh()->status);
        $this->assertSame($first->id, $one->fresh()->bank_transaction_id);
        $this->assertSame($second->id, $two->fresh()->bank_transaction_id);
        $this->assertSame('ambiguous', $shared->fresh()->status);

        $second->refresh()->update(['payment_ref_no' => '123456789']);
        \App\Services\PaymentHistory::indexFile($first->file);
        $this->assertFalse($first->file->transactions()->where('distinct_settlement', true)->exists());
    }

    public function test_erp_rechecks_latest_response_even_if_reference_and_date_change(): void
    {
        $owner = $this->owner();
        $payment = $this->expected($owner);
        $key = str_repeat('c', 64);
        $this->responseRow($owner, ['payment_identity' => $key]);
        $this->responseRow($owner, ['payment_identity' => $key, 'bank_status' => 'FAIL',
            'payment_ref_no' => 'CORRECTION-22', 'liquidation_date' => '2026-11-30']);
        app(ReconciliationService::class)->run($owner);
        $this->assertSame('rejected', $payment->fresh()->status);
    }

    public function test_global_run_does_not_share_payment_claims_across_owners(): void
    {
        $admin = User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);
        $other = $this->owner();
        $one = $this->expected($admin);
        $two = $this->expected($other);
        $first = $this->responseRow($admin, ['payment_identity' => str_repeat('b', 64)]);
        $second = $this->responseRow($other, ['payment_identity' => str_repeat('b', 64)]);
        app(ReconciliationService::class)->run($admin);
        $this->assertSame($first->id, $one->fresh()->bank_transaction_id);
        $this->assertSame($second->id, $two->fresh()->bank_transaction_id);
        app(ReconciliationService::class)->run($other);
        $this->assertSame('matched', $two->fresh()->status);
    }
}
