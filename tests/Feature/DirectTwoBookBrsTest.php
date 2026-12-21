<?php

namespace Tests\Feature;

use App\Imports\SBIBankFileImport;
use App\Models\BankAccountMapping;
use App\Models\BankFile;
use App\Models\BankStatementLine;
use App\Models\DirectBrsLineState;
use App\Models\DirectBrsSession;
use App\Models\ErpCashBook;
use App\Models\ErpCashBookEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DirectTwoBookBrsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('bankfiles.icici_automatic_brs', false);
        config()->set('bankfiles.sbi_automatic_brs', false);
        Storage::fake('local');
        $this->owner = User::factory()->create(['role' => 'UPLOADER', 'is_active' => true]);
    }

    public function test_two_book_brs_matches_debits_credits_batches_and_isolates_all_discrepancies(): void
    {
        BankAccountMapping::create([
            'user_id' => $this->owner->id,
            'erp_bank_name' => 'ICICI CORP 0129',
            'bank_type' => 'ICICI',
            'account_number' => '000651000129',
        ]);

        // Realistic Oracle BI Publisher HTML Cash/Bank Book with Opening Balance, Closing Balance, DR & CR,
        // N-to-1 batch cheque split across 2 invoices, unpresented cheque, amount mismatch, date lag, polarity error, and receipt!
        $erpHtml = '<html><head><meta charset="UTF-8"></head><body><table>'
            .'<tr><td>OPENING BALANCE:</td><td colspan="2">10000.00</td><td colspan="4">BANK NAME: ICICI CORP 0129</td></tr>'
            .'<tr><td>Invoice Num</td><td>Invoice Date</td><td>Vendor Name</td><td>Check Number</td><td>Debit</td><td>Credit</td><td>Description</td></tr>'
            // 1. Exact 1:1 Debit match
            .'<tr><td>INV-101</td><td>02-May-26</td><td>WEBSTEP TECH</td><td>001947841666</td><td>1000.00</td><td></td><td>CMS Vendor Pay</td></tr>'
            // 2. Many-to-One Batch (2 invoices sharing Check/UTR 001234569999 = 600 + 400 = 1000.00)
            .'<tr><td>INV-102A</td><td>03-May-26</td><td>DG MICRO</td><td>001234569999</td><td>600.00</td><td></td><td>Batch Part A</td></tr>'
            .'<tr><td>INV-102B</td><td>03-May-26</td><td>DG MICRO</td><td>001234569999</td><td>400.00</td><td></td><td>Batch Part B</td></tr>'
            // 3. Exact 1:1 Credit / Receipt match (pool credit / customer credit in ERP)
            .'<tr><td>RCP-001</td><td>04-May-26</td><td>ZONAL POOL</td><td>M3657778</td><td></td><td>2000.00</td><td>Zonal Pool Transfer</td></tr>'
            // 4. Amount mismatch (ERP 500 vs Bank 525)
            .'<tr><td>INV-103</td><td>05-May-26</td><td>BHARTI AIRTEL</td><td>001947841664</td><td>500.00</td><td></td><td>Amount typo test</td></tr>'
            // 5. Date lag mismatch (cleared 10 days later outside +-3d tolerance)
            .'<tr><td>INV-104</td><td>05-May-26</td><td>LATE VENDOR</td><td>IN42615350159999</td><td>300.00</td><td></td><td>Slow cheque</td></tr>'
            // 6. Opposite DR/CR polarity error (ERP recorded Credit 750 instead of Debit 750)
            .'<tr><td>INV-105</td><td>06-May-26</td><td>POLARITY ERR</td><td>001947849999</td><td></td><td>750.00</td><td>Reversed side entry</td></tr>'
            // 7. Unpresented cheque in ERP (not cleared in bank statement)
            .'<tr><td>INV-106</td><td>29-May-26</td><td>UNPRESENTED LTD</td><td>001947840000</td><td>1200.00</td><td></td><td>Issued not cleared</td></tr>'
            .'<tr><td>CLOSING BALANCE:</td><td colspan="2">8000.00</td><td>TOTAL</td><td>4000.00</td><td>2750.00</td><td></td></tr>'
            .'</table></body></html>';

        $h = fopen('php://temp', 'w+');
        fputcsv($h, ['Transactions List - BRIDGE & ROOF (INR) - 000651000129']);
        fputcsv($h, ['No.', 'Transaction ID', 'Value Date', 'Txn Posted Date', 'ChequeNo.', 'Description', 'Cr/Dr', 'Transaction Amount(INR)', 'Available Balance(INR)']);
        // Exact match DR 1000 (bal 9000)
        fputcsv($h, ['1', 'S101', '02/05/2026', '02/05/2026 10:00:00 AM', '-', 'CMS/001947841666/WEBSTEP TECHNOLOGIES', 'DR', '1000.00', '9000.00']);
        // Batch N:1 DR 1000 (bal 8000)
        fputcsv($h, ['2', 'S102', '03/05/2026', '03/05/2026 11:00:00 AM', '-', 'CMS/001234569999/DG MICROPRONIX', 'DR', '1000.00', '8000.00']);
        // Exact match CR 2000 (bal 10000)
        fputcsv($h, ['3', 'M3657778', '04/05/2026', '04/05/2026 12:00:00 PM', '-', 'TRANSFER FROM 034305003802', 'CR', '2000.00', '10000.00']);
        // Amount mismatch DR 525 (bal 9475)
        fputcsv($h, ['4', 'S103', '05/05/2026', '05/05/2026 01:00:00 PM', '-', 'CMS/001947841664/BHARTI AIRTEL', 'DR', '525.00', '9475.00']);
        // Polarity mismatch DR 750 vs ERP CR 750 (bal 8725)
        fputcsv($h, ['5', 'S104', '06/05/2026', '06/05/2026 02:00:00 PM', '-', 'CMS/001947849999/POLARITY', 'DR', '750.00', '8725.00']);
        // Unbooked Bank Charge & Input GST ITC (bal 8575)
        fputcsv($h, ['6', 'S105', '07/05/2026', '07/05/2026 03:00:00 PM', '-', 'NTS/DE-0006BGR0105620-Commission-01-May-26 to 31-May-26', 'DR', '150.00', '8575.00']);
        // Unbooked Genuine Bounce CR (bal 8675)
        fputcsv($h, ['7', 'S106', '08/05/2026', '08/05/2026 04:00:00 PM', '-', 'NEFT-RETURN-IN42615350153421-BRIDGEANDROOFCO-AC01', 'CR', '100.00', '8675.00']);
        // Date lag outside 3d window DR 300 (15-May vs 05-May) (bal 8375)
        fputcsv($h, ['8', 'S107', '15/05/2026', '15/05/2026 05:00:00 PM', '-', 'INF/NEFT/IN42615350159999/LATE VENDOR', 'DR', '300.00', '8375.00']);
        rewind($h);
        $stmtCsv = stream_get_contents($h);
        fclose($h);

        $this->actingAs($this->owner);

        $resp = $this->post(route('brs.upload-run'), [
            'bank_type' => 'ICICI',
            'payment_side' => 'debit',
            'date_tolerance' => 3,
            'period_from' => '2026-05-01',
            'period_to' => '2026-05-31',
            'erp_file' => UploadedFile::fake()->createWithContent('erp_cashbook.xls', $erpHtml),
            'statement_file' => UploadedFile::fake()->createWithContent('icici_may.csv', $stmtCsv),
        ]);
        $resp->assertSessionHasNoErrors();

        $session = DirectBrsSession::firstOrFail();
        $resp->assertRedirect(route('brs.show', $session))->assertSessionHasNoErrors();

        $cashBook = ErpCashBook::firstOrFail();
        $this->assertSame('10000.00', $cashBook->opening_balance);
        $this->assertSame('8000.00', $cashBook->closing_balance);
        $this->assertSame(8, $cashBook->row_count);

        // The pool facility remains excluded even when an ERP reference points at it.
        $this->assertSame('CRITICAL_VARIANCE', $session->status);
        $this->assertSame(3, $session->matched_count);
        $this->assertSame('2000.00', $session->matched_amount);
        $this->assertSame('1200.00', $session->unpresented_erp_dr_amount);
        $this->assertSame('150.00', $session->unbooked_bank_dr_amount);
        $this->assertSame('100.00', $session->unbooked_bank_cr_amount);
        $this->assertSame('25.00', $session->variance_amount);

        // Verify individual discrepancy statuses
        $this->assertDatabaseHas('erp_cash_book_entries', ['invoice_num' => 'INV-101', 'brs_status' => 'matched']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['invoice_num' => 'INV-102A', 'brs_status' => 'batch_matched']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['invoice_num' => 'INV-102B', 'brs_status' => 'batch_matched']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['invoice_num' => 'RCP-001', 'brs_status' => 'unpresented']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['invoice_num' => 'INV-103', 'brs_status' => 'amount_mismatch']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['invoice_num' => 'INV-104', 'brs_status' => 'review', 'match_rule' => 'delayed_clearing_review']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['invoice_num' => 'INV-105', 'brs_status' => 'direction_mismatch']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['invoice_num' => 'INV-106', 'brs_status' => 'unpresented']);

        $this->assertDatabaseHas('direct_brs_line_states', ['direct_brs_session_id' => $session->id, 'brs_status' => 'unbooked_charge_gst']);
        $this->assertDatabaseHas('direct_brs_line_states', ['direct_brs_session_id' => $session->id, 'brs_status' => 'unbooked_bounce']);

        $this->owner->forceFill(['role' => 'SUPERUSER'])->save();
        // UI pages render cleanly across all tabs
        $this->get(route('brs.index'))->assertOk()->assertSee('erp_cashbook.xls');
        $this->get(route('brs.show', [$session, 'tab' => 'unpresented']))->assertOk()->assertSee('INV-106');
        $this->get(route('brs.show', [$session, 'tab' => 'unbooked']))->assertOk()->assertSee('0006BGR0105620');
        $this->get(route('brs.show', [$session, 'tab' => 'variances']))->assertOk()->assertSee('Amount typo test');

        // Resolve a bank discrepancy and export full Discrepancy CSV Pack
        $chargeState = DirectBrsLineState::where('direct_brs_session_id', $session->id)->where('brs_status', 'unbooked_charge_gst')->firstOrFail();
        $this->post(route('brs.resolve', $session), [
            'side' => 'statement',
            'target_id' => $chargeState->id,
            'resolution_status' => 'pending_erp_jv',
            'review_note' => 'Booked JV #445 in Oracle GL',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $csv = $this->get(route('brs.export', $session))->assertOk()->streamedContent();
        $this->assertStringContainsString('TWO-BOOK BRS REPORT', $csv);
        $this->assertStringContainsString('INV-106', $csv);
        $this->assertStringContainsString('Booked JV #445 in Oracle GL', $csv);

        // Unauthorized VIEWER cannot resolve or run
        $viewer = User::factory()->create(['role' => 'VIEWER', 'is_active' => true]);
        $this->actingAs($viewer)->post(route('brs.resolve', $session), [
            'side' => 'statement',
            'target_id' => $chargeState->id,
            'resolution_status' => 'pending_erp_jv',
            'review_note' => 'Denied',
        ])->assertForbidden();
    }

    private function repeatUploadFiles(): array
    {
        BankAccountMapping::create([
            'user_id' => $this->owner->id,
            'erp_bank_name' => 'ICICI BANK (CC A/C)-104',
            'bank_type' => 'ICICI',
            'account_number' => '000651000129',
        ]);

        $erpHtml = '<html><head><meta charset="UTF-8"></head><body><table>'
            .'<tr><td>OPENING BALANCE:</td><td colspan="2">10000.00</td><td colspan="4">BANK NAME: ICICI BANK (CC A/C)-104</td></tr>'
            .'<tr><td>Invoice Num</td><td>Invoice Date</td><td>Vendor Name</td><td>Check Number</td><td>Debit</td><td>Credit</td><td>Description</td></tr>'
            .'<tr><td>INV-1</td><td>02-May-26</td><td>SUPPLIER A</td><td>001918654466</td><td>1000.00</td><td></td><td>Vendor Payment</td></tr>'
            .'<tr><td>CLOSING BALANCE:</td><td colspan="2">9000.00</td><td>TOTAL</td><td>1000.00</td><td>0.00</td><td></td></tr>'
            .'</table></body></html>';

        $h = fopen('php://temp', 'w+');
        fputcsv($h, ['Transactions List - BRIDGE & ROOF (INR) - 000651000129']);
        fputcsv($h, ['No.', 'Transaction ID', 'Value Date', 'Txn Posted Date', 'ChequeNo.', 'Description', 'Cr/Dr', 'Transaction Amount(INR)', 'Available Balance(INR)']);
        fputcsv($h, ['1', 'S1', '02/05/2026', '02/05/2026 10:00:00 AM', '-', 'CMS/001918654466/SUPPLIER A', 'DR', '1000.00', '9000.00']);
        fputcsv($h, ['2', 'S2', '02/05/2026', '02/05/2026 08:00:00 PM', '-', 'REVERSAL OF SI', 'DR', '5000.00', '4000.00']);
        fputcsv($h, ['3', 'S3', '02/05/2026', '02/05/2026 11:15:00 PM', '-', 'TRANSFER FROM 034305003802', 'CR', '5000.00', '9000.00']);
        fputcsv($h, ['4', 'S4', '02/05/2026', '02/05/2026 09:00:00 AM', '-', 'SISO CHARGES FOR APRIL 2026', 'DR', '100.00', '8900.00']);
        rewind($h);
        $stmtCsv = stream_get_contents($h);
        fclose($h);

        return [$erpHtml, $stmtCsv];
    }

    public function test_repeat_upload_resumes_visible_current_work_and_protects_reviewed_statements(): void
    {
        [$erp, $csv] = $this->repeatUploadFiles();
        $files = static fn ($bank) => [
            'bank_type' => 'ICICI', 'payment_side' => 'debit', 'date_tolerance' => 3,
            'erp_file' => UploadedFile::fake()->createWithContent('renamed.xls', $erp),
            'statement_file' => UploadedFile::fake()->createWithContent('copy.csv', $bank),
        ];
        $upload = route('brs.upload-run');
        $preview = route('brs.preflight');
        $first = ['bank_type' => 'AUTO'] + $files($csv);
        $this->actingAs($this->owner)->postJson($preview, ['bank_type' => 'AUTO'] + $files($csv))
            ->assertOk()->assertJsonPath('bank_type', 'ICICI');
        $first['erp_file'] = UploadedFile::fake()->createWithContent('original.xls', $erp);
        $this->actingAs($this->owner)->post($upload, $first)->assertSessionHasNoErrors();
        $run = DirectBrsSession::sole();
        $this->postJson($preview, $files($csv))->assertOk()->assertJsonPath('history.url', route('brs.show', $run, false));
        $this->post($upload, $files($csv))->assertRedirect(route('brs.show', $run))->assertSessionHasNoErrors();
        $this->assertSame(1, DirectBrsSession::count());
        $this->assertSame(1, ErpCashBook::count());
        $this->assertSame(4, BankStatementLine::count());
        $this->assertSame('0.00', $run->summary['adjusted_proof_difference']);
        $this->postJson($preview, ['date_tolerance' => 2] + $files($csv))->assertJsonPath('history.url', null);
        $this->postJson($preview, ['period_to' => '2026-05-03'] + $files($csv))->assertJsonPath('history.url', null);
        $other = User::factory()->create(['role' => 'UPLOADER', 'is_active' => true]);
        $this->actingAs($other)->postJson($preview, $files($csv))->assertOk()->assertJsonPath('history.message', '');
        $summary = $run->summary;
        $run->update(['summary' => ['approval_source_hash' => 'stale'] + $summary]);
        $this->actingAs($this->owner)->postJson($preview, $files($csv))->assertJsonPath('history.url', null);
        $run->update(['summary' => $summary]);
        $this->actingAs($this->owner)->post($upload, ['fresh_run' => 1] + $files($csv))->assertSessionHasNoErrors();
        $this->assertSame(2, DirectBrsSession::count());
        $changed = str_replace('APRIL', 'MARCH', $csv);
        $this->postJson($preview, $files($changed))->assertJsonPath('history.url', null)->assertSee('Bank statement differs');
        foreach (['REVIEW', 'APPROVED'] as $status) {
            $run->update(['close_status' => $status]);
            $this->postJson($preview, $files($changed))->assertJsonPath('history.protected', true)
                ->assertJsonPath('history.url', route('brs.show', $run, false));
            $this->post($upload, ['replace_existing_statement' => 1] + $files($changed))
                ->assertSessionHasErrors(['erp_file' => 'This statement is under review or already approved. The original is unchanged. Open the bank dashboard to review the period with Finance.']);
            $this->assertNotSame('superseded', $run->statement->fresh()->status);
            $this->assertSame(2, DirectBrsSession::count());
        }
        $run->update(['close_status' => 'OPEN']);
        $this->post($upload, ['replace_existing_statement' => 1] + $files($changed))->assertSessionHasNoErrors();
        $this->assertSame('superseded', $run->statement->fresh()->status);
    }

    public function test_siso_sweeps_are_separated_into_dedicated_tab_and_excluded_from_ops_totals(): void
    {
        [$erpHtml, $stmtCsv] = $this->repeatUploadFiles();

        // Balmer Lawrie batch check + invoice BALMER/... bridges to H2H BALMER LAWRIE & corroborates CMS/0019... statement pair into payment_response_review
        $balmerFile = \App\Models\BankFile::create([
            'created_by' => $this->owner->id, 'original_filename' => 'balmer_h2h.xls', 'stored_path' => 'test',
            'source_type' => 'MANUAL', 'bank_type' => 'ICICI', 'received_at' => now(), 'file_hash' => bin2hex(random_bytes(32)),
        ]);
        \App\Models\BankTransaction::create([
            'bank_file_id' => $balmerFile->id, 'row_number' => 1, 'debit_account_no' => '000651000129', 'beneficiary_account_no' => '8888',
            'beneficiary_name' => 'BALMER LAWRIE & CO LTD', 'transaction_id' => '21769', 'payment_ref_no' => 'CMS5618404810',
            'utr_bank_remarks' => 'IN22609206559240-Credited on 2026-04-02', 'invoice_id' => '3421648', 'amount' => '10984.00',
            'transaction_date' => '2026-04-02', 'liquidation_date' => '2026-04-02', 'bank_status' => 'Paid', 'import_status' => 'OK',
        ]);

        $this->actingAs($this->owner)->post(route('brs.upload-run'), [
            'bank_type' => 'ICICI',
            'payment_side' => 'debit',
            'date_tolerance' => 3,
            'period_from' => '2026-05-02',
            'period_to' => '2026-05-02',
            'erp_file' => UploadedFile::fake()->createWithContent('erp_siso.xls', $erpHtml),
            'statement_file' => UploadedFile::fake()->createWithContent('stmt_siso.csv', $stmtCsv),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $session = DirectBrsSession::latest('id')->firstOrFail();

        // SISO sweeps (5000 DR + 5000 CR) must NOT pollute operational unbooked totals (only 100.00 SISO CHARGES should be operational)
        $this->assertSame('100.00', $session->unbooked_bank_dr_amount);
        $this->assertSame('0.00', $session->unbooked_bank_cr_amount);
        $this->assertSame('0.00', $session->proof_difference);
        $this->assertSame('DISCREPANCIES_FOUND', $session->status);
        $this->assertSame(2, $session->summary['siso_sweeps']['count']);
        $this->assertSame('5000.00', $session->summary['siso_sweeps']['dr']);
        $this->assertSame('5000.00', $session->summary['siso_sweeps']['cr']);
        $this->assertSame('0.00', $session->summary['siso_sweeps']['net']);

        // Unbooked Ops tab shows Bank Charge (100) and NOT REVERSAL OF SI / TRANSFER FROM; Sweeps tab shows both SISO lines
        $this->owner->forceFill(['role' => 'SUPERUSER'])->save();
        $this->get(route('brs.show', [$session, 'tab' => 'unbooked']))
            ->assertOk()
            ->assertSee('SISO CHARGES FOR APRIL 2026')
            ->assertDontSee('TRANSFER FROM 034305003802');

        $this->get(route('brs.show', [$session, 'tab' => 'sweeps']))
            ->assertOk()
            ->assertSee('REVERSAL OF SI')
            ->assertSee('TRANSFER FROM 034305003802')
            ->assertDontSee('SISO CHARGES FOR APRIL 2026');

        $csv = $this->get(route('brs.export', $session))->assertOk()->streamedContent();
        $this->assertStringContainsString('Sweep Out (REVERSAL OF SI — Excluded)', $csv);
        $this->assertStringContainsString('Sweep In (TRANSFER FROM — Excluded)', $csv);
    }

    public function test_icici_and_sbi_h2h_response_bridge_matches_via_invoice_batch_txnid_and_utr_plus_review_approval(): void
    {
        BankAccountMapping::create([
            'user_id' => $this->owner->id,
            'erp_bank_name' => 'ICICI CORP H2H',
            'bank_type' => 'ICICI',
            'account_number' => '000651000129',
        ]);
        BankAccountMapping::create([
            'user_id' => $this->owner->id,
            'erp_bank_name' => 'SBI MAIN H2H',
            'bank_type' => 'SBI',
            'account_number' => '35204728870',
        ]);

        // Create realistic ICICI batch 26457 H2H response file (multiple invoices under one transaction_id) + 1 rejected row
        $iciciFile = \App\Models\BankFile::create([
            'created_by' => $this->owner->id, 'original_filename' => 'icici_h2h.csv', 'stored_path' => 'test',
            'source_type' => 'AUTO', 'bank_type' => 'ICICI', 'received_at' => now(), 'file_hash' => bin2hex(random_bytes(32)),
        ]);
        \App\Models\BankTransaction::create([
            'bank_file_id' => $iciciFile->id, 'row_number' => 1, 'debit_account_no' => '000651000129', 'beneficiary_account_no' => '9988',
            'beneficiary_name' => 'GURU TILAK KOLLEY', 'transaction_id' => '26457', 'payment_ref_no' => 'CMS5960996953',
            'utr_bank_remarks' => 'ICICR22026110319830888', 'invoice_id' => '3480058', 'amount' => '664050.00',
            'transaction_date' => '2026-11-03', 'liquidation_date' => '2026-11-03', 'bank_status' => 'Paid', 'import_status' => 'OK',
        ]);
        \App\Models\BankTransaction::create([
            'bank_file_id' => $iciciFile->id, 'row_number' => 2, 'debit_account_no' => '000651000129', 'beneficiary_account_no' => '9989',
            'beneficiary_name' => 'NITIN KR RAJ', 'transaction_id' => '26457', 'payment_ref_no' => 'CMS5960996961',
            'utr_bank_remarks' => 'IN22630715917207-Credited on 2026-11-03 19.23.00', 'invoice_id' => '3480063', 'amount' => '668500.00',
            'transaction_date' => '2026-11-03', 'liquidation_date' => '2026-11-03', 'bank_status' => 'Paid', 'import_status' => 'OK',
        ]);
        \App\Models\BankTransaction::create([
            'bank_file_id' => $iciciFile->id, 'row_number' => 3, 'debit_account_no' => '000651000129', 'beneficiary_account_no' => '9990',
            'beneficiary_name' => 'RESONANCE ENERGY PRIVATE LIMITED', 'transaction_id' => '26457', 'payment_ref_no' => 'CMS5960996965',
            'utr_bank_remarks' => null, 'invoice_id' => '3479973', 'amount' => '935776.00',
            'transaction_date' => '2026-11-03', 'liquidation_date' => '2026-11-03', 'bank_status' => 'Paid', 'import_status' => 'OK',
        ]);
        \App\Models\BankTransaction::create([
            'bank_file_id' => $iciciFile->id, 'row_number' => 4, 'debit_account_no' => '000651000129', 'beneficiary_account_no' => '9991',
            'beneficiary_name' => 'ADVENT PUBLICITY', 'transaction_id' => '26439', 'payment_ref_no' => 'CMS5958787315',
            'utr_bank_remarks' => 'IN22630614547833', 'invoice_id' => '3478806', 'amount' => '456.00',
            'transaction_date' => '2026-11-02', 'liquidation_date' => '2026-11-03', 'bank_status' => 'Rejected', 'import_status' => 'OK',
        ]);

        // ERP Cash Book for ICICI has: exact invoice 3480058, BVE internal voucher under batch 26457 (NITIN KR RAJ), exact 3479973 (CMS zero-padded), + 1 unreferenced vendor payment for review approval
        $erpHtml = '<html><head><meta charset="UTF-8"></head><body><table>'
            .'<tr><td>OPENING BALANCE:</td><td colspan="2">5000000.00</td><td colspan="4">BANK NAME: ICICI CORP H2H</td></tr>'
            .'<tr><td>Invoice Num</td><td>Invoice Date</td><td>Vendor Name</td><td>Check Number</td><td>Debit</td><td>Credit</td><td>Description</td></tr>'
            .'<tr><td>3480058</td><td>03-Nov-26</td><td>GURU TILAK KOLLEY</td><td>26457</td><td>664050.00</td><td></td><td>RTGS Payout</td></tr>'
            .'<tr><td>BVE-1009999</td><td>03-Nov-26</td><td>NITIN KR RAJ</td><td>26457</td><td>668500.00</td><td></td><td>Voucher via batch 26457</td></tr>'
            .'<tr><td>3479973</td><td>03-Nov-26</td><td>RESONANCE ENERGY PRIVATE LIMITED</td><td>26457</td><td>935776.00</td><td></td><td>Padded CMS corroborated by H2H Inv+Vendor</td></tr>'
            .'<tr><td>BVE-1008888</td><td>03-Nov-26</td><td>UNREF SUPPLIER PVT LTD</td><td>99001</td><td>5000.00</td><td></td><td>Manual review pair</td></tr>'
            .'<tr><td>CLOSING BALANCE:</td><td colspan="2">2726674.00</td><td>TOTAL</td><td>2273326.00</td><td>0.00</td><td></td></tr>'
            .'</table></body></html>';

        $h = fopen('php://temp', 'w+');
        fputcsv($h, ['Transactions List - BRIDGE & ROOF (INR) - 000651000129']);
        fputcsv($h, ['No.', 'Transaction ID', 'Value Date', 'Txn Posted Date', 'ChequeNo.', 'Description', 'Cr/Dr', 'Transaction Amount(INR)', 'Available Balance(INR)']);
        fputcsv($h, ['1', 'S1', '03/11/2026', '03/11/2026 10:00:00 AM', '-', 'RTGS/ICICR22026110319830888/SBIN0007665/GURU TILAK KOLLEY', 'DR', '664050.00', '4335950.00']);
        fputcsv($h, ['2', 'S2', '03/11/2026', '03/11/2026 10:05:00 AM', '-', 'INF/NEFT/IN22630715917207/SBIN0007665/NITIN KR RAJ', 'DR', '668500.00', '3667450.00']);
        fputcsv($h, ['3', 'S3', '03/11/2026', '03/11/2026 10:10:00 AM', '-', 'CMS/005960996965/RESONANCE ENERGY PRIVATE LIMITED', 'DR', '935776.00', '2731674.00']);
        fputcsv($h, ['4', 'S4', '03/11/2026', '03/11/2026 10:15:00 AM', '-', 'NEFT/NOMATCHUTR0001/UNREF SUPPLIER PVT LTD', 'DR', '5000.00', '2726674.00']);
        fputcsv($h, ['5', 'S5', '03/11/2026', '03/11/2026 11:00:00 AM', '-', 'NEFT-RETURN-IN22630614547833-ADVENT PUBLICITY-AC01', 'CR', '456.00', '2727130.00']);
        rewind($h);
        $stmtCsv = stream_get_contents($h);
        fclose($h);

        // Balmer Lawrie batch check + invoice BALMER/... bridges to H2H BALMER LAWRIE & corroborates CMS/0019... statement pair into payment_response_review
        $balmerFile = \App\Models\BankFile::create([
            'created_by' => $this->owner->id, 'original_filename' => 'balmer_h2h.xls', 'stored_path' => 'test',
            'source_type' => 'MANUAL', 'bank_type' => 'ICICI', 'received_at' => now(), 'file_hash' => bin2hex(random_bytes(32)),
        ]);
        \App\Models\BankTransaction::create([
            'bank_file_id' => $balmerFile->id, 'row_number' => 1, 'debit_account_no' => '000651000129', 'beneficiary_account_no' => '8888',
            'beneficiary_name' => 'BALMER LAWRIE & CO LTD', 'transaction_id' => '21769', 'payment_ref_no' => 'CMS5618404810',
            'utr_bank_remarks' => 'IN22609206559240-Credited on 2026-04-02', 'invoice_id' => '3421648', 'amount' => '10984.00',
            'transaction_date' => '2026-04-02', 'liquidation_date' => '2026-04-02', 'bank_status' => 'Paid', 'import_status' => 'OK',
        ]);

        $this->actingAs($this->owner)->post(route('brs.upload-run'), [
            'bank_type' => 'ICICI',
            'payment_side' => 'debit',
            'date_tolerance' => 3,
            'period_from' => '2026-11-03',
            'period_to' => '2026-11-03',
            'erp_file' => UploadedFile::fake()->createWithContent('icici_h2h_erp.xls', $erpHtml),
            'statement_file' => UploadedFile::fake()->createWithContent('icici_h2h_stmt.csv', $stmtCsv),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $session = DirectBrsSession::latest('id')->firstOrFail();

        // Only the exact invoice + typed UTR bridge auto-matches. A check/name bridge remains review-only.
        $this->assertSame(1, $session->matched_count);
        $this->assertSame('664050.00', $session->matched_amount);
        $this->assertSame(3, $session->summary['payment_bridge']['linked_erp_rows']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['invoice_num' => '3480058', 'brs_status' => 'matched', 'match_rule' => 'payment_response_bridge']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['invoice_num' => 'BVE-1009999', 'brs_status' => 'review', 'match_rule' => 'payment_response_review']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['invoice_num' => '3479973', 'brs_status' => 'review', 'match_rule' => 'payment_response_review']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['invoice_num' => 'BVE-1008888', 'brs_status' => 'review']);

        // Bounced statement line must be enriched with failed H2H Invoice 3478806 & beneficiary
        $bounceState = DirectBrsLineState::where('direct_brs_session_id', $session->id)->where('brs_status', 'unbooked_bounce')->firstOrFail();
        $this->assertStringContainsString('3478806', $bounceState->discrepancy_note);

        // Now verify SBI SBIN... UTR extraction & H2H bridge
        $sbiFile = \App\Models\BankFile::create([
            'created_by' => $this->owner->id, 'original_filename' => 'sbi_h2h.csv', 'stored_path' => 'test',
            'source_type' => 'AUTO', 'bank_type' => 'SBI', 'received_at' => now(), 'file_hash' => bin2hex(random_bytes(32)),
        ]);
        \App\Models\BankTransaction::create([
            'bank_file_id' => $sbiFile->id, 'row_number' => 1, 'debit_account_no' => '35204728870', 'beneficiary_account_no' => '7788',
            'beneficiary_name' => 'SHARDA TRADING CO', 'transaction_id' => '26472', 'payment_ref_no' => 'SBIN526308696067',
            'invoice_id' => '3184634', 'amount' => '168300.00',
            'transaction_date' => '2026-11-04', 'liquidation_date' => '2026-11-04', 'bank_status' => 'SUCCESS', 'import_status' => 'OK',
        ]);
        $sbiErpHtml = '<html><body><table>'
            .'<tr><td>OPENING BALANCE:</td><td colspan="2">500000.00</td><td colspan="4">BANK NAME: SBI MAIN H2H</td></tr>'
            .'<tr><td>Invoice Num</td><td>Invoice Date</td><td>Vendor Name</td><td>Check Number</td><td>Debit</td><td>Credit</td><td>Description</td></tr>'
            .'<tr><td>3184634</td><td>04-Nov-26</td><td>SHARDA TRADING CO</td><td>26472</td><td>168300.00</td><td></td><td>SBI NEFT</td></tr>'
            .'<tr><td>CLOSING BALANCE:</td><td colspan="2">331700.00</td><td>TOTAL</td><td>168300.00</td><td>0.00</td><td></td></tr>'
            .'</table></body></html>';
        $sh = fopen('php://temp', 'w+');
        fputcsv($sh, ['Account Number: 35204728870']);
        fputcsv($sh, ['Transaction ID', 'Value Date', 'Description', 'Cr/Dr', 'Transaction Amount(INR)', 'Available Balance(INR)']);
        fputcsv($sh, ['SB1', '04/11/2026', 'WDL TFR NEFT*SBIN0007665*SBIN526308696067*SHARDA TRADING CO', 'DR', '168300.00', '331700.00']);
        rewind($sh);
        $sbiStmtCsv = stream_get_contents($sh);
        fclose($sh);

        // Balmer Lawrie batch check + invoice BALMER/... bridges to H2H BALMER LAWRIE & corroborates CMS/0019... statement pair into payment_response_review
        $balmerFile = \App\Models\BankFile::create([
            'created_by' => $this->owner->id, 'original_filename' => 'balmer_h2h.xls', 'stored_path' => 'test',
            'source_type' => 'MANUAL', 'bank_type' => 'ICICI', 'received_at' => now(), 'file_hash' => bin2hex(random_bytes(32)),
        ]);
        \App\Models\BankTransaction::create([
            'bank_file_id' => $balmerFile->id, 'row_number' => 1, 'debit_account_no' => '000651000129', 'beneficiary_account_no' => '8888',
            'beneficiary_name' => 'BALMER LAWRIE & CO LTD', 'transaction_id' => '21769', 'payment_ref_no' => 'CMS5618404810',
            'utr_bank_remarks' => 'IN22609206559240-Credited on 2026-04-02', 'invoice_id' => '3421648', 'amount' => '10984.00',
            'transaction_date' => '2026-04-02', 'liquidation_date' => '2026-04-02', 'bank_status' => 'Paid', 'import_status' => 'OK',
        ]);

        $this->actingAs($this->owner)->post(route('brs.upload-run'), [
            'bank_type' => 'SBI', 'payment_side' => 'debit', 'date_tolerance' => 3,
            'period_from' => '2026-11-04', 'period_to' => '2026-11-04',
            'erp_file' => UploadedFile::fake()->createWithContent('sbi_erp.xls', $sbiErpHtml),
            'statement_file' => UploadedFile::fake()->createWithContent('sbi_stmt.csv', $sbiStmtCsv),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $sbiSess = DirectBrsSession::latest('id')->firstOrFail();
        $this->assertSame('TALLIED', $sbiSess->status);
        $this->assertSame(1, $sbiSess->matched_count);

        // Maker-Checker Review Approval on the first ICICI session
        // New response history was uploaded after that run; re-run before reviewing current evidence.
        $session = app(\App\Services\DirectBrsReconciliationService::class)->reconcile(
            $session->cashBook, $session->statement, $this->owner, 3, '2026-11-03', '2026-11-03');
        $reviewEntry = ErpCashBookEntry::where('erp_cash_book_id', $session->erp_cash_book_id)->where('invoice_num', 'BVE-1008888')->firstOrFail();
        $this->post(route('brs.approve-review', $session), [
            'erp_entry_ids' => [$reviewEntry->id],
            'approval_note' => 'Verified vendor & amount',
        ])->assertForbidden(); // UPLOADER lacks reconciliation.approve by default

        $this->owner->forceFill(['permission_overrides' => ['reconciliation.approve' => true]])->save();
        $this->actingAs($this->owner->fresh())->post(route('brs.approve-review', $session), [
            'erp_entry_ids' => [$reviewEntry->id],
            'approval_note' => 'Verified vendor & amount on bank portal',
            'review_token' => app(\App\Services\BrsApprovalEvidence::class)->token($session),
        ])->assertRedirect()->assertSessionHasErrors('approval');
        $checker = User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);
        $this->actingAs($checker)->post(route('brs.approve-review', $session), [
            'erp_entry_ids' => [$reviewEntry->id], 'approval_note' => 'Independent source verification',
            'review_token' => app(\App\Services\BrsApprovalEvidence::class)->token($session),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $session->refresh();
        $this->assertSame(2, $session->matched_count);
        $this->assertSame('669050.00', $session->matched_amount);
    }

    public function test_icici_deep_rules_bank_service_gst_rounding_collapsed_names_and_statutory_reviews(): void
    {
        BankAccountMapping::create([
            'user_id' => $this->owner->id,
            'erp_bank_name' => 'ICICI BANK (CC A/C)-104',
            'bank_type' => 'ICICI',
            'account_number' => '000651000129',
        ]);
        $erpHtml = '<html><body><table>'
            .'<tr><td>OPENING BALANCE:</td><td colspan="2">1000000.00</td><td colspan="4">BANK NAME: ICICI BANK (CC A/C)-104</td></tr>'
            .'<tr><td>Invoice Num</td><td>Invoice Date</td><td>Vendor Name</td><td>Check Number</td><td>Debit</td><td>Credit</td><td>Description</td></tr>'
            .'<tr><td>DR/APR26/ICICI/BCH/JS-01</td><td>01-Apr-26</td><td>ICICI BANK LIMITED</td><td>21501724</td><td>35400.00</td><td></td><td>NTS/DE-0006NDLG00117021-Pos Ex Commission, NTS/DE-0006BGR0105620-Commission</td></tr>'
            .'<tr><td>DR/APR26/ICICI/BCH/JS-01</td><td>01-Apr-26</td><td>ICICI BANK LIMITED</td><td>21501725</td><td>4739.16</td><td></td><td>NTS/DE-0006NDLG00117021-Pos Ex Commission, NTS/DE-0006BGR0105620-Commission</td></tr>'
            .'<tr><td>CR/APR26/ICICI/BCH/JS-03</td><td>22-Apr-26</td><td>ICICI BANK LIMITED</td><td>21510499</td><td></td><td>15644.80</td><td>NTS/CAN-RE-0006NDLG00104021</td></tr>'
            .'<tr><td>100407/APR-2026/1</td><td>30-Apr-26</td><td>100407-BHOLA PROSAD KAHAR</td><td>21560717</td><td>123569.00</td><td></td><td>Salary for the Month of APR-2026</td></tr>'
            .'<tr><td>BALMER/MAR26/018</td><td>02-Apr-26</td><td>INTERGLOBE AVIATION LIMITED (INDIGO)</td><td>21769</td><td>10984.00</td><td></td><td>AIR TICKET</td></tr>'
            .'<tr><td>DR/APR26/ICICI/CARD/1130</td><td>03-Apr-26</td><td>61036-ADV-CARD-HPCL-BHATINDA-1130</td><td>6087828285</td><td>96500.00</td><td></td><td>RECHARGE OF CASH CARD-1130/61036</td></tr>'
            .'<tr><td>BVG-0001487</td><td>09-Apr-26</td><td>GOODS AND SERVICES TAX AUTHORITY</td><td>6087828451</td><td>3890662.00</td><td></td><td>GST-TDS FOR MARCH 2026</td></tr>'
            .'<tr><td>CLOSING BALANCE:</td><td colspan="2">-3146209.36</td><td>TOTAL</td><td>4161854.16</td><td>15644.80</td><td></td></tr>'
            .'</table></body></html>';

        $h = fopen('php://temp', 'w+');
        fputcsv($h, ['Transactions List - BRIDGE & ROOF (INR) - 000651000129']);
        fputcsv($h, ['No.', 'Transaction ID', 'Value Date', 'Txn Posted Date', 'ChequeNo.', 'Description', 'Cr/Dr', 'Transaction Amount(INR)', 'Available Balance(INR)']);
        fputcsv($h, ['1', 'S1', '01/04/2026', '01/04/2026 10:00:00 AM', '-', 'NTS/DE-0006NDLG00117021-Pos Ex Commission-01-Apr-26 to 30-Apr-26', 'DR', '35400.00', '964600.00']);
        fputcsv($h, ['2', 'S2', '01/04/2026', '01/04/2026 10:00:00 AM', '-', 'NTS/DE-0006BGR0105620-Commission-01-Apr-26 to 31-May-26', 'DR', '4739.17', '959860.83']);
        fputcsv($h, ['3', 'S3', '02/04/2026', '02/04/2026 10:00:00 AM', '-', 'CMS/001918654496/BALMER LAWRIE & CO LTD', 'DR', '10984.00', '948876.83']);
        fputcsv($h, ['4', 'S4', '03/04/2026', '03/04/2026 10:00:00 AM', '-', 'INF/NEFT/IN42609357036309/ICIC0000106/PREPAID CARD/BRIDGEANDROOFCO', 'DR', '96500.00', '852376.83']);
        fputcsv($h, ['5', 'S5', '09/04/2026', '09/04/2026 10:00:00 AM', '-', 'GIB/002062581819/GST       /26041800010088', 'DR', '3890662.00', '-3038285.17']);
        fputcsv($h, ['6', 'S6', '22/04/2026', '22/04/2026 10:00:00 AM', '-', 'NTS/CAN-RE-0006NDLG00104021', 'CR', '15644.80', '-3022640.37']);
        fputcsv($h, ['7', 'S7', '30/04/2026', '30/04/2026 10:00:00 AM', '-', 'INF/NEFT/IN42612056116553/UCBA0000798/SALARY AND TA APR 26/BHOLAPRASADKAHA', 'DR', '123569.00', '-3146209.37']);
        rewind($h);
        $stmtCsv = stream_get_contents($h);
        fclose($h);

        // Balmer Lawrie batch check + invoice BALMER/... bridges to H2H BALMER LAWRIE & corroborates CMS/0019... statement pair into payment_response_review
        $balmerFile = \App\Models\BankFile::create([
            'created_by' => $this->owner->id, 'original_filename' => 'balmer_h2h.xls', 'stored_path' => 'test',
            'source_type' => 'MANUAL', 'bank_type' => 'ICICI', 'received_at' => now(), 'file_hash' => bin2hex(random_bytes(32)),
        ]);
        \App\Models\BankTransaction::create([
            'bank_file_id' => $balmerFile->id, 'row_number' => 1, 'debit_account_no' => '000651000129', 'beneficiary_account_no' => '8888',
            'beneficiary_name' => 'BALMER LAWRIE & CO LTD', 'transaction_id' => '21769', 'payment_ref_no' => 'CMS5618404810',
            'utr_bank_remarks' => 'IN22609206559240-Credited on 2026-04-02', 'invoice_id' => '3421648', 'amount' => '10984.00',
            'transaction_date' => '2026-04-02', 'liquidation_date' => '2026-04-02', 'bank_status' => 'Paid', 'import_status' => 'OK',
        ]);

        $this->actingAs($this->owner)->post(route('brs.upload-run'), [
            'bank_type' => 'ICICI',
            'payment_side' => 'debit',
            'date_tolerance' => 3,
            'period_from' => '2026-04-01',
            'period_to' => '2026-04-30',
            'erp_file' => UploadedFile::fake()->createWithContent('icici_deep.xls', $erpHtml),
            'statement_file' => UploadedFile::fake()->createWithContent('icici_deep.csv', $stmtCsv),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $session = DirectBrsSession::latest('id')->firstOrFail();
        // 2 exact BANK_SERVICE matches (35400 NTS/DE + 15644.80 NTS/CAN-RE)
        $this->assertSame(2, $session->matched_count);
        // 1 BANK_SERVICE GST rounding variance (4739.16 vs 4739.17 => 0.01)
        $this->assertDatabaseHas('erp_cash_book_entries', [
            'erp_cash_book_id' => $session->erp_cash_book_id,
            'reference' => '21501725',
            'brs_status' => 'amount_mismatch',
        ]);
        // All 4 ICICI party/channel patterns cleanly link into review (0 left blindly unpresented!); 21769 upgrades to payment_response_review via Balmer H2H corroboration
        $this->assertDatabaseHas('erp_cash_book_entries', [
            'erp_cash_book_id' => $session->erp_cash_book_id,
            'reference' => '21769',
            'brs_status' => 'review',
            'match_rule' => 'payment_response_review',
        ]);
        foreach (['21560717', '6087828285', '6087828451'] as $reviewRef) {
            $this->assertDatabaseHas('erp_cash_book_entries', [
                'erp_cash_book_id' => $session->erp_cash_book_id,
                'reference' => $reviewRef,
                'brs_status' => 'review',
                'match_rule' => 'amount_date_vendor_review',
            ]);
        }
        $this->actingAs($this->owner)->get(route('brs.show', [$session, 'tab' => 'ready', 'rule' => 'amount_date_vendor_review']))
            ->assertOk()
            ->assertDontSee('brs-select-all-review');

        $this->owner->forceFill(['permission_overrides' => ['reconciliation.approve' => true]])->save();
        $checker = User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);
        $this->actingAs($checker)->get(route('brs.show', [$session, 'tab' => 'ready', 'rule' => 'amount_date_vendor_review']))
            ->assertOk()
            ->assertSee('brs-select-all-review');
    }

    public function test_n_to_1_vendor_batch_1_to_n_tranche_split_delayed_clearing_and_phonetic_h2h_corroboration(): void
    {
        BankAccountMapping::create([
            'user_id' => $this->owner->id,
            'erp_bank_name' => 'ICICI BANK (CC A/C)-104',
            'bank_type' => 'ICICI',
            'account_number' => '000651000129',
        ]);
        $this->owner->forceFill(['permission_overrides' => ['reconciliation.approve' => true]])->save();

        // H2H file holds unlinked tx_id/invoice for JAMMU SRINU so secondary H2H amount+date+beneficiary corroboration kicks in
        $h2hFile = \App\Models\BankFile::create([
            'created_by' => $this->owner->id, 'original_filename' => 'icici_corrob.xls', 'stored_path' => 'test',
            'source_type' => 'MANUAL', 'bank_type' => 'ICICI', 'received_at' => now(), 'file_hash' => bin2hex(random_bytes(32)),
        ]);
        \App\Models\BankTransaction::create([
            'bank_file_id' => $h2hFile->id, 'row_number' => 1, 'debit_account_no' => '000651000129', 'beneficiary_account_no' => '7777',
            'beneficiary_name' => 'JAMMU SRINU', 'transaction_id' => '21637', 'payment_ref_no' => 'CMS5623318999',
            'utr_bank_remarks' => 'IN22609610099999-Credited on 2026-04-06', 'invoice_id' => '3422808', 'amount' => '21240.00',
            'transaction_date' => '2026-04-06', 'liquidation_date' => '2026-04-06', 'bank_status' => 'Paid', 'import_status' => 'OK',
        ]);

        // Opening 100000000 - debits (92825 + 58485412 + 21240 + 32835 + 95763 + 151796 + 49500 + 29252 + 29252) = 41012125.00
        $erpHtml = '<html><body><table>'
            .'<tr><td>OPENING BALANCE:</td><td colspan="2">100000000.00</td><td colspan="4">BANK NAME: ICICI BANK (CC A/C)-104</td></tr>'
            .'<tr><td>Invoice Num</td><td>Invoice Date</td><td>Vendor Name</td><td>Check Number</td><td>Debit</td><td>Credit</td><td>Description</td></tr>'
            .'<tr><td>BVC/APR25/MISC-2</td><td>06-Apr-26</td><td>JAMMU SRINU</td><td>6087829406</td><td>21240.00</td><td></td><td>Voucher corroboration</td></tr>'
            .'<tr><td>KOL/JCC/MAT26/002</td><td>07-Apr-26</td><td>JCC INDIA PRIVATE LIMITED</td><td>21889</td><td>32835.00</td><td></td><td>Transport bill</td></tr>'
            .'<tr><td>KOL/JCC/MAT26/008</td><td>07-Apr-26</td><td>JCC INDIA PRIVATE LIMITED</td><td>21889</td><td>29252.00</td><td></td><td>Equal K=K bill A</td></tr>'
            .'<tr><td>KOL/JCC/MAT26/011</td><td>07-Apr-26</td><td>JCC INDIA PRIVATE LIMITED</td><td>21889</td><td>29252.00</td><td></td><td>Equal K=K bill B</td></tr>'
            .'<tr><td>88887/GST-TDS/MAR-26/01</td><td>10-Apr-26</td><td>GOODS AND SERVICES TAX AUTHORITY</td><td>6087829508</td><td>58485412.00</td><td></td><td>GST-TDS tranche split</td></tr>'
            .'<tr><td>101045/APR-2026/120</td><td>30-Apr-26</td><td>101045-CHAKRADHAR DUTTA</td><td>21560344</td><td>82686.00</td><td></td><td>Salary APR 26</td></tr>'
            .'<tr><td>101045/APR/068</td><td>30-Apr-26</td><td>101045-CHAKRADHAR DUTTA</td><td>6087828598</td><td>10139.00</td><td></td><td>TA APR 26</td></tr>'
            .'<tr><td>101190/APR-2026/56</td><td>30-Apr-26</td><td>101190-GONESH CHAKRABARTY</td><td>21558000</td><td>95763.00</td><td></td><td>Salary phonetic</td></tr>'
            .'<tr><td>100638/APR-2026/224</td><td>30-Apr-26</td><td>100638-TAPAS KUMAR SOM</td><td>21557258</td><td>151796.00</td><td></td><td>Salary delayed clearing</td></tr>'
            .'<tr><td>BVC-MAR26-297</td><td>07-May-26</td><td>A.P.DHAMIJA</td><td>6087832081</td><td>55000.00</td><td></td><td>Gross invoice</td></tr>'
            .'<tr><td>BVC-MAR26-297-TDS</td><td>07-May-26</td><td>A.P.DHAMIJA</td><td>6087829856</td><td></td><td>5500.00</td><td>TDS deduction</td></tr>'
            .'<tr><td>CLOSING BALANCE:</td><td colspan="2">41012125.00</td><td>TOTAL</td><td>58993375.00</td><td>5500.00</td><td></td></tr>'
            .'</table></body></html>';

        $h = fopen('php://temp', 'w+');
        fputcsv($h, ['Transactions List - BRIDGE & ROOF (INR) - 000651000129']);
        fputcsv($h, ['No.', 'Transaction ID', 'Value Date', 'Txn Posted Date', 'ChequeNo.', 'Description', 'Cr/Dr', 'Transaction Amount(INR)', 'Available Balance(INR)']);
        fputcsv($h, ['1', 'S1', '06/04/2026', '', '-', 'CMS/001920539999/JAMMU SRINU', 'DR', '21240.00', '99978760.00']);
        fputcsv($h, ['2', 'S2', '07/04/2026', '', '-', 'CMS/001921220115/JCC INDIA PRIVATE LIMITED', 'DR', '32835.00', '99945925.00']);
        fputcsv($h, ['2a', 'S2A', '07/04/2026', '', '-', 'CMS/001921220113/JCC INDIA PRIVATE LIMITED', 'DR', '29252.00', '99916673.00']);
        fputcsv($h, ['2b', 'S2B', '07/04/2026', '', '-', 'CMS/001921220114/JCC INDIA PRIVATE LIMITED', 'DR', '29252.00', '99887421.00']);
        fputcsv($h, ['3', 'S3', '10/04/2026', '', '-', 'GIB/002062650867/GST       /26042700078734', 'DR', '8485412.00', '91402009.00']);
        fputcsv($h, ['4', 'S4', '10/04/2026', '', '-', 'GIB/002062650585/GST       /26042700078655', 'DR', '50000000.00', '41402009.00']);
        fputcsv($h, ['5', 'S5', '30/04/2026', '', '-', 'INF/NEFT/IN42612056115979/SBIN0007192/SALARY AND TA APR 26/CHAKRADHARDUTTA', 'DR', '92825.00', '41309184.00']);
        fputcsv($h, ['6', 'S6', '30/04/2026', '', '-', 'INF/NEFT/IN42612056119186/IDIB000R024/SALARY AND TA APR 26/GANESHCHAKRABOR', 'DR', '95763.00', '41213421.00']);
        fputcsv($h, ['7', 'S7', '07/05/2026', '', '-', 'INF/NEFT/IN42612751076526/SBIN0000178/SALARY AND TA APR 26/TAPASKUMARSOM', 'DR', '151796.00', '41061625.00']);
        fputcsv($h, ['8', 'S8', '07/05/2026', '', '-', 'CMS/001936293000/A.P.DHAMIJA', 'DR', '49500.00', '41012125.00']);
        rewind($h);
        $stmtCsv = stream_get_contents($h);
        fclose($h);

        $this->actingAs($this->owner->fresh())->post(route('brs.upload-run'), [
            'bank_type' => 'ICICI',
            'payment_side' => 'debit',
            'date_tolerance' => 3,
            'period_from' => '2026-04-01',
            'period_to' => '2026-05-15',
            'erp_file' => UploadedFile::fake()->createWithContent('icici_full_auto.xls', $erpHtml),
            'statement_file' => UploadedFile::fake()->createWithContent('icici_full_auto.csv', $stmtCsv),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $session = DirectBrsSession::latest('id')->firstOrFail();
        $this->assertSame('0.00', $session->proof_difference);
        $this->assertSame(0, ErpCashBookEntry::forBrsSession($session)->where('result.brs_status', 'unpresented')->count());

        $this->assertDatabaseHas('erp_cash_book_entries', ['reference' => '6087829406', 'brs_status' => 'review', 'match_rule' => 'payment_response_review']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['reference' => '21889', 'brs_status' => 'review', 'match_rule' => 'amount_date_vendor_review']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['reference' => '21558000', 'brs_status' => 'review', 'match_rule' => 'amount_date_vendor_review']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['reference' => '21560344', 'brs_status' => 'review', 'match_rule' => 'vendor_batch_sum_review']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['reference' => '6087828598', 'brs_status' => 'review', 'match_rule' => 'vendor_batch_sum_review']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['reference' => '6087829508', 'brs_status' => 'review', 'match_rule' => 'split_bank_tranche_review']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['reference' => '21557258', 'brs_status' => 'review', 'match_rule' => 'delayed_clearing_review']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['reference' => '6087832081', 'brs_status' => 'review', 'match_rule' => 'vendor_batch_sum_review']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['invoice_num' => 'KOL/JCC/MAT26/008', 'brs_status' => 'review', 'match_rule' => 'equal_amount_party_review']);

        // 1-Click Confirm All Verified Pairs on Ready-to-Confirm tab -> promotes all 11 ERP rows atomically to TALLIED!
        $checker = User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);
        $this->actingAs($checker)->get(route('brs.show', [$session, 'tab' => 'ready']))
            ->assertOk()
            ->assertSee('brs-approve-all');

        $this->actingAs($checker)->post(route('brs.approve-all', $session), [
            'rule' => 'all',
            'approval_note' => 'Verified N:1 payroll/TDS batches, 1:N GST split, K=K tickets, phonetic & H2H pairs',
            'review_token' => app(\App\Services\BrsApprovalEvidence::class)->token($session),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $session->refresh();
        $this->assertSame(11, $session->matched_count);
        $this->assertSame('58998875.00', $session->matched_amount);
        $this->assertSame('0.00', $session->proof_difference);
        $this->assertSame('0.00', $session->summary['unresolved_totals']['erp_dr']);
        $this->assertSame('0.00', $session->summary['unresolved_totals']['erp_cr']);
        $this->assertSame('0.00', $session->summary['unresolved_totals']['bank_dr']);
    }

    public function test_sbi_corporate_statement_17digit_header_dcr_ref_col_mod_sweep_and_3way_h2h_bridge(): void
    {
        BankAccountMapping::create([
            'user_id' => $this->owner->id,
            'erp_bank_name' => 'SBI CC 35204728870',
            'bank_type' => 'SBI',
            'account_number' => '00000035204728870',
        ]);
        $this->owner->forceFill(['permission_overrides' => ['reconciliation.approve' => true]])->save();

        // 1. Import real SBI ~-delimited H2H reverse response (11-digit debit_account_no 35204728870 + rejected col-20 row)
        $bankFile = BankFile::create([
            'bank_type' => 'SBI',
            'source_type' => 'MANUAL',
            'original_filename' => 'rev_SBI_test.txt',
            'stored_path' => 'uploads/rev_SBI_test.txt',
            'file_hash' => hash('sha256', 'rev_SBI_test'),
            'status' => 'PROCESSING',
            'received_at' => now(),
            'created_by' => $this->owner->id,
        ]);

        $h2hLines = [
            implode('~', ['Sl. No', 'CORP ID', 'Customer Name', 'Transaction type', 'Amount', 'Debit Account no', 'IFSC', 'Beneficiary Account No', 'Beneficiary Name', 'Remarks for Client', 'Remarks for Beneficiary', 'Transaction Id', 'TRANSACTION DATE', 'Invoice Id', 'Invoice Id & Advice Date', 'Email Id', 'Mobile', 'PAYMENT DATE', 'PAYMENT STATUS', 'PAYMENT UTR NUMBER', 'BANK REMARKS']),
            implode('~', ['1', 'BRCORP', 'BRIDGE & ROOF', 'NEFT', '12000.00', '_00000035204728870', 'SBIN0001234', '111222333444', 'ALPHA SUPPLIES', '', '', 'SBITX01', '02/05/2026', 'INV-SBI-1', 'INV-SBI-1', '', '', '02/05/2026', 'PAID', 'SBIN526308696067', 'Processed']),
            implode('~', ['2', 'BRCORP', 'BRIDGE & ROOF', 'RTGS', '25000.00', '35204728870', 'HDFC0000100', '222333444555', 'BETA ENGINEERING', '', '', 'SBITX02', '03/05/2026', 'INV-SBI-2', 'INV-SBI-2', '', '', '03/05/2026', 'PAID', 'SBINR12026110448995535', 'Processed']),
            implode('~', ['3', 'BRCORP', 'BRIDGE & ROOF', 'DCR', '8500.00', '35204728870', 'SBIN0000001', '333444555666', 'GAMMA SERVICES', '', '', 'SBITX03', '04/05/2026', 'INV-SBI-3', 'INV-SBI-3', '', '', '04/05/2026', 'PAID', '862619608', 'DCR Internal']),
            implode('~', ['4', 'BRCORP', 'BRIDGE & ROOF', 'NEFT', '9999.00', '35204728870', 'SBIN0000001', '444555666777', 'FAILED VENDOR', '', '', 'SBITX04', '04/05/2026', 'INV-SBI-FAIL', 'INV-SBI-FAIL', '', '', '04/05/2026', 'REJECTED', '', 'INSUFFICIENT FUNDS']),
        ];

        $tmpPath = tempnam(sys_get_temp_dir(), 'sbi_h2h_');
        file_put_contents($tmpPath, implode("\n", $h2hLines));
        try {
            (new SBIBankFileImport($bankFile))->import($tmpPath);
        } finally {
            @unlink($tmpPath);
        }

        $this->assertDatabaseHas('bank_transactions', [
            'bank_file_id' => $bankFile->id,
            'transaction_id' => 'SBITX01',
            'debit_account_no' => '00000035204728870',
            'import_status' => 'OK',
        ]);
        $this->assertDatabaseHas('bank_transactions', [
            'bank_file_id' => $bankFile->id,
            'transaction_id' => 'SBITX04',
            'import_status' => 'OK',
            'bank_status' => 'REJECTED',
            'utr_bank_remarks' => 'INSUFFICIENT FUNDS',
            'reject_reason' => 'INSUFFICIENT FUNDS',
        ]);

        // 2. ERP Cash Book + SBI Corporate 2-cell 17-digit underscored account statement with Ref No./Cheque No.
        $erpHtml = '<html><head><meta charset="UTF-8"></head><body><table>'
            .'<tr><td>OPENING BALANCE:</td><td colspan="2">500000.00</td><td colspan="4">BANK NAME: SBI CC 35204728870</td></tr>'
            .'<tr><td>Invoice Num</td><td>Invoice Date</td><td>Vendor Name</td><td>Check Number</td><td>Debit</td><td>Credit</td><td>Description</td></tr>'
            .'<tr><td>INV-SBI-1</td><td>02-May-26</td><td>ALPHA SUPPLIES</td><td>6087810001</td><td>12000.00</td><td></td><td>NEFT payment</td></tr>'
            .'<tr><td>INV-SBI-2</td><td>03-May-26</td><td>BETA ENGINEERING</td><td>6087810002</td><td>25000.00</td><td></td><td>RTGS payment</td></tr>'
            .'<tr><td>INV-SBI-3</td><td>04-May-26</td><td>GAMMA SERVICES</td><td>6087810003</td><td>8500.00</td><td></td><td>SBI DCR payment</td></tr>'
            .'<tr><td>INV-SBI-4</td><td>05-May-26</td><td>DELTA INFRA</td><td>IGADQ998877</td><td>6000.00</td><td></td><td>INB online payment</td></tr>'
            .'<tr><td>INV-SBI-5</td><td>05-May-26</td><td>CLEARING VENDOR</td><td>456789</td><td>4000.00</td><td></td><td>Cheque issued</td></tr>'
            .'<tr><td>TDS-26Q-01</td><td>06-May-26</td><td>INCOME TAX DEPT</td><td>6087810006</td><td>15000.00</td><td></td><td>Direct Tax OLTAS Challan</td></tr>'
            .'<tr><td>CLOSING BALANCE:</td><td colspan="2">429500.00</td><td>TOTAL</td><td>70500.00</td><td>0.00</td><td></td></tr>'
            .'</table></body></html>';

        $h = fopen('php://temp', 'w+');
        fputcsv($h, ['Account Number', '_00000035204728870', '', '', '', '', '']);
        fputcsv($h, ['Txn Date', 'Value Date', 'Description', 'Ref No./Cheque No.', 'Debit', 'Credit', 'Balance']);
        fputcsv($h, ['02/05/2026', '02/05/2026', 'BY TRANSFER-NEFT*SBIN0001234*SBIN526308696067*ALPHA SUPPLIES', '-', '12000.00', '', '488000.00']);
        fputcsv($h, ['03/05/2026', '03/05/2026', 'TO TRANSFER-RTGS*HDFC0000100*SBINR12026110448995535*BETA ENGINEERING', '-', '25000.00', '', '463000.00']);
        fputcsv($h, ['04/05/2026', '04/05/2026', 'TO TRANSFER-DCR-GAMMA SERVICES', '862619608', '8500.00', '', '454500.00']);
        fputcsv($h, ['05/05/2026', '05/05/2026', 'TO TRANSFER-INB*IGADQ998877*DELTA INFRA', '-', '6000.00', '', '448500.00']);
        fputcsv($h, ['05/05/2026', '05/05/2026', 'TO CLEARING-CHQ CLEARING VENDOR', '456789', '4000.00', '', '444500.00']);
        fputcsv($h, ['06/05/2026', '06/05/2026', 'DIRECT TAX-CBDT-OLTAS CHALLAN', '-', '15000.00', '', '429500.00']);
        fputcsv($h, ['06/05/2026', '06/05/2026', 'WDL TFR AUTO SWEEP TO MOD 00000035209999999', '-', '50000.00', '', '379500.00']);
        rewind($h);
        $stmtCsv = stream_get_contents($h);
        fclose($h);

        $this->actingAs($this->owner->fresh())->post(route('brs.upload-run'), [
            'bank_type' => 'SBI',
            'payment_side' => 'debit',
            'date_tolerance' => 3,
            'period_from' => '2026-05-01',
            'period_to' => '2026-05-10',
            'erp_file' => UploadedFile::fake()->createWithContent('sbi_cashbook.xls', $erpHtml),
            'statement_file' => UploadedFile::fake()->createWithContent('sbi_statement.csv', $stmtCsv),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $session = DirectBrsSession::latest('id')->firstOrFail();
        $this->assertSame('00000035204728870', $session->statement->account_number);
        $this->assertSame(0, ErpCashBookEntry::forBrsSession($session)->where('result.brs_status', 'unpresented')->count());

        // Full SBI account digits (11 <-> 17 CBS padding) bridge via H2H across padded and unpadded representations.
        $this->assertDatabaseHas('erp_cash_book_entries', ['invoice_num' => 'INV-SBI-1', 'brs_status' => 'matched', 'match_rule' => 'payment_response_bridge']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['invoice_num' => 'INV-SBI-2', 'brs_status' => 'matched', 'match_rule' => 'payment_response_bridge']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['invoice_num' => 'INV-SBI-3', 'brs_status' => 'review', 'match_rule' => 'payment_response_review']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['invoice_num' => 'INV-SBI-4', 'brs_status' => 'matched']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['invoice_num' => 'INV-SBI-5', 'brs_status' => 'matched']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['invoice_num' => 'TDS-26Q-01', 'brs_status' => 'review', 'match_rule' => 'amount_date_vendor_review']);

        // SBI MOD Auto-Sweep isolated into unbooked_sweep, NOT operational unbooked_debit
        $sweepLine = BankStatementLine::where('bank_statement_id', $session->bank_statement_id)
            ->where('narration', 'WDL TFR AUTO SWEEP TO MOD 00000035209999999')
            ->firstOrFail();
        $this->assertDatabaseHas('direct_brs_line_states', [
            'direct_brs_session_id' => $session->id,
            'bank_statement_line_id' => $sweepLine->id,
            'brs_status' => 'unbooked_sweep',
        ]);
        $this->assertSame(0, DirectBrsLineState::where('direct_brs_session_id', $session->id)->where('brs_status', 'unbooked_debit')->count());

        // 1-Click Confirm All promotes DCR & OLTAS Tax pairs -> 6/6 matched and operational proof = 0.00!
        $checker = User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);
        $this->actingAs($checker)->post(route('brs.approve-all', $session), [
            'rule' => 'all',
            'approval_note' => 'Confirmed SBI DCR & OLTAS pairs',
            'review_token' => app(\App\Services\BrsApprovalEvidence::class)->token($session),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $session->refresh();
        $this->assertSame(6, $session->matched_count);
        $this->assertSame('70500.00', $session->matched_amount);
        $this->assertSame('0.00', $session->summary['unresolved_totals']['erp_dr']);
        $this->assertSame('0.00', $session->summary['unresolved_totals']['bank_dr']);
        $this->assertSame(1, $session->summary['siso_sweeps']['count']);
        $this->assertSame('50000.00', $session->summary['siso_sweeps']['dr']);
        $this->assertSame('0.00', $session->summary['adjusted_proof_difference']);
    }
}
