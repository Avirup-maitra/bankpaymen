<?php

namespace Tests\Feature;

use App\Models\AccessProfile;
use App\Models\AuditLog;
use App\Models\BankFile;
use App\Models\BankStatement;
use App\Models\BankTransaction;
use App\Models\DirectBrsSession;
use App\Models\ErpCashBook;
use App\Models\User;
use App\Services\BrsAgeingAndBounceService;
use App\Services\BrsAuditTrailService;
use App\Services\BulkUserImportService;
use App\Services\PaymentReport;
use App\Services\StatementReferences;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LocalHardeningCompletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_scientific_notation_helper_and_sql_avoid_false_positives(): void
    {
        $this->assertTrue(PaymentReport::hasScientificNotation('1.23E+11'));
        $this->assertTrue(PaymentReport::hasScientificNotation('1E12'));
        $this->assertTrue(PaymentReport::hasScientificNotation('00012345', '1E-5'));
        $this->assertFalse(PaymentReport::hasScientificNotation('00012345', 'NEFT-E-1', 'E+REF'));

        $file = BankFile::create([
            'original_filename' => 'sci.xlsx', 'stored_path' => 'test/sci.xlsx', 'source_type' => 'MANUAL',
            'received_at' => now(), 'file_hash' => str_repeat('a', 64),
            'bank_type' => 'SBI', 'status' => 'PROCESSED', 'created_by' => User::factory()->create()->id,
        ]);
        $ok = BankTransaction::create([
            'bank_file_id' => $file->id, 'row_number' => 1, 'debit_account_no' => 'NEFT-E-1', 'beneficiary_account_no' => '00012345',
            'amount' => '100.00', 'bank_status' => 'PAID', 'import_status' => 'OK', 'transaction_date' => '2026-05-01',
        ]);
        $sci = BankTransaction::create([
            'bank_file_id' => $file->id, 'row_number' => 2, 'debit_account_no' => '1.23E+11', 'beneficiary_account_no' => '00012345',
            'amount' => '100.00', 'bank_status' => 'PAID', 'import_status' => 'OK', 'transaction_date' => '2026-05-01',
        ]);
        $sciPlain = BankTransaction::create([
            'bank_file_id' => $file->id, 'row_number' => 3, 'debit_account_no' => '1E12', 'beneficiary_account_no' => '00012345',
            'amount' => '100.00', 'bank_status' => 'PAID', 'import_status' => 'OK', 'transaction_date' => '2026-05-01',
        ]);

        $outcomes = BankTransaction::query()
            ->whereIn('id', [$ok->id, $sci->id, $sciPlain->id])
            ->select('id')
            ->selectRaw(PaymentReport::outcomeSql().' as outcome')
            ->pluck('outcome', 'id');

        $this->assertSame('paid', $outcomes[$ok->id]);
        $this->assertSame('invalid', $outcomes[$sci->id]);
        $this->assertSame('invalid', $outcomes[$sciPlain->id]);
    }

    public function test_statement_references_indexes_long_utr_credited_with_and_without_prefix(): void
    {
        $long = new BankTransaction(['utr_bank_remarks' => 'UTR1234567890-Credited on 2026-11-07']);
        $longKeys = StatementReferences::paymentLookups($long);
        $this->assertArrayHasKey('UTR:UTR1234567890', $longKeys);
        $this->assertArrayHasKey('UTR:1234567890', $longKeys);

        $short = new BankTransaction(['utr_bank_remarks' => 'UTR123456-Credited on 2026-11-07']);
        $shortKeys = StatementReferences::paymentLookups($short);
        $this->assertArrayHasKey('UTR:UTR123456', $shortKeys);
        $this->assertArrayNotHasKey('UTR:123456', $shortKeys);
    }

    public function test_password_reset_does_not_leak_reuse_history_for_invalid_token(): void
    {
        $user = User::factory()->create(['email' => 'target@example.test', 'password' => Hash::make('OldPass#1234')]);

        $response = $this->from('/reset-password/bad-token')->post('/reset-password', [
            'token' => 'invalid-token',
            'email' => $user->email,
            'password' => 'OldPass#1234',
            'password_confirmation' => 'OldPass#1234',
        ]);

        $response->assertSessionHasErrors('email');
        $response->assertSessionDoesntHaveErrors('password');
        $this->assertSame(0, AuditLog::where('action', 'password_reuse_blocked')->count());
    }

    public function test_self_registration_does_not_apply_superuser_default_profile(): void
    {
        config(['auth.allow_registration' => true]);
        AccessProfile::query()->update(['is_default' => false]);
        AccessProfile::create([
            'name' => 'Temp Default Super',
            'base_role' => 'SUPERUSER',
            'permission_overrides' => [],
            'is_default' => true,
        ]);

        $this->post('/register', [
            'name' => 'Self Registered',
            'email' => 'self@example.test',
            'password' => 'Strong#Pass9912',
            'password_confirmation' => 'Strong#Pass9912',
        ])->assertRedirect();

        $user = User::where('email', 'self@example.test')->firstOrFail();
        $this->assertNotSame('SUPERUSER', $user->role);
        $this->assertNotSame('ADMIN', $user->role);
    }

    public function test_bulk_user_import_enforces_password_defaults_on_csv_passwords(): void
    {
        $admin = User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);
        $csv = "employee_no,name,email,password\nE1001,Weak User,weak@example.test,alllowercase\nE1002,Strong User,strong@example.test,Strong#Pass9912\n";
        $file = UploadedFile::fake()->createWithContent('users.csv', $csv);

        $result = app(BulkUserImportService::class)->import($file, null, null, $admin, false, true);

        $this->assertSame(1, $result['created']);
        $this->assertSame(1, $result['skipped']);
        $this->assertDatabaseMissing('users', ['employee_no' => 'E1001']);
        $this->assertDatabaseHas('users', ['employee_no' => 'E1002']);
    }

    public function test_preflight_reports_actual_rows_duplicates_and_fails_on_balance_breaks_and_wrong_bank(): void
    {
        $user = User::factory()->create(['role' => 'SUPERUSER', 'is_active' => true]);
        $erp = UploadedFile::fake()->createWithContent('erp.csv', implode("\n", [
            'BANK NAME:,ERP SBI',
            'Invoice Num,Invoice Date,Vendor Name,Check Number,Debit,Credit,Description',
            'INV-1,2026-05-01,SUPPLIER,CHK1,100.00,,Payment',
        ]));
        $dupLine = '2,S1,02/05/2026,02/05/2026 10:00:00 AM,-,OTHER,DR,100.00,900.00';
        $stmt = UploadedFile::fake()->createWithContent('stmt.csv', implode("\n", [
            'Account Number:,_00000010945133624',
            'IFS Code:,SBIN0007502',
            'No.,Transaction ID,Value Date,Txn Posted Date,ChequeNo.,Description,Cr/Dr,Transaction Amount(INR),Available Balance(INR)',
            '1,S0,01/05/2026,01/05/2026 10:00:00 AM,-,OPENING,CR,1000.00,1000.00',
            $dupLine,
            '3,S2,03/05/2026,03/05/2026 10:00:00 AM,-,BREAK,DR,100.00,799.00',
            $dupLine,
        ]));

        $res = $this->actingAs($user)->postJson(route('brs.preflight'), [
            'bank_type' => 'ICICI',
            'erp_file' => $erp,
            'statement_file' => $stmt,
        ])->assertOk()->json();

        $this->assertFalse($res['ok']);
        $this->assertSame('SBI', $res['detected_bank_type']);
        $this->assertSame(4, $res['statement_rows']);
        $this->assertSame(1, $res['duplicates']);
        // In source_row order both row 3 (expected 800, actual 799) and trailing dup row 4 (after 03/05) are flagged.
        $this->assertSame(2, $res['balance_breaks']);
    }

    public function test_supersede_blocks_approved_session_and_bounce_audit_label_matches_trail(): void
    {
        $owner = User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);
        $book = ErpCashBook::create([
            'user_id' => $owner->id, 'batch_id' => 'batch-1', 'erp_bank_name' => 'ERP SBI', 'bank_type' => 'SBI', 'account_number' => '00000010945133624',
            'original_filename' => 'erp.csv', 'file_hash' => str_repeat('b', 64), 'payment_side' => 'debit',
            'date_from' => '2026-05-01', 'date_to' => '2026-05-31', 'controls' => [],
        ]);
        $statement = BankStatement::create([
            'user_id' => $owner->id, 'bank_type' => 'SBI', 'account_number' => '00000010945133624',
            'original_filename' => 'stmt.csv', 'stored_path' => 'test/stmt.csv', 'file_hash' => str_repeat('c', 64), 'status' => 'completed',
            'date_from' => '2026-05-01', 'date_to' => '2026-05-31', 'row_count' => 1, 'debit_total' => '0.00', 'credit_total' => '100.00', 'controls' => [],
        ]);
        $lineId = DB::table('bank_statement_lines')->insertGetId([
            'bank_statement_id' => $statement->id, 'source_row' => 1, 'value_date' => '2026-05-02',
            'narration' => 'RTGS RETURNED BOUNCE', 'direction' => 'CR', 'amount' => '100.00',
            'balance' => '1100.00', 'references' => '[]', 'identity_hash' => str_repeat('d', 64),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $session = DirectBrsSession::create([
            'user_id' => $owner->id, 'erp_cash_book_id' => $book->id, 'bank_statement_id' => $statement->id,
            'date_tolerance' => 3, 'status' => 'TALLIED', 'close_status' => 'APPROVED', 'summary' => [],
        ]);
        DB::table('direct_brs_line_states')->insert([
            'direct_brs_session_id' => $session->id, 'bank_statement_line_id' => $lineId,
            'brs_status' => 'unbooked_bounce', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($owner)->post(route('statements.supersede', $statement))
            ->assertSessionHasErrors('statement');
        $this->assertSame('completed', $statement->fresh()->status);

        $raised = app(BrsAgeingAndBounceService::class)->raiseBounceExceptionCases($session, $owner);
        $this->assertSame(1, $raised);
        $this->assertArrayHasKey('direct_brs_bounces_raised', BrsAuditTrailService::ACTION_LABELS);
        $this->assertSame(1, AuditLog::where('action', 'direct_brs_bounces_raised')->where('entity_id', $session->id)->count());
    }
}
