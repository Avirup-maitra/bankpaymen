<?php

namespace Tests\Feature;

use App\Models\{BankAccountMapping, BankFile, BankStatementLine, BankTransaction, DirectBrsSession, ErpCashBookEntry, User};
use App\Services\{BankStatementImport, BankStatementParser, DirectBrsReconciliationService, ErpCashBookImportService};
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SbiAutomaticBrsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('bankfiles.sbi_automatic_brs', true);
        Storage::fake('local');
        $this->owner = User::factory()->create(['role' => 'UPLOADER', 'is_active' => true]);
        BankAccountMapping::create([
            'user_id' => $this->owner->id,
            'erp_bank_name' => 'SBI,MAIN-104',
            'bank_type' => 'SBI',
            'account_number' => '00000010945133624',
        ]);
    }

    private function reconcile(array $erp, array $bank, string $opening = '1000000.00'): DirectBrsSession
    {
        $closing = BankStatementParser::paise($opening);
        $entries = [];
        foreach ($erp as $i => $e) {
            $e += [
                'invoice' => '99999/OCT-26/INV/'.($i + 1),
                'date' => '2026-10-02',
                'party' => 'ALPHA ENGINEERING LIMITED',
                'ref' => '',
                'amount' => '1000.00',
                'dir' => 'DR',
                'description' => '',
            ];
            $closing += BankStatementParser::paise(Money::parse($e['amount'])) * ($e['dir'] === 'DR' ? -1 : 1);
            $entries[] = [
                $e['invoice'], $e['date'], $e['party'], $e['ref'],
                $e['dir'] === 'DR' ? $e['amount'] : '', $e['dir'] === 'CR' ? $e['amount'] : '', $e['description'],
            ];
        }

        $book = app(ErpCashBookImportService::class)->importCashBookDetailed($this->owner, [
            ['CASH BOOK FOR PERIOD FROM 01-Oct-26 TO 31-Oct-26'],
            ['OPENING BALANCE:', $opening, 'BANK NAME: SBI,MAIN-104'],
            ['Invoice Num', 'Invoice Date', 'Vendor Name', 'Check Number', 'Debit', 'Credit', 'Description'],
            ...$entries,
            ['CLOSING BALANCE:', BankStatementParser::decimal($closing)],
        ], (string) Str::uuid(), 'sbi_book.xls', 'debit', true, null, 'MANUAL', false)['cash_book'];

        $h = fopen('php://temp', 'w+');
        fputcsv($h, ['Account Number', '_00000010945133624', '', '', '', '', '']);
        fputcsv($h, ['Txn Date', 'Value Date', 'Description', 'Ref No./Cheque No.', 'Debit', 'Credit', 'Balance']);
        $balance = BankStatementParser::paise($opening);
        foreach ($bank as $b) {
            $b += [
                'date' => '2026-10-02',
                'narration' => 'TO TRANSFER-CMP ALPHA ENGINEERING LIMITED--',
                'ref_col' => '-',
                'amount' => '1000.00',
                'dir' => 'DR',
                'break_paise' => 0,
            ];
            $balance += BankStatementParser::paise(Money::parse($b['amount'])) * ($b['dir'] === 'DR' ? -1 : 1);
            $balance += $b['break_paise'];
            $d = date('d/m/Y', strtotime($b['date']));
            fputcsv($h, [
                $d, $d, $b['narration'], $b['ref_col'],
                $b['dir'] === 'DR' ? $b['amount'] : '',
                $b['dir'] === 'CR' ? $b['amount'] : '',
                BankStatementParser::decimal($balance),
            ]);
        }
        rewind($h);
        $file = UploadedFile::fake()->createWithContent('sbi_stmt.csv', stream_get_contents($h));
        fclose($h);

        $statement = app(BankStatementImport::class)->import($this->owner, [$file], 'SBI')[0];
        $run = app(DirectBrsReconciliationService::class)->reconcile($book, $statement, $this->owner, 3, '2026-10-01', '2026-10-31');

        $this->assertSame('sbi_automatic', $run->summary['matching_mode']);
        $this->assertSame('0.00', $run->summary['adjusted_proof_difference']);
        $this->assertSame(0, ErpCashBookEntry::forBrsSession($run)->where('result.brs_status', 'review')->count());
        $this->assertSame(0, $run->lineStates()->where('brs_status', 'review')->count());

        return $run;
    }

    private function response(array $overrides = []): BankTransaction
    {
        $file = BankFile::create([
            'created_by' => $this->owner->id,
            'bank_type' => 'SBI',
            'original_filename' => 'rev_sbi.txt',
            'stored_path' => 'test',
            'source_type' => 'MANUAL',
            'received_at' => now(),
            'file_hash' => bin2hex(random_bytes(32)),
        ]);

        return BankTransaction::create($overrides + [
            'bank_file_id' => $file->id,
            'row_number' => 2,
            'debit_account_no' => '10945133624',
            'beneficiary_account_no' => '9988776655',
            'beneficiary_name' => 'VENDOR WITHOUT NARRATION',
            'payment_ref_no' => 'SBINR12026100144717936',
            'instrument_no' => '',
            'transaction_date' => '2026-10-02',
            'amount' => '1000.00',
            'invoice_id' => '99999/OCT-26/INV/1',
            'bank_status' => 'Paid',
            'import_status' => 'OK',
        ]);
    }

    public static function sbiIdentityCases(): array
    {
        return [
            'cbdt oltas statutory' => [['party' => 'INCOME TAX DEPARTMENT', 'invoice' => 'ITD/26Q/01'], ['narration' => 'DIRECT TAX-CBDT-OLTAS CHALLAN'], 1],
            'cbdt without erp tax stays open' => [['party' => 'UNRELATED SUPPLIER'], ['narration' => 'DIRECT TAX-CBDT-OLTAS CHALLAN'], 0],
            'epfo statutory' => [['party' => 'EMPLOYEES PROVIDENT FUND ORGANISATION', 'invoice' => 'EPFO/OCT26'], ['narration' => 'TO TRANSFER-INB EPFO CHALLAN'], 1],
            'liquidity charges' => [['party' => 'STATE BANK OF INDIA (KOLKATA)', 'description' => 'BANK LIQUIDITY CHARGES'], ['narration' => 'TO TRANSFER-INB Liquidity Charges including GST for Sep 2026--'], 1],
            'cmp service charges' => [['party' => 'STATE BANK OF INDIA (KOLKATA)', 'description' => 'CMP CHARGES FOR SEP 26'], ['narration' => 'TO TRANSFER-INB SBICMPNEW CHARGES FOR_09-2026_AODT736676--'], 1],
            'wcdl interest transfer' => [['party' => 'STATE BANK OF INDIA (KOLKATA)', 'description' => 'WCDL INT'], ['narration' => 'WITHDRAWAL TRANSFER-WCDL INT TRF FRM 10945133624 TO 43014169087--'], 1],
            'loan account alone is not wcdl proof' => [['party' => 'STATE BANK OF INDIA (KOLKATA)', 'description' => 'WCDL INT'], ['narration' => 'WITHDRAWAL TRANSFER-INT TRF FRM 10945133624 TO 43014169087--'], 0],
            'bg margin matching id' => [['dir' => 'CR', 'party' => 'STATE BANK OF INDIA (KOLKATA)', 'invoice' => 'MRG/0750226BG0B00068'], ['dir' => 'CR', 'narration' => 'BY TRANSFER- MARGIN AGAINST BG 0750226BG0B00068 RELEASED--'], 1],
            'bg margin conflicting id blocked' => [['dir' => 'CR', 'party' => 'STATE BANK OF INDIA (KOLKATA)', 'invoice' => 'MRG/0750226BG0B00999'], ['dir' => 'CR', 'narration' => 'BY TRANSFER- MARGIN AGAINST BG 0750226BG0B00068 RELEASED--'], 0],
            'nrl named pooling receipt' => [['dir' => 'CR', 'party' => 'NUMALIGARH REFINERY LIMITED'], ['dir' => 'CR', 'narration' => 'BY TRANSFER-BANK TRANSFER--', 'ref_col' => 'TRANSFER FROM 40660771133 NUMALIGARH REFINERY LI'], 1],
            'nrl account alone is not beneficiary proof' => [['dir' => 'CR', 'party' => 'NUMALIGARH REFINERY LIMITED'], ['dir' => 'CR', 'narration' => 'BY TRANSFER-BANK TRANSFER--', 'ref_col' => 'TRANSFER FROM 40660771133'], 0],
            'mstc scrap credit' => [['dir' => 'CR', 'party' => 'BRIDGE & ROOF CO ( INDIA ) LTD.', 'description' => 'MSTC SCRAP DISPOSAL'], ['dir' => 'CR', 'narration' => 'BY TRANSFER-NEFT*SBIN0001*MSTC123*MSTC LIMITED--'], 1],
            'cmp bridge and roof company india ltd' => [['party' => 'BRIDGE & ROOF CO ( INDIA ) LTD.'], ['narration' => 'TO TRANSFER-CMP BRIDGE AND ROOF COMPANY  INDIA  LTD--'], 1],
            'cmp bharat pet nhq alias' => [['dir' => 'CR', 'party' => 'BHARAT PETROLEUM CORPORATION LIMITED'], ['dir' => 'CR', 'narration' => 'BY TRANSFER-CMP BHARAT PET 326494 NHQ01 00415567742027326494 N--'], 1],
            'nalco alumina aluminium alias' => [['dir' => 'CR', 'party' => 'NATIONAL ALUMINA COMPANY LIMITED'], ['dir' => 'CR', 'narration' => 'BY TRANSFER-CMP NATIONAL ALUMINIUM CO LTD--'], 1],
            'cp ac indian oil alias' => [['dir' => 'CR', 'party' => 'INDIAN OIL CORPORATION LIMITED'], ['dir' => 'CR', 'narration' => 'BY TRANSFER-NEFT*HDFC0000240*HDFCH01301012037*CP AC INDIAN OIL--'], 1],
            'inb ref match' => [['invoice' => '99999/OCT/AODT695832', 'party' => 'OTHER PARTY'], ['narration' => 'TO TRANSFER-INB RTGS', 'ref_col' => 'RTGS INB: AODT695832 TRAN'], 1],
            'anonymous clearing gl never guesses' => [['dir' => 'CR', 'party' => 'GREATER VISAKHAPATNAM MUNICIPAL CORP'], ['dir' => 'CR', 'narration' => 'BY TRANSFER-RTGS UTR NO: RBISH00926627266--'], 0],
        ];
    }

    #[DataProvider('sbiIdentityCases')]
    public function test_sbi_identity_purpose_and_negative_guards(array $erp, array $bank, int $expectedMatched): void
    {
        $run = $this->reconcile([$erp], [$bank]);
        $this->assertSame($expectedMatched, $run->matched_count, json_encode($run->summary));
    }

    public function test_global_candidates_cannot_be_consumed_by_an_earlier_rule(): void
    {
        $run = $this->reconcile([['amount'=>'100'], ['amount'=>'60']], [['amount'=>'100'], ['amount'=>'60'], ['amount'=>'40']]);
        $this->assertSame(0, $run->matched_count);
        $this->assertSame(0, $run->lineStates()->whereIn('brs_status', ['matched','batch_matched'])->count());
    }

    public function test_unique_two_sum_cannot_hide_a_three_tranche_alternative_in_a_large_pool(): void
    {
        config()->set('bankfiles.brs_rounding_tolerance', '0.00');
        $bank = array_map(fn ($v)=>['amount'=>(string)$v], [60,40,20,30,50,...array_fill(0,12,91)]);
        $run = $this->reconcile([['amount'=>'100']], $bank);
        $this->assertSame(0, $run->matched_count);
        $this->assertSame('ambiguous_split', ErpCashBookEntry::forBrsSession($run)->first()->discrepancy_type);
    }

    public function test_same_day_split_cannot_hide_a_cross_date_alternative(): void
    {
        config()->set('bankfiles.brs_rounding_tolerance', '0.00');
        $run = $this->reconcile([['amount'=>'100']], [
            ['amount'=>'60'], ['amount'=>'40'], ['amount'=>'20','date'=>'2026-10-03'],
            ['amount'=>'30','date'=>'2026-10-03'], ['amount'=>'50','date'=>'2026-10-03'],
        ]);
        $this->assertSame(0, $run->matched_count);
    }

    public function test_rejected_response_blocks_rounding_even_without_an_erp_invoice_link(): void
    {
        $this->response(['amount'=>'1000.50','beneficiary_name'=>'ALPHA ENGINEERING LIMITED','bank_status'=>'Rejected','import_status'=>'REJECTED','invoice_id'=>'UNLINKED-GL']);
        $run = $this->reconcile([[]], [['amount'=>'1000.50']]);
        $this->assertSame(0, $run->matched_count);
        $this->assertSame('h2h_rejection_conflict', ErpCashBookEntry::forBrsSession($run)->first()->discrepancy_type);
    }

    public function test_rejected_response_blocks_a_bg_family_not_just_one_to_one(): void
    {
        $this->response(['amount'=>'1180.00','invoice_id'=>'99999/OCT/BCRG/0750226BG0B00068','bank_status'=>'Rejected','import_status'=>'REJECTED']);
        $run = $this->reconcile([['amount'=>'1180','invoice'=>'99999/OCT/BCRG/0750226BG0B00068','party'=>'STATE BANK OF INDIA','description'=>'BG COMMISSION']], [
            ['amount'=>'1000','narration'=>'COMMISSION OF 0750226BG0B00068'], ['amount'=>'180','narration'=>'GST 0750226BG0B00068'],
        ]);
        $this->assertSame(0, $run->matched_count);
        $this->assertSame('h2h_rejection_conflict', ErpCashBookEntry::forBrsSession($run)->first()->discrepancy_type);
    }

    public function test_employee_abbreviation_requires_bank_payroll_context(): void
    {
        $e = [['party'=>'12345-SANJAY KUMAR DAS','description'=>'SALARY OCTOBER']];
        $this->assertSame(0, $this->reconcile($e, [['narration'=>'TO TRANSFER-CMP SANJAY KR DAS--']])->matched_count);
        $this->assertSame(1, $this->reconcile($e, [['narration'=>'TO TRANSFER-SALARY SANJAY KR DAS--']])->matched_count);
    }

    public function test_rounding_sign_is_recorded_and_absolute_variance_does_not_cancel(): void
    {
        $run = $this->reconcile([['amount'=>'1000'], ['amount'=>'2000','dir'=>'CR']], [['amount'=>'1000.75'], ['amount'=>'2000.75','dir'=>'CR']]);
        $this->assertSame(2, $run->matched_count);
        $this->assertSame('0.00', $run->summary['rounding_adjustments']['net']);
        $this->assertSame('1.50', $run->summary['rounding_adjustments']['absolute']);
        $this->assertSame('1.50', $run->variance_amount);
        $this->assertSame(2, $run->summary['rounding_adjustments']['group_count']);
    }

    public function test_rejected_statement_utr_blocks_an_otherwise_named_party_match(): void
    {
        $this->response(['invoice_id'=>'UNRELATED','beneficiary_name'=>'OTHER PARTY','bank_status'=>'Rejected','import_status'=>'REJECTED']);
        $run = $this->reconcile([[]], [['narration'=>'RTGS UTR NO: SBINR12026100144717936 ALPHA ENGINEERING LIMITED']]);
        $this->assertSame(0, $run->matched_count);
    }

    public function test_sbi_bg_commission_1_to_n_family_rtgsr_bounce_and_sweep_isolation(): void
    {
        $run = $this->reconcile(
            [['party' => 'STATE BANK OF INDIA (KOLKATA)', 'invoice' => 'BGC/0750226BG0B00329', 'amount' => '2948.82']],
            [
                ['amount' => '1749.00', 'narration' => 'TO TRANSFER- : 0750226BG0B00329 01822243000001'],
                ['amount' => '314.82', 'narration' => 'TO TRANSFER- : 0750226BG0B00329 01822243000001'],
                ['amount' => '295.00', 'narration' => 'TO TRANSFER- : 0750226BG0B00329 01822243000001'],
                ['amount' => '590.00', 'narration' => 'TO TRANSFER- : 0750226BG0B00329 01822243000001'],
                ['amount' => '750.00', 'narration' => 'TO TRANSFER-RTGS UTR NO: SBINR12026101546000001--'],
                ['amount' => '750.00', 'dir' => 'CR', 'narration' => 'BY TRANSFER-RTGSR UTR NO: SBINR12026101546000001--'],
                ['amount' => '50000.00', 'narration' => 'DEPOSIT TRF SWEEP-TRGT'],
                ['amount' => '50000.00', 'dir' => 'CR', 'narration' => 'REV-SWEEP-TRGT'],
            ]
        );

        $this->assertSame(1, $run->matched_count);
        $this->assertDatabaseHas('erp_cash_book_entries', [
            'invoice_num' => 'BGC/0750226BG0B00329',
            'brs_status' => 'batch_matched',
            'match_rule' => 'sbi_bg_commission_family',
        ]);
        $this->assertSame(2, $run->lineStates()->where('brs_status', 'unbooked_bounce')->count());
        $this->assertSame(2, $run->lineStates()->where('brs_status', 'unbooked_sweep')->count());
    }

    public function test_sbi_job_grouped_batch_7day_net_batch_and_unique_cmp_split(): void
    {
        $run = $this->reconcile(
            [
                ['party' => 'ENGINEERS INDIA LIMITED', 'invoice' => '71155/26-27/01', 'dir' => 'CR', 'amount' => '1200.00'],
                ['party' => 'ENGINEERS INDIA LIMITED', 'invoice' => '71155/26-27/02', 'dir' => 'CR', 'amount' => '250.00'],
                ['party' => 'NUMALIGARH REFINERY LIMITED', 'invoice' => 'NRL-1', 'date' => '2026-10-05', 'dir' => 'CR', 'amount' => '1000.00'],
                ['party' => 'NUMALIGARH REFINERY LIMITED', 'invoice' => 'NRL-2', 'date' => '2026-10-08', 'dir' => 'CR', 'amount' => '500.00'],
                ['party' => 'NUMALIGARH REFINERY LIMITED', 'invoice' => 'NRL-TDS', 'date' => '2026-10-08', 'dir' => 'DR', 'amount' => '2.00'],
                ['party' => 'BRIDGE & ROOF CO ( INDIA ) LTD.', 'invoice' => '99999/OCT/01', 'date' => '2026-10-12', 'dir' => 'DR', 'amount' => '200.00'],
            ],
            [
                ['dir' => 'CR', 'amount' => '1450.00', 'narration' => 'BY TRANSFER-CMP ENGINEERS INDIA LTD--'],
                ['dir' => 'CR', 'amount' => '1498.00', 'date' => '2026-10-10', 'narration' => 'BY TRANSFER-NUMALIGARH REFINERY--', 'ref_col' => 'TRANSFER FROM 40660771133'],
                ['dir' => 'DR', 'amount' => '120.00', 'date' => '2026-10-12', 'narration' => 'TO TRANSFER-CMP BRIDGE AND ROOF COMPANY  INDIA  LTD--'],
                ['dir' => 'DR', 'amount' => '80.00', 'date' => '2026-10-12', 'narration' => 'TO TRANSFER-CMP BRIDGE AND ROOF COMPANY  INDIA  LTD--'],
            ]
        );

        $this->assertSame(6, $run->matched_count);
    }

    public function test_sbi_h2h_11_to_17_cbs_padding_bridges_while_shortened_7_digits_never_aliases(): void
    {
        $this->response();
        $runFull = $this->reconcile(
            [['party' => 'VENDOR WITHOUT NARRATION', 'invoice' => '99999/OCT-26/INV/1']],
            [['narration' => 'TO TRANSFER-INB RTGS UTR NO: SBINR12026100144717936--']]
        );
        $this->assertSame(1, $runFull->matched_count);
        $this->assertDatabaseHas('direct_brs_erp_states', [
            'direct_brs_session_id' => $runFull->id,
            'brs_status' => 'matched',
            'match_rule' => 'payment_response_bridge',
        ]);

        // Only 7 digits ('45133624' is 8 digits < 10): must never alias across padding!
        $this->response([
            'debit_account_no' => '45133624',
            'payment_ref_no' => 'SBINR12026100299999999',
            'invoice_id' => '99999/OCT-26/INV/9',
            'transaction_id' => 'SBITX_SHORT',
        ]);
        $runShort = $this->reconcile(
            [['party' => 'ANOTHER UNRELATED VENDOR', 'invoice' => '99999/OCT-26/INV/9']],
            [['narration' => 'TO TRANSFER-INB RTGS UTR NO: SBINR12026100299999999--']]
        );
        $this->assertSame(0, $runShort->matched_count);
    }

    public function test_sbi_float_truncation_vs_real_break_and_suggested_counterparts_batch_confirmation(): void
    {
        $run = $this->reconcile(
            [
                ['invoice' => 'CLR-1', 'party' => 'GREATER VISAKHAPATNAM MUNICIPAL', 'amount' => '1500.00', 'dir' => 'CR'],
                ['invoice' => 'CLR-SPLIT', 'party' => 'BRIDGE & ROOF CO ( INDIA ) LTD.', 'amount' => '900.00', 'dir' => 'DR'],
                ['invoice' => 'TRUNC-OK', 'party' => 'BHARAT PETROLEUM CORPORATION LIMITED', 'amount' => '500.00', 'dir' => 'CR'],
                ['invoice' => 'BUF-UNRELATED', 'party' => 'BUFFER PARTY NOT IN BANK', 'amount' => '77.00', 'dir' => 'DR'],
                ['invoice' => 'REAL-BRK', 'party' => 'INDIAN OIL CORPORATION LIMITED', 'amount' => '250.00', 'dir' => 'CR'],
            ],
            [
                ['dir' => 'CR', 'amount' => '1500.00', 'narration' => 'BY TRANSFER-RTGS UTR NO: RBISH00926627266--'],
                ['dir' => 'DR', 'amount' => '550.00', 'narration' => 'TO TRANSFER-INB RTGS UTR NO: SBINR12026100200000001--'],
                ['dir' => 'DR', 'amount' => '350.00', 'narration' => 'TO TRANSFER-INB RTGS UTR NO: SBINR12026100200000002--'],
                ['dir' => 'DR', 'amount' => '10.00', 'narration' => 'UNRELATED BUFFER BEFORE SOURCE BREAK'],
                ['dir' => 'CR', 'amount' => '500.00', 'narration' => 'BY TRANSFER-CMP BHARAT PET 326494 NHQ01--', 'break_paise' => 4],
                ['dir' => 'DR', 'amount' => '10.00', 'narration' => 'TO TRANSFER-INB BUFFER LINE--'],
                ['dir' => 'CR', 'amount' => '250.00', 'narration' => 'BY TRANSFER-NEFT*HDFC0000240*UTR1*CP AC INDIAN OIL--', 'break_paise' => 150],
            ],
            '12000000.00'
        );

        // Both small and large source breaks require corrected bank evidence.
        // CLR-1 (1:1 Clearing GL) & CLR-SPLIT (1:N Clearing GL) stay manual_action with unique suggestions!
        $this->assertSame(0, $run->matched_count);
        $this->assertDatabaseHas('erp_cash_book_entries', ['invoice_num' => 'TRUNC-OK', 'discrepancy_type' => 'source_balance_break']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['invoice_num' => 'REAL-BRK', 'discrepancy_type' => 'source_balance_break']);

        $this->owner->forceFill(['permission_overrides' => ['reconciliation.approve' => true]])->save();
        $clr1 = ErpCashBookEntry::forBrsSession($run)->where('invoice_num', 'CLR-1')->firstOrFail();
        $clrSplit = ErpCashBookEntry::forBrsSession($run)->where('invoice_num', 'CLR-SPLIT')->firstOrFail();

        $this->actingAs($this->owner)->get(route('brs.show', [$run, 'tab' => 'manual_match']))
            ->assertOk()
            ->assertSee('Suggested Exact Counterparts')
            ->assertSee('CLR-1')
            ->assertSee('CLR-SPLIT');

        // Duplicate/overlapping suggested pair must fail closed without mutating balances
        $dupPayload = $clr1->id.'|'.implode(',', $clr1->match_evidence['candidate_bank_line_ids']);
        $this->post(route('brs.manual-match-batch', $run), [
            'manual_note' => 'Duplicate attempt',
            'selected_pairs' => [$dupPayload, $dupPayload],
        ])->assertSessionHasErrors('manual_match');

        // Viewer without reconciliation.approve permission gets 403
        $viewer = User::factory()->create(['role' => 'VIEWER', 'is_active' => true]);
        $this->actingAs($viewer)->post(route('brs.manual-match-batch', $run), [
            'manual_note' => 'Unauthorized',
            'selected_pairs' => [$dupPayload],
        ])->assertForbidden();

        // Atomic batch confirmation of both non-overlapping suggestions
        $this->actingAs($this->owner)->post(route('brs.manual-match-batch', $run), [
            'manual_note' => 'Verified Clearing-GL advices for GVMC & split RTGS',
            'selected_pairs' => [
                $clr1->id.'|'.implode(',', $clr1->match_evidence['candidate_bank_line_ids']),
                $clrSplit->id.'|'.implode(',', $clrSplit->match_evidence['candidate_bank_line_ids']),
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $run->refresh();
        $this->assertSame(2, $run->matched_count);
        $this->assertSame('0.00', $run->summary['adjusted_proof_difference']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['id' => $clr1->id, 'match_rule' => 'manual_side_by_side']);
        $this->assertDatabaseHas('erp_cash_book_entries', ['id' => $clrSplit->id, 'brs_status' => 'batch_matched', 'match_rule' => 'manual_side_by_side']);

        // Unmatch the 1:N manual group cleanly and restore proof
        $groupId = ErpCashBookEntry::findOrFail($clrSplit->id)->match_group_id;
        $this->post(route('brs.unmatch', $run), ['match_group_id' => $groupId, 'unmatch_note' => 'Revert test'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, $run->fresh()->matched_count);
    }

    public function test_oracle_rtf_doc_cashbook_and_sbi_tab_xls_statement_upload_via_http(): void
    {
        $this->owner->forceFill(['permission_overrides' => ['reconciliation.run' => true]])->save();

        $rtf = <<<'RTF'
{\rtf1\ansi\deff0
{\trowd\cellx2000\cellx6000\intbl OPENING BALANCE:\cell 500000.00\cell\row}
{\trowd\cellx2000\cellx6000\intbl BANK NAME:\cell SBI,MAIN-104\cell\row}
{\trowd\cellx1500\cellx3000\cellx5000\cellx6500\cellx8000\cellx9500\cellx12000\intbl Invoice Num\cell Invoice Date\cell Vendor Name\cell Check Number\cell Debit\cell Credit\cell Description\cell\row}
{\trowd\cellx1500\cellx3000\cellx5000\cellx6500\cellx8000\cellx9500\cellx12000\intbl INV-RTF-1\cell 02-Oct-26\cell ALPHA ENGINEERING LIMITED\cell 123456\cell 2500.00\cell \cell RTF test payment\cell\row}
{\trowd\cellx2000\cellx6000\intbl CLOSING BALANCE:\cell 497500.00\cell\row}
}
RTF;
        $tsv = implode("\n", [
            "Account Number\t_00000010945133624\t\t\t\t\t",
            "Txn Date\tValue Date\tDescription\tRef No./Cheque No.\tDebit\tCredit\tBalance",
            "02-10-2026\t02-10-2026\tTO TRANSFER-CMP ALPHA ENGINEERING LIMITED--\t-\t\"2,500.00\"\t\t\"4,97,500.00\"\t",
        ]);

        $this->actingAs($this->owner)->post(route('brs.upload-run'), [
            'bank_type' => 'SBI',
            'payment_side' => 'debit',
            'date_tolerance' => 3,
            'period_from' => '2026-10-01',
            'period_to' => '2026-10-31',
            'erp_file' => UploadedFile::fake()->createWithContent('B_R_Corprate_Cash_Bank_0OCT-26.rtf.doc', $rtf),
            'statement_file' => UploadedFile::fake()->createWithContent('SBI_OCT.xls', $tsv),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $session = DirectBrsSession::latest('id')->firstOrFail();
        $this->assertSame('sbi_automatic', $session->summary['matching_mode']);
        $this->assertSame(1, $session->matched_count);
        $this->assertSame('0.00', $session->summary['adjusted_proof_difference']);
        $this->assertSame(0, BankStatementLine::where('bank_statement_id', $session->bank_statement_id)->where('status', 'invalid')->count());

        // Reject unsafe extension upload
        $this->actingAs($this->owner)->post(route('brs.upload-run'), [
            'bank_type' => 'SBI',
            'payment_side' => 'debit',
            'date_tolerance' => 3,
            'erp_file' => UploadedFile::fake()->createWithContent('bad.pdf', '%PDF-1.4'),
            'statement_file' => UploadedFile::fake()->createWithContent('SBI_OCT.xls', $tsv),
        ])->assertSessionHasErrors('erp_file');
    }

    public function test_underscore_prefixed_sbi_account_normalizes_everywhere_backfills_unmapped_books_and_blocks_wrong_bank_dropdown(): void
    {
        $this->owner->forceFill([
            'role' => 'SUPERUSER',
            'permission_overrides' => [
                'reconciliation.mapping' => true,
                'reconciliation.import' => true,
                'reconciliation.run' => true,
            ],
        ])->save();

        // Remove default mapping so we can simulate importing ERP BEFORE mapping, then mapping with _000000...
        BankAccountMapping::where('user_id', $this->owner->id)->delete();

        $erpBook = app(ErpCashBookImportService::class)->importCashBookDetailed($this->owner, [
            ['CASH BOOK FOR PERIOD FROM 01-Sep-26 TO 30-Sep-26'],
            ['OPENING BALANCE:', '500000.00', 'BANK NAME: SBI,MAIN-104'],
            ['Invoice Num', 'Invoice Date', 'Vendor Name', 'Check Number', 'Debit', 'Credit', 'Description'],
            ['99999/SEP-26/1', '02-Sep-26', 'ALPHA ENGINEERING LIMITED', '112233', '2500.00', '', 'Payment'],
            ['CLOSING BALANCE:', '497500.00'],
        ], (string) Str::uuid(), 'sep.rtf.doc', 'debit', true, null, 'MANUAL', false)['cash_book'];

        $this->assertSame('UNMAPPED', $erpBook->bank_type);

        // Import mapping with SBI Excel-style leading underscore "_00000010945133624"
        $this->actingAs($this->owner)->post('/reconciliation/import/mapping', [
            'files' => [UploadedFile::fake()->createWithContent('master.csv', "erp_bank_name,bank_type,account_number\n\"SBI,MAIN-104\",SBI,_00000010945133624\n")],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $mapping = BankAccountMapping::where('user_id', $this->owner->id)->where('erp_bank_name', 'SBI,MAIN-104')->firstOrFail();
        $this->assertSame('00000010945133624', $mapping->account_number);
        $this->assertSame('SBI', $erpBook->fresh()->bank_type);
        $this->assertSame('00000010945133624', $erpBook->fresh()->account_number);

        $tsv = implode("\n", [
            "Account Number               :\t_00000010945133624\t\t\t\t\t",
            "IFS Code                     :\tSBIN0007502\t\t\t\t\t",
            "Txn Date\tValue Date\tDescription\tRef No./Cheque No.\tDebit\tCredit\tBalance",
            "02-09-2026\t02-09-2026\tTO TRANSFER-CMP ALPHA ENGINEERING LIMITED--\t-\t2500.00\t\t497500.00",
        ]);
        $erpHtml = '<html><body><table>'
            .'<tr><td>OPENING BALANCE:</td><td colspan="2">500000.00</td><td colspan="4">BANK NAME: SBI,MAIN-104</td></tr>'
            .'<tr><td>Invoice Num</td><td>Invoice Date</td><td>Vendor Name</td><td>Check Number</td><td>Debit</td><td>Credit</td><td>Description</td></tr>'
            .'<tr><td>99999/SEP-26/2</td><td>02-Sep-26</td><td>ALPHA ENGINEERING LIMITED</td><td>112234</td><td>2500.00</td><td></td><td>Test</td></tr>'
            .'<tr><td>CLOSING BALANCE:</td><td colspan="2">497500.00</td></tr>'
            .'</table></body></html>';

        // Selecting wrong bank_type=ICICI must fail upfront WITHOUT saving an ICICI-tagged SBI statement
        $beforeStmtCount = \App\Models\BankStatement::count();
        $this->actingAs($this->owner)->post(route('brs.upload-run'), [
            'bank_type' => 'ICICI',
            'account_number' => '_00000010945133624',
            'payment_side' => 'debit',
            'date_tolerance' => 3,
            'erp_file' => UploadedFile::fake()->createWithContent('sep2.xls', $erpHtml),
            'statement_file' => UploadedFile::fake()->createWithContent('SBI_SEP.xls', $tsv),
        ])->assertSessionHasErrors('erp_file');
        $this->assertSame($beforeStmtCount, \App\Models\BankStatement::count());

        // Selecting bank_type=SBI with _00000010945133624 pasted in Account Number field succeeds cleanly
        $this->actingAs($this->owner)->post(route('brs.upload-run'), [
            'bank_type' => 'SBI',
            'account_number' => '_00000010945133624',
            'payment_side' => 'debit',
            'date_tolerance' => 3,
            'period_from' => '2026-09-01',
            'period_to' => '2026-09-30',
            'erp_file' => UploadedFile::fake()->createWithContent('sep2.xls', $erpHtml),
            'statement_file' => UploadedFile::fake()->createWithContent('SBI_SEP.xls', $tsv),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $session = DirectBrsSession::latest('id')->firstOrFail();
        $this->assertSame('00000010945133624', $session->statement->account_number);
        $this->assertSame('sbi_automatic', $session->summary['matching_mode']);
        $this->assertSame(1, $session->matched_count);
    }
    public function test_delayed_clearing_cannot_bypass_primary_ambiguity():void {
        $r=$this->reconcile([[]],[[],['date'=>'2026-10-03'],['date'=>'2026-10-09']]);
        $this->assertSame(0,$r->matched_count);
    }
    public function test_skipping_an_extra_line_does_not_create_two_splits():void {
        $m=new \ReflectionMethod(\App\Services\SbiReconciliationRules::class,'uniqueToleranceSubset');
        $ids=$m->invoke(app(\App\Services\SbiReconciliationRules::class),[['id'=>1,'paise'=>6000],['id'=>2,'paise'=>4000],['id'=>3,'paise'=>1500]],10000,100,3);
        $this->assertSame([1,2],$ids);
    }
    public function test_rejected_response_blocks_rounding_with_same_invoice():void {
        $this->response(['bank_status'=>'Rejected','import_status'=>'REJECTED','beneficiary_name'=>'ALPHA ENGINEERING LIMITED','amount'=>'1000.50']);
        $r=$this->reconcile([[]],[['amount'=>'1000.50']]);
        $this->assertSame(0,$r->matched_count);
    }
    public function test_source_integrity_is_separate_from_transaction_tolerance():void {
        $r=$this->reconcile([[]],[['amount'=>'20'],['break_paise'=>4]],'20000000.00');
        $this->assertSame(0,$r->matched_count);
    }
    public function test_authorized_one_rupee_is_inclusive():void {
        $r=$this->reconcile([[]],[['amount'=>'1001.00']]);
        $this->assertSame(1,$r->matched_count);
    }
    public function test_above_one_rupee_stays_open():void {
        $r=$this->reconcile([[]],[['amount'=>'1001.01']]);
        $this->assertSame(0,$r->matched_count);
    }

    public function test_large_pool_at_production_tolerance_does_not_hide_an_alternative():void{
        $bank = array_map(fn ($v)=>['amount'=>(string)$v], [60,40,20,30,50,...array_fill(0,20,91)]);
        $r=$this->reconcile([['amount'=>'100']],$bank);
        $this->assertSame(0,$r->matched_count);
    }
    public function test_padding_scoped_to_sbi_cbs_widths():void{
        $this->assertFalse(\App\Services\DirectBrsPaymentBridge::accountNumbersMatch('ICICI','10945133624','00000010945133624'));
        $this->assertTrue(\App\Services\DirectBrsPaymentBridge::accountNumbersMatch('SBI','10945133624','00000010945133624'));
        $this->assertFalse(\App\Services\DirectBrsPaymentBridge::accountNumbersMatch('SBI','123456789012','00000123456789012'));
    }

    public function test_delayed_split_does_not_compete_with_a_verified_primary_payment(): void
    {
        $run = $this->reconcile([['amount' => '100']], [
            ['amount' => '100'],
            ['amount' => '60', 'date' => '2026-10-06'],
            ['amount' => '40', 'date' => '2026-10-06'],
        ]);
        $this->assertSame(1, $run->matched_count);
        $this->assertSame(1, $run->lineStates()->where('brs_status', 'matched')->count());
        $this->assertSame(0, $run->lineStates()->where('brs_status', 'batch_matched')->count());
    }
}
