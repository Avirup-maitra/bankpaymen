<?php

namespace App\Services;

use App\Models\BankStatement;
use App\Models\ErpCashBook;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** All balances use bank-positive signs and integer paise; source rows are never rewritten. */
class DirectBrsPeriod
{
    public function prepare(ErpCashBook $book, BankStatement $statement, Collection $erp, Collection $bank, ?string $from, ?string $to): array
    {
        $dominantMonth = $statement->controls['dominant_month'] ?? null;
        if ($from === null && is_string($dominantMonth) && preg_match('/^\d{4}-\d{2}$/D', $dominantMonth)) {
            $monthStart = $dominantMonth.'-01';
            $monthEnd = CarbonImmutable::parse($monthStart)->endOfMonth()->toDateString();
            $start = max($statement->date_from->toDateString(), $monthStart);
            $end = $to ?? min($statement->date_to->toDateString(), $monthEnd);
        } else {
            $start = $from ?? $statement->date_from->toDateString();
            // Monthly default deliberately excludes a following month's spillover; users can select a longer period.
            $end = $to ?? min($statement->date_to->toDateString(), CarbonImmutable::parse($start)->endOfMonth()->toDateString());
        }
        foreach ([$start, $end] as $date) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) || ! $parsed || $parsed->format('Y-m-d') !== $date) {
                throw ValidationException::withMessages(['period_from' => 'Use valid YYYY-MM-DD reconciliation dates.']);
            }
        }
        if ($start > $end) {
            throw ValidationException::withMessages(['period_to' => 'The reconciliation end must be on or after its start.']);
        }
        $bookStart = $book->controls['declared_from'] ?? $book->date_from->toDateString();
        $bookEnd = $book->controls['declared_to'] ?? $book->date_to->toDateString();
        if ($end < $bookStart || $start > $bookEnd || $end < $statement->date_from->toDateString() || $start > $statement->date_to->toDateString()) {
            throw ValidationException::withMessages(['period_from' => 'Select a period overlapping both the ERP book and bank statement.']);
        }
        $checks = [];
        if ($start < $bookStart || $end > $bookEnd) {
            $checks[] = 'ERP export does not establish coverage of the whole selected period.';
        }
        if ($start < $statement->date_from->toDateString() || $end > $statement->date_to->toDateString()) {
            $checks[] = 'Bank statement does not establish coverage of the whole selected period.';
        }
        $erpOpening = $book->opening_balance === null ? null : BankStatementParser::paise($book->opening_balance);
        $erpClosing = $erpOpening;
        $fullClosing = $erpOpening;
        $erpIds = [];
        foreach ($erp as $entry) {
            $date = $entry->entry_date->toDateString();
            $movement = BankStatementParser::paise($entry->amount) * ($entry->bank_direction === 'CR' ? 1 : -1);
            if ($fullClosing !== null) {
                $fullClosing += $movement;
                if ($date < $start) {
                    $erpOpening += $movement;
                }
                if ($date <= $end) {
                    $erpClosing += $movement;
                }
            }
            if ($date >= $start && $date <= $end) {
                $erpIds[$entry->id] = true;
            }
        }
        $erpControl = $fullClosing !== null && $book->closing_balance !== null
            ? BankStatementParser::decimal($fullClosing - BankStatementParser::paise($book->closing_balance)) : null;
        if ($erpControl !== '0.00') {
            $checks[] = $erpControl === null ? 'ERP opening or closing balance is missing; full-book proof cannot be verified.'
                : 'ERP opening plus movements does not equal its printed closing balance for the selected payment column.';
        }

        $duplicates = array_fill_keys(array_column($statement->controls['in_file_duplicate_rows'] ?? [], 'row'), true);
        $seen = [];
        // Identify exact in-file repeats in original source_row order before canonical chronological ordering.
        foreach ($bank as $line) {
            // A repeat in another uploaded file is still part of THIS statement's accounting universe.
            if ($line->statement_transaction_id && $line->balance !== null && isset($seen[$line->identity_hash])) {
                $duplicates[$line->source_row] = true;
            }
            $seen[$line->identity_hash] = true;
        }
        $orderedBank = BankStatementOrder::orderLines($bank, $duplicates);
        $bankOrderBasis = $orderedBank['basis'];
        $bankIds = [];
        $bankOpening = null;
        $bankClosing = null;
        $previousBalance = null;
        $previousDate = null;
        $breaks = [];
        $reviewRows = [];
        $previousRow = null;
        foreach ($orderedBank['lines'] as $line) {
            if (isset($duplicates[$line->source_row])) {
                continue;
            }
            $date = $line->value_date->toDateString();
            $movement = BankStatementParser::paise($line->amount) * ($line->direction === 'CR' ? 1 : -1);
            $balance = $line->balance === null ? null : BankStatementParser::paise($line->balance);
            if ($date <= $end && $previousDate !== null && $date < $previousDate) {
                $checks[] = 'Bank value dates are out of source order; verify the cutoff balance against the bank.';
            }
            if ($date >= $start && $date <= $end) {
                $bankIds[$line->id] = true;
                if (count($bankIds) === 1) {
                    // A cutoff-row break belongs in breaks_total, not also in the opening balance.
                    $bankOpening = $previousBalance ?? ($balance === null ? null : $balance - $movement);
                }
                $bankClosing = $balance;
                if ($balance === null) {
                    $checks[] = 'A selected bank row has no running balance.';
                }
            }
            if ($previousBalance !== null && $balance !== null && $date <= $end && $date >= $start && $balance !== $previousBalance + $movement) {
                $diffPaise = $balance - $previousBalance - $movement;
                $breaks[] = ['row' => $line->source_row, 'difference' => BankStatementParser::decimal($diffPaise)];
                // Preserve exact accounting diff in $breaks for proof_difference, but ignore <= Rs 0.10 IEEE-754 print truncation on balances >= Rs 1 Cr.
                $isFloatTruncation = abs($diffPaise) <= 10 && max(abs($balance), abs($previousBalance)) >= 1000000000;
                if (! $isFloatTruncation) {
                    $reviewRows[$line->source_row] = true;
                    if ($previousRow !== null) {
                        $reviewRows[$previousRow] = true;
                    }
                }
            }
            $previousBalance = $balance;
            $previousDate = $date;
            $previousRow = $line->source_row;
        }
        if ($breaks) {
            $checks[] = 'Bank running balances contain unexplained differences after exact in-file duplicates are removed.';
        }
        if ($bankOpening === null || $bankClosing === null) {
            $checks[] = 'Bank opening or cutoff balance is unavailable.';
        }
        if (! $erpIds || ! $bankIds) {
            $checks[] = 'One side has no transactions in the selected period.';
        }
        $decimal = fn ($v) => $v === null ? null : BankStatementParser::decimal($v);

        return ['from' => $start, 'to' => $end, 'erp_ids' => $erpIds, 'bank_ids' => $bankIds, 'duplicate_rows' => $duplicates,
            'review_rows' => $reviewRows, 'checks' => array_values(array_unique($checks)), 'balance_breaks' => $breaks,
            'bank_order_basis' => $bankOrderBasis,
            'erp_opening' => $decimal($erpOpening), 'erp_closing' => $decimal($erpClosing), 'erp_source_difference' => $erpControl,
            'bank_opening' => $decimal($bankOpening), 'bank_closing' => $decimal($bankClosing),
            'opening_difference' => $erpOpening !== null && $bankOpening !== null ? $decimal($bankOpening - $erpOpening) : null];
    }
}
