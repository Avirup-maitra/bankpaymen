<?php

namespace App\Modules\DevInvoiceWorkflow\Tests;

use App\Modules\DevInvoiceWorkflow\Ledger;
use PHPUnit\Framework\TestCase;

final class CanonicalTest extends TestCase
{
    public function test_object_key_order_is_stable_and_line_order_is_bound(): void
    {
        $a = ['header' => ['amount' => '12.00', 'vendor' => 'A'], 'lines' => [2, 1]];
        $b = ['lines' => [2, 1], 'header' => ['vendor' => 'A', 'amount' => '12.00']];
        self::assertSame(Ledger::json($a), Ledger::json($b));
        $b['lines'] = [1, 2];
        self::assertNotSame(Ledger::json($a), Ledger::json($b));
    }
}
