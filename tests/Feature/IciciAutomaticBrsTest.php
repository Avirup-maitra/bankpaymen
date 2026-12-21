<?php

namespace Tests\Feature;

use App\Models\{BankAccountMapping, BankFile, BankStatement, BankTransaction, ErpCashBookEntry, User};
use App\Services\{BankStatementImport, BankStatementParser, DirectBrsReconciliationService, ErpCashBookImportService};
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class IciciAutomaticBrsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('bankfiles.icici_automatic_brs', true);
        Storage::fake('local');
        $this->owner = User::factory()->create(['role' => 'UPLOADER', 'is_active' => true]);
        BankAccountMapping::create(['user_id' => $this->owner->id, 'erp_bank_name' => 'ICICI AUTO TEST',
            'bank_type' => 'ICICI', 'account_number' => '00012345']);
    }

    // Every fixture passes through both real importers, then the entire reconciliation service.
    private function reconcile(array $erp, array $bank)
    {
        $closing = 100000000;
        $entries = [];
        foreach ($erp as $i => $e) {
            $e += ['invoice' => 'INV-'.($i+1), 'date' => '2026-05-02', 'party' => 'ALPHA ENGINEERING LIMITED',
                'ref' => '', 'amount' => '100.00', 'dir' => 'DR', 'description' => ''];
            $closing += BankStatementParser::paise(Money::parse($e['amount'])) * ($e['dir'] === 'DR' ? -1 : 1);
            $entries[] = [$e['invoice'], $e['date'], $e['party'], $e['ref'],
                $e['dir'] === 'DR' ? $e['amount'] : '', $e['dir'] === 'CR' ? $e['amount'] : '', $e['description']];
        }
        $book = app(ErpCashBookImportService::class)->importCashBookDetailed($this->owner, [
            ['CASH BOOK FOR PERIOD FROM 01-May-26 TO 30-Jun-26'],
            ['OPENING BALANCE:', '1000000.00', 'BANK NAME: ICICI AUTO TEST'],
            ['Invoice Num', 'Invoice Date', 'Vendor Name', 'Check Number', 'Debit', 'Credit', 'Description'],
            ...$entries, ['CLOSING BALANCE:', BankStatementParser::decimal($closing)],
        ], (string) Str::uuid(), 'book.xls', 'debit', true, null, 'MANUAL', false)['cash_book'];
        $h = fopen('php://temp', 'w+');
        fputcsv($h, ['Transactions List - TEST (INR) - 00012345']);
        fputcsv($h, ['No.', 'Transaction ID', 'Value Date', 'Txn Posted Date', 'ChequeNo.', 'Description', 'Cr/Dr', 'Transaction Amount(INR)', 'Available Balance(INR)']);
        $balance = 100000000;
        foreach ($bank as $i => $b) {
            $b += ['date' => '2026-05-02', 'narration' => 'CMS/009900001234/ALPHA ENGINEERING LIMITED', 'amount' => '100.00', 'dir' => 'DR'];
            $balance += BankStatementParser::paise(Money::parse($b['amount'])) * ($b['dir'] === 'DR' ? -1 : 1);
            $balance += $b['break_paise'] ?? 0;
            fputcsv($h, [$i+1, 'TXN-'.($i+1), date('d/m/Y', strtotime($b['date'])), '', '-', $b['narration'], $b['dir'], $b['amount'], BankStatementParser::decimal($balance)]);
        }
        rewind($h);
        $file = UploadedFile::fake()->createWithContent('statement.csv', stream_get_contents($h));
        fclose($h);
        $statement = app(BankStatementImport::class)->import($this->owner, [$file], 'ICICI')[0];
        $run = app(DirectBrsReconciliationService::class)->reconcile($book, $statement, $this->owner, 3, '2026-05-01', '2026-06-30');
        $this->assertSame('icici_automatic', $run->summary['matching_mode']);
        $this->assertSame('0.00', $run->summary['adjusted_proof_difference']);
        $this->assertSame(0, ErpCashBookEntry::forBrsSession($run)->where('result.brs_status', 'review')->count());
        $this->assertSame(0, $run->lineStates()->where('brs_status', 'review')->count());
        $this->assertAllocations($run);
        return $run;
    }

    private function assertAllocations($run): void
    {
        $erp = ErpCashBookEntry::forBrsSession($run)->get()->keyBy('id');
        $banks = $run->lineStates()->with('statementLine')->get()->keyBy('bank_statement_line_id');
        $seen = [];
        foreach ($erp as $e) {
            if (!in_array($e->brs_status, ['matched', 'batch_matched'], true)) continue;
            $eids = $e->match_evidence['erp_entry_ids'] ?? [$e->id];
            $bids = $e->match_evidence['group_statement_line_ids'] ?? [$e->matched_statement_line_id];
            $key = implode(',', $eids).'|'.implode(',', $bids);
            $ep = $bp = 0;
            foreach ($eids as $id) $ep += BankStatementParser::paise($erp[$id]->amount) * ($erp[$id]->bank_direction === 'DR' ? 1 : -1);
            foreach ($bids as $id) {
                $this->assertTrue(!isset($seen[$id]) || $seen[$id] === $key, 'Bank allocation was reused.');
                $seen[$id] = $key;
                $this->assertContains($e->id, $banks[$id]->erp_entry_ids ?? [$banks[$id]->erp_cash_book_entry_id]);
                $line = $banks[$id]->statementLine;
                $bp += BankStatementParser::paise($line->amount) * ($line->direction === 'DR' ? 1 : -1);
            }
            $adjustment = $e->match_evidence['rounding_adjustment_paise'] ?? 0;
            $this->assertLessThanOrEqual(100, abs($adjustment));
            $this->assertSame($ep + $adjustment, $bp, 'Every allocation must conserve source paise plus its explicit adjustment.');
        }
    }

    public static function identityCases(): array
    {
        return [
            'full party and paise' => [[], [], 1],
            'collapsed legal name' => [[], ['narration' => 'CMS/009900001234/ALPHAENGINEERINGLIMITED'], 1],
            '15 character truncation' => [[], ['narration' => 'CMS/009900001234/ALPHAENGINEERIN'], 1],
            'short prefix is insufficient' => [[], ['narration' => 'CMS/009900001234/ALPHA'], 0],
            'different party same amount' => [[], ['narration' => 'CMS/009900001234/BETA ENGINEERING'], 0],
            '4 day clearing' => [[], ['date' => '2026-05-06'], 1],
            '15 day clearing' => [[], ['date' => '2026-05-17'], 1],
            '16 day clearing' => [[], ['date' => '2026-05-18'], 0],
            'early outside window' => [['date' => '2026-05-07'], [], 0],
            'authorized one paisa adjustment' => [[], ['amount' => '100.01'], 1],
            'difference above authorized limit' => [[], ['amount' => '101.01'], 0],
            'direction mandatory' => [[], ['dir' => 'CR'], 0],
            'employee middle abbreviation' => [['party' => '123456-DILIP KUMAR GHOSH'], ['narration' => 'SALARY/DILIPKRGHOSH'], 1],
            'middle omission limited to payroll' => [['party' => 'DILIP KUMAR GHOSH'], ['narration' => 'CMS/009900001234/DILIPGHOSH'], 0],
            'phonetics are not proof' => [['party' => '123456-KHOKHAN KOLAY'], ['narration' => 'SALARY/KHOKANKOLEY'], 0],
            'incoming remitter' => [['dir' => 'CR'], ['dir' => 'CR', 'narration' => 'RTGS-HDFCH00000001234-ALPHA ENGINEERING LTD-RECEIPT'], 1],
            'agency invoice family' => [['party' => '123456-EMPLOYEE NAME', 'invoice' => 'BALMER/TRAVEL/1'], ['narration' => 'CMS/009900001234/BALMER LAWRIE'], 1],
            'prepaid card purpose' => [['description' => 'CASH CARD RELOAD'], ['narration' => 'PREPAID CARD RELOAD'], 1],
            'stamp purpose' => [['description' => 'BG STAMP PAPER'], ['narration' => 'BG STAMP PAPER'], 1],
            'income tax purpose' => [['description' => 'INCOME TAX TDS'], ['narration' => 'GIB/123456789/DTAX'], 1],
            'GST purpose' => [['description' => 'GST DEPOSIT'], ['narration' => 'GIB/123456789/GST'], 1],
            'PF purpose' => [['description' => 'PROVIDENT FUND'], ['narration' => 'GIB/123456789/EPFO'], 1],
            'professional tax purpose' => [['description' => 'PROFESSIONAL TAX'], ['narration' => 'GIB/123456789/STAX'], 1],
            'grips professional tax' => [['description' => 'PROFESSIONAL TAX'], ['narration' => 'GRIPS/SBI MOPS'], 1],
            'tax code alone cannot identify vendor' => [[], ['narration' => 'GIB/123456789/GST'], 0],
            'names ending in pan are not truncated' => [['party' => '100928-SANDIPAN MANDAL'], ['narration' => 'INF/NEFT/IN42612056118016/SBIN0002233/SALARY AND TA APR 26/SANDIPANMANDAL'], 1],
            'trailing pan and truncated pan paren still strip' => [['party' => 'CONACENT CONSULTING PVT.LTD. (PAN NO.AACCC6156A)'], ['narration' => 'CMS/001933606369/CONACENT CONSULTING PVT.LTD. (PAN'], 1],
            'middle sri is preserved in employee name' => [['party' => '101979-SATYAVARAPU SRI RAMA R PRASANT'], ['narration' => 'INF/INFT/044949655341/SALARY AND TA JUNE 26/SATYAVARAPUSRIR'], 1],
            'two-letter surname with kumar abbreviation matches' => [['party' => '101052-LALTU KUMAR DE'], ['narration' => 'RTGS/ICICR42026053000547451/SBIN0010979/LALTU KRDE/SALARY'], 1],
            'leading mr honorific without space strips on payroll' => [['party' => '101626-MR.BABU'], ['narration' => 'INF/NEFT/IN42612056119779/SBIN0013212/SALARY AND TA APR 26/BABU'], 1],
            'legal suffix truncated before completion still matches at 14+ chars' => [['party' => 'STARBIC BUSINESS SOLUTIONS PRIVATE LIMITED'], ['narration' => 'CMS/001931903206/STARBIC BUSINESS SOLUTIONS PRIVAT'], 1],
            'erp and bank both truncated on private limited' => [['party' => 'TCA CORPORATE ADVISORS PRIVATE LIM'], ['narration' => 'CMS/001956453830/TCA CORPORATE ADVISORS PRIVATE LI'], 1],
            'relation slash inside cms tail is preserved' => [['party' => 'SOMA DAS (W/O 100697-MOHIT KUMAR DAS)'], ['narration' => 'CMS/001943079707/SOMA DAS (W/O 100697-MOHIT KUMAR'], 1],
            'fd rd transfer extracts corporate party' => [['party' => 'BRIDGE & ROOF CO ( INDIA ) LTD.'], ['narration' => 'TRF to FD/RD 000613118447 BRIDGE & ROOF COMPANY (I'], 1],
            'dropping first name requires independent proof' => [['party' => '100765-MD. SAMSAD ALI'], ['narration' => 'INF/NEFT/IN42612056119686/SBIN0001822/SALARY AND TA APR 26/SAMSADALI'], 0],
            'short two-letter surname guard prevents md prefix ambiguity' => [['party' => '100001-MD ROY'], ['narration' => 'SALARY/ROY'], 0],
            'unprovided middle name cannot be invented' => [['party' => '100412-AMAL KANTHAL'], ['narration' => 'INF/NEFT/IN42612056116568/SBIN0001414/SALARY AND TA APR 26/AMALKUMARKANTHA'], 0],
            'prepaid pool cancellation credit' => [['dir' => 'CR', 'party' => 'ICICI BANK LIMITED', 'invoice' => 'CR/ICICI/CARD-CANCEL/25-26/01'], ['dir' => 'CR', 'narration' => 'CMS/ CMS5628700411/ICICI BANK PREPAID POOL A/C'], 1],
            'payment processor alone does not prove labor purpose' => [['party' => 'ALC, ASANSOL', 'invoice' => '71172/ALC/08042606040920'], ['narration' => 'BIL/ONL/001192826735/Controller WORLDLINE EPAYM'], 0],
            'worldline without labor hint stays unverified' => [[], ['narration' => 'BIL/ONL/001192826735/Controller WORLDLINE EPAYM'], 0],
            'mops alone does not prove tender fee purpose' => [['party' => 'MAHARASHTRA METRO RAIL', 'invoice' => '88887/TENDER FEE/SIDM/01'], ['narration' => 'BIL/ONL/001197192770/SBI MOPS(B'], 0],
            'employee CMS middle omission requires payroll context' => [['party'=>'123456-ARUN KUMAR GHOSH','invoice'=>'123456/OTHER/1'],['narration'=>'CMS/009900001234/ARUNGHOSH'],0],
        ];
    }

    #[DataProvider('identityCases')]
    public function test_identity_date_and_paise_rules(array $erp, array $bank, int $matched): void
    {
        $run = $this->reconcile([$erp], [$bank]);
        $this->assertSame($matched, $run->matched_count, json_encode($run->summary));
    }

    public function test_net_payroll_cross_date_and_equal_count_groups_have_whole_group_evidence(): void
    {
        $run = $this->reconcile([['amount' => '120'], ['amount' => '20', 'dir' => 'CR']], [[]]);
        $this->assertSame(2, $run->matched_count);
        $run = $this->reconcile([['party' => '123456-ARUN KUMAR SEN', 'amount' => '60'],
            ['party' => '123456-ARUN KUMAR SEN', 'amount' => '40', 'date' => '2026-05-04']],
            [['narration' => 'SALARY/ARUNKUMARSEN', 'date' => '2026-05-04']]);
        $this->assertSame(2, $run->matched_count);
        $run = $this->reconcile([[], []], [[], []]);
        $this->assertSame(2, $run->matched_count);
        foreach (ErpCashBookEntry::forBrsSession($run)->get() as $e) {
            $this->assertFalse($e->match_evidence['individual_allocation_known']);
            $this->assertCount(2, $e->match_evidence['group_statement_line_ids']);
        }
    }

    public function test_equal_count_group_does_not_consume_an_external_competing_claim(): void
    {
        $run = $this->reconcile([[], [], ['date' => '2026-05-03']], [[], []]);
        $this->assertSame(0, $run->matched_count);
    }

    public function test_split_is_unique_across_all_candidates(): void
    {
        $run = $this->reconcile([['amount' => '1000']], [['amount' => '600'], ['amount' => '400']]);
        $this->assertSame(1, $run->matched_count);
        $run = $this->reconcile([['amount' => '1000']], [['amount' => '600'], ['amount' => '400'], ['amount' => '400']]);
        $this->assertSame(0, $run->matched_count);
    }

    public function test_siso_fee_tax_group_requires_exact_rates_consecutive_rows_and_same_date(): void
    {
        $erp = [['amount' => '118', 'description' => 'SISO CHARGES FOR APRIL 2026']];
        $bank = [['narration' => 'SISO CHARGES FOR APRIL 2026'], ['amount' => '9', 'narration' => 'CGST123'], ['amount' => '9', 'narration' => 'SGST123']];
        $this->assertSame(1, $this->reconcile($erp, $bank)->matched_count);
        $wrong = $bank; $wrong[1]['amount'] = '8'; $wrong[2]['amount'] = '10';
        $this->assertSame(0, $this->reconcile($erp, $wrong)->matched_count);
        $wrong = $bank; $wrong[2]['date'] = '2026-05-03';
        $this->assertSame(0, $this->reconcile($erp, $wrong)->matched_count);
        $wrong = $bank; array_splice($wrong, 1, 0, [['narration' => 'UNRELATED', 'amount' => '1']]);
        $this->assertSame(0, $this->reconcile($erp, $wrong)->matched_count);
    }

    public function test_lc_invoice_and_fee_family_needs_exact_net_and_identified_principal(): void
    {
        $erp = [['invoice' => 'PUR/LC/2026/1', 'amount' => '1000'], ['invoice' => 'PUR/LC/2026/1/BCH', 'party' => 'ICICI BANK', 'amount' => '5']];
        $bank = [['narration' => 'NTS/0006NIBLC1234567 IMP/ALPHA ENGINEERING LIMITED', 'amount' => '990'],
            ['narration' => 'NTS/0006NIBLC1234567 COURIER/ALPHA ENGINEERING LIMITED', 'amount' => '5'],
            ['narration' => 'NTS/0006NIBLC1234567 OTHER CHARGES', 'amount' => '10']];
        $this->assertSame(2, $this->reconcile($erp, $bank)->matched_count);
        $bank[2]['amount'] = '8.99';
        $this->assertSame(0, $this->reconcile($erp, $bank)->matched_count);
    }

    public function test_daily_transfers_are_grouped_without_inventing_individual_tranche_allocation(): void
    {
        $erp = [['amount' => '70', 'description' => 'FUND TRANSFER'], ['amount' => '100', 'description' => 'FUND TRANSFER']];
        $bank = [['amount' => '50'], ['amount' => '20'], ['amount' => '50'], ['amount' => '50']];
        $this->assertSame(2, $this->reconcile($erp, $bank)->matched_count);
        array_pop($bank);
        $this->assertSame(0, $this->reconcile($erp, $bank)->matched_count);
    }

    private function response(array $overrides = []): BankTransaction
    {
        $file = BankFile::create(['created_by' => $this->owner->id, 'bank_type' => 'ICICI', 'original_filename' => 'response.csv',
            'stored_path' => 'test', 'source_type' => 'MANUAL', 'received_at' => now(), 'file_hash' => bin2hex(random_bytes(32))]);
        return BankTransaction::create($overrides + ['bank_file_id' => $file->id, 'row_number' => 2, 'debit_account_no' => '00012345',
            'beneficiary_account_no' => '00999999', 'beneficiary_name' => 'ALPHA ENGINEERING LIMITED', 'payment_ref_no' => 'CMS001234567890',
            'instrument_no' => 'CHECK99', 'transaction_date' => '2026-05-02', 'amount' => '100.00',
            'invoice_id' => 'BANK-INVOICE-OTHER', 'bank_status' => 'Paid', 'import_status' => 'OK']);
    }

    public function test_h2h_check_links_internal_bank_sequence_and_preserves_source_proof(): void
    {
        $payment = $this->response();
        foreach (['CMS/001234567890/UNKNOWN'] as $narration) {
            $run = $this->reconcile([['ref' => 'CHECK99']], [['narration' => $narration]]);
            $this->assertSame(1, $run->matched_count);
            $proof = ErpCashBookEntry::forBrsSession($run)->first()->match_evidence['payment_bridge'];
            $this->assertSame($payment->id, $proof['payment_id']);
            $this->assertSame($payment->bank_file_id, $proof['bank_file_id']);
            $this->assertSame(2, $proof['source_row']);
        }
        // A matching beneficiary cannot override two conflicting typed CMS references.
        $this->assertSame(0, $this->reconcile([['ref' => 'CHECK99']], [['narration' => 'CMS/009999998888/ALPHA ENGINEERING LIMITED']])->matched_count);
    }

    public function test_rejected_h2h_prevents_automatic_narration_match(): void
    {
        $this->response(['bank_status' => 'Rejected', 'import_status' => 'REJECTED']);
        $run = $this->reconcile([['ref' => 'CHECK99']], [[]]);
        $this->assertSame(0, $run->matched_count);
        $this->assertSame('h2h_rejection_conflict', ErpCashBookEntry::forBrsSession($run)->first()->discrepancy_type);
    }

    public function test_h2h_cannot_be_reused_for_distinct_invoice_allocations(): void
    {
        $this->response();
        $run = $this->reconcile([['ref' => 'CHECK99'], ['ref' => 'CHECK99']],
            [['narration' => 'CMS/001234567890/UNKNOWN']]);
        $this->assertSame(0, $run->matched_count);
    }

    public function test_weak_h2h_name_and_padded_reference_without_identity_are_not_finalized(): void
    {
        $this->response(['beneficiary_name' => 'ALPHA ENGINEERING PROJECTS']);
        $run = $this->reconcile([['ref' => 'CHECK99']], [['narration' => 'CMS/001234567890/UNKNOWN']]);
        $this->assertSame(0, $run->matched_count);
        $run = $this->reconcile([['ref' => '1234567890', 'party' => 'UNIDENTIFIED']],
            [['narration' => 'CMS/001234567890/UNRELATED']]);
        $this->assertSame(0, $run->matched_count);
    }

    public function test_conflicting_typed_references_and_truncated_party_collision_require_action(): void
    {
        $run = $this->reconcile([['ref' => 'CMS001234567890']], [[]]);
        $this->assertSame(0, $run->matched_count);
        $run = $this->reconcile([['party' => 'ALPHA ENGINEERING EAST'], ['party' => 'ALPHA ENGINEERING WEST']],
            [['narration' => 'CMS/009900001234/ALPHAENGINEERIN']]);
        $this->assertSame(0, $run->matched_count);
    }

    public function test_delayed_fallback_cannot_steal_a_primary_window_candidate(): void
    {
        $run = $this->reconcile([[], ['date' => '2026-05-12']], [['date' => '2026-05-12']]);
        $this->assertSame(1, $run->matched_count);
        $this->assertSame('INV-2', ErpCashBookEntry::forBrsSession($run)->where('result.brs_status', 'matched')->first()->invoice_num);
    }

    public function test_running_balance_break_remains_an_exception_and_sweeps_are_excluded(): void
    {
        $run = $this->reconcile([[]], [['narration' => 'UNRELATED', 'amount' => '10'], ['break_paise' => 100]]);
        $this->assertSame(0, $run->matched_count);
        $this->assertSame('1.00', $run->summary['statement_breaks_total']);
        $this->assertSame('source_balance_break', ErpCashBookEntry::forBrsSession($run)->first()->discrepancy_type);
        $run = $this->reconcile([[]], [['narration' => 'TRANSFER FROM 00055555', 'dir' => 'CR']]);
        $this->assertSame(0, $run->matched_count);
        $this->assertSame(1, $run->lineStates()->where('brs_status', 'unbooked_sweep')->count());
    }

    public function test_automatic_ui_and_export_have_no_confirmation_workflow(): void
    {
        $run = $this->reconcile([[], ['party' => 'MISSING PARTY', 'amount' => '55']], [[]]);
        $this->owner->forceFill(['role' => 'SUPERUSER'])->save();
        $this->actingAs($this->owner)->get(route('brs.show', $run))->assertOk()
            ->assertSee('Auto-Reconciled')->assertSee('Non-Reconciled')->assertDontSee('Ready to Confirm')
            ->assertDontSee('brs-approve-all')->assertSee('MISSING PARTY');
        $this->get(route('brs.show', [$run, 'tab' => 'ready']))->assertOk()->assertDontSee('Ready to Confirm');
        $csv = $this->get(route('brs.export', $run))->assertOk()->streamedContent();
        $this->assertStringContainsString('Auto-Reconciled', $csv);
        $this->assertStringContainsString('Non-Reconciled (Manual Action Required)', $csv);
        $this->assertStringContainsString('Adjusted Allocation Proof Difference', $csv);
    }

    public function test_net_reversal_employee_batch_unique_gst_split_and_prepaid_purpose_groups_auto_finalize(): void
    {
        // 1. Net DR+CR+DR reversal+reissue employee batch reconciles cleanly without self-collision
        $run = $this->reconcile(
            [
                ['party' => '100415-BIKASH KUMAR DUTTA', 'invoice' => '100415-SALARY-APR26', 'amount' => '100', 'dir' => 'DR'],
                ['party' => '100415-BIKASH KUMAR DUTTA', 'invoice' => '100415-SALARY-APR26', 'amount' => '100', 'dir' => 'CR'],
                ['party' => '100415-BIKASH KUMAR DUTTA', 'invoice' => '100415/APR-2026/58', 'amount' => '100', 'dir' => 'DR'],
            ],
            [['narration' => 'INF/NEFT/IN42612056116865/SBIN0000091/SALARY AND TA APR 26/BIKASHKUMARDUTT', 'amount' => '100', 'dir' => 'DR']]
        );
        $this->assertSame(3, $run->matched_count);

        // 2. Unclaimed unique 1:N GST split still succeeds when other same-day GST lines are already uniquely matched 1:1
        $run = $this->reconcile(
            [
                ['party' => 'GST', 'invoice' => 'BVG-1', 'description' => 'GST', 'amount' => '50'],
                ['party' => 'GST', 'invoice' => 'BVG-2', 'description' => 'GST', 'amount' => '1000'],
            ],
            [
                ['narration' => 'GIB/2062635045/GST/26040600024346', 'amount' => '50'],
                ['narration' => 'GIB/2062650867/GST/26042700078734', 'amount' => '600'],
                ['narration' => 'GIB/2062650585/GST/26042700078655', 'amount' => '400'],
            ]
        );
        $this->assertSame(2, $run->matched_count);

        // 3. Same-day K===K Prepaid Card equal-amount groups across distinct branch site names finalize as a group
        $run = $this->reconcile(
            [
                ['party' => '61042-SOLAR-KHAVDA-0995', 'invoice' => 'DR/APR26/ICICI/CARD/0995', 'amount' => '1000'],
                ['party' => '61043-SOLAR-KHAVDA-1001', 'invoice' => 'DR/APR26/ICICI/CARD/1001', 'amount' => '1000'],
            ],
            [
                ['narration' => 'INF/NEFT/IN1/ICIC0000106/PREPAID CARD/BRIDGEANDROOFCO', 'amount' => '1000'],
                ['narration' => 'INF/NEFT/IN2/ICIC0000106/PREPAID CARD/BRIDGEANDROOFCO', 'amount' => '1000'],
            ]
        );
        $this->assertSame(2, $run->matched_count);
    }

    public function test_side_by_side_manual_match_unmatch_and_per_section_csv_and_print_reports(): void
    {
        $this->owner->forceFill(['permission_overrides' => ['reconciliation.approve' => true, 'reconciliation.export' => true]])->save();

        // Two unidentifiable ERP entries (60 + 40) + one unidentifiable Bank line (100) + one Auto-matched entry (25)
        $run = $this->reconcile(
            [
                ['party' => 'ALPHA ENGINEERING LIMITED', 'amount' => '25'],
                ['party' => '100999-SPELLING ONE', 'invoice' => 'MANUAL-A', 'amount' => '60'],
                ['party' => '100999-SPELLING TWO', 'invoice' => 'MANUAL-B', 'amount' => '40'],
            ],
            [
                ['narration' => 'CMS/009900001234/ALPHA ENGINEERING LIMITED', 'amount' => '25'],
                ['narration' => 'CMS/009900009999/SPELING DIFFERENCE', 'amount' => '100'],
            ]
        );
        $this->assertSame(1, $run->matched_count);
        $this->assertSame('100.00', $run->summary['unresolved_totals']['erp_dr']);
        $this->assertSame('100.00', $run->summary['unresolved_totals']['bank_dr']);

        $erpManual = ErpCashBookEntry::forBrsSession($run)->where('result.brs_status', 'manual_action')->orderBy('source_row')->get();
        $bankManual = $run->lineStates()->whereNotIn('brs_status', ['matched', 'batch_matched', 'duplicate', 'out_of_period', 'unbooked_sweep'])->with('statementLine')->firstOrFail();
        $this->assertCount(2, $erpManual);

        $this->owner->forceFill(['role' => 'SUPERUSER'])->save();
        // UI displays Side-by-Side Manual Match tab right alongside Non-Reconciled & Section Export/Print buttons
        $this->actingAs($this->owner->fresh())->get(route('brs.show', [$run, 'tab' => 'manual_match']))
            ->assertOk()
            ->assertSee('Side-by-Side Manual Match')
            ->assertSee('Download Section CSV')
            ->assertSee('Print Section Report')
            ->assertSee('brs-mm-check-col')
            ->assertSee('brs-mm-allow-variance')
            ->assertSee('MANUAL-A')
            ->assertSee('SPELING DIFFERENCE');

        // Viewer is forbidden from manual match and section print/export
        $viewer = User::factory()->create(['role' => 'VIEWER', 'is_active' => true]);
        $this->actingAs($viewer)->post(route('brs.manual-match', $run), [
            'erp_entry_ids' => $erpManual->pluck('id')->all(),
            'bank_line_ids' => [$bankManual->bank_statement_line_id],
            'manual_note' => 'Denied',
        ])->assertForbidden();
        $this->actingAs($viewer)->get(route('brs.print', [$run, 'tab' => 'exceptions']))->assertForbidden();

        // Unbalanced selection (60 ERP vs 100 Bank) fails validation with zero mutations
        $this->actingAs($this->owner->fresh())->post(route('brs.manual-match', $run), [
            'erp_entry_ids' => [$erpManual->first()->id],
            'bank_line_ids' => [$bankManual->bank_statement_line_id],
            'manual_note' => 'Unbalanced test',
        ])->assertSessionHasErrors('manual_match');
        $this->assertSame(1, $run->fresh()->matched_count);

        // Per-section CSV & Print for Remaining Exceptions BEFORE manual match
        $excCsv = $this->actingAs($this->owner->fresh())->get(route('brs.export', [$run, 'tab' => 'exceptions']))->assertOk()->streamedContent();
        $this->assertStringContainsString('MANUAL-A', $excCsv);
        $this->assertStringContainsString('SPELING DIFFERENCE', $excCsv);
        $this->assertStringNotContainsString('CMS/009900001234/ALPHA ENGINEERING LIMITED', $excCsv);

        $this->get(route('brs.print', [$run, 'tab' => 'exceptions']))
            ->assertOk()
            ->assertSee('Non-Reconciled')
            ->assertSee('MANUAL-A')
            ->assertDontSee('CMS/009900001234/ALPHA ENGINEERING LIMITED');

        // Balanced N:1 Side-by-Side Manual Match (60 + 40 = 100) transitions session to TALLIED
        $this->post(route('brs.manual-match', $run), [
            'erp_entry_ids' => $erpManual->pluck('id')->all(),
            'bank_line_ids' => [$bankManual->bank_statement_line_id],
            'manual_note' => 'Verified split employee salary+TA vouchers',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $run->refresh();
        $this->assertSame(3, $run->matched_count);
        $this->assertSame('125.00', $run->matched_amount);
        $this->assertSame('0.00', $run->summary['adjusted_proof_difference']);
        $this->assertSame('0.00', $run->summary['unresolved_totals']['erp_dr']);
        $this->assertSame('0.00', $run->summary['unresolved_totals']['bank_dr']);

        $matchedErp = ErpCashBookEntry::forBrsSession($run)->where('invoice_num', 'MANUAL-A')->firstOrFail();
        $this->assertSame('batch_matched', $matchedErp->brs_status);
        $this->assertSame('manual_side_by_side', $matchedErp->match_rule);
        $this->assertNotEmpty($matchedErp->match_group_id);

        // Auto-Reconciled tab & CSV stay strictly automatic (excludes manual_side_by_side)
        $matchedCsv = $this->get(route('brs.export', [$run, 'tab' => 'matched']))->assertOk()->streamedContent();
        $this->assertStringNotContainsString('MANUAL-A', $matchedCsv);
        $this->assertStringContainsString('CMS/009900001234/ALPHA ENGINEERING LIMITED', $matchedCsv);

        // Dedicated Manually Reconciled tab, search, CSV, and Management Print Report show criteria & paired proof
        $this->get(route('brs.show', [$run, 'tab' => 'manual_matched']))
            ->assertOk()
            ->assertSee('Manually Reconciled (2 ERP · 1 Bank)')
            ->assertSee('MANUAL-A')
            ->assertSee('MANUAL-B')
            ->assertSee('SPELING DIFFERENCE')
            ->assertSee('Exact Signed Paise Match')
            ->assertSee('Verified split employee salary+TA vouchers')
            ->assertDontSee('ALPHA ENGINEERING LIMITED');

        $this->get(route('brs.show', [$run, 'tab' => 'manual_matched', 'q' => 'SPELING']))
            ->assertOk()
            ->assertSee('MANUAL-A');

        $manualCsv = $this->get(route('brs.export', [$run, 'tab' => 'manual_matched']))->assertOk()->streamedContent();
        $this->assertStringContainsString('Manually Reconciled', $manualCsv);
        $this->assertStringContainsString('MANUAL-A', $manualCsv);
        $this->assertStringNotContainsString('CMS/009900001234/ALPHA ENGINEERING LIMITED', $manualCsv);

        $this->get(route('brs.print', [$run, 'tab' => 'manual_matched']))
            ->assertOk()
            ->assertSee('Manually Reconciled Audit')
            ->assertSee('MANUAL-A')
            ->assertSee('SPELING DIFFERENCE')
            ->assertSee('Exact Signed Paise Match')
            ->assertSee('Verified split employee salary+TA vouchers')
            ->assertDontSee('ALPHA ENGINEERING LIMITED');

        // Unmatch restores rows cleanly back to manual_action & DISCREPANCIES_FOUND
        $this->post(route('brs.unmatch', $run), [
            'match_group_id' => $matchedErp->match_group_id,
            'unmatch_note' => 'Re-check voucher',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $run->refresh();
        $this->assertSame(1, $run->matched_count);
        $this->assertSame('100.00', $run->summary['unresolved_totals']['erp_dr']);
        $this->assertSame('100.00', $run->summary['unresolved_totals']['bank_dr']);
        $this->assertSame('0.00', $run->summary['adjusted_proof_difference']);
        $this->assertSame('manual_action', ErpCashBookEntry::forBrsSession($run)->where('invoice_num', 'MANUAL-A')->firstOrFail()->brs_status);
    }

    public static function roundingCases(): array
    {
        return [['DR','101.00',100,1],['DR','99.00',-100,1],['CR','101.00',-100,1],['CR','99.00',100,1],
            ['DR','101.01',0,0],['CR','98.99',0,0]];
    }

    #[DataProvider('roundingCases')]
    public function test_rounding_boundaries_preserve_original_money_and_accounting_proof(string $dir,string $amount,int $delta,int $matched): void
    {
        $run=$this->reconcile([['dir'=>$dir]],[['dir'=>$dir,'amount'=>$amount]]);
        $this->assertSame($matched,$run->matched_count);
        $this->assertSame('100.00',$run->cashBook->entries()->first()->amount);
        $this->assertSame($amount,$run->statement->lines()->first()->amount);
        $this->assertSame(BankStatementParser::decimal($delta),$run->summary['rounding_adjustments']['net']);
        $this->assertSame($matched,$run->summary['rounding_adjustments']['group_count']);
        $this->assertSame('0.00',$run->summary['adjusted_proof_difference']);
        if($matched) $this->assertSame(BankStatementParser::decimal(-$delta),$run->summary['unadjusted_proof_difference']);
    }

    public function test_rounding_cannot_choose_between_competing_amounts_or_bypass_h2h_rejection(): void
    {
        $run=$this->reconcile([[]],[['amount'=>'99.50'],['amount'=>'100.50']]);
        $this->assertSame(0,$run->matched_count);
        $this->assertSame('ambiguous_candidates',ErpCashBookEntry::forBrsSession($run)->first()->discrepancy_type);
        $this->response(['bank_status'=>'Rejected','import_status'=>'REJECTED']);
        $this->assertSame(0,$this->reconcile([['ref'=>'CHECK99']],[['amount'=>'100.01']])->matched_count);
    }

    public function test_tolerance_applies_to_whole_net_batch_and_unique_split_once(): void
    {
        $run=$this->reconcile([['amount'=>'60'],['amount'=>'40']],[['amount'=>'101']]);
        $this->assertSame(2,$run->matched_count);
        $this->assertSame(1,$run->summary['rounding_adjustments']['group_count']);
        $this->assertSame('1.00',$run->summary['rounding_adjustments']['net']);
        $this->assertSame(0,$this->reconcile([['amount'=>'60'],['amount'=>'40']],[['amount'=>'101.01']])->matched_count);
        $run=$this->reconcile([['amount'=>'1000']],[['amount'=>'600'],['amount'=>'400.50']]);
        $this->assertSame(1,$run->matched_count);
        $this->assertSame('0.50',$run->summary['rounding_adjustments']['net']);
        $run=$this->reconcile([['amount'=>'1000']],[['amount'=>'600'],['amount'=>'400.50'],['amount'=>'400']]);
        $this->assertSame(0,$run->matched_count,'An exact subset and a tolerance subset are competing allocations.');
    }

    public function test_rounding_can_be_disabled_and_source_breaks_never_pass(): void
    {
        config()->set('bankfiles.brs_rounding_tolerance','0.00');
        $this->assertSame(0,$this->reconcile([[]],[['amount'=>'100.01']])->matched_count);
        config()->set('bankfiles.brs_rounding_tolerance','1.00');
        $this->assertSame(0,$this->reconcile([[]],[['narration'=>'OTHER','amount'=>'10'],['amount'=>'100.01','break_paise'=>100]])->matched_count);
    }

    public function test_auto_filters_and_export_print_share_the_same_rows_and_sorting(): void
    {
        $run=$this->reconcile([['invoice'=>'ROUND-ONE'],['invoice'=>'EXACT-TWO','amount'=>'250']],
            [['amount'=>'100.25'],['amount'=>'250']]);
        $params=['tab'=>'matched','method'=>'rounding','from'=>'2026-05-02','to'=>'2026-05-02','dir'=>'DR','amount_min'=>'50','amount_max'=>'200','sort'=>'amount','order'=>'desc'];
        $this->owner->forceFill(['role' => 'SUPERUSER'])->save();
        $this->actingAs($this->owner)->get(route('brs.show',[$run]+$params))->assertOk()
            ->assertViewHas('erpRows',fn($rows)=>$rows->total()===1&&$rows->first()->invoice_num==='ROUND-ONE')
            ->assertSee('Rounding adjustments');
        $csv=$this->get(route('brs.export',[$run]+$params))->assertOk()->streamedContent();
        $this->assertStringContainsString('ROUND-ONE',$csv); $this->assertStringNotContainsString('EXACT-TWO',$csv);
        $this->get(route('brs.print',[$run]+$params))->assertOk()->assertSee('ROUND-ONE')->assertDontSee('EXACT-TWO');
        $this->getJson(route('brs.show',[$run,'tab'=>'matched','sort'=>'amount;drop']))->assertUnprocessable();
    }

    public function test_manual_pairing_rejects_changed_sources_and_opposite_direction_even_inside_tolerance(): void
    {
        $this->owner->forceFill(['permission_overrides'=>['reconciliation.approve'=>true]])->save();
        $run=$this->reconcile([['party'=>'ERP UNKNOWN','amount'=>'0.10']],[['narration'=>'BANK UNKNOWN','amount'=>'0.10','dir'=>'CR']]);
        $e=$run->cashBook->entries()->first(); $b=$run->statement->lines()->first();
        $args=['erp_entry_ids'=>[$e->id],'bank_line_ids'=>[$b->id],'manual_note'=>'Check mismatch','allow_variance'=>'1'];
        $this->actingAs($this->owner)->post(route('brs.manual-match',$run),$args)->assertSessionHasErrors('manual_match');
        $b->update(['direction'=>'DR']);
        $this->post(route('brs.manual-match',$run),$args)->assertSessionHasErrors('manual_match');
        $this->assertSame(0,$run->fresh()->matched_count);
    }

    public function test_side_by_side_manual_match_authorized_rounding_variance_and_limit(): void
    {
        $this->owner->forceFill(['permission_overrides' => ['reconciliation.approve' => true, 'reconciliation.export' => true]])->save();

        $run = $this->reconcile(
            [
                ['party' => 'ICICI BANK LIMITED', 'invoice' => 'COM-ROUND', 'amount' => '4739.16'],
                ['party' => 'VENDOR LARGE DIFF', 'invoice' => 'INV-BIG', 'amount' => '60'],
            ],
            [
                ['narration' => 'NTS/DE-0006BGR0105620-Commission', 'amount' => '4739.17'],
                ['narration' => 'CMS/BIG-DIFF-TXN', 'amount' => '70'],
            ]
        );
        $this->assertSame(0, $run->matched_count);

        $erpRound = ErpCashBookEntry::forBrsSession($run)->where('invoice_num', 'COM-ROUND')->firstOrFail();
        $bankRound = $run->lineStates()->whereHas('statementLine', fn ($q) => $q->where('amount', '4739.17'))->firstOrFail();

        $erpBig = ErpCashBookEntry::forBrsSession($run)->where('invoice_num', 'INV-BIG')->firstOrFail();
        $bankBig = $run->lineStates()->whereHas('statementLine', fn ($q) => $q->where('amount', '70.00'))->firstOrFail();

        // ₹0.01 variance fails closed without explicit authorization
        $this->actingAs($this->owner->fresh())->post(route('brs.manual-match', $run), [
            'erp_entry_ids' => [$erpRound->id],
            'bank_line_ids' => [$bankRound->bank_statement_line_id],
            'manual_note' => 'LC commission rounding',
        ])->assertSessionHasErrors('manual_match');
        $this->assertSame(0, $run->fresh()->matched_count);

        // Variances above ₹5.00 fail even when allow_variance is ticked
        $this->post(route('brs.manual-match', $run), [
            'erp_entry_ids' => [$erpBig->id],
            'bank_line_ids' => [$bankBig->bank_statement_line_id],
            'allow_variance' => '1',
            'manual_note' => 'Too large to override',
        ])->assertSessionHasErrors('manual_match');
        $this->assertSame(0, $run->fresh()->matched_count);

        // Authorized ₹0.01 rounding variance succeeds and conserves closing balance proof
        $this->post(route('brs.manual-match', $run), [
            'erp_entry_ids' => [$erpRound->id],
            'bank_line_ids' => [$bankRound->bank_statement_line_id],
            'allow_variance' => '1',
            'manual_note' => 'Verified ₹0.01 LC commission rounding',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $run->refresh();
        $this->assertSame(1, $run->matched_count);
        $this->assertSame('0.01', $run->variance_amount);
        $this->assertSame('0.00', $run->summary['adjusted_proof_difference']);
        $this->assertSame('0.01', $run->summary['manual_variance_net']);

        $matchedErp = ErpCashBookEntry::forBrsSession($run)->where('invoice_num', 'COM-ROUND')->firstOrFail();
        $this->assertSame('matched', $matchedErp->brs_status);
        $this->assertSame('manual_side_by_side', $matchedErp->match_rule);
        $this->assertSame(1, $matchedErp->match_evidence['manual_variance_paise']);

        $this->owner->forceFill(['role' => 'SUPERUSER'])->save();
        // Manually Reconciled tab & Management Print Report show authorized ₹0.01 variance criteria
        $this->get(route('brs.show', [$run, 'tab' => 'manual_matched']))
            ->assertOk()
            ->assertSee('Authorized Variance Match (₹0.01)')
            ->assertSee('Verified ₹0.01 LC commission rounding')
            ->assertSee('COM-ROUND');

        $this->get(route('brs.print', [$run, 'tab' => 'manual_matched']))
            ->assertOk()
            ->assertSee('Authorized Variance Match (₹0.01)')
            ->assertSee('Verified ₹0.01 LC commission rounding')
            ->assertSee('COM-ROUND')
            ->assertSee('NTS/DE-0006BGR0105620-Commission');

        // Unmatching reverses both row status and manual variance cleanly
        $this->post(route('brs.unmatch', $run), [
            'match_group_id' => $matchedErp->match_group_id,
            'unmatch_note' => 'Reverse rounding link',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $run->refresh();
        $this->assertSame(0, $run->matched_count);
        $this->assertSame('0.00', $run->variance_amount);
        $this->assertSame('0.00', $run->summary['adjusted_proof_difference']);
        $this->assertSame('manual_action', ErpCashBookEntry::forBrsSession($run)->where('invoice_num', 'COM-ROUND')->firstOrFail()->brs_status);
    }

    public function test_cms_in_erp_description_blocks_conflicting_party_match(): void
    {
        $run = $this->reconcile([['description' => 'Settlement CMS/001111111111']], [[]]);
        $this->assertSame(0, $run->matched_count);
        $entry = ErpCashBookEntry::forBrsSession($run)->firstOrFail();
        $this->assertNull($entry->matched_statement_line_id);
        $this->assertEmpty($entry->match_evidence['candidate_bank_line_ids'] ?? []);
    }

    public function test_manual_allocation_cannot_reseal_an_altered_session(): void
    {
        $this->owner->forceFill(['permission_overrides' => ['reconciliation.approve' => true]])->save();
        $run = $this->reconcile([['party' => 'ERP UNKNOWN']], [['narration' => 'BANK UNKNOWN']]);
        $entry = $run->cashBook->entries()->firstOrFail();
        $line = $run->statement->lines()->firstOrFail();
        $run->lineStates()->update(['match_rule' => 'unexpected_change']);
        $this->actingAs($this->owner)->post(route('brs.manual-match', $run), [
            'erp_entry_ids' => [$entry->id], 'bank_line_ids' => [$line->id], 'manual_note' => 'Checked remittance advice',
        ])->assertSessionHasErrors('manual_match');
        $this->assertSame(0, $run->fresh()->matched_count);
    }

    public function test_verified_reference_with_wrong_amount_is_not_a_missing_bank_payment(): void
    {
        $run = $this->reconcile([['ref' => 'CMS/009900001234']], [['amount' => '101.01']]);
        $this->assertSame(0, $run->matched_count);
        $this->assertSame('amount_mismatch', ErpCashBookEntry::forBrsSession($run)->firstOrFail()->discrepancy_type);
    }

    public function test_exact_reference_cannot_be_displaced_by_an_unreferenced_equal_amount(): void
    {
        $run = $this->reconcile([['ref' => 'CMS/009900001234']], [
            ['amount' => '150.00'],
            ['narration' => 'ALPHA ENGINEERING LIMITED'],
        ]);
        $this->assertSame(0, $run->matched_count);
        $this->assertSame('amount_mismatch', ErpCashBookEntry::forBrsSession($run)->firstOrFail()->discrepancy_type);
    }

    public function test_latest_rejection_follows_the_original_invoice_even_after_rekeying(): void
    {
        $identity = str_repeat('e', 64);
        $this->response(['payment_identity' => $identity, 'invoice_id' => 'INV-1', 'payment_ref_no' => 'CMS009900001234']);
        $this->response(['payment_identity' => $identity, 'bank_status' => 'FAIL', 'instrument_no' => 'CORRECTED',
            'invoice_id' => 'REVISED', 'payment_ref_no' => 'CMS004444555566', 'liquidation_date' => '2026-06-20']);
        $run = $this->reconcile([[]], [[]]);
        $this->assertSame(0, $run->matched_count);
        $this->assertSame('h2h_rejection_conflict', ErpCashBookEntry::forBrsSession($run)->firstOrFail()->discrepancy_type);
    }
}
