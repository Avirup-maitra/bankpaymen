<?php

namespace Tests\Unit;

use App\Services\BankStatementOrder;
use PHPUnit\Framework\TestCase;

class BankStatementOrderTest extends TestCase
{
    private function row(int $sourceRow, string $date, string $dir, string $amount, string $balance, ?string $seq = null, ?string $posted = null): array
    {
        return [
            'source_row' => $sourceRow,
            'source_sequence' => $seq,
            'value_date' => $date,
            'posted_at_text' => $posted,
            'direction' => $dir,
            'amount' => $amount,
            'balance' => $balance,
        ];
    }

    public function test_already_ordered_statement_keeps_source_order(): void
    {
        $rows = [
            $this->row(1, '2026-04-01', 'DR', '100.00', '900.00', '1', '01/04/2026 09:00:00 AM'),
            $this->row(2, '2026-04-02', 'CR', '50.00', '950.00', '2', '02/04/2026 10:00:00 AM'),
        ];

        $result = BankStatementOrder::orderRows($rows);
        $this->assertSame('source_row', $result['basis']);
        $this->assertSame([1, 2], array_column($result['rows'], 'source_row'));
    }

    public function test_scrambled_icici_sequence_restores_exact_unbroken_chain_without_rewriting_source_row(): void
    {
        // Mirrors real ICICI Session #2 where rows 5..7 (20 Apr, seq 3..5) sat above row 14 (01 Apr, seq 1)
        // and interleaved with row 464 (seq 2) and row 465 (seq 4): naive value_date sort would break balances.
        $rows = [
            $this->row(5, '2026-04-20', 'DR', '200.00', '700.00', '3', '20/04/2026 04:42:55 PM'),
            $this->row(6, '2026-04-20', 'DR', '100.00', '550.00', '5', '20/04/2026 05:10:21 PM'),
            $this->row(14, '2026-04-01', 'DR', '100.00', '900.00', '1', '01/04/2026 06:00:45 AM'),
            $this->row(464, '2026-04-20', 'CR', '0.00', '900.00', '2', '20/04/2026 04:17:08 PM'),
            $this->row(465, '2026-04-20', 'DR', '50.00', '650.00', '4', '20/04/2026 05:10:20 PM'),
        ];

        $result = BankStatementOrder::orderRows($rows);
        $this->assertSame('source_sequence', $result['basis']);
        $this->assertSame([14, 464, 5, 465, 6], array_column($result['rows'], 'source_row'));
    }

    public function test_posted_timestamp_restores_order_when_sequence_is_missing(): void
    {
        $rows = [
            $this->row(1, '2026-04-20', 'DR', '200.00', '700.00', null, '20/04/2026 04:42:55 PM'),
            $this->row(2, '2026-04-01', 'DR', '100.00', '900.00', null, '01/04/2026 06:00:45 AM'),
        ];

        $result = BankStatementOrder::orderRows($rows);
        $this->assertSame('posted_timestamp', $result['basis']);
        $this->assertSame([2, 1], array_column($result['rows'], 'source_row'));
    }

    public function test_reverse_chronological_export_uses_reversed_source_order(): void
    {
        $rows = [
            $this->row(1, '2026-04-02', 'CR', '50.00', '950.00'),
            $this->row(2, '2026-04-02', 'DR', '20.00', '900.00'),
            $this->row(3, '2026-04-01', 'DR', '80.00', '920.00'),
        ];

        $result = BankStatementOrder::orderRows($rows);
        $this->assertSame('reversed_source', $result['basis']);
        $this->assertSame([3, 2, 1], array_column($result['rows'], 'source_row'));
    }

    public function test_simple_out_of_order_dates_fall_back_to_value_date_when_unbroken(): void
    {
        $rows = [
            $this->row(1, '2026-04-02', 'CR', '50.00', '950.00'),
            $this->row(2, '2026-04-01', 'DR', '100.00', '900.00'),
            $this->row(3, '2026-04-03', 'DR', '10.00', '940.00'),
        ];

        $result = BankStatementOrder::orderRows($rows);
        $this->assertSame('value_date', $result['basis']);
        $this->assertSame([2, 1, 3], array_column($result['rows'], 'source_row'));
    }

    public function test_corrupted_file_never_hides_breaks_or_increases_breaks(): void
    {
        $rows = [
            $this->row(1, '2026-04-20', 'DR', '150.00', '700.00'),
            $this->row(2, '2026-04-01', 'DR', '100.00', '900.00'),
            $this->row(3, '2026-04-20', 'DR', '50.00', '500.00'),
        ];

        $result = BankStatementOrder::orderRows($rows);
        $this->assertSame('source_row', $result['basis']);
        $this->assertSame([1, 2, 3], array_column($result['rows'], 'source_row'));
    }

    public function test_backdated_value_date_with_unbroken_running_balance_is_not_reordered(): void
    {
        $rows = [
            $this->row(1, '2026-04-05', 'DR', '100.00', '900.00'),
            $this->row(2, '2026-04-02', 'CR', '50.00', '950.00'),
            $this->row(3, '2026-04-06', 'DR', '20.00', '930.00'),
        ];

        $result = BankStatementOrder::orderRows($rows);
        $this->assertSame('source_row', $result['basis']);
        $this->assertSame([1, 2, 3], array_column($result['rows'], 'source_row'));
    }

    public function test_in_file_duplicates_are_excluded_from_scoring_and_appended_safely(): void
    {
        $rows = [
            $this->row(1, '2026-04-02', 'DR', '200.00', '700.00', '2'),
            $this->row(2, '2026-04-02', 'DR', '200.00', '700.00', '2'),
            $this->row(3, '2026-04-01', 'DR', '100.00', '900.00', '1'),
        ];

        $result = BankStatementOrder::orderRows($rows, [2 => true]);
        $this->assertSame('source_sequence', $result['basis']);
        $this->assertSame([3, 1, 2], array_column($result['rows'], 'source_row'));
    }
}
