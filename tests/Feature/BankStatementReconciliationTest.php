<?php

namespace Tests\Feature;

use App\Jobs\ReconcileBankStatement;
use App\Models\BankFile;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\BankTransaction;
use App\Models\User;
use App\Services\BankStatementImport;
use App\Services\BankStatementParser;
use App\Services\ErpWorkbook;
use App\Services\StatementReconciliationService;
use App\Services\StatementReferences;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class BankStatementReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->owner = User::factory()->create(['role' => 'UPLOADER', 'is_active' => true]);
    }

    private function file(array $rows = [], string $name = 'statement.csv'): UploadedFile
    {
        $h = fopen('php://temp', 'w+');
        fputcsv($h, ['Transactions List - EXAMPLE (INR) - 00012345']);
        fputcsv($h, ['No.', 'Transaction ID', 'Value Date', 'Txn Posted Date', 'ChequeNo.', 'Description', 'Cr/Dr', 'Transaction Amount(INR)', 'Available Balance(INR)']);
        foreach ($rows ?: [['1', 'S001', '02/05/2026', '02/05/2026 10:00:00 AM', '-', 'CMS/001234567890/EXAMPLE', 'DR', '1250', '8750']] as $row) {
            fputcsv($h, $row);
        }
        rewind($h);
        $text = stream_get_contents($h);
        fclose($h);

        return UploadedFile::fake()->createWithContent($name, $text);
    }

    private function statement(array $rows = []): BankStatement
    {
        return app(BankStatementImport::class)->import($this->owner, [$this->file($rows)], 'ICICI')[0];
    }

    private function payment(array $extra = [], ?User $owner = null, string $source = 'MANUAL'): BankTransaction
    {
        $file = BankFile::create(['created_by' => ($owner ?? $this->owner)->id, 'original_filename' => 'response.csv', 'stored_path' => 'test', 'source_type' => $source,
            'bank_type' => 'ICICI', 'received_at' => now(), 'file_hash' => bin2hex(random_bytes(32))]);

        return BankTransaction::create(array_merge(['bank_file_id' => $file->id, 'row_number' => 1, 'debit_account_no' => '00012345', 'beneficiary_account_no' => '00987654',
            'beneficiary_name' => 'Example Supplier', 'transaction_id' => 'BATCH1', 'payment_ref_no' => 'CMS001234567890', 'amount' => '1250.00', 'transaction_date' => '2026-05-02',
            'bank_status' => 'Paid', 'import_status' => 'OK', 'invoice_id' => 'INV001', 'invoice_id_and_date' => 'INV001020526'], $extra));
    }

    private function runStatement(BankStatement $s, int $tolerance = 3): BankStatementLine
    {
        app(StatementReconciliationService::class)->run($s, $this->owner, $tolerance);

        return $s->lines()->orderBy('source_row')->first();
    }

    public function test_cms_and_utr_extraction_preserves_zeroes_and_ignores_ifsc_accounts_and_unlabelled_numbers(): void
    {
        $this->assertSame([['type' => 'CMS', 'value' => '001234567890']], StatementReferences::extract('CMS/001234567890/SUPPLIER'));
        $this->assertSame([['type' => 'UTR', 'value' => 'IN42612257364821']], StatementReferences::extract('INF/NEFT/IN42612257364821/ICIC0000106/PREPAID CARD'));
        $this->assertSame([['type' => 'UTR', 'value' => 'ICICR22026050216047316']], StatementReferences::extract('RTGS/ICICR22026050216047316/SBIN0007665/SUPPLIER'));
        $this->assertSame([], StatementReferences::extract('TRANSFER FROM 000605033783; IFSC SBIN0007665; 1234567890'));
        $this->assertSame([], StatementReferences::extract('SGST202605026957408408 CGST202605026957408410'));
        $this->assertSame('548548.06', BankStatementParser::money(548548.06000000006));
        $this->expectException(\RuntimeException::class);
        BankStatementParser::money(1250.005);
    }

    public function test_exact_match_retrieves_invoice_and_is_idempotent(): void
    {
        $p = $this->payment();
        $s = $this->statement();
        $line = $this->runStatement($s);
        $this->assertSame('matched', $line->status);
        $this->assertSame($p->id, $line->bank_transaction_id);
        $this->assertSame('INV001', $line->match_evidence['invoice_id']);
        $this->assertSame('00012345', $s->account_number);
        $this->assertSame('10000.00', $s->controls['derived_opening_balance']);
        $auditCount = DB::table('audit_logs')->where('action', 'statement_line_checked')->count();
        $this->runStatement($s);
        $this->assertSame($auditCount, DB::table('audit_logs')->where('action', 'statement_line_checked')->count());
        $this->assertSame(1, DB::table('statement_payment_claims')->count());
        $again = $this->statement();
        $this->assertSame($s->id, $again->id);
        $this->assertSame(1, BankStatementLine::count());
    }

    public function test_utr_credit_confirmation_and_liquidation_date_are_used(): void
    {
        $s = $this->statement([['1', 'S002', '02/05/2026', '', '-', 'INF/NEFT/IN42612257364821/SBIN0007665/EXAMPLE', 'DR', '1250', '8750']]);
        $this->payment(['payment_ref_no' => 'CMS9999999999', 'utr_bank_remarks' => 'IN42612257364821-Credited on 2026-05-02 18.00.00', 'transaction_date' => '2026-04-20', 'liquidation_date' => '2026-05-02']);
        $this->assertSame('matched', $this->runStatement($s, 0)->status);
    }

    public function test_account_owner_demo_deleted_and_out_of_date_records_cannot_match(): void
    {
        $s = $this->statement();
        $this->payment(['debit_account_no' => '12345']); // Leading zeros must not be lost.
        $this->payment([], User::factory()->create());
        $this->payment([], null, 'DEMO');
        $this->payment()->delete();
        $this->payment(['transaction_date' => '2026-05-06']);
        $this->assertSame('unmatched', $this->runStatement($s, 3)->status);
        $this->assertSame('matched', $this->runStatement($s, 4)->status);
    }

    public function test_amount_and_payment_status_are_not_overridden_by_reference(): void
    {
        $s = $this->statement();
        $p = $this->payment(['amount' => '1250.01']);
        $this->assertSame('amount_mismatch', $this->runStatement($s)->status);
        $p->update(['amount' => '1250.00', 'bank_status' => 'Rejected']);
        $this->assertSame('payment_status', $this->runStatement($s)->status);
        $this->assertSame(0, DB::table('statement_payment_claims')->count());
        $p->update(['bank_status' => 'Paid', 'invoice_id' => null]);
        $this->assertSame('invoice_missing', $this->runStatement($s)->status);
        $this->assertSame(1, DB::table('statement_payment_claims')->count());
    }

    public function test_batch_reference_is_not_summed_and_distinct_invoices_are_not_collapsed_as_history(): void
    {
        $s = $this->statement();
        $this->payment(['payment_identity' => str_repeat('a', 64), 'invoice_id' => 'ONE']);
        $this->payment(['payment_identity' => str_repeat('a', 64), 'invoice_id' => 'TWO']);
        $this->assertSame('ambiguous', $this->runStatement($s)->status);
        BankTransaction::query()->update(['amount' => '625.00']);
        $this->assertSame('amount_mismatch', $this->runStatement($s)->status);
    }

    public function test_proven_identical_history_uses_latest_status(): void
    {
        $s = $this->statement();
        $this->payment(['payment_identity' => str_repeat('a', 64)]);
        $latest = $this->payment(['payment_identity' => str_repeat('a', 64), 'bank_status' => 'Pending']);
        $this->assertSame('payment_status', $this->runStatement($s)->status);
        $latest->update(['bank_status' => 'Paid']);
        $this->assertSame($latest->id, $this->runStatement($s)->bank_transaction_id);
    }

    public function test_conflicting_cms_and_utr_references_are_ambiguous(): void
    {
        $s = $this->statement([['1', 'S001', '02/05/2026', '', '-', 'CMS/001234567890/UTR: IN42612257364821', 'DR', '1250', '8750']]);
        $this->payment();
        $this->payment(['payment_ref_no' => 'CMS999999999', 'utr_bank_remarks' => 'IN42612257364821-Credited on 2026-05-02']);
        $this->assertSame('ambiguous', $this->runStatement($s)->status);
    }

    public function test_repeated_statement_ids_are_retained_and_competing_rows_are_both_blocked(): void
    {
        $s = $this->statement([
            ['1', 'S001', '02/05/2026', '', '-', 'CMS/001234567890/EXAMPLE', 'DR', '1250', '8750'],
            ['2', 'S001', '02/05/2026', '', '-', 'CMS/001234567890/EXAMPLE', 'DR', '1250', '7500'],
        ]);
        $this->payment();
        $this->runStatement($s);
        $this->assertSame(['ambiguous', 'ambiguous'], $s->lines()->pluck('status')->all());
        $this->assertSame(0, DB::table('statement_payment_claims')->count());
    }

    public function test_overlap_is_flagged_and_other_statement_cannot_reuse_payment(): void
    {
        $first = $this->statement();
        $this->payment();
        $this->runStatement($first);
        $second = $this->statement([
            ['1', 'S001', '02/05/2026', '02/05/2026 10:00:00 AM', '-', 'CMS/001234567890/EXAMPLE', 'DR', '1250', '8750'],
            ['2', 'S003', '02/05/2026', '', '-', 'CMS/001234567890/DIFFERENT POSTING', 'DR', '1250', '7500'],
        ]);
        $this->runStatement($second);
        $this->assertSame(['duplicate', 'ambiguous'], $second->lines()->orderBy('source_row')->pluck('status')->all());
        $this->assertSame(1, DB::table('statement_payment_claims')->count());
    }

    public function test_credit_reversal_charges_and_balance_breaks_are_not_auto_matched(): void
    {
        $s = $this->statement([
            ['1', 'S001', '02/05/2026', '', '-', 'CMS/001234567890/EXAMPLE', 'DR', '1250', '8750'],
            ['2', 'S002', '02/05/2026', '', '-', 'CMS/001234567890/RETURN', 'CR', '1250', '10000'],
            ['3', 'S003', '02/05/2026', '', '-', 'BANK CHARGES', 'DR', '50', '9950'],
            ['4', 'S004', '02/05/2026', '', '-', 'TRANSFER FROM 00099999', 'CR', '50', '10000'],
        ]);
        $this->payment();
        $this->runStatement($s);
        $this->assertSame(['return_review', 'return_review', 'charges', 'credit'], $s->lines()->pluck('status')->all());
        $bad = $this->statement([
            ['1', 'B001', '03/05/2026', '', '-', 'CMS/009999999999/EXAMPLE', 'DR', '1250', '8750'],
            ['2', 'B002', '03/05/2026', '', '-', 'UNKNOWN', 'DR', '100', '8000'],
        ]);
        $this->payment(['payment_ref_no' => 'CMS009999999999', 'transaction_date' => '2026-05-03']);
        $this->assertSame([4], $bad->controls['balance_break_rows']);
        $this->assertSame('review', $this->runStatement($bad)->status);
    }

    public function test_upload_validation_is_atomic_and_account_cannot_be_substituted(): void
    {
        Queue::fake();
        $this->actingAs($this->owner)->post('/reconciliation/statements', ['files' => [$this->file()], 'bank_type' => 'ICICI', 'account_number' => '99912345'])->assertRedirect()->assertSessionHasErrors('files');
        $this->assertSame(0, BankStatement::count());
        $bad = $this->file([['2', 'S002', 'INVALID', '', '-', 'CMS/001234567890/EXAMPLE', 'DR', '1250', '8750']], 'bad.csv');
        $this->post('/reconciliation/statements', ['files' => [$this->file(), $bad], 'bank_type' => 'ICICI'])->assertSessionHasErrors('files');
        $this->assertSame(0, BankStatement::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
        Queue::assertNothingPushed();
    }

    public function test_pages_export_permissions_and_queue_revocation(): void
    {
        Queue::fake();
        $this->payment();
        $this->actingAs($this->owner)->post('/reconciliation/statements', ['files' => [$this->file()], 'bank_type' => 'ICICI'])->assertRedirect()->assertSessionHasNoErrors();
        $s = BankStatement::first();
        Queue::assertPushed(ReconcileBankStatement::class);
        $this->runStatement($s);
        $this->get('/reconciliation/statements')->assertOk()->assertSee('statement.csv');
        $this->get('/reconciliation/statements/'.$s->id)->assertOk()->assertSee('INV001')->assertSee('001234567890');
        $this->get('/reconciliation/statements/'.$s->id.'?status=matched&q=INV001&sort=amount&direction=desc')->assertOk()->assertSee('INV001');
        $export = $this->get('/reconciliation/statements/'.$s->id.'/export')->assertOk();
        $this->assertStringContainsString('INV001', $export->streamedContent());
        $line = $s->lines()->first();
        $this->post('/reconciliation/statement-lines/'.$line->id.'/review', ['review_note' => 'Checked with finance'])->assertSessionHasNoErrors();
        $this->owner->forceFill(['permission_overrides' => ['reconciliation.run' => false, 'reconciliation.export' => false]])->save();
        $this->actingAs($this->owner->fresh());
        $this->post('/reconciliation/statements/'.$s->id.'/run', ['date_tolerance' => 3])->assertForbidden();
        $this->get('/reconciliation/statements/'.$s->id.'/export')->assertForbidden();
        try {
            (new ReconcileBankStatement($s->id, $this->owner->id, 3))->handle(app(StatementReconciliationService::class));
            $this->fail('Revoked job should be denied.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->actingAs(User::factory()->create(['role' => 'VIEWER', 'is_active' => true]));
        $this->get('/reconciliation/statements/'.$s->id)->assertForbidden();
        $this->get('/reconciliation/statements/'.$s->id.'/export')->assertForbidden();
        $this->post('/reconciliation/statements', ['files' => [$this->file()], 'bank_type' => 'ICICI'])->assertForbidden();
    }

    public function test_rerun_does_not_treat_a_previous_return_flag_as_a_new_return(): void
    {
        $s = $this->statement([
            ['1', 'S001', '02/05/2026', '', '-', 'CMS/001234567890/EXAMPLE', 'DR', '1250', '8750'],
            ['2', 'S002', '03/05/2026', '', '-', 'CMS/001234567890/RETURN', 'CR', '1250', '10000'],
        ]);
        $this->payment();
        $this->assertSame('return_review', $this->runStatement($s, 3)->status);
        $this->assertSame('matched', $this->runStatement($s, 0)->status);
    }

    public function test_insufficient_duplicate_evidence_keeps_both_postings_for_review(): void
    {
        $s = $this->statement([
            ['1', '', '02/05/2026', '', '-', 'CMS/001234567890/EXAMPLE', 'DR', '1250', ''],
            ['2', '', '02/05/2026', '', '-', 'CMS/001234567890/EXAMPLE', 'DR', '1250', ''],
        ]);
        $this->payment();
        $this->runStatement($s);
        $this->assertSame(['ambiguous', 'ambiguous'], $s->lines()->pluck('status')->all());
        $this->assertSame(0, $s->lines()->whereNotNull('duplicate_of_id')->count());
    }

    public function test_corrected_copy_preserves_evidence_and_releases_old_allocations_atomically(): void
    {
        $s = $this->statement();
        $this->payment();
        $this->runStatement($s);
        $bad = $this->file([['1', 'S002', '03/05/2026', '', '-', 'CMS/001234567890/EXAMPLE', 'DR', '1250', '8750']]);
        try {
            app(BankStatementImport::class)->import($this->owner, [$bad], 'ICICI', null, $s->id);
            $this->fail('Different period cannot replace original.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('full date period', $e->getMessage());
        }
        $this->assertSame('completed', $s->fresh()->status);
        $this->assertSame(1, DB::table('statement_payment_claims')->count());
        $corrected = $this->file([
            ['1', 'S001', '02/05/2026', '02/05/2026 10:00:00 AM', '-', 'CMS/001234567890/EXAMPLE', 'DR', '1250', '8750'],
            ['2', 'S002', '02/05/2026', '', '-', 'BANK CHARGE', 'DR', '50', '8700'],
        ], 'corrected.csv');
        $new = app(BankStatementImport::class)->import($this->owner, [$corrected], 'ICICI', null, $s->id)[0];
        $this->assertSame('superseded', $s->fresh()->status);
        $this->assertSame($s->id, $new->supersedes_id);
        $this->assertSame('matched', $this->runStatement($new)->status);
        $this->assertSame(1, DB::table('statement_payment_claims')->count());
        $this->assertSame([], app(StatementReconciliationService::class)->run($s, $this->owner));
        $this->actingAs($this->owner)->get('/reconciliation/statements?replace='.$new->id)->assertOk()->assertSee('Replacing');
        $this->get('/reconciliation/statements/'.$s->id)->assertOk()->assertSee('historical results');
    }

    public function test_formatted_columns_do_not_expand_the_excel_data_range(): void
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->fromArray([
            ['Transactions List - EXAMPLE (INR) - 00012345'],
            ['Transaction ID', 'Value Date', 'Description', 'Cr/Dr', 'Transaction Amount(INR)', 'Available Balance(INR)'],
            ['S001', '02/05/2026', 'CMS/001234567890/EXAMPLE', 'DR', 1250, 8750],
        ]);
        $sheet->getColumnDimension('XFD')->setWidth(12);
        $path = tempnam(sys_get_temp_dir(), 'statement-test-');
        try {
            (new Xlsx($book))->save($path);
            $file = new UploadedFile($path, 'formatted-statement.xlsx', null, null, true);
            $rows = app(ErpWorkbook::class)->rows($file);
            $this->assertCount(3, $rows);
            $this->assertCount(6, $rows[1]);
            $parsed = app(BankStatementParser::class)->parse($file);
            $this->assertSame(1, $parsed['row_count']);
            $this->assertSame('1250.00', $parsed['debit_total']);
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }

    public function test_reference_index_handles_multiple_chunks_and_exact_invoice_coverage(): void
    {
        $base = $this->payment(['payment_ref_no' => 'NOT-A-REFERENCE']);
        $rows = [];
        $payments = [];
        for ($i = 0; $i < 1200; $i++) {
            $ref = '009'.str_pad((string) $i, 9, '0', STR_PAD_LEFT);
            $rows[] = [(string) $i, 'S'.$i, '02/05/2026', '', '-', 'CMS/'.$ref.'/EXAMPLE', 'DR', '10.25', ''];
            $payments[] = ['bank_file_id' => $base->bank_file_id, 'row_number' => $i + 2, 'debit_account_no' => '00012345', 'beneficiary_account_no' => '00987654',
                'payment_ref_no' => 'CMS'.$ref, 'amount' => '10.25', 'transaction_date' => '2026-05-02', 'bank_status' => 'Paid', 'import_status' => 'OK', 'invoice_id' => 'INV'.$i];
        }
        foreach (array_chunk($payments, 100) as $chunk) {
            BankTransaction::insert($chunk);
        }
        $s = $this->statement($rows);
        $counts = app(StatementReconciliationService::class)->run($s, $this->owner, 0);
        $this->assertSame(['matched' => 1200], $counts);
        $this->assertSame('12300.00', $s->debit_total);
        $this->assertSame(1200, DB::table('statement_payment_claims')->count());
        $this->assertSame('INV1199', $s->lines()->orderByDesc('source_row')->first()->match_evidence['invoice_id']);
    }

    private function grantApproval(): void
    {
        $this->owner->forceFill(['permission_overrides' => ['reconciliation.approve' => true]])->save();
    }

    private function approveLine(BankStatement $statement, BankStatementLine $line): array
    {
        return app(StatementReconciliationService::class)->approve($statement, $this->owner, [$line->id => $line->match_evidence['approval_signature']], 'Finance checked original bank and response evidence.');
    }

    public function test_additional_statement_channels_and_bank_services_have_distinct_reference_types(): void
    {
        $this->assertSame([['type' => 'INFT', 'value' => '044313965051']], StatementReferences::extract('INF/INFT/044313965051/SALARY'));
        $this->assertSame([['type' => 'GIB', 'value' => '002064611061'], ['type' => 'TAX', 'value' => '26050700184654ICIC']], StatementReferences::extract('GIB/002064611061/DTAX      /26050700184654ICIC'));
        $this->assertSame([['type' => 'BIL', 'value' => '001207173098']], StatementReferences::extract('BIL/ONL/001207173098/Dirc of A/'));
        $refs = StatementReferences::extract('NTS/0006NILC0186526:SFMS');
        $this->assertSame('BANK_SERVICE', $refs[0]['type']);
        $this->assertSame([], StatementReferences::lookupKeys($refs[0]));
        $this->assertSame('bank_service', StatementReferences::category('NTS/0006NILC0186526:SFMS', 'DR', $refs));
    }

    public function test_typed_new_references_auto_match_and_old_imports_are_reextracted(): void
    {
        foreach (['INFT' => '044313965051', 'GIB' => '002064611061', 'BIL' => '001207173098'] as $type => $number) {
            $s = $this->statement([['1', 'S'.$type, '02/05/2026', '', '-', $type.'/'.$number.'/EXAMPLE', 'DR', '1250', '8750']]);
            $s->lines()->update(['references' => '[]', 'status' => 'no_reference']);
            $p = $this->payment(['payment_ref_no' => $type.'/'.$number, 'invoice_id' => 'INV-'.$type]);
            $line = $this->runStatement($s);
            $this->assertSame('matched', $line->status);
            $this->assertSame($p->id, $line->bank_transaction_id);
            $this->assertSame($type, $line->references[0]['type']);
        }
    }

    public function test_cms_padding_requires_audited_approval_and_reruns_preserve_it(): void
    {
        $this->grantApproval();
        $p = $this->payment(['payment_ref_no' => 'CMS1234567890']);
        $s = $this->statement();
        $line = $this->runStatement($s);
        $this->assertSame('review', $line->status);
        $this->assertNull($line->bank_transaction_id);
        $this->assertSame('001234567890', $line->references[0]['value']);
        $this->assertSame('cms_padding', $line->match_evidence['reference_evidence'][0]['rule']);
        $this->assertSame(0, DB::table('statement_payment_claims')->count());
        $this->approveLine($s, $line);
        $line->refresh();
        $this->assertSame('matched', $line->status);
        $this->assertSame($p->id, $line->bank_transaction_id);
        $this->assertSame($this->owner->id, $line->approved_by);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'statement_candidate_approved')->count());
        $this->assertSame('matched', $this->runStatement($s)->status);
        $this->assertSame(1, DB::table('statement_payment_claims')->count());
    }

    public function test_bare_numeric_channel_references_are_review_candidates_not_auto_matches(): void
    {
        $this->payment(['payment_ref_no' => '044313965051']);
        $s = $this->statement([['1', 'S-INFT', '02/05/2026', '', '-', 'INF/INFT/044313965051/SALARY', 'DR', '1250', '8750']]);
        $line = $this->runStatement($s);
        $this->assertSame('review', $line->status);
        $this->assertSame('untyped_reference', $line->match_evidence['reference_evidence'][0]['rule']);
        $this->assertNull($line->bank_transaction_id);
    }

    public function test_exact_utr_corroborates_a_padded_cms_but_conflicting_references_do_not(): void
    {
        $p = $this->payment(['payment_ref_no' => 'CMS1234567890', 'utr_bank_remarks' => 'IN42612257364821']);
        $s = $this->statement([['1', 'S-CORROBORATED', '02/05/2026', '', '-', 'CMS/001234567890 NEFT/IN42612257364821', 'DR', '1250', '8750']]);
        $this->assertSame('matched', $this->runStatement($s)->status);
        $p->update(['utr_bank_remarks' => null]);
        $this->payment(['payment_ref_no' => 'CMS9999999999', 'utr_bank_remarks' => 'IN42612257364821', 'invoice_id' => 'OTHER']);
        $this->assertSame('ambiguous', $this->runStatement($s)->status);
        $this->assertSame(0, DB::table('statement_payment_claims')->count());
    }

    public function test_padding_collisions_and_wrong_accounts_are_never_approved(): void
    {
        $p = $this->payment(['payment_ref_no' => 'CMS1234567890', 'debit_account_no' => '12345']);
        $s = $this->statement();
        $this->assertSame('unmatched', $this->runStatement($s)->status);
        $p->update(['debit_account_no' => '00012345']);
        $this->payment(['payment_ref_no' => 'CMS01234567890', 'invoice_id' => 'ANOTHER']);
        $line = $this->runStatement($s);
        $this->assertSame('ambiguous', $line->status);
        $this->assertArrayNotHasKey('approval_signature', $line->match_evidence);
    }

    public function test_balance_differences_hold_only_bordering_entries_and_sequence_gaps_are_diagnostic(): void
    {
        $rows = [];
        foreach ([['1', '001234567890', '8750'], ['3', '001234567891', '7500'], ['4', '001234567892', '6300']] as $i => [$seq,$ref,$balance]) {
            $rows[] = [$seq, 'S-BAL-'.$i, '02/05/2026', '', '-', 'CMS/'.$ref.'/EXAMPLE', 'DR', '1250', $balance];
            $this->payment(['payment_ref_no' => 'CMS'.$ref, 'invoice_id' => 'INV'.$i]);
        }
        $s = $this->statement($rows);
        $this->assertSame([5], $s->controls['balance_break_rows']);
        $this->assertSame([['row' => 4, 'from' => '1', 'to' => '3']], $s->controls['sequence_gaps']);
        $this->runStatement($s);
        $this->assertSame(['matched', 'review', 'review'], $s->lines()->orderBy('source_row')->pluck('status')->all());
        $this->grantApproval();
        $this->approveLine($s, $s->lines()->where('source_row', 4)->first());
        $this->assertSame([5], $s->fresh()->controls['balance_break_rows']);
        $this->assertSame('matched', $s->lines()->where('source_row', 4)->first()->status);
    }

    public function test_stale_approval_batch_rolls_back_every_selection(): void
    {
        $this->grantApproval();
        $this->payment(['payment_ref_no' => 'CMS1234567890']);
        $p = $this->payment(['payment_ref_no' => 'CMS1234567891', 'invoice_id' => 'INV002']);
        $s = $this->statement([
            ['1', 'S1', '02/05/2026', '', '-', 'CMS/001234567890', 'DR', '1250', '8750'],
            ['2', 'S2', '02/05/2026', '', '-', 'CMS/001234567891', 'DR', '1250', '7500'],
        ]);
        $this->runStatement($s);
        $selections = $s->lines()->get()->mapWithKeys(fn ($l) => [$l->id => $l->match_evidence['approval_signature']])->all();
        $p->update(['amount' => '1251']);
        try {
            app(StatementReconciliationService::class)->approve($s, $this->owner, $selections, 'Checked evidence');
            $this->fail('Stale batch must not be approved.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Financial evidence changed', $e->getMessage());
        }
        $this->assertSame(['review', 'review'], $s->lines()->orderBy('source_row')->pluck('status')->all());
        $this->assertSame(0, DB::table('statement_payment_claims')->count());
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'statement_candidate_approved')->count());
        $this->assertSame('completed', $s->fresh()->status);
    }

    public function test_changed_invoice_invalidates_saved_approval_and_releases_claim(): void
    {
        $this->grantApproval();
        $p = $this->payment(['payment_ref_no' => 'CMS1234567890']);
        $s = $this->statement();
        $line = $this->runStatement($s);
        $this->approveLine($s, $line);
        $p->update(['invoice_id' => 'CORRECTED-INVOICE']);
        $line = $this->runStatement($s);
        $this->assertSame('review', $line->status);
        $this->assertNull($line->approved_signature);
        $this->assertNull($line->bank_transaction_id);
        $this->assertSame(0, DB::table('statement_payment_claims')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'statement_approval_invalidated')->count());
    }

    public function test_review_approval_is_a_separate_right_with_owner_scope_and_export_audit(): void
    {
        $this->payment(['payment_ref_no' => 'CMS1234567890']);
        $s = $this->statement();
        $line = $this->runStatement($s);
        $data = ['candidates' => [$line->id => $line->match_evidence['approval_signature']], 'approval_note' => 'Verified with Finance'];
        $this->actingAs($this->owner)->post(route('statements.approve', $s), $data)->assertForbidden();
        $this->actingAs($this->owner)->get(route('statements.show', $s))->assertOk()->assertDontSee('id="approve-candidates"', false);
        $other = User::factory()->create(['role' => 'UPLOADER', 'is_active' => true]);
        $other->forceFill(['permission_overrides' => ['reconciliation.approve' => true]])->save();
        $this->actingAs($other)->post(route('statements.approve', $s), $data)->assertForbidden();
        $this->grantApproval();
        $this->actingAs($this->owner)->get(route('statements.show', $s))->assertOk()->assertSee('Reference comparison')->assertSee('Select row');
        $this->actingAs($this->owner)->post(route('statements.approve', $s), $data)->assertRedirect()->assertSessionHasNoErrors();
        $csv = $this->actingAs($this->owner)->get(route('statements.export', $s))->assertOk()->streamedContent();
        $this->assertStringContainsString('Verified with Finance', $csv);
        $this->assertStringContainsString('review_approved', $csv);
    }

    public function test_new_return_invalidates_approval_and_new_claim_rejects_a_stale_review(): void
    {
        $this->grantApproval();
        $this->payment(['payment_ref_no' => 'CMS1234567890']);
        $s = $this->statement();
        $line = $this->runStatement($s);
        $this->approveLine($s, $line);
        $this->statement([['1', 'RETURN', '03/05/2026', '', '-', 'CMS/001234567890 RETURN', 'CR', '1250', '10000']]);
        $line = $this->runStatement($s);
        $this->assertSame('return_review', $line->status);
        $this->assertNull($line->approved_at);
        $this->assertSame(0, DB::table('statement_payment_claims')->count());
    }

    public function test_legacy_allocation_keys_survive_new_reference_rules(): void
    {
        $p = $this->payment(['customer_ref_no' => 'INFT/044313965051']);
        $s = $this->statement();
        $this->runStatement($s);
        $legacyRefs = ['CMS:001234567890' => 'payment_ref_no'];
        $expected = hash('sha256', json_encode([$s->user_id, $s->bank_type, $s->account_number, 'row:'.$p->id, $p->invoice_id, $p->payment_ref_no, $p->instrument_no, $legacyRefs]));
        $this->assertSame($expected, DB::table('statement_payment_claims')->value('payment_key'));
        $other = $this->statement([['1', 'S-DIFFERENT', '02/05/2026', '', '-', 'INFT/044313965051', 'DR', '1250', '8750']]);
        $this->assertSame('ambiguous', $this->runStatement($other)->status);
    }

    public function test_a_competing_claim_prevents_approval_from_an_old_review_screen(): void
    {
        $this->grantApproval();
        $this->payment(['payment_ref_no' => 'CMS1234567890']);
        $first = $this->statement();
        $line = $this->runStatement($first);
        $other = $this->statement([['1', 'SECOND-STATEMENT', '02/05/2026', '', '-', 'CMS/1234567890', 'DR', '1250', '8750']]);
        $this->assertSame('matched', $this->runStatement($other)->status);
        try {
            $this->approveLine($first, $line);
            $this->fail('A claimed response must not be approved a second time.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Another entry claims', $e->getMessage());
        }
        $this->assertSame(1, DB::table('statement_payment_claims')->count());
        $this->assertNull($line->fresh()->approved_at);
        $this->assertSame('matched', $other->lines()->first()->status);
    }

    public function test_changed_payment_identity_cannot_bypass_a_claim_on_the_same_response_row(): void
    {
        $p = $this->payment();
        $first = $this->statement();
        $this->assertSame('matched', $this->runStatement($first)->status);
        $p->update(['invoice_id' => 'CORRECTED']);
        $other = $this->statement([['1', 'DIFFERENT-SOURCE-ID', '02/05/2026', '', '-', 'CMS/001234567890', 'DR', '1250', '8750']]);
        $this->assertSame('ambiguous', $this->runStatement($other)->status);
        $this->assertSame(1, DB::table('statement_payment_claims')->count());
    }

    public function test_approval_requires_current_successful_amount_account_and_date_evidence(): void
    {
        $this->grantApproval();
        $p = $this->payment(['payment_ref_no' => 'CMS1234567890']);
        $s = $this->statement();
        $line = $this->runStatement($s);
        foreach ([
            ['amount' => '1251'],
            ['debit_account_no' => '99999999'],
            ['transaction_date' => '2026-07-01'],
            ['bank_status' => 'Rejected'],
        ] as $changed) {
            $p->update($changed);
            try {
                $this->approveLine($s, $line);
                $this->fail('Failed financial control must stop approval: '.array_key_first($changed));
            } catch (ValidationException $e) {
                $this->assertStringContainsString('Financial evidence changed', $e->getMessage());
            }
            $this->assertSame(0, DB::table('statement_payment_claims')->count());
            $p->update(['amount' => '1250', 'debit_account_no' => '00012345', 'transaction_date' => '2026-05-02', 'bank_status' => 'Paid']);
        }
        $s->update(['status' => 'queued']);
        $this->expectException(ValidationException::class);
        $this->approveLine($s, $line);
    }

    public function test_latest_history_cannot_reuse_reference_evidence_removed_from_that_history(): void
    {
        $p = $this->payment(['payment_identity' => 'same-proven-payment', 'payment_ref_no' => '', 'customer_ref_no' => 'INFT/044313965051']);
        $s = $this->statement([['1', 'INFT-HISTORY', '02/05/2026', '', '-', 'INFT/044313965051', 'DR', '1250', '8750']]);
        $this->assertSame('matched', $this->runStatement($s)->status);
        $this->payment(['payment_identity' => $p->payment_identity, 'payment_ref_no' => '', 'customer_ref_no' => '']);
        $this->assertSame('unmatched', $this->runStatement($s)->status);
    }

    public function test_split_debit_credit_columns_and_timestamp_dates_auto_reconcile_cleanly(): void
    {
        $h = fopen('php://temp', 'w+');
        fputcsv($h, ['Account Number: 00012345']);
        fputcsv($h, ['Txn Date', 'Particulars', 'Debit', 'Credit', 'Balance']);
        fputcsv($h, ['02-05-2026 10:15:00 AM', 'CMS/001234567890/EXAMPLE SUPPLIER', '1250.00', '', '8750.00']);
        fputcsv($h, ['02-05-2026 11:00:00 AM', 'TRANSFER FROM CLIENT', '', '500.00', '9250.00']);
        rewind($h);
        $text = stream_get_contents($h);
        fclose($h);

        $file = UploadedFile::fake()->createWithContent('split-columns.csv', $text);
        $statement = app(BankStatementImport::class)->import($this->owner, [$file], 'ICICI')[0];
        $this->assertSame('1250.00', $statement->debit_total);
        $this->assertSame('500.00', $statement->credit_total);
        $this->assertSame([], $statement->controls['balance_break_rows']);

        $this->payment();
        $counts = app(StatementReconciliationService::class)->run($statement, $this->owner, 0);
        $this->assertSame(['matched' => 1, 'credit' => 1], $counts);
        $this->actingAs($this->owner)->get(route('statements.show', $statement))->assertOk()->assertSee('INV001');
    }

    public function test_in_file_icici_pagination_duplicates_taxonomy_continuity_and_oracle_exports(): void
    {
        $april = $this->statement([
            ['1', 'S-APR-1', '30/04/2026', '30/04/2026 03:00:00 AM', '-', 'REVERSAL OF SI', 'DR', '1000.00', '9000.00'],
            ['2', 'S-APR-2', '30/04/2026', '30/04/2026 11:00:00 PM', '-', 'TRANSFER FROM 034305003802', 'CR', '1000.00', '10000.00'],
        ]);

        // May statement starts seamlessly at 10000.00 and includes an in-file duplicate posting + spillover date + GST ITC + BG commission + NEFT-RETURN
        $may = $this->statement([
            ['1', 'S65879221', '01/05/2026', '01/05/2026 03:00:00 AM', '-', 'SISO CHARGES FOR APRIL 2026', 'DR', '500.00', '9500.00'],
            ['2', 'S65879221', '01/05/2026', '01/05/2026 03:00:00 AM', '-', 'SGST202605026957408408', 'DR', '45.00', '9455.00'],
            ['3', 'S65879221', '01/05/2026', '01/05/2026 03:00:00 AM', '-', 'CGST202605026957408410', 'DR', '45.00', '9410.00'],
            ['4', 'S8448711', '02/05/2026', '02/05/2026 03:45:30 AM', '-', 'REVERSAL OF SI', 'DR', '410.00', '9000.00'],
            ['1', 'S8448711', '02/05/2026', '02/05/2026 03:45:30 AM', '-', 'REVERSAL OF SI', 'DR', '410.00', '9000.00'],
            ['2', 'S-BG-1', '02/05/2026', '02/05/2026 05:00:00 AM', '-', 'NTS/DE-0006BGR0105620-Commission-01-May-26 to 31-May-26', 'DR', '100.00', '8900.00'],
            ['3', 'S-NEFT-1', '03/05/2026', '03/05/2026 11:00:00 AM', '-', 'INF/NEFT/IN42615350153421/ICIC0000106/PREPAID CARD/BRIDGEANDROOFCO', 'DR', '50.00', '8850.00'],
            ['4', 'S-RET-1', '04/05/2026', '04/05/2026 12:00:00 PM', '-', 'NEFT-RETURN-IN42615350153421-BRIDGEANDROOFCOILTD-Incorrect Account Number  AC01', 'CR', '50.00', '8900.00'],
            ['5', 'S-TAX-1', '01/06/2026', '01/06/2026 01:00:00 PM', '-', 'GIB/002064611061/DTAX      /26050700184654ICIC', 'DR', '200.00', '8700.00'],
        ]);

        // Duplicate REVERSAL OF SI (410.00) must be tracked accurately without inflating unique debits
        $this->assertCount(1, $may->controls['in_file_duplicate_rows']);
        $this->assertSame('410.00', $may->controls['in_file_duplicate_debit']);
        $this->assertSame('1350.00', $may->controls['unique_debit_total']);
        $this->assertSame(['2026-06-01' => 1], $may->controls['spillover_dates']);

        $brs = app(\App\Services\BrSWorkbenchService::class);
        $analysis = $brs->analyzeStatement($may);

        $this->assertSame(8, $analysis['unique_count']);
        $this->assertSame(1, $analysis['duplicate_count']);
        $this->assertSame('90.00', $analysis['gst_itc']['itc_amount']);
        $this->assertSame('600.00', $analysis['gst_itc']['fee_amount']);
        $this->assertCount(1, $analysis['bounces']);
        $this->assertSame('IN42615350153421', $analysis['bounces'][0]['utr']);
        $this->assertSame('AC01', $analysis['bounces'][0]['reason_code']);
        $this->assertNotNull($analysis['bounces'][0]['original_source_row']);
        $this->assertSame('exact', $analysis['continuity']['prev']['status']);
        $this->assertSame('0006BGR0105620', $analysis['bg_facilities'][0]['facility_ref']);

        // Create an unmatched ERP instruction pointing to IN42615350153421 to verify 3-way statement hint + ageing
        \App\Models\ExpectedPayment::create([
            'user_id' => $this->owner->id,
            'batch_id' => 'erp-test',
            'reference' => 'IN42615350153421',
            'bank_type' => 'ICICI',
            'debit_account_no' => '00012345',
            'beneficiary_account_no' => '',
            'beneficiary_name' => 'PREPAID CARD IMPREST',
            'amount' => '50.00',
            'expected_date' => '2026-05-03',
            'status' => 'unmatched',
        ]);

        $this->actingAs($this->owner);
        $this->get(route('statements.index'))->assertOk()->assertSee('Exact match');
        $this->get(route('statements.show', [$may, 'tax_category' => 'bg_lc_charges']))->assertOk()->assertSee('0006BGR0105620');
        $this->get(route('reconciliation.index'))->assertOk()->assertSee('Cleared in Statement');

        $ceCsv = $this->get(route('statements.export-oracle-ce', $may))->assertOk()->streamedContent();
        $this->assertStringContainsString('STATEMENT_NUMBER', $ceCsv);
        $this->assertStringContainsString('0006BGR0105620', $ceCsv);

        $glCsv = $this->get(route('statements.export-gl-pack', $may))->assertOk()->streamedContent();
        $this->assertStringContainsString('Input GST Tax Credit', $glCsv);
        $this->assertStringContainsString('Bank Control Offset', $glCsv);

        $brsCsv = $this->get(route('reconciliation.export-brs'))->assertOk()->streamedContent();
        $this->assertStringContainsString('IN42615350153421', $brsCsv);
        $this->assertStringContainsString('Cleared in Statement', $brsCsv);

        $proofCsv = $this->get(route('statements.export-brs-proof', $may))->assertOk()->streamedContent();
        $this->assertStringContainsString('System BRS Calculated Proof', $proofCsv);
        $this->assertStringContainsString('EXCEPTION_REVIEW', $proofCsv);

        unset($april);
    }

    public function test_health_distinguishes_delayed_jobs_from_stalled_uploads(): void
    {
        config(['queue.worker_state_dir' => null]);
        DB::table('jobs')->insert(['queue' => 'upload-recovery', 'payload' => '{}',
            'attempts' => 0, 'available_at' => time() + 60, 'created_at' => time()]);
        $this->artisan('system:health')->assertSuccessful();
        DB::table('jobs')->update(['available_at' => time() - 600]);
        $this->artisan('system:health')->expectsOutputToContain('upload-recovery')->assertFailed();
    }

    public function test_reconciliation_jobs_can_run_independently_of_uploads(): void
    {
        config(['queue.reconciliation_queue' => 'reconciliation']);
        $this->assertSame('reconciliation', (new ReconcileBankStatement(1, 2, 3))->queue);
        $this->assertSame('reconciliation', (new \App\Jobs\ReconcilePayments(2, 3))->queue);
        $this->assertNull((new \App\Jobs\ProcessBulkFiles([1]))->queue);
        config(['queue.reconciliation_queue' => null]);
        $this->assertNull((new ReconcileBankStatement(1, 2, 3))->queue);
    }

    public function test_legacy_sequence_requires_every_paise_and_cannot_certify_or_modify_source(): void
    {
        $stmt = $this->statement([
            ['2', 'S002', '02/05/2026', '', '-', 'VENDOR B', 'DR', '100', '8700'],
            ['1', 'S001', '02/05/2026', '', '-', 'VENDOR A', 'DR', '200', '8800'],
            ['3', 'S003', '02/05/2026', '', '-', 'VENDOR C', 'DR', '100', '8600'],
        ]);
        $controls = $stmt->controls;
        unset($controls['order_basis']);
        $controls['unexplained_balance_break_rows'] = [3, 4];
        $controls['derived_opening_balance'] = '8800.00';
        $stmt->update(['controls' => $controls]);
        $service = app(\App\Services\BrSWorkbenchService::class);
        $analysis = $service->analyzeStatement($stmt);
        $this->assertSame('9000.00', $analysis['sequence_opening']);
        $this->assertSame([], $analysis['unexplained_balance_break_rows']);
        $proof = $service->buildFormalBrsProof($stmt);
        $this->assertSame('0.00', $proof['arithmetic_gap']);
        $this->assertNotSame('CERTIFIED_READY', $proof['gate']);
        $this->assertEquals($controls, $stmt->fresh()->controls);
        $stmt->lines()->where('source_sequence', '2')->update(['balance' => '8700.01']);
        $this->assertSame([3, 4], $service->analyzeStatement($stmt)['unexplained_balance_break_rows']);
    }

    public function test_zero_touch_auto_brs_pipeline_ingests_erp_and_statements_and_writes_proof_outbox(): void
    {
        $tmpRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'auto-brs-test-'.bin2hex(random_bytes(4));
        $erpMapDir = $tmpRoot.DIRECTORY_SEPARATOR.'erp_map';
        $erpCashDir = $tmpRoot.DIRECTORY_SEPARATOR.'erp_cash';
        $erpProcDir = $tmpRoot.DIRECTORY_SEPARATOR.'erp_proc';
        $erpRejDir = $tmpRoot.DIRECTORY_SEPARATOR.'erp_rej';
        $stmtIciciDir = $tmpRoot.DIRECTORY_SEPARATOR.'stmt_icici';
        $stmtSbiDir = $tmpRoot.DIRECTORY_SEPARATOR.'stmt_sbi';
        $stmtProcDir = $tmpRoot.DIRECTORY_SEPARATOR.'stmt_proc';
        $stmtRejDir = $tmpRoot.DIRECTORY_SEPARATOR.'stmt_rej';
        $outboxDir = $tmpRoot.DIRECTORY_SEPARATOR.'outbox';

        foreach ([$erpMapDir, $erpCashDir, $erpProcDir, $erpRejDir, $stmtIciciDir, $stmtSbiDir, $stmtProcDir, $stmtRejDir, $outboxDir] as $d) {
            mkdir($d, 0755, true);
        }

        config([
            'bankfiles.erp_brs.mapping_inbox' => $erpMapDir,
            'bankfiles.erp_brs.cashbook_inbox' => $erpCashDir,
            'bankfiles.erp_brs.processed' => $erpProcDir,
            'bankfiles.erp_brs.rejected' => $erpRejDir,
            'bankfiles.erp_brs.outbox' => $outboxDir,
            'bankfiles.statements.icici_inbox' => $stmtIciciDir,
            'bankfiles.statements.sbi_inbox' => $stmtSbiDir,
            'bankfiles.statements.processed' => $stmtProcDir,
            'bankfiles.statements.rejected' => $stmtRejDir,
        ]);

        try {
            $this->payment(['payment_ref_no' => 'CMS001234567890', 'invoice_id' => 'INV-AUTO-1']);

            file_put_contents($erpMapDir.DIRECTORY_SEPARATOR.'master.csv', "erp_bank_name,bank_type,account_number\nBR ICICI MAIN,ICICI,00012345\n");
            file_put_contents($erpCashDir.DIRECTORY_SEPARATOR.'cashbook.csv', "erp_bank_name,reference,expected_date,amount,beneficiary_name,beneficiary_account_no\nBR ICICI MAIN,CMS001234567890,2026-05-02,1250.00,Example Supplier,\nBR ICICI MAIN,CHQ-UNPRESENTED,2026-05-02,400.00,Pending Vendor,\n");
            file_put_contents($stmtIciciDir.DIRECTORY_SEPARATOR.'stmt.csv', "Transactions List - EXAMPLE (INR) - 00012345\nNo.,Transaction ID,Value Date,Txn Posted Date,ChequeNo.,Description,Cr/Dr,Transaction Amount(INR),Available Balance(INR)\n1,S001,02/05/2026,02/05/2026 10:00:00 AM,-,CMS/001234567890/EXAMPLE,DR,1250.00,8750.00\n");

            // An uploader cannot import mappings. No certification may exist after a failed stage.
            $this->artisan('brs:auto-run', ['--user' => $this->owner->email, '--export' => true])
                ->assertExitCode(1);
            $this->assertSame([], glob($outboxDir.DIRECTORY_SEPARATOR.'brs-proof-*.csv'));
            $this->owner->forceFill(['role'=>'ADMIN'])->save();
            $this->artisan('brs:auto-run', ['--user' => $this->owner->email, '--export' => true])
                ->assertExitCode(1); // Missing source balances must remain a critical variance.

            $this->assertDatabaseHas('expected_payments', ['reference' => 'CMS001234567890', 'status' => 'matched']);
            $this->assertDatabaseHas('expected_payments', ['reference' => 'CHQ-UNPRESENTED', 'status' => 'unmatched']);
            $this->assertDatabaseHas('bank_statements', ['account_number' => '00012345', 'status' => 'completed']);
            $this->assertDatabaseHas('bank_statement_lines', ['statement_transaction_id' => 'S001', 'status' => 'matched']);

            $outFiles = glob($outboxDir.DIRECTORY_SEPARATOR.'brs-proof-*.csv') ?: [];
            $this->assertCount(1, $outFiles);
            $csv = file_get_contents($outFiles[0]);
            $this->assertStringNotContainsString('CERTIFIED_READY', $csv);
            $this->assertStringContainsString('EXCEPTION_REVIEW', $csv);
            $this->assertStringContainsString('-400.00', $csv);
            $this->assertDatabaseCount('direct_brs_sessions', 1);
            $this->artisan('brs:auto-run', ['--user' => $this->owner->email])->assertExitCode(1);
            $this->assertDatabaseCount('direct_brs_sessions', 1);
            $blocked = $this->statement([['1', 'SEPT', '02/09/2026', '', '-', 'VENDOR', 'DR', '100', '1000']]);
            $blocked->update(['status' => 'completed']);
            $this->artisan('brs:auto-run', ['--user' => $this->owner->email, '--export' => true])->assertExitCode(1);
            $report = $outboxDir.'/exceptions/brs-exceptions-id'.$blocked->id.'.csv';
            $this->assertFileExists($report);
            $this->assertStringContainsString('CERTIFICATION WITHHELD', file_get_contents($report));
            $this->assertCount(1, glob($outboxDir.'/brs-proof-*.csv'));
            $audit = \App\Models\AuditLog::where('action', 'brs_auto_pipeline_run')->latest('id')->first();
            $this->assertSame(2, $audit->metadata['accounts_evaluated']);
            $row = collect($audit->metadata['summary'])->firstWhere('statement_id', $blocked->id);
            $this->assertNull($row['outbox_file']);
            $this->assertSame(basename($report), $row['exception_file']);
        } finally {
            \Illuminate\Support\Facades\File::deleteDirectory($tmpRoot);
        }
    }

    public function test_statement_matches_sbi_cbs_padding_without_reusing_it_as_a_new_account(): void
    {
        $s = $this->statement();
        $s->update(['bank_type' => 'SBI', 'account_number' => '00000010945133624']);
        $payment = $this->payment(['debit_account_no' => '10945133624']);
        $payment->file->update(['bank_type' => 'SBI']);
        $this->assertSame('matched', $this->runStatement($s)->status);
        $s->update(['account_number' => '10945133624']);
        $this->assertSame('matched', $this->runStatement($s)->status);
        $this->assertSame(1, DB::table('statement_payment_claims')->count());
    }

    public function test_later_rejection_cannot_disappear_when_the_payment_reference_or_date_changes(): void
    {
        $s = $this->statement();
        $identity = str_repeat('d', 64);
        $this->payment(['payment_identity' => $identity]);
        $this->payment(['payment_identity' => $identity, 'payment_ref_no' => 'CMS008888888888',
            'liquidation_date' => '2026-05-20', 'bank_status' => 'FAIL']);
        $line = $this->runStatement($s);
        $this->assertSame('payment_status', $line->status);
        $this->assertNull($line->bank_transaction_id);
        $this->assertDatabaseCount('statement_payment_claims', 0);
    }

    public function test_one_debit_cannot_clear_two_erp_instructions_or_another_bank_in_workbench_totals(): void
    {
        $s = $this->statement();
        $service = app(\App\Services\BrSWorkbenchService::class);
        $row = ['user_id' => $this->owner->id, 'batch_id' => 'verify', 'reference' => 'CMS001234567890',
            'bank_type' => 'SBI', 'debit_account_no' => '00012345', 'amount' => '1250.00',
            'beneficiary_name' => 'Example Supplier', 'beneficiary_account_no' => '', 'expected_date' => '2026-05-02', 'status' => 'unmatched'];
        $first = \App\Models\ExpectedPayment::create($row);
        $this->assertSame(0, $service->erpCashBookAnalytics($this->owner)['cleared_stmt_only_count']);
        $first->update(['bank_type' => 'ICICI']);
        $this->assertSame(1, $service->erpCashBookAnalytics($this->owner)['cleared_stmt_only_count']);
        \App\Models\ExpectedPayment::create(array_replace($row, ['bank_type' => 'ICICI', 'batch_id' => 'another', 'reference' => 'CMS/001234567890']));
        $this->assertSame(0, $service->erpCashBookAnalytics($this->owner)['cleared_stmt_only_count']);
        $this->assertSame(2, $service->buildFormalBrsProof($s)['erp_unpresented_count']);
    }

    public function test_statement_rerun_preserves_parser_balance_break_neighbours_in_posting_order(): void
    {
        $s = $this->statement([
            ['1', 'S1', '02/05/2026', '', '-', 'CMS/001234567890/EXAMPLE', 'DR', '1250', '8750'],
            ['2', 'S2', '02/05/2026', '', '-', 'OTHER', 'DR', '250', '8500'],
            ['3', 'S3', '02/05/2026', '', '-', 'OTHER', 'DR', '100', '8400'],
        ]);
        $s->update(['controls' => array_replace($s->controls, [
            'balance_break_rows' => [5], 'balance_review_rows' => [5, 3], 'order_basis' => 'posted_timestamp',
        ])]);
        $this->payment();
        $this->assertSame('review', $this->runStatement($s)->status);
        $this->assertEqualsCanonicalizing([3, 5], $s->fresh()->controls['balance_review_rows']);
    }
}
