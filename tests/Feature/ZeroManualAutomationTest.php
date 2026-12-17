<?php

namespace Tests\Feature;

use App\Models\BankFile;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\BankTransaction;
use App\Models\User;
use App\Modules\JobCashFlow\Models\CashFlowLine;
use App\Modules\JobCashFlow\Models\CashFlowSyncState;
use App\Modules\JobCashFlow\Services\CashFlowImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ZeroManualAutomationTest extends TestCase
{
    use RefreshDatabase;

    private function cashFlowWorkbook(string $jobCode, string $chequeNo, string $amount, string $date): UploadedFile
    {
        $rows = [
            ['BNR Cash Flow Report'],
            ['From Date: 01-APR-26'],
            ['To Date: 31-DEC-26'],
            ['Job Code: '.$jobCode.'-Automated Bridge'],
            ['Opening Balance: 0.00'],
            [],
            ['Summary of Cash Flow Report'],
            ['SBU', 'JOB CODE', 'Period', 'Amount Received from HO', 'Fund Transfer from HO to Zone', 'Site Expense'],
            ['Bridge SBU', $jobCode, substr($date, 0, 7).'-01', 2000, 0, (float) $amount],
            [null, null, null, 2000, 0, (float) $amount],
            [],
            ['BNR Corporate Fund Collection'],
            ['Invoice Number', 'Invoice Date', 'Customer Name', 'Job Code', 'SBU', 'Received Amount'],
            ['C-'.$jobCode, $date, 'Client Corp', $jobCode, 'Bridge SBU', 2000],
            [null, null, null, null, null, 2000],
            ['Fund Transfer from HO to Zone'],
            ['Invoice Number', 'Invoice Date', 'Vendor Name', 'Job Code', 'Zone Bank Code', 'Transfer Amount'],
            [null, null, null, null, null, 0],
            ['Site Expenses against Fund'],
            ['Invoice Number', 'Invoice Date', 'Vendor Name', 'Invoice Amount', 'Cheque Number', 'Cheque Date', 'Cheque Amount'],
            ['INV-'.$jobCode, $date, 'Steel Supplier', (float) $amount, $chequeNo, $date, (float) $amount],
            [null, null, null, (float) $amount, null, null, (float) $amount],
            ['Closing Balance : '.number_format(2000 - (float) $amount, 2, '.', '')],
        ];

        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray($rows, null, 'A1', true);
        $tmp = tempnam(sys_get_temp_dir(), 'zero-cf-');
        try {
            (new Xlsx($book))->save($tmp);

            return UploadedFile::fake()->createWithContent('cf-'.$jobCode.'.xlsx', file_get_contents($tmp));
        } finally {
            $book->disconnectWorksheets();
            @unlink($tmp);
        }
    }

    private function removeTree(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $dir.DIRECTORY_SEPARATOR.$entry;
            if (is_dir($full)) {
                $this->removeTree($full);
            } else {
                @unlink($full);
            }
        }
        @rmdir($dir);
    }

    public function test_end_to_end_single_user_automation_links_cash_flow_bank_payout_auto_brs_and_rest_priorities(): void
    {
        Storage::fake('local');

        $serviceUser = User::factory()->create([
            'email' => 'sync.owner@bridgeroof.co.in',
            'role' => 'UPLOADER',
            'is_active' => true,
        ]);

        $suffix = uniqid('zero-auto-');
        $root = storage_path('app/'.$suffix);
        $iciciBankInbox = $root.'/bank/icici/inbox';
        $sbiBankInbox = $root.'/bank/sbi/inbox';
        $bankProcessed = $root.'/bank/processed';
        $bankRejected = $root.'/bank/rejected';
        $iciciStmtInbox = $root.'/stmt/icici/inbox';
        $sbiStmtInbox = $root.'/stmt/sbi/inbox';
        $stmtProcessed = $root.'/stmt/processed';
        $stmtRejected = $root.'/stmt/rejected';

        foreach ([$iciciBankInbox, $sbiBankInbox, $iciciStmtInbox, $sbiStmtInbox] as $dir) {
            mkdir($dir, 0755, true);
        }

        config()->set('bankfiles.cash_flow.owner_email', $serviceUser->email);
        config()->set('bankfiles.auto_import.icici_inbox', $iciciBankInbox);
        config()->set('bankfiles.auto_import.sbi_inbox', $sbiBankInbox);
        config()->set('bankfiles.auto_import.processed', $bankProcessed);
        config()->set('bankfiles.auto_import.rejected', $bankRejected);
        config()->set('bankfiles.statements.icici_inbox', $iciciStmtInbox);
        config()->set('bankfiles.statements.sbi_inbox', $sbiStmtInbox);
        config()->set('bankfiles.statements.processed', $stmtProcessed);
        config()->set('bankfiles.statements.rejected', $stmtRejected);
        config()->set('bankfiles.statements.date_tolerance', 3);

        $payoutDate = now()->subDays(2)->format('Y-m-d');
        $stmtDate = now()->subDays(2)->format('d/m/Y');

        try {
            // 1. Existing Cash Flow report under single service user
            app(CashFlowImport::class)->import($serviceUser, $this->cashFlowWorkbook('81001', 'CHQ810011', '1250.00', $payoutDate));

            // 2. Automated ICICI payout drop -> bank:process-files assigns created_by & runs cross-module linking + priority boost
            $iciciTsv = implode("\t", [
                'Debit Account No', 'Beneficiary Name', 'Transaction type', 'Amount', 'Payment Ref No',
                'Instrument No', 'Transaction_Date', 'Liquidation_Date', 'Status', 'Invoice Id', 'Remarks For Client',
            ])."\n".implode("\t", [
                '00012345', 'Steel Supplier', 'NEFT', '1250.00', 'CMS001234567890',
                'CHQ810011', $payoutDate, $payoutDate, 'Paid', 'INV-81001', 'Job 81001 site bill',
            ])."\n";
            file_put_contents($iciciBankInbox.'/icici_payouts.xls', $iciciTsv);

            $exitBank = Artisan::call('bank:process-files');
            $this->assertSame(0, $exitBank);

            $bankFile = BankFile::latest('id')->firstOrFail();
            $this->assertSame($serviceUser->id, $bankFile->created_by);

            $txn = BankTransaction::firstOrFail();
            $expenseLine = CashFlowLine::where('kind', 'expense')->firstOrFail();
            $this->assertSame($txn->id, $expenseLine->bank_transaction_id);
            $this->assertSame('high', CashFlowSyncState::where('user_id', $serviceUser->id)->where('job_code', '81001')->firstOrFail()->priority_tier);

            // 3. Automated Bank Statement drop -> statements:process-inbox imports, runs Auto-BRS & propagates clearance to Cash Flow
            $csvHandle = fopen('php://temp', 'w+');
            fputcsv($csvHandle, ['Transactions List - EXAMPLE (INR) - 00012345']);
            fputcsv($csvHandle, ['No.', 'Transaction ID', 'Value Date', 'Txn Posted Date', 'ChequeNo.', 'Description', 'Cr/Dr', 'Transaction Amount(INR)', 'Available Balance(INR)']);
            fputcsv($csvHandle, ['1', 'STMT8101', $stmtDate, $stmtDate.' 10:00:00 AM', '-', 'CMS/001234567890/STEEL SUPPLIER', 'DR', '1250', '8750']);
            rewind($csvHandle);
            file_put_contents($iciciStmtInbox.'/icici_stmt.csv', stream_get_contents($csvHandle));
            fclose($csvHandle);

            file_put_contents($iciciStmtInbox.'/bad_statement.txt', 'invalid');

            $exitStmt = Artisan::call('statements:process-inbox');
            $this->assertSame(1, $exitStmt, 'Any rejected input must stop subsequent certification.');
            $this->assertStringContainsString('1 succeeded (1 Auto-BRS runs triggered), 1 rejected', Artisan::output());

            $statement = BankStatement::firstOrFail();
            $this->assertSame($serviceUser->id, $statement->user_id);
            $this->assertSame('completed', $statement->status);

            $stmtLine = BankStatementLine::where('bank_statement_id', $statement->id)->firstOrFail();
            $this->assertSame('matched', $stmtLine->status);
            $this->assertSame($txn->id, $stmtLine->bank_transaction_id);

            $expenseLine->refresh();
            $this->assertSame($stmtLine->id, $expenseLine->bank_statement_line_id);
            $this->assertSame('brs_cleared', $expenseLine->link_status);
            $this->assertNotEmpty(glob($stmtRejected.'/icici/*/*bad_statement.txt.error.txt'));

            // 4. Oracle REST pull includes since, tiers, and high-priority job_codes
            config()->set('bankfiles.oracle_sync.endpoint', 'https://ebs.example.test/ords/cashflow/deltas');
            config()->set('bankfiles.oracle_sync.token', 'rest-token');

            Http::fake([
                'https://ebs.example.test/*' => Http::response(['rows' => []], 200),
            ]);

            $exitRest = Artisan::call('cash-flow:sync-incremental', ['--skip-inbox' => true]);
            $this->assertSame(0, $exitRest);

            Http::assertSent(function ($request) {
                $url = $request->url();

                return str_contains($url, 'since=')
                    && str_contains($url, 'tiers=high%2Cnormal')
                    && str_contains($url, 'job_codes=81001');
            });
        } finally {
            $this->removeTree($root);
        }
    }
}
