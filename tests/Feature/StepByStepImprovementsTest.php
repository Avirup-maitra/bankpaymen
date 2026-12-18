<?php

namespace Tests\Feature;

use App\Models\BankAccountMapping;
use App\Models\User;
use App\Services\BankStatementImport;
use App\Services\DirectBrsReconciliationService;
use App\Services\ErpCashBookImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StepByStepImprovementsTest extends TestCase
{
    use RefreshDatabase;

    public function test_icici_dtax_daily_pool_matches_exact_same_day_nm_group(): void
    {
        config(['bankfiles.icici_automatic_brs' => true]);
        $owner = User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);
        BankAccountMapping::create([
            'user_id' => $owner->id, 'erp_bank_name' => 'ERP ICICI', 'bank_type' => 'ICICI', 'account_number' => '000651000129',
        ]);

        $erpCsv = implode("\n", [
            'OPENING BALANCE:,2000000,BANK NAME: ERP ICICI',
            'Invoice Num,Invoice Date,Vendor Name,Check Number,Debit,Credit,Description',
            'IT-TDS-1,2026-04-30,Commissioner of Income Tax,,201886.00,,Income Tax TDS',
            'IT-TDS-2,2026-04-30,Commissioner of Income Tax,,1716855.00,,Income Tax TDS',
            'CLOSING BALANCE:,81259.00',
        ]);
        $stmtCsv = implode("\n", [
            'Transactions List - TEST (INR) - 000651000129',
            'No.,Transaction ID,Value Date,Txn Posted Date,ChequeNo.,Description,Cr/Dr,Transaction Amount(INR),Available Balance(INR)',
            '1,S1,30/04/2026,30/04/2026 10:00:00 AM,-,GIB/002063569271/DTAX/26043000102981ICIC,DR,200000.00,1800000.00',
            '2,S2,30/04/2026,30/04/2026 10:00:00 AM,-,GIB/002063569272/DTAX/26043000102982ICIC,DR,1886.00,1798114.00',
            '3,S3,30/04/2026,30/04/2026 10:00:00 AM,-,GIB/002063569273/DTAX/26043000102983ICIC,DR,864452.00,933662.00',
            '4,S4,30/04/2026,30/04/2026 10:00:00 AM,-,GIB/002063569274/DTAX/26043000102984ICIC,DR,852403.00,81259.00',
        ]);

        $book = app(ErpCashBookImportService::class)->importCashBookDetailed(
            $owner,
            app(\App\Services\ErpWorkbook::class)->rows(UploadedFile::fake()->createWithContent('erp.csv', $erpCsv)),
            (string) \Illuminate\Support\Str::uuid(), 'erp.csv', 'debit', true, null, 'MANUAL', false
        )['cash_book'];
        $stmt = app(BankStatementImport::class)->import(
            $owner,
            [UploadedFile::fake()->createWithContent('stmt.csv', $stmtCsv)],
            'ICICI'
        )[0];

        $session = app(DirectBrsReconciliationService::class)->reconcile($book, $stmt, $owner, 3, '2026-04-01', '2026-04-30');
        $this->assertSame(2, $session->matched_count);
        $this->assertSame('0.00', $session->summary['adjusted_proof_difference']);
        $this->assertSame(2, DB::table('direct_brs_erp_states')
            ->where('direct_brs_session_id', $session->id)
            ->where('match_rule', 'icici_dtax_daily_pool')
            ->count());
    }

    public function test_read_only_manual_match_hides_checkboxes_and_sidebar_links_to_brs_banks(): void
    {
        $owner = User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);
        $viewer = User::factory()->create([
            'role' => 'VIEWER',
            'is_active' => true,
            'permission_overrides' => ['reconciliation.view' => true, 'data.all' => true],
        ]);
        BankAccountMapping::create([
            'user_id' => $owner->id, 'erp_bank_name' => 'ERP ICICI', 'bank_type' => 'ICICI', 'account_number' => '000651000129',
        ]);
        $book = app(ErpCashBookImportService::class)->importCashBookDetailed(
            $owner,
            app(\App\Services\ErpWorkbook::class)->rows(UploadedFile::fake()->createWithContent('erp.csv', "OPENING BALANCE:,1000,BANK NAME: ERP ICICI\nInvoice Num,Invoice Date,Vendor Name,Check Number,Debit,Credit,Description\nINV-1,2026-04-02,UNKNOWN VENDOR,,100.00,,Unmatched\nCLOSING BALANCE:,900.00\n")),
            (string) \Illuminate\Support\Str::uuid(), 'erp.csv', 'debit', true, null, 'MANUAL', false
        )['cash_book'];
        $stmt = app(BankStatementImport::class)->import(
            $owner,
            [UploadedFile::fake()->createWithContent('stmt.csv', "Transactions List - TEST (INR) - 000651000129\nNo.,Transaction ID,Value Date,Txn Posted Date,ChequeNo.,Description,Cr/Dr,Transaction Amount(INR),Available Balance(INR)\n1,S1,02/04/2026,02/04/2026 10:00:00 AM,-,OTHER,DR,100.00,900.00\n")],
            'ICICI'
        )[0];
        $session = app(DirectBrsReconciliationService::class)->reconcile($book, $stmt, $owner, 3, '2026-04-01', '2026-04-30');

        $this->actingAs($viewer)->get(route('brs.show', [$session, 'tab' => 'manual_match']))
            ->assertOk()
            ->assertSee('View-only mode:')
            ->assertDontSee('class="brs-mm-cb"', false)
            ->assertSee(route('brs.banks'), false);
    }
}
