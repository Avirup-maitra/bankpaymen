<?php

namespace Tests\Unit;

use App\Support\Money;
use PHPUnit\Framework\TestCase;

class MoneyFormatTest extends TestCase
{
    public function test_oracle_sub_rupee_values_keep_exact_paise_without_accepting_extra_precision(): void
    {
        $this->assertSame('0.04', Money::parse('.04'));
        $this->assertSame('0.40', Money::parse('.4'));
        $this->assertSame('-0.04', Money::parse('-.04'));
        $this->assertNull(Money::parse('.004'));
        $this->assertNull(Money::parse('.'));
        $this->assertNull(Money::parse('4e-2'));
    }

    public function test_currency_format_preserves_large_decimal_totals_and_sign(): void
    {
        $this->assertSame('9,99,99,99,99,99,99,999.99', Money::format('9999999999999999.99'));
        $this->assertSame('-9,99,99,99,99,99,99,999.99', Money::format('-9999999999999999.99'));
        $this->assertSame('17,17,07,21,931.96', Money::format('17170721931.96'));
        $this->assertSame('1,250.00', Money::format('1250'));
        $this->assertSame('0.50', Money::format('0.5'));
        $this->assertSame('0.00', Money::format('-0.00'));
        $this->assertSame('12.35', Money::format(12.345));
    }
}
