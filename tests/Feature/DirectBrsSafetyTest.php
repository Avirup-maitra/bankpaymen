<?php

namespace Tests\Feature;

use App\Models\BankAccountMapping;
use App\Models\BankFile;
use App\Models\BankStatement;
use App\Models\BankTransaction;
use App\Models\ErpCashBook;
use App\Models\ErpCashBookEntry;
use App\Models\User;
use App\Services\BankStatementImport;
use App\Services\BankStatementParser;
use App\Services\DirectBrsPaymentBridge;
use App\Services\PaymentHistory;
use App\Services\PaymentSettlementIndex;
use App\Services\DirectBrsReconciliationService;
use App\Services\ErpCashBookImportService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DirectBrsSafetyTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private const REF = '001234567890';

    protected function setUp(): void
    {
        parent::setUp();
        // Historical review mode remains supported for archived runs and approval regression coverage.
        config()->set('bankfiles.icici_automatic_brs', false);
        Storage::fake('local');
        $this->owner = User::factory()->create(['role' => 'UPLOADER', 'is_active' => true]);
        BankAccountMapping::create(['user_id' => $this->owner->id, 'erp_bank_name' => 'ICICI TEST',
            'bank_type' => 'ICICI', 'account_number' => '00012345']);
    }

    private function book(array $entries = [], string $opening = '1000.00', ?string $closing = null): ErpCashBook
    {
        $entries = $entries ?: [['INV-1', '2026-05-02', 'SUPPLIER', self::REF, '100.00', '', '']];
        $p = BankStatementParser::paise($opening);
        foreach ($entries as $entry) {
            $p -= BankStatementParser::paise(Money::parse($entry[4] ?: '0'));
            $p += BankStatementParser::paise(Money::parse($entry[5] ?: '0'));
        }
        $rows = [
            ['CASH BOOK FOR PERIOD FROM 01-May-26 TO 30-Jun-26'],
            ['OPENING BALANCE:', $opening, 'BANK NAME: ICICI TEST'],
            ['Invoice Num', 'Invoice Date', 'Vendor Name', 'Check Number', 'Debit', 'Credit', 'Description'],
            ...$entries, ['CLOSING BALANCE:', $closing ?? BankStatementParser::decimal($p)],
        ];

        return app(ErpCashBookImportService::class)->importCashBookDetailed($this->owner, $rows, (string) Str::uuid(), 'book.xls',
            'debit', true, null, 'MANUAL', false)['cash_book'];
    }

    private function statement(array $entries = [], string $title = 'EXAMPLE'): BankStatement
    {
        $entries = $entries ?: [['1', 'S001', '02/05/2026', '02/05/2026 10:00:00 AM', '-', 'CMS/'.self::REF.'/SUPPLIER', 'DR', '100.00', '900.00']];
        $h = fopen('php://temp', 'w+');
        fputcsv($h, ['Transactions List - '.$title.' (INR) - 00012345']);
        fputcsv($h, ['No.', 'Transaction ID', 'Value Date', 'Txn Posted Date', 'ChequeNo.', 'Description', 'Cr/Dr', 'Transaction Amount(INR)', 'Available Balance(INR)']);
        foreach ($entries as $entry) {
            fputcsv($h, $entry);
        }
        rewind($h);
        $file = UploadedFile::fake()->createWithContent('statement.csv', stream_get_contents($h));
        fclose($h);

        return app(BankStatementImport::class)->import($this->owner, [$file], 'ICICI')[0];
    }

    private function runBrs(ErpCashBook $book, BankStatement $statement, int $tolerance = 3, ?string $from = null, ?string $to = null)
    {
        return app(DirectBrsReconciliationService::class)->reconcile($book, $statement, $this->owner, $tolerance, $from, $to);
    }

    private function response(array $attributes = [], ?User $owner = null): BankTransaction
    {
        $file = BankFile::create(['created_by' => ($owner ?? $this->owner)->id, 'bank_type' => 'ICICI', 'original_filename' => 'response.csv',
            'stored_path' => 'test', 'source_type' => 'MANUAL', 'received_at' => now(), 'file_hash' => bin2hex(random_bytes(32))]);

        return BankTransaction::create(array_replace(['bank_file_id' => $file->id, 'row_number' => 1, 'debit_account_no' => '00012345',
            'beneficiary_account_no' => '9999999', 'beneficiary_name' => 'SUPPLIER', 'payment_ref_no' => 'CMS'.self::REF,
            'instrument_no' => 'CHECK99', 'transaction_date' => '2026-05-02', 'amount' => '100.00',
            'invoice_id' => 'INV-1', 'bank_status' => 'Paid', 'import_status' => 'OK'], $attributes));
    }

    private function settlementBatch(): BankFile
    {
        $first = $this->response(['transaction_id' => 'BATCH-77', 'utr_bank_remarks' => 'ICIC123456789001',
            'payment_ref_no' => 'CMS000000000001']);
        foreach ([2, 3] as $n) {
            $row = $first->replicate();
            $row->fill(['row_number' => $n, 'invoice_id' => 'INV-'.$n, 'payment_ref_no' => 'CMS00000000000'.$n,
                'utr_bank_remarks' => 'ICIC12345678900'.$n])->save();
        }
        PaymentHistory::indexFile($first->file);

        return $first->file;
    }

    public function test_independent_settlements_keep_one_correction_history_and_never_reuse_a_payment(): void
    {
        $file = $this->settlementBatch();
        $this->assertSame(1, $file->transactions()->distinct()->count('payment_identity'));
        $this->assertSame(3, $file->transactions()->where('distinct_settlement', true)->count());
        $latest = BankTransaction::query();
        PaymentHistory::latest($latest);
        $this->assertSame(3, $latest->count());
        $this->assertSame(0, app(PaymentSettlementIndex::class)->scan(null, true)['changes']);
        $book = $this->book(array_map(fn ($n) => ['INV-'.$n, '2026-05-02', 'SUPPLIER', 'CHECK99', '100', '', ''], [1, 2, 3]));
        $statement = $this->statement();
        $bridge = app(DirectBrsPaymentBridge::class);
        $result = $bridge->build($statement, $book->entries, 3);
        $this->assertSame(3, $result['linked_erp_rows']);
        $this->assertCount(3, array_unique(array_column($result['entries'], 'payment_id')));
        $this->assertSame(30000, array_sum(array_map(fn ($row) => BankStatementParser::paise($row['amount']), $result['entries'])));

        $rejected = $this->response(['transaction_id' => 'BATCH-77', 'invoice_id' => 'CHANGED',
            'instrument_no' => 'CHANGED', 'payment_ref_no' => 'CHANGED', 'bank_status' => 'Rejected']);
        PaymentHistory::indexFile($rejected->file);
        $this->assertSame([$rejected->id], $latest->pluck('id')->all());
        $result = $bridge->build($statement, $book->entries, 3);
        $this->assertSame([], $result['entries']);
        $this->assertCount(3, $result['unpaid_entries']);
    }

    public function test_repeated_utr_or_unpaid_member_cannot_split_history(): void
    {
        $file = $this->settlementBatch();
        $row = $file->transactions()->latest('id')->first();
        $row->update(['utr_bank_remarks' => 'ICIC123456789001']);
        PaymentHistory::indexFile($file);
        $this->assertFalse($file->transactions()->where('distinct_settlement', true)->exists());
        $row->update(['utr_bank_remarks' => 'ICIC123456789003', 'bank_status' => 'Pending']);
        PaymentHistory::indexFile($file);
        $this->assertFalse($file->transactions()->where('distinct_settlement', true)->exists());
    }

    public function test_missing_account_master_cannot_infer_mapping_from_selected_statement(): void
    {
        BankAccountMapping::query()->delete();
        $book = $this->book();
        $this->expectException(ValidationException::class);
        $this->runBrs($book, $this->statement());
    }

    public function test_bank_type_must_match_even_when_account_digits_are_identical(): void
    {
        $book = $this->book();
        $statement = $this->statement();
        $statement->update(['bank_type' => 'SBI']);
        $this->expectException(ValidationException::class);
        $this->runBrs($book, $statement);
    }

    public function test_competing_erp_entries_never_claim_the_same_bank_row_by_iteration_order(): void
    {
        $book = $this->book([
            ['INV-1', '2026-05-02', 'SUPPLIER', self::REF, '100', '', ''],
            ['INV-2', '2026-05-02', 'SUPPLIER', self::REF, '100', '', ''],
        ]);
        $run = $this->runBrs($book, $this->statement());
        $this->assertSame(0, $run->matched_count);
        $this->assertSame(2, ErpCashBookEntry::forBrsSession($run)->where('result.brs_status', 'ambiguous')->count());
        $this->assertSame('0.00', $run->proof_difference);
        $this->assertSame('DISCREPANCIES_FOUND', $run->status, json_encode($run->summary));
    }

    public function test_padded_batch_is_review_only_and_every_batch_member_must_meet_date_tolerance(): void
    {
        $book = $this->book([
            ['INV-1', '2026-05-02', 'SUPPLIER', ltrim(self::REF, '0'), '60', '', ''],
            ['INV-2', '2026-05-02', 'SUPPLIER', ltrim(self::REF, '0'), '40', '', ''],
        ]);
        $run = $this->runBrs($book, $this->statement());
        $this->assertSame(0, $run->matched_count);
        $this->assertSame(2, ErpCashBookEntry::forBrsSession($run)->where('result.brs_status', 'review')->count());
        $wide = $this->book([
            ['INV-3', '2026-05-01', 'SUPPLIER', self::REF, '60', '', ''],
            ['INV-4', '2026-05-08', 'SUPPLIER', self::REF, '40', '', ''],
        ]);
        $run = $this->runBrs($wide, $this->statement(), 3, '2026-05-01', '2026-05-08');
        $this->assertSame(0, $run->matched_count);
        $this->assertSame(0, ErpCashBookEntry::forBrsSession($run)->where('result.brs_status', 'batch_matched')->count());
    }

    public function test_nonzero_and_unknown_proofs_cannot_be_tallied_even_if_all_transactions_match(): void
    {
        $book = $this->book(opening: '1100.00');
        $run = $this->runBrs($book, $this->statement());
        $this->assertSame(1, $run->matched_count);
        $this->assertSame('-100.00', $run->proof_difference);
        $this->assertSame('CRITICAL_VARIANCE', $run->status, json_encode($run->summary));
        $book->update(['opening_balance' => null]);
        $run = $this->runBrs($book, $this->statement());
        $this->assertNull($run->proof_difference);
        $this->assertSame('CRITICAL_VARIANCE', $run->status, json_encode($run->summary));
    }

    public function test_printed_erp_closing_failure_is_not_hidden_by_computed_cutoff_balance(): void
    {
        $run = $this->runBrs($this->book(closing: '950.00'), $this->statement());
        $this->assertSame('0.00', $run->proof_difference);
        $this->assertSame('-50.00', $run->summary['erp_source_difference']);
        $this->assertSame('CRITICAL_VARIANCE', $run->status, json_encode($run->summary));
    }

    public function test_monthly_cutoff_uses_prior_erp_movements_and_excludes_next_month_bank_rows(): void
    {
        $book = $this->book([
            ['EARLIER', '2026-05-01', 'OTHER', 'EARLIER1', '50', '', ''],
            ['INV-1', '2026-05-31', 'SUPPLIER', self::REF, '100', '', ''],
            ['LATER', '2026-06-01', 'OTHER', 'LATER001', '25', '', ''],
        ]);
        $bank = $this->statement([
            ['1', 'S001', '31/05/2026', '', '-', 'CMS/'.self::REF.'/SUPPLIER', 'DR', '100', '850'],
            ['2', 'S002', '01/06/2026', '', '-', 'CMS/009999999999/OTHER', 'DR', '25', '825'],
        ]);
        $run = $this->runBrs($book, $bank);
        $this->assertSame('2026-05-31', $run->summary['period_to']);
        $this->assertSame('950.00', $run->summary['erp_opening']);
        $this->assertSame('850.00', $run->erp_closing_balance);
        $this->assertSame('850.00', $run->bank_closing_balance);
        $this->assertSame(1, $run->summary['bank_outside_period']);
        $this->assertSame(2, $run->summary['erp_outside_period']);
        $this->assertSame('TALLIED', $run->status, json_encode($run->summary));
    }

    public function test_rerun_preserves_old_session_results_and_review_notes(): void
    {
        $book = $this->book();
        $bank = $this->statement();
        $first = $this->runBrs($book, $bank);
        $entry = $book->entries()->first();
        app(DirectBrsReconciliationService::class)->resolveErpDiscrepancy($first, $entry, 'approved', 'First run reviewed', $this->owner);
        $bank2 = $this->statement([['1', 'OTHER', '02/05/2026', '', '-', 'UNRELATED', 'DR', '20', '980']]);
        $second = $this->runBrs($book, $bank2);
        $this->assertSame('matched', ErpCashBookEntry::forBrsSession($first)->first()->brs_status);
        $this->assertSame('First run reviewed', ErpCashBookEntry::forBrsSession($first)->first()->review_note);
        $this->assertSame('unpresented', ErpCashBookEntry::forBrsSession($second)->first()->brs_status);
        $this->owner->forceFill(['role' => 'SUPERUSER'])->save();
        $this->actingAs($this->owner)->get(route('brs.show', [$first, 'tab' => 'matched']))->assertOk()->assertSee('First run reviewed');
        $csv = $this->get(route('brs.export', $first))->assertOk()->streamedContent();
        $this->assertStringContainsString('First run reviewed', $csv);
        $this->assertStringContainsString('Matched with Statement', $csv);
    }

    public function test_existing_payment_response_links_invoice_to_typed_cms_and_retains_evidence(): void
    {
        $book = $this->book([['INV-1', '2026-05-02', 'SUPPLIER', 'CHECK99', '100', '', '']]);
        $payment = $this->response();
        $run = $this->runBrs($book, $this->statement());
        $entry = ErpCashBookEntry::forBrsSession($run)->first();
        $this->assertSame(1, $run->matched_count);
        $this->assertSame('payment_response_bridge', $entry->match_rule);
        $this->assertSame($payment->id, $entry->match_evidence['payment_bridge']['payment_id']);
        $this->assertSame('TALLIED', $run->status, json_encode($run->summary));
    }

    public function test_bridge_rejects_wrong_owner_account_amount_and_newest_rejected_response(): void
    {
        $book = $this->book([['INV-1', '2026-05-02', 'SUPPLIER', 'CHECK99', '100', '', '']]);
        $bank = $this->statement();
        $this->response([], User::factory()->create());
        $this->response(['debit_account_no' => '0012345']);
        $wrong = $this->response(['amount' => '101.00']);
        $this->assertSame(0, $this->runBrs($book, $bank)->matched_count);
        $wrong->delete();
        $identity = hash('sha256', 'same-payment');
        $this->response(['payment_identity' => $identity]);
        $this->response(['payment_identity' => $identity, 'bank_status' => 'Rejected']);
        $this->assertSame(0, $this->runBrs($book, $bank)->matched_count);
    }

    public function test_cross_file_duplicates_remain_in_selected_book_and_source_gaps_require_review(): void
    {
        $book = $this->book();
        $this->statement();
        $copy = $this->statement(title: 'SECOND COPY');
        $this->assertNotNull($copy->lines()->first()->duplicate_of_id);
        $this->assertSame(1, $this->runBrs($book, $copy)->matched_count);
        $bad = $this->statement([
            ['1', 'S000', '01/05/2026', '', '-', 'OTHER', 'CR', '10', '1000'],
            ['2', 'S001', '02/05/2026', '', '-', 'CMS/'.self::REF.'/SUPPLIER', 'DR', '100', '899'],
        ]);
        $run = $this->runBrs($book, $bad);
        $this->assertSame(0, $run->matched_count);
        $this->assertSame('CRITICAL_VARIANCE', $run->status, json_encode($run->summary));
        $this->assertCount(1, $run->summary['balance_breaks']);
    }

    public function test_import_is_atomic_and_reimport_cannot_reverse_payment_column(): void
    {
        $book = $this->book();
        $before = DB::table('expected_payments')->count();
        try {
            $this->book([
                ['NEW', '2026-05-02', 'SUPPLIER', 'VALID999', '100', '', ''],
                ['BAD', 'invalid date', 'SUPPLIER', 'INVALID9', '100', '', ''],
            ]);
            $this->fail('Invalid row must reject the entire import.');
        } catch (\RuntimeException $e) {
            $this->assertSame($before, DB::table('expected_payments')->count());
            $this->assertSame(1, ErpCashBook::count());
        }
        $book->update(['payment_side' => 'credit']);
        $this->expectException(\RuntimeException::class);
        $this->book();
    }

    public function test_latest_identity_outcome_is_checked_even_if_rejection_changes_invoice_and_check(): void
    {
        $book = $this->book([['INV-1', '2026-05-02', 'SUPPLIER', 'CHECK99', '100', '', '']]);
        $identity = hash('sha256', 'corrected-response');
        $this->response(['payment_identity' => $identity]);
        $this->response(['payment_identity' => $identity, 'invoice_id' => 'CHANGED', 'instrument_no' => 'CHANGED',
            'customer_ref_no' => 'CHANGED', 'payment_ref_no' => 'CHANGED', 'bank_status' => 'Rejected']);
        $this->assertSame(0, $this->runBrs($book, $this->statement())->matched_count);
    }

    public function test_untyped_numeric_response_bridge_is_visible_but_needs_review(): void
    {
        $book = $this->book([['INV-1', '2026-05-02', 'SUPPLIER', 'CHECK99', '100', '', '']]);
        $payment = $this->response(['payment_ref_no' => self::REF]);
        $run = $this->runBrs($book, $this->statement());
        $result = ErpCashBookEntry::forBrsSession($run)->first();
        $this->assertSame(0, $run->matched_count);
        $this->assertSame('review', $result->brs_status);
        $this->assertSame('payment_response_review', $result->match_rule);
        $this->assertSame($payment->id, $result->match_evidence['payment_bridge']['payment_id']);
    }

    public function test_distinct_unindexed_responses_are_not_invented_as_one_payment_history(): void
    {
        $book = $this->book([['INV-1', '2026-05-02', 'SUPPLIER', 'CHECK99', '100', '', '']]);
        $this->response();
        $this->response();
        $this->assertSame(0, $this->runBrs($book, $this->statement())->matched_count);
    }

    public function test_typed_reference_conflicts_prevent_automatic_matching(): void
    {
        $book = $this->book([['INV-1', '2026-05-02', 'SUPPLIER', self::REF, '100', '', 'UTR IN42615350159999']]);
        $bank = $this->statement([['1', 'S001', '02/05/2026', '', '-', 'CMS/'.self::REF.'/UTR IN42615350158888', 'DR', '100', '900']]);
        $run = $this->runBrs($book, $bank);
        $this->assertSame(0, $run->matched_count);
        $this->assertSame('review', ErpCashBookEntry::forBrsSession($run)->first()->brs_status);
    }

    public function test_excessive_shared_references_cannot_be_sliced_into_a_false_unique_match(): void
    {
        $rows = [];
        for ($i = 1; $i <= 60; $i++) {
            $rows[] = [(string) $i, 'S'.$i, '02/05/2026', '', '-', 'CMS/'.self::REF.'/SUPPLIER', 'DR', '100',
                BankStatementParser::decimal(1000000 - 10000 * $i)];
        }
        $book = $this->book();
        $run = $this->runBrs($book, $this->statement($rows));
        $this->assertSame(0, $run->matched_count);
        $this->assertSame(1, $run->summary['reference_candidate_limit_rows']);
        $this->assertSame('ambiguous', ErpCashBookEntry::forBrsSession($run)->first()->brs_status);
        $this->assertSame(60, $run->lineStates()->where('brs_status', 'ambiguous')->count());
    }

    private function reviewRun()
    {
        return $this->runBrs($this->book([['INV-1', '2026-05-02', 'SUPPLIER', 'CHECK99', '100', '', '']]), $this->statement());
    }

    private function checker(): User
    {
        return User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);
    }

    private function confirm($run, User $checker, ?string $token = null): int
    {
        return app(DirectBrsReconciliationService::class)->approveAllReviewedMatches($run, null, 'Independently checked source documents', $checker,
            $token ?? app(\App\Services\BrsApprovalEvidence::class)->token($run));
    }

    public function test_exact_paise_parsing_does_not_treat_integer_rupees_as_paise(): void
    {
        $this->assertSame(10000, BankStatementParser::paise('100'));
        $this->assertSame(-4, BankStatementParser::paise('-.04'));
        $this->assertSame(10000001, BankStatementParser::paise('1,00,000.01'));
        $this->expectException(\InvalidArgumentException::class);
        BankStatementParser::paise('1E+11');
    }

    public function test_cutoff_opening_does_not_double_count_first_selected_balance_break(): void
    {
        $book = $this->book([
            ['INV-A', '2026-05-01', 'SUPPLIER', 'CHECK1', '100', '', ''],
            ['INV-B', '2026-05-02', 'SUPPLIER', 'CHECK2', '100', '', ''],
        ]);
        $bank = $this->statement([
            ['1', 'S1', '01/05/2026', '', '-', 'OTHER', 'DR', '100', '900'],
            ['2', 'S2', '02/05/2026', '', '-', 'OTHER', 'DR', '100', '900'],
        ]);
        $run = $this->runBrs($book, $bank, 3, '2026-05-02', '2026-05-02');
        $this->assertSame('900.00', $run->summary['bank_opening']);
        $this->assertSame('0.00', $run->summary['opening_difference']);
        $this->assertSame('100.00', $run->summary['statement_breaks_total']);
        $this->assertSame('0.00', $run->summary['adjusted_proof_difference']);
        $this->assertSame('CRITICAL_VARIANCE', $run->status);
    }

    public function test_nonconsecutive_duplicate_does_not_change_proof(): void
    {
        $row = ['1', 'S1', '02/05/2026', '', '-', 'CMS/'.self::REF.'/SUPPLIER', 'DR', '100', '900'];
        $bank = $this->statement([$row, ['2', 'S2', '02/05/2026', '', '-', 'OTHER', 'DR', '50', '850'], $row]);
        $run = $this->runBrs($this->book(), $bank);
        $this->assertSame(1, $run->lineStates()->where('brs_status', 'duplicate')->count());
        $this->assertSame('0.00', $run->summary['statement_breaks_total']);
        $this->assertSame('0.00', $run->summary['adjusted_proof_difference']);
    }

    public function test_maker_cannot_confirm_even_with_approval_permission(): void
    {
        $run = $this->reviewRun();
        $this->owner->forceFill(['permission_overrides' => ['reconciliation.approve' => true]])->save();
        $this->expectException(ValidationException::class);
        $this->confirm($run, $this->owner);
    }

    public function test_checker_confirms_atomically_and_recalculates_tallied_status(): void
    {
        $run = $this->reviewRun();
        $originalCompatibility = $run->cashBook->entries()->first()->brs_status;
        $checker = $this->checker();
        $this->assertSame(1, $this->confirm($run, $checker));
        $run->refresh();
        $this->assertSame('TALLIED', $run->status);
        $this->assertSame('0.00', $run->summary['unresolved_totals']['erp_dr']);
        $entry = ErpCashBookEntry::forBrsSession($run)->first();
        $this->assertSame($checker->id, $entry->match_evidence['approved_by']);
        $this->assertSame($originalCompatibility, $run->cashBook->entries()->first()->brs_status,
            'Session approvals must not overwrite another run in the legacy mutable view.');
        $this->expectException(ValidationException::class);
        $this->confirm($run, $checker);
    }

    public function test_new_rejected_response_invalidates_review_before_confirmation(): void
    {
        $run = $this->reviewRun();
        $this->response(['bank_status' => 'Rejected', 'import_status' => 'REJECTED']);
        try {
            $this->confirm($run, $this->checker());
            $this->fail('Stale H2H evidence was approved.');
        } catch (ValidationException $e) {
            $this->assertSame(0, $run->fresh()->matched_count);
            $this->assertSame('review', ErpCashBookEntry::forBrsSession($run)->first()->brs_status);
        }
    }

    public function test_equal_paise_but_changed_source_reference_cannot_be_approved(): void
    {
        $run = $this->reviewRun();
        $run->statement->lines()->update(['narration' => 'UNRELATED CUSTOMER']);
        $this->expectException(ValidationException::class);
        $this->confirm($run, $this->checker());
    }

    public function test_tampered_summary_cannot_pass_using_a_fresh_page_token(): void
    {
        $run = $this->reviewRun();
        $summary = $run->summary;
        $summary['unresolved_totals']['erp_dr'] = '1000.00';
        $run->update(['summary' => $summary]);
        $this->expectException(ValidationException::class);
        $this->confirm($run, $this->checker());
    }

    public function test_weak_check_and_name_bridge_stays_review_despite_typed_utr(): void
    {
        $this->response(['invoice_id' => 'DIFFERENT-INVOICE', 'payment_ref_no' => 'IN42615350153421']);
        $book = $this->book([['INV-1', '2026-05-02', 'SUPPLIER', 'CHECK99', '100', '', '']]);
        $bank = $this->statement([['1', 'S1', '02/05/2026', '', '-', 'NEFT/IN42615350153421/SUPPLIER', 'DR', '100', '900']]);
        $run = $this->runBrs($book, $bank);
        $this->assertSame(0, $run->matched_count);
        $this->assertSame('payment_response_review', ErpCashBookEntry::forBrsSession($run)->first()->match_rule);
    }

    public function test_more_than_fifty_payees_does_not_block_a_unique_exact_invoice_bridge(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->response(['invoice_id' => 'INV-'.$i, 'beneficiary_name' => 'SUPPLIER '.$i,
                'payment_ref_no' => 'CMS'.str_pad((string) (12345670000 + $i), 12, '0', STR_PAD_LEFT)]);
        }
        $book = $this->book([['INV-42', '2026-05-02', 'SUPPLIER 42', 'CHECK99', '100', '', '']]);
        $bank = $this->statement([['1', 'S1', '02/05/2026', '', '-', 'CMS/012345670042/SUPPLIER 42', 'DR', '100', '900']]);
        $this->assertSame(1, $this->runBrs($book, $bank)->matched_count);
    }

    public function test_equal_count_group_has_no_invented_individual_invoice_allocation(): void
    {
        $book = $this->book([
            ['INV-A', '2026-05-02', 'SUPPLIER', 'CHECKA', '100', '', ''],
            ['INV-B', '2026-05-02', 'SUPPLIER', 'CHECKB', '100', '', ''],
        ]);
        $bank = $this->statement([
            ['1', 'S1', '02/05/2026', '', '-', 'SUPPLIER', 'DR', '100', '900'],
            ['2', 'S2', '02/05/2026', '', '-', 'SUPPLIER', 'DR', '100', '800'],
        ]);
        $run = $this->runBrs($book, $bank);
        $entries = ErpCashBookEntry::forBrsSession($run)->get();
        $this->assertCount(1, $entries->pluck('match_group_id')->unique());
        foreach ($entries as $entry) {
            $this->assertFalse($entry->match_evidence['individual_allocation_known']);
            $this->assertCount(2, $entry->match_evidence['group_statement_line_ids']);
        }
        $this->assertSame(2, app(DirectBrsReconciliationService::class)->approveReviewedMatches($run, [$entries[0]->id],
            'Checked the whole group', $this->checker(), app(\App\Services\BrsApprovalEvidence::class)->token($run)));
        $this->assertSame(2, $run->fresh()->matched_count);
    }

    public function test_cross_date_cluster_cannot_span_months_or_precede_clearing_by_more_than_window(): void
    {
        $book = $this->book([
            ['SAL', '2026-05-02', '123456-SUPPLIER', '', '60', '', 'Salary'],
            ['TA', '2026-06-20', '123456-SUPPLIER', '', '40', '', 'Travel'],
        ]);
        $run = $this->runBrs($book, $this->statement(), 3, '2026-05-01', '2026-06-30');
        $this->assertSame(2, ErpCashBookEntry::forBrsSession($run)->where('result.brs_status', 'unpresented')->count());
    }

    public function test_earlier_bank_date_is_not_a_delayed_clearing_suggestion(): void
    {
        $book = $this->book([['INV-1', '2026-05-12', 'SUPPLIER', 'CHECK99', '100', '', '']]);
        $run = $this->runBrs($book, $this->statement(), 3, '2026-05-01', '2026-05-31');
        $this->assertSame('unpresented', ErpCashBookEntry::forBrsSession($run)->first()->brs_status);
    }

    public function test_rejected_h2h_conflict_cannot_be_hidden_by_a_direct_reference_match(): void
    {
        $this->response(['bank_status' => 'Rejected', 'import_status' => 'REJECTED']);
        $run = $this->runBrs($this->book(), $this->statement());
        $this->assertSame(0, $run->matched_count);
        $entry = ErpCashBookEntry::forBrsSession($run)->first();
        $this->assertSame('ambiguous', $entry->brs_status);
        $this->assertNotEmpty($entry->match_evidence['h2h_exceptions']);
    }

    public function test_reference_index_refresh_removes_old_keys_and_avoids_text_like_scans(): void
    {
        $payment = $this->response(['utr_bank_remarks' => 'IN42615350153421-Credited']);
        $this->assertDatabaseHas('bank_transaction_references', ['bank_transaction_id' => $payment->id, 'reference_key' => 'UTR:IN42615350153421']);
        $payment->update(['utr_bank_remarks' => 'IN42615350158888-Credited']);
        $this->assertDatabaseMissing('bank_transaction_references', ['bank_transaction_id' => $payment->id, 'reference_key' => 'UTR:IN42615350153421']);
        $this->assertDatabaseHas('bank_transaction_references', ['bank_transaction_id' => $payment->id, 'reference_key' => 'UTR:IN42615350158888']);
        $queries = [];
        DB::listen(function ($event) use (&$queries) { $queries[] = $event->sql; });
        $this->reviewRun();
        $this->assertDoesNotMatchRegularExpression('/utr_bank_remarks.{0,8}like/i', implode("\n", $queries));
    }

    public function test_batch_with_conflicting_typed_utr_cannot_automatically_match(): void
    {
        $book = $this->book([
            ['INV-A', '2026-05-02', 'SUPPLIER', self::REF, '60', '', 'UTR IN42615350158888'],
            ['INV-B', '2026-05-02', 'SUPPLIER', self::REF, '40', '', 'UTR IN42615350158888'],
        ]);
        $bank = $this->statement([['1', 'S1', '02/05/2026', '', '-', 'CMS/'.self::REF.'/UTR IN42615350153421', 'DR', '100', '900']]);
        $run = $this->runBrs($book, $bank);
        $this->assertSame(0, $run->matched_count);
        $this->assertSame(2, ErpCashBookEntry::forBrsSession($run)->where('result.brs_status', 'review')->count());
    }

    public function test_every_cross_date_member_must_be_within_the_bank_clearing_window(): void
    {
        $book = $this->book([
            ['SAL', '2026-05-15', '123456-SUPPLIER', '', '60', '', 'Salary'],
            ['TA', '2026-05-27', '123456-SUPPLIER', '', '40', '', 'Travel'],
        ]);
        $run = $this->runBrs($book, $this->statement(), 3, '2026-05-01', '2026-05-31');
        $this->assertSame(2, ErpCashBookEntry::forBrsSession($run)->where('result.brs_status', 'unpresented')->count());
    }

    public function test_source_validation_issues_render_as_compact_bar_and_preserve_details(): void
    {
        $run = $this->runBrs($this->book(), $this->statement());
        $summary = $run->summary ?? [];
        $summary['source_checks'] = [
            'Bank value dates are out of source order; verify the cutoff balance against the bank.',
            'Bank running balances contain unexplained differences after exact in-file duplicates are removed.',
        ];
        $summary['balance_breaks'] = [
            ['row' => 9, 'difference' => '-41958.00'],
            ['row' => 14, 'difference' => '473402332.19'],
        ];
        $summary['statement_breaks_total'] = '473360374.19';
        $summary['overlap_warnings'] = [
            'overlapping_statements' => [
                ['statement_id' => 1, 'account_number' => '000651000129', 'date_from' => '2026-05-01', 'date_to' => '2026-05-31'],
            ],
            'double_cleared_bank_lines' => [],
            'double_cleared_erp_entries' => [],
        ];
        $run->update(['summary' => $summary]);

        $this->owner->forceFill(['role' => 'SUPERUSER'])->save();
        $this->actingAs($this->owner)
            ->get(route('brs.show', $run))
            ->assertOk()
            ->assertSee('brs-issues-bar', false)
            ->assertSee('3 file checks flagged')
            ->assertSee('Value dates out of order')
            ->assertSee('2 balance breaks')
            ->assertSee('Overlapping period')
            ->assertSee('Bank value dates are out of source order; verify the cutoff balance against the bank.')
            ->assertSee('Row 14')
            ->assertSee('Statement #1')
            ->assertDontSee('class="notice brs-source-warning"', false);

        $this->actingAs($this->owner)
            ->get(route('brs.print', [$run, 'tab' => 'summary']))
            ->assertOk()
            ->assertSee('File Checks Flagged (3)')
            ->assertSee('Value dates out of order')
            ->assertSee('2 balance breaks');

        $this->actingAs($this->owner)
            ->get(route('brs.print', [$run, 'tab' => 'pack']))
            ->assertOk()
            ->assertSee('Draft Management Reconciliation Pack')->assertSee('PENDING APPROVAL')
            ->assertSee('Part 1 · Executive Summary')
            ->assertSee('Part 2 · Manual Match Audit')
            ->assertSee('Part 3 · Open Exceptions Appendix')
            ->assertSee('Period Close Status');

        $this->actingAs($this->owner)
            ->get(route('brs.print', [$run, 'tab' => 'sheet']))
            ->assertOk()
            ->assertSee('BANK RECONCILIATION STATEMENT AS ON')
            ->assertSee('POOLING OF FUND / SISO SWEEPS')
            ->assertSee('TOTAL A)')
            ->assertSee('TOTAL B)')
            ->assertSee('TOTAL C)')
            ->assertSee('TOTAL D)');
    }

    public function test_print_submit_and_approve_one_version_of_a_tallied_bank_period(): void
    {
        $this->owner->forceFill(['role' => 'ADMIN'])->save();
        config(['bankfiles.icici_automatic_brs' => true, 'bankfiles.brs_require_maker_checker' => true]);
        $run = $this->runBrs($this->book(), $this->statement());
        $checker = $this->checker();
        $packs = app(\App\Services\BrsReviewPack::class);
        $dashboard = app(\App\Services\BrsBankDashboardService::class);
        $draft = $packs->snapshot($run);
        $print = route('brs.print', [$run, 'tab' => 'pack']);
        $this->actingAs($this->owner)->get(route('brs.banks'))->assertOk()->assertSee('Continue work')
            ->assertSeeInOrder(['Runs &amp; reports', 'Pending approval', 'My work', 'Search accounts', 'Account totals'], false)
            ->assertSee('More actions for')->assertSee('Reconciliation guide')->assertSee('Draft report')
            ->assertSee(route('brs.run'), false)->assertDontSee('Quick status filters');
        $this->get($print)->assertOk()->assertSee('PENDING APPROVAL')
            ->assertSee($draft['code'])->assertSee('Automatic matches');
        $this->post(route('brs.submit-pack', $run), ['version' => $draft['version']])->assertRedirect()->assertSessionHasNoErrors();
        $submitted = $packs->snapshot($run->refresh());
        $this->assertTrue($submitted['current']);
        $this->assertSame(1, $dashboard->build($checker)['summary']['periods_review']);
        $decision = ['version' => $draft['version'], 'submission' => $submitted['submission']->id, 'verified' => 1];
        $confirm = route('brs.confirm-pack', $run);
        $this->post($confirm, $decision)->assertForbidden();
        $this->get(route('brs.banks', ['status' => 'review']))->assertOk()->assertDontSee('Review submission');
        $this->actingAs($checker)->get(route('brs.banks', ['status' => 'review']))->assertOk()->assertSee('Review submission');
        $this->post($confirm, ['version' => str_repeat('0', 64)] + $decision)->assertSessionHasErrors('pack');
        $this->post($confirm, ['verified' => 0] + $decision)->assertSessionHasErrors('verified');
        $this->assertSame('REVIEW', $run->fresh()->close_status);
        $this->post($confirm, $decision)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('APPROVED', $run->refresh()->close_status);
        $this->assertSame($checker->id, $run->approved_by);
        $this->assertSame(1, $dashboard->build($checker)['summary']['periods_approved']);
        $this->get($print)->assertOk()->assertSee('Final Management Reconciliation Pack')
            ->assertSee('Reviewed draft '.$draft['code'])->assertDontSee('PENDING APPROVAL');
        $this->post($confirm, $decision)->assertSessionHasErrors('pack');
    }

    public function test_staff_workspace_keeps_print_and_submission_but_excludes_advanced_reports(): void
    {
        config(['bankfiles.icici_automatic_brs' => true, 'bankfiles.brs_require_maker_checker' => true]);
        $run = $this->runBrs($this->book(), $this->statement());
        $url = route('brs.show', [$run, 'tab'=>'all', 'advanced'=>1, 'guide_erp'=>1]);
        foreach (['UPLOADER', 'CORPORATE'] as $role) {
            $this->owner->forceFill(['role' => $role])->save();
            $this->actingAs($this->owner)->get(route('brs.banks'))->assertOk()
                ->assertSee('Continue reconciliation')->assertDontSee('More actions for')->assertDontSee('Advanced tools')->assertDontSee('Recheck</button>', false);
            $this->get(route('brs.index'))->assertOk()->assertSee('Start Reconciliation')
                ->assertSee('Previous reports')->assertDontSee('CSV ↓');
            $this->get($url)->assertOk()->assertViewHas('tab', 'manual_match')
                ->assertViewHas('guide', null)->assertSee('Print draft')->assertSee('Submit for approval')
                ->assertDontSee('Advanced details')->assertDontSee('Reconciliation guide')
                ->assertDontSee('Period &amp; source validation', false)->assertDontSee('Discrepancy & Match Explorer');
            $this->get(route('brs.export', $run))->assertForbidden();
            $this->get(route('brs.export-sheet', $run))->assertForbidden();
            $this->get(route('brs.print', [$run, 'tab'=>'all']))->assertForbidden();
            $this->get(route('brs.print', [$run, 'tab'=>'pack']))->assertOk()->assertDontSee('Download Full CSV');
        }
        foreach (['ADMIN', 'SUPERUSER'] as $role) {
            $this->owner->forceFill(['role' => $role])->save();
            $this->actingAs($this->owner)->get(route('brs.show', $run))->assertOk()
                ->assertSee('Advanced details')->assertSee('Reconciliation guide');
            $this->get(route('brs.banks', ['bank_type'=>'ICICI', 'q'=>'00012345']))->assertOk()
                ->assertSee('Search accounts')->assertSee('More actions for')->assertSee('Open latest');
            $this->get(route('brs.banks', ['simple'=>1]))->assertOk()
                ->assertSee('Advanced tools')->assertDontSee('More actions for');
        }
        $this->assertSame('0.00', $run->fresh()->summary['adjusted_proof_difference']);
        $this->assertDatabaseCount('brs_match_proposals', 0);
    }

    public function test_guide_keeps_matched_rows_out_of_scope_and_does_not_modify_the_run(): void
    {
        config(['bankfiles.icici_automatic_brs' => true]);
        $book = $this->book([
            ['INV-1', '2026-05-02', 'SUPPLIER', self::REF, '100.00', '', ''],
            ['INV-2', '2026-05-02', 'UNPAID VENDOR', '99998', '30.00', '', ''],
        ]);
        $run = $this->runBrs($book, $this->statement());
        $query = ['session' => $run, 'tab' => 'manual_match'];
        $open = $book->entries()->where('invoice_num', 'INV-2')->firstOrFail();
        $matched = $book->entries()->where('invoice_num', 'INV-1')->firstOrFail();
        $this->owner->forceFill(['role' => 'SUPERUSER'])->save();
        $this->actingAs($this->owner)->get(route('brs.index'))->assertOk()->assertSee('#brs-guide-start');
        $this->get(route('brs.banks'))->assertOk()->assertSee('#brs-guide-start');
        $this->get(route('brs.show', [$run, 'tab'=>'exceptions']))->assertOk()->assertSee('#brs-guide-start');
        $start = route('brs.show', $query + ['include_saved'=>1, 'guide_erp'=>$open->id]);
        $this->get(route('brs.show', $query))->assertOk()->assertSee('Guide me through ERP row')
            ->assertSeeInOrder(['Start guided review', 'Review remaining rows'])
            ->assertSee($start.'#brs-mm-workbench');
        $this->get($start)->assertOk()->assertSee('Go to active guide')
            ->assertViewHas('guide', fn ($guide) => $guide['row']->id === $open->id);
        $this->get(route('brs.show', $query + ['guide_erp' => $open->id, 'compare' => 'dates']))
            ->assertOk()->assertSee('No bank entry was confirmed')->assertSee('No open counterpart')
            ->assertViewHas('stmtRows', fn ($rows) => $rows->total() === 0);
        $this->get(route('brs.show', $query + ['guide_erp' => $matched->id]))
            ->assertOk()->assertSee('This row is no longer available');
        $this->get(route('brs.show', $query + ['guide_erp' => $open->id, 'guide_bank' => 1]))
            ->assertSessionHasErrors('guide_erp');
        $this->assertSame(1, $run->fresh()->matched_count);
        $this->assertSame('0.00', $run->fresh()->summary['adjusted_proof_difference']);
        $this->assertDatabaseCount('brs_match_proposals', 0);
    }

    public function test_work_review_compares_only_the_same_period_and_filters_only_erp_rows(): void
    {
        config(['bankfiles.icici_automatic_brs' => true]);
        $book = $this->book([
            ['INV-1', '2026-05-02', 'SUPPLIER', self::REF, '100.00', '', ''],
            ['INV-2', '2026-05-02', 'UNPAID VENDOR', '99998', '30.00', '', ''],
        ]);
        $statement = $this->statement();
        $first = $this->runBrs($book, $statement, 3, '2026-05-01', '2026-05-31');
        $otherPeriod = $this->runBrs($book, $statement, 3, '2026-05-02', '2026-05-02');
        $this->owner->forceFill(['role' => 'SUPERUSER'])->save();
        $this->actingAs($this->owner)->get(route('brs.show', $otherPeriod))->assertOk()
            ->assertViewHas('workReview', fn ($review) => $review['previous'] === null);
        $run = $this->runBrs($book, $statement, 3, '2026-05-01', '2026-05-31');
        $url = ['session' => $run, 'tab' => 'manual_match', 'erp_reason' => 'no_bank_counterpart'];
        $this->get(route('brs.show', $url))->assertOk()
            ->assertViewHas('workReview', fn ($review) => $review['previous'] === $first->id)
            ->assertViewHas('erpRows', fn ($rows) => $rows->total() === 1 && $rows->first()->invoice_num === 'INV-2');
        $this->get(route('brs.show', $url + ['reopened' => 1]))->assertOk()
            ->assertViewHas('erpRows', fn ($rows) => $rows->total() === 0);
        $this->assertSame('0.00', $run->summary['adjusted_proof_difference']);
        $this->assertSame(1, $run->matched_count);
        $this->assertSame(0, $run->lineStates()->where('brs_status', 'review')->count());
    }

    public function test_close_requires_an_independent_checker_current_evidence_and_an_exclusive_period(): void
    {
        $this->owner->forceFill(['role' => 'ADMIN'])->save();
        config(['bankfiles.icici_automatic_brs' => true]);
        $book = $this->book();
        $statement = $this->statement();
        $run = $this->runBrs($book, $statement);
        $other = $this->runBrs($book, $statement);
        $checker = $this->checker();
        $workflow = app(\App\Services\BrsCloseWorkflow::class);
        $this->assertSame('TALLIED', $run->status);
        $run = $workflow->transition($run, 'REVIEW', $this->owner);
        try {
            $workflow->transition($run, 'APPROVED', $this->owner);
            $this->fail('Maker approved their own work.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('different Finance checker', $e->getMessage());
        }
        $approved = $workflow->transition($run, 'APPROVED', $checker);
        $this->assertSame($checker->id, $approved->approved_by);
        $other = $workflow->transition($other, 'REVIEW', $this->owner);
        try {
            $workflow->transition($other, 'APPROVED', $checker);
            $this->fail('Closed the same statement twice.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('overlapping approved period', $e->getMessage());
        }
        $sent = $workflow->transition($approved, 'EXPORTED_TO_ORACLE', $checker);
        config(['bankfiles.brs_rounding_tolerance' => '0.50']);
        $this->expectExceptionMessage('matching policy changed');
        $workflow->transition($sent, 'POSTED', $checker, 'BATCH-TEST');
    }

    public function test_zero_adjusted_difference_cannot_hide_a_source_variance_at_close(): void
    {
        $this->owner->forceFill(['role' => 'ADMIN'])->save();
        $run = $this->runBrs($this->book([], '1100.00'), $this->statement());
        $this->assertSame('0.00', $run->summary['adjusted_proof_difference']);
        $workflow = app(\App\Services\BrsCloseWorkflow::class);
        $review = $workflow->transition($run, 'REVIEW', $this->owner);
        $this->expectExceptionMessage('opening_difference');
        $workflow->transition($review, 'APPROVED', $this->checker());
    }
}
