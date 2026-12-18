<?php

namespace Tests\Unit;

use App\Services\BankStatementParser;
use App\Services\ErpWorkbook;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\TestCase;

class NewBankOnboardingTest extends TestCase
{
    public function test_extract_bank_name_handles_inline_merged_cells_and_stops_at_header(): void
    {
        $inline = [['BRIDGE & ROOF CO. (I) LTD.'], ['BANK NAME: 88887- SBI, NAVI MUMBAI'], ['Invoice Num', 'Check Number']];
        $this->assertSame('88887- SBI, NAVI MUMBAI', ErpWorkbook::extractBankName($inline));

        $merged = [['BANK NAME:', null, '', '88887 - SBI, NAVI MUMBAI'], ['Invoice Num', 'Check Number']];
        $this->assertSame('88887 - SBI, NAVI MUMBAI', ErpWorkbook::extractBankName($merged));

        $afterHeader = [['Invoice Num', 'Check Number'], ['BANK NAME: SHOULD NOT MATCH']];
        $this->assertSame('', ErpWorkbook::extractBankName($afterHeader));
    }

    public function test_erp_workbook_date_supports_common_indian_bank_formats(): void
    {
        $this->assertSame('2026-11-01', ErpWorkbook::date('2026-11-01'));
        $this->assertSame('2026-11-01', ErpWorkbook::date('01/11/2026'));
        $this->assertSame('2026-11-01', ErpWorkbook::date('01.11.2026'));
        $this->assertSame('2026-11-01', ErpWorkbook::date('1-Nov-26'));
        $this->assertSame('2026-11-01', ErpWorkbook::date('01 Nov 2026'));
        $this->assertSame('2026-11-01', ErpWorkbook::date('1 Nov 2026'));
    }

    public function test_bank_statement_parser_handles_new_branch_layout_and_footer_rows(): void
    {
        $csv = implode("\n", [
            '"Branch: Navi Mumbai   Account No.: 00000037666424408","","",""',
            '"Value Date","Details","Chq. No.","Withdrawal","Deposit","Running Balance"',
            '"01.11.2026","BY TRANSFER-RTGS UTR NO: ICICR12026110100001","","","5000.00","-15000.00"',
            '"02 Nov 2026","TO CLEARING-Chq 123456","123456","2000.00","","-17000.00"',
            '"","Closing Balance","","2000.00","5000.00","-17000.00"',
            '"*** END OF STATEMENT ***"',
        ]);
        $tmp = tempnam(sys_get_temp_dir(), 'stmt_test_');
        $csvPath = $tmp.'.csv';
        rename($tmp, $csvPath);
        file_put_contents($csvPath, $csv);

        try {
            $file = new UploadedFile($csvPath, 'navi-mumbai.csv', 'text/csv', null, true);
            $parsed = (new BankStatementParser)->parse($file);
            $this->assertSame('00000037666424408', $parsed['account_number']);
            $this->assertSame(2, $parsed['row_count']);
            $this->assertSame('2000.00', $parsed['debit_total']);
            $this->assertSame('5000.00', $parsed['credit_total']);
            $this->assertEmpty($parsed['controls']['balance_break_rows']);
        } finally {
            @unlink($csvPath);
        }
    }

    public function test_bank_statement_parser_normalizes_dr_cr_variants(): void
    {
        $csv = implode("\n", [
            '"Account Number: 000651000999","","",""',
            '"Value Date","Description","Cr/Dr","Transaction Amount(INR)","Available Balance(INR)"',
            '"01/11/2026","NEFT CREDIT","Cr.","1000.00","1000.00"',
            '"02/11/2026","BANK CHARGE","Debit","100.00","900.00"',
            '"---- ---- ----"',
        ]);
        $tmp = tempnam(sys_get_temp_dir(), 'stmt_dr_');
        $csvPath = $tmp.'.csv';
        rename($tmp, $csvPath);
        file_put_contents($csvPath, $csv);

        try {
            $file = new UploadedFile($csvPath, 'icici-new.csv', 'text/csv', null, true);
            $parsed = (new BankStatementParser)->parse($file);
            $this->assertSame('000651000999', $parsed['account_number']);
            $this->assertSame(2, $parsed['row_count']);
            $this->assertSame('CR', $parsed['lines'][0]['direction']);
            $this->assertSame('DR', $parsed['lines'][1]['direction']);
        } finally {
            @unlink($csvPath);
        }
    }
}
