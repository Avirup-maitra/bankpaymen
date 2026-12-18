<?php

namespace Tests\Unit;

use App\Models\BankAccountMapping;
use PHPUnit\Framework\TestCase;

class BankAccountMappingTest extends TestCase
{
    public function test_normalize_ledger_key_handles_spacing_around_punctuation_without_merging_distinct_banks(): void
    {
        $expected = '88887-SBI,NAVI MUMBAI';
        $this->assertSame($expected, BankAccountMapping::normalizeLedgerKey('88887- SBI, NAVI MUMBAI'));
        $this->assertSame($expected, BankAccountMapping::normalizeLedgerKey('88887 - SBI, NAVI MUMBAI'));
        $this->assertSame($expected, BankAccountMapping::normalizeLedgerKey('  88887-sbi ,  navi   mumbai  '));
        $this->assertSame('SBI,MAIN-104', BankAccountMapping::normalizeLedgerKey('SBI, MAIN-104'));
        $this->assertSame('ICICI BANK (CC A/C)-104', BankAccountMapping::normalizeLedgerKey('ICICI BANK (CC A / C) - 104'));

        // Distinct banks/branches must NEVER collide
        $this->assertNotSame(
            BankAccountMapping::normalizeLedgerKey('88887- SBI, NAVI MUMBAI'),
            BankAccountMapping::normalizeLedgerKey('88887- SBI, KOLKATA')
        );
        $this->assertNotSame(
            BankAccountMapping::normalizeLedgerKey('ICICI BANK (CC A/C)-104'),
            BankAccountMapping::normalizeLedgerKey('ICICI BANK (CC A/C)-105')
        );
    }
}
