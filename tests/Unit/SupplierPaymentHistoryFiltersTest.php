<?php

namespace Tests\Unit;

use App\Services\SupplierPaymentHistory;
use Illuminate\Http\Request;
use Tests\TestCase;

class SupplierPaymentHistoryFiltersTest extends TestCase
{
    public function test_financial_year_for_date_maps_indian_apr_to_mar_boundaries(): void
    {
        $beforeBoundary = SupplierPaymentHistory::financialYearForDate('2025-03-31');
        $atBoundary = SupplierPaymentHistory::financialYearForDate('2025-04-01');

        $this->assertSame('2024-25', $beforeBoundary['code']);
        $this->assertSame('2024-04-01', $beforeBoundary['from']);
        $this->assertSame('2025-03-31', $beforeBoundary['to']);

        $this->assertSame('2025-26', $atBoundary['code']);
        $this->assertSame('2025-04-01', $atBoundary['from']);
        $this->assertSame('2026-03-31', $atBoundary['to']);
    }

    public function test_filters_expand_selected_financial_year_into_date_range(): void
    {
        $request = Request::create('/transactions/supplier-history', 'GET', [
            'fy' => '2024-25',
        ]);

        $filters = SupplierPaymentHistory::filters($request);

        $this->assertSame('2024-25', $filters['fy']);
        $this->assertSame('2024-04-01', $filters['date_from']);
        $this->assertSame('2025-03-31', $filters['date_to']);
    }

    public function test_filters_clear_fy_when_custom_dates_do_not_match_full_fy(): void
    {
        $request = Request::create('/transactions/supplier-history', 'GET', [
            'fy' => '2024-25',
            'date_from' => '2024-05-01',
            'date_to' => '2024-12-31',
        ]);

        $filters = SupplierPaymentHistory::filters($request);

        $this->assertSame('', $filters['fy']);
        $this->assertSame('2024-05-01', $filters['date_from']);
        $this->assertSame('2024-12-31', $filters['date_to']);
    }
}
