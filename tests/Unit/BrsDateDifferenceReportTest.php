<?php

namespace Tests\Unit;

use App\Services\BrsDateDifferenceReportService;
use PHPUnit\Framework\TestCase;

class BrsDateDifferenceReportTest extends TestCase
{
    public function test_compute_lag_returns_null_when_dates_match(): void
    {
        $this->assertNull(BrsDateDifferenceReportService::computeLag(['2026-11-04'], ['2026-11-04']));
        $this->assertNull(BrsDateDifferenceReportService::computeLag(['2026-11-04', '2026-11-05'], ['2026-11-05', '2026-11-04']));
        $this->assertNull(BrsDateDifferenceReportService::computeLag([], ['2026-11-04']));
    }

    public function test_compute_lag_classifies_bank_later_earlier_and_mixed_ranges(): void
    {
        $later = BrsDateDifferenceReportService::computeLag(['2026-11-04'], ['2026-11-07']);
        $this->assertNotNull($later);
        $this->assertSame('bank_later', $later['lag_kind']);
        $this->assertSame(3, $later['min_lag']);
        $this->assertSame(3, $later['max_lag']);
        $this->assertSame(3, $later['max_abs_lag']);
        $this->assertSame('+3d', $later['short_lag']);
        $this->assertSame('+3 days (Bank later)', $later['lag_label']);

        $earlier = BrsDateDifferenceReportService::computeLag(['2026-11-03'], ['2026-11-02']);
        $this->assertNotNull($earlier);
        $this->assertSame('bank_earlier', $earlier['lag_kind']);
        $this->assertSame(-1, $earlier['min_lag']);
        $this->assertSame(1, $earlier['max_abs_lag']);
        $this->assertSame('-1 day (Bank earlier)', $earlier['lag_label']);

        $mixed = BrsDateDifferenceReportService::computeLag(['2026-11-03', '2026-11-06'], ['2026-11-05']);
        $this->assertNotNull($mixed);
        $this->assertSame('mixed', $mixed['lag_kind']);
        $this->assertSame(-1, $mixed['min_lag']);
        $this->assertSame(2, $mixed['max_lag']);
        $this->assertSame(2, $mixed['max_abs_lag']);
        $this->assertSame('-1d to +2d (Mixed dates)', $mixed['lag_label']);
    }

    public function test_describe_reason_clarifies_exact_ref_match_and_manual_notes(): void
    {
        $cheque = BrsDateDifferenceReportService::describeReason('exact_ref_amount_date', ['explanation' => 'Exact reference, direction, amount and date match.'], 3, '+3d', '936594');
        $this->assertStringContainsString('936594', $cheque);
        $this->assertStringContainsString('3-day clearing window', $cheque);
        $this->assertStringContainsString('+3d', $cheque);
        $this->assertStringNotContainsString('and date match.', $cheque);

        $manual = BrsDateDifferenceReportService::describeReason('manual_side_by_side', [], 3, '+1d', '', 'Admin', 'Verified UTR on bank portal');
        $this->assertSame('Manually paired side-by-side by Admin: Verified UTR on bank portal', $manual);

        $icici = BrsDateDifferenceReportService::describeReason('icici_stamp_service', ['explanation' => 'Icici stamp service'], 3, '+1d');
        $this->assertSame('ICICI stamp service.', $icici);
    }
}
