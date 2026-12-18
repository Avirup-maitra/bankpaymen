<?php

namespace Tests\Unit;

use App\Services\BulkUserImportService;
use PHPUnit\Framework\TestCase;

class BulkUserImportTest extends TestCase
{
    public function test_locate_header_skips_blank_and_title_rows(): void
    {
        $rows = [
            ['BRIDGE & ROOF CO. (I) LTD.'],
            ['', ''],
            ["\xEF\xBB\xBFEmp ID", 'Full Name', 'Email Address', 'Password'],
            [101979.0, 'Test User', 'test@example.com', ''],
        ];

        $located = BulkUserImportService::locateHeader($rows);
        $this->assertNotNull($located);
        $this->assertSame(2, $located['index']);
        $this->assertSame(0, $located['columns']['employee_no']);
        $this->assertSame(1, $located['columns']['name']);
        $this->assertSame(2, $located['columns']['email']);
        $this->assertSame(3, $located['columns']['password']);
    }

    public function test_normalize_employee_no_handles_excel_numeric_cells(): void
    {
        $this->assertSame('101979', BulkUserImportService::normalizeEmployeeNo(101979));
        $this->assertSame('101979', BulkUserImportService::normalizeEmployeeNo(101979.0));
        $this->assertSame('101979', BulkUserImportService::normalizeEmployeeNo('101979.0'));
        $this->assertSame('101979', BulkUserImportService::normalizeEmployeeNo('101979.00'));
        $this->assertSame('001234', BulkUserImportService::normalizeEmployeeNo("  001234\xC2\xA0 "));
        $this->assertSame('EMP-002', BulkUserImportService::normalizeEmployeeNo(' EMP-002 '));
    }

    public function test_generated_password_meets_strict_policy(): void
    {
        $pw = BulkUserImportService::generateSecurePassword(14);
        $this->assertGreaterThanOrEqual(14, strlen($pw));
        $this->assertMatchesRegularExpression('/[A-Z]/', $pw);
        $this->assertMatchesRegularExpression('/[a-z]/', $pw);
        $this->assertMatchesRegularExpression('/[0-9]/', $pw);
        $this->assertMatchesRegularExpression('/[^A-Za-z0-9]/', $pw);
    }
}
