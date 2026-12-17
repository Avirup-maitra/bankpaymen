<?php

namespace Tests\Unit;

use App\Services\BrsSessionSummaryService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BrsSourceIssuesSummaryTest extends TestCase
{
    public function test_clean_session_summary_reports_no_issues(): void
    {
        $issues = BrsSessionSummaryService::buildSourceIssues([
            'erp_snapshots' => true,
            'source_checks' => [],
            'balance_breaks' => [],
            'overlap_warnings' => [],
        ]);

        $this->assertFalse($issues['has_issues']);
        $this->assertSame(0, $issues['count']);
        $this->assertSame([], $issues['items']);
    }

    public function test_formats_value_order_balance_breaks_and_overlap_into_compact_items(): void
    {
        $issues = BrsSessionSummaryService::buildSourceIssues([
            'erp_snapshots' => true,
            'source_checks' => [
                'Bank value dates are out of source order; verify the cutoff balance against the bank.',
                'Bank running balances contain unexplained differences after exact in-file duplicates are removed.',
            ],
            'balance_breaks' => [
                ['row' => 9, 'difference' => '-41958.00'],
                ['row' => 12, 'difference' => '-31091967.00'],
                ['row' => 14, 'difference' => '473402332.19'],
                ['row' => 465, 'difference' => '-122680238.00'],
                ['row' => 466, 'difference' => '-128761944.00'],
                ['row' => 467, 'difference' => '-82181438.00'],
            ],
            'statement_breaks_total' => '108644787.19',
            'overlap_warnings' => [
                'overlapping_statements' => [
                    ['statement_id' => 1, 'account_number' => '000651000129', 'date_from' => '2026-04-01', 'date_to' => '2026-04-30'],
                ],
                'double_cleared_bank_lines' => [],
                'double_cleared_erp_entries' => [],
            ],
        ]);

        $this->assertTrue($issues['has_issues']);
        $this->assertSame(3, $issues['count']);

        $this->assertSame('Value dates out of order', $issues['items'][0]['chip']);
        $this->assertSame('warn', $issues['items'][0]['severity']);

        $this->assertSame('6 balance breaks', $issues['items'][1]['chip']);
        $this->assertSame('6 rows · ₹10,86,44,787.19', $issues['items'][1]['metric']);
        $this->assertSame('Bank running balances contain unexplained differences after exact in-file duplicates are removed.', $issues['items'][1]['detail']);

        $this->assertSame('Overlapping period', $issues['items'][2]['chip']);
        $this->assertSame('1 stmt', $issues['items'][2]['metric']);
        $this->assertSame('warn', $issues['items'][2]['severity']);
    }

    public function test_double_cleared_overlap_is_marked_critical_and_legacy_flag_included(): void
    {
        $issues = BrsSessionSummaryService::buildSourceIssues([
            'source_checks' => [],
            'overlap_warnings' => [
                'overlapping_statements' => [],
                'double_cleared_bank_lines' => [101, 102],
                'double_cleared_erp_entries' => [201],
            ],
        ]);

        $this->assertTrue($issues['has_issues']);
        $this->assertSame(2, $issues['count']);
        $this->assertSame('Legacy run', $issues['items'][0]['chip']);
        $this->assertSame('Double-cleared rows', $issues['items'][1]['chip']);
        $this->assertSame('critical', $issues['items'][1]['severity']);
        $this->assertSame('2 bank · 1 ERP', $issues['items'][1]['metric']);
    }

    #[DataProvider('periodMessageProvider')]
    public function test_all_direct_brs_period_messages_map_to_short_chips(string $message, string $expectedChip): void
    {
        $meta = BrsSessionSummaryService::sourceCheckMeta($message, 1, '250.00');
        $this->assertSame($expectedChip, $meta['chip']);
        $this->assertSame($message, $meta['detail']);
    }

    public static function periodMessageProvider(): array
    {
        return [
            ['ERP export does not establish coverage of the whole selected period.', 'Incomplete ERP period'],
            ['Bank statement does not establish coverage of the whole selected period.', 'Incomplete bank period'],
            ['ERP opening or closing balance is missing; full-book proof cannot be verified.', 'ERP balances missing'],
            ['ERP opening plus movements does not equal its printed closing balance for the selected payment column.', 'ERP balance mismatch'],
            ['A selected bank row has no running balance.', 'Missing running balance'],
            ['Bank opening or cutoff balance is unavailable.', 'Bank balance unavailable'],
            ['One side has no transactions in the selected period.', 'Empty period side'],
            ['Custom future validation note.', 'Source check'],
        ];
    }

    public function test_traditional_sheet_paise_signs_reconcile_exactly_to_erp_closing(): void
    {
        // Real Bridge & Roof Apr 2026 ICICI session numbers (in integer paise):
        $totals = BrsSessionSummaryService::traditionalSheetPaise(
            bankClosingPaise: 146724285087,
            sisoNetPaise: 107318366188,
            openingDiffPaise: 40718174731,
            breaksPaise: 10864478719,
            openErpDrPaise: 33270125803,
            openBankCrPaise: 55000000000,
            openBankDrPaise: 33062478332,
            openErpCrPaise: 55014575171,
            totalAdjNetPaise: 4,
            erpClosingPaise: -12369806847,
        );

        $this->assertSame(-12176734551, $totals['adjusted_bank_balance']);
        $this->assertSame(-12369806847, $totals['computed_book_balance']);
        $this->assertSame(0, $totals['check_diff']);
    }
}
