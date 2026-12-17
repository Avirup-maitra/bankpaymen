<?php

namespace App\Services;

use App\Support\Money;
use Illuminate\Http\UploadedFile;

class BankStatementParser
{
    public function parse(UploadedFile $file, ?string $suppliedAccount = null): array
    {
        $rows = app(ErpWorkbook::class)->rows($file);
        $header = null;
        $columns = [];
        $accounts = [];
        $detectedIfsc = null;
        $aliases = [
            'no' => 'sequence', 'sno' => 'sequence', 'srno' => 'sequence', 'srlno' => 'sequence',
            'transactionid' => 'id', 'tranid' => 'id', 'txnid' => 'id',
            'refnochequeno' => 'ref_col', 'chequeno' => 'ref_col', 'chequenumber' => 'ref_col', 'chqno' => 'ref_col', 'chqrefno' => 'ref_col', 'refno' => 'ref_col', 'referenceno' => 'ref_col', 'utrno' => 'ref_col', 'instno' => 'ref_col', 'instrumentno' => 'ref_col',
            'valuedate' => 'date', 'txndate' => 'fallback_date', 'trandate' => 'fallback_date', 'transactiondate' => 'fallback_date',
            'txnposteddate' => 'posted', 'posteddate' => 'posted', 'postdate' => 'posted',
            'description' => 'narration', 'narration' => 'narration', 'particulars' => 'narration', 'transactionparticulars' => 'narration', 'remarks' => 'narration', 'transactionremarks' => 'narration', 'details' => 'narration',
            'crdr' => 'direction', 'drcr' => 'direction',
            'transactionamountinr' => 'amount', 'transactionamount' => 'amount', 'amountinr' => 'amount', 'amount' => 'amount',
            'debit' => 'debit', 'debitinr' => 'debit', 'debitamount' => 'debit', 'withdrawalamtinr' => 'debit', 'withdrawalamountinr' => 'debit', 'withdrawal' => 'debit',
            'credit' => 'credit', 'creditinr' => 'credit', 'creditamount' => 'credit', 'depositamtinr' => 'credit', 'depositamountinr' => 'credit', 'deposit' => 'credit',
            'availablebalanceinr' => 'balance', 'availablebalance' => 'balance', 'runningbalance' => 'balance', 'balanceinr' => 'balance', 'balance' => 'balance', 'closingbalance' => 'balance', 'closingbal' => 'balance',
        ];
        foreach (array_slice($rows, 0, 50, true) as $index => $row) {
            $cells = array_values(array_map(fn ($v) => trim((string) $v), $row));
            foreach ($cells as $cIdx => $text) {
                if (preg_match('/Transactions List.*?\(INR\)\s*-\s*[\'"_\s\x{00A0}]*([0-9]{5,50})\s*$/iu', $text, $m)
                    || preg_match('/(?:Account(?:\s*(?:Number|No\.?))?|A\/C(?:\s*No\.?)?)\s*[:#-]\s*[\'"_\s\x{00A0}]*([0-9]{5,50})\b/iu', $text, $m)) {
                    $accounts[] = $m[1];
                } elseif (preg_match('/^(?:Account\s*(?:Number|No\.?)|A\/C(?:\s*No\.?)?)\s*[:#-]?$/i', $text)) {
                    for ($next = $cIdx + 1; $next < count($cells) && $next <= $cIdx + 3; $next++) {
                        $cand = ErpWorkbook::cleanAccountPrefix($cells[$next]) ?? '';
                        if ($cand !== '') {
                            if (preg_match('/^([0-9]{5,50})\b/', $cand, $nm)) {
                                $accounts[] = $nm[1];
                            }
                            break;
                        }
                    }
                }
                if (preg_match('/^IFS\s*Code\s*[:#-]\s*([A-Z]{4}0[A-Z0-9]{6})\b/i', $text, $im)) {
                    $detectedIfsc = strtoupper($im[1]);
                } elseif (preg_match('/^IFS\s*Code\s*[:#-]?$/i', $text)) {
                    for ($next = $cIdx + 1; $next < count($cells) && $next <= $cIdx + 3; $next++) {
                        if (preg_match('/^([A-Z]{4}0[A-Z0-9]{6})\b/i', $cells[$next], $im)) {
                            $detectedIfsc = strtoupper($im[1]);
                            break;
                        }
                    }
                }
            }
            $map = [];
            foreach ($row as $column => $cell) {
                $key = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $cell));
                if (isset($aliases[$key])) {
                    $map[$aliases[$key]] = $column;
                }
            }
            if (! isset($map['date']) && isset($map['fallback_date'])) {
                $map['date'] = $map['fallback_date'];
            }
            $hasSingleAmount = count(array_intersect(['date', 'narration', 'direction', 'amount'], array_keys($map))) === 4;
            $hasSplitColumns = count(array_intersect(['date', 'narration', 'debit', 'credit'], array_keys($map))) === 4;
            if ($hasSingleAmount || $hasSplitColumns) {
                $header = $index;
                $columns = $map;
                break;
            }
        }
        if ($header === null) {
            throw new \RuntimeException('Statement header not found. Expected Value Date, Description, Cr/Dr and Transaction Amount(INR) (or Debit and Credit columns). Upload the original detailed statement or the sample CSV format.');
        }
        $accounts = array_values(array_unique($accounts));
        if (count($accounts) > 1) {
            throw new \RuntimeException('Multiple account numbers found. Use one bank account per statement.');
        }
        $account = $accounts[0] ?? $suppliedAccount;
        $account = ErpWorkbook::account($account);
        if ($suppliedAccount && $account !== ErpWorkbook::account($suppliedAccount)) {
            throw new \RuntimeException('Entered account differs from the statement header. Account substitution is not allowed.');
        }
        $lines = [];
        $debits = 0;
        $credits = 0;
        $dupDebits = 0;
        $dupCredits = 0;
        $previousBalance = null;
        $firstOpening = null;
        $balanceErrors = [];
        $balanceDifferences = [];
        $balanceChecks = 0;
        $balanceReviewRows = [];
        $sequenceGaps = [];
        $seenPostings = [];
        $inFileDuplicates = [];
        $monthCounts = [];
        $dupAdjacentRows = [];
        foreach (array_slice($rows, $header + 1, null, true) as $index => $row) {
            if (! array_filter($row, fn ($cell) => trim((string) $cell) !== '')) {
                continue;
            }
            $cell = fn ($key) => isset($columns[$key]) ? ($row[$columns[$key]] ?? null) : null;
            $sourceRow = $index + 1;
            // Skip obvious bank-portal summary/footer/separator rows (never skip rows with a valid transaction date & amount).
            $dateCellStr = trim((string) $cell('date'));
            $narCellStr = trim((string) $cell('narration'));
            $rowJoin = trim(implode(' ', array_map(fn ($v) => trim((string) $v), $row)));
            if (preg_match('/^[-=*_\s]{4,}$/', $rowJoin)
                || ($dateCellStr === '' && preg_match('/^(?:opening\s+balance|closing\s+balance|brought\s+forward|carried\s+forward|grand\s+total|total|statement\s+summary|end\s+of\s+statement|page\s+\d+|generated\s+on|\*+\s*end|\*+\s*this\s+is\s+a\s+computer)/i', ltrim($narCellStr !== '' ? $narCellStr : $rowJoin)))
                || preg_match('/^(?:\*+\s*end\s+of\s+statement|\*+\s*this\s+is\s+a\s+computer|statement\s+summary\b)/i', $rowJoin)) {
                continue;
            }
            try {
                if (isset($columns['direction'], $columns['amount'])) {
                    $rawDir = rtrim(strtoupper(trim((string) $cell('direction'))), '.');
                    $direction = match ($rawDir) {
                        'DR', 'DEBIT', 'DEB' => 'DR',
                        'CR', 'CREDIT', 'CRE' => 'CR',
                        default => $rawDir,
                    };
                    if (! in_array($direction, ['DR', 'CR'], true)) {
                        throw new \RuntimeException('Cr/Dr must be DR or CR. Totals, repeated headers and other layouts must be removed.');
                    }
                    $amount = self::money($cell('amount'));
                } else {
                    $debitRaw = trim((string) $cell('debit'));
                    $creditRaw = trim((string) $cell('credit'));
                    $debit = $debitRaw === '' ? '0.00' : self::money($cell('debit'));
                    $credit = $creditRaw === '' ? '0.00' : self::money($cell('credit'));
                    $debitPaise = self::paise($debit);
                    $creditPaise = self::paise($credit);
                    if ($debitPaise < 0 || $creditPaise < 0) {
                        throw new \RuntimeException('Debit and Credit amounts must not be negative.');
                    }
                    if ($debitPaise > 0 && $creditPaise > 0) {
                        throw new \RuntimeException('Cannot have both Debit and Credit amounts on the same entry.');
                    }
                    if ($debitPaise > 0) {
                        $direction = 'DR';
                        $amount = $debit;
                    } elseif ($creditPaise > 0) {
                        $direction = 'CR';
                        $amount = $credit;
                    } else {
                        throw new \RuntimeException('Transaction amount must be greater than zero.');
                    }
                }
                $date = ErpWorkbook::date($cell('date'));
                if (self::paise($amount) <= 0) {
                    throw new \RuntimeException('Transaction amount must be greater than zero.');
                }
                $balance = trim((string) $cell('balance')) === '' ? null : self::money($cell('balance'));
                $narration = trim((string) $cell('narration'));
                if ($narration === '' || mb_strlen($narration) > 10000 || str_starts_with($narration, '=')) {
                    throw new \RuntimeException('Description is missing, too long, or contains a formula.');
                }
                $rawId = trim((string) $cell('id'));
                if (strlen($rawId) > 100) {
                    throw new \RuntimeException('Transaction ID or posted date is too long.');
                }
                $refCol = preg_replace('/\s+/', ' ', trim((string) $cell('ref_col')));
                $refColClean = preg_match('/^(?:-|0+|NIL|N\/?A|NONE)$/i', $refCol) ? '' : $refCol;
                $id = $rawId !== '' ? $rawId : ($refColClean !== '' ? mb_substr($refColClean, 0, 100) : '');
                $posted = trim((string) $cell('posted'));
                $sequence = trim((string) $cell('sequence'));
                if (strlen($sequence) > 50) {
                    throw new \RuntimeException('Statement sequence is too long.');
                }
                if (strlen($id) > 100 || strlen($posted) > 100) {
                    throw new \RuntimeException('Transaction ID or posted date is too long.');
                }
                $refs = StatementReferences::extract($narration.($refColClean !== '' ? ' '.$refColClean : ''));
                if ($refColClean !== '' && preg_match('/^[0-9]{5,12}$/D', $refColClean)) {
                    $hasCheck = false;
                    foreach ($refs as $r) {
                        if ($r['type'] === 'CHECK' && $r['value'] === $refColClean) {
                            $hasCheck = true;
                            break;
                        }
                    }
                    if (! $hasCheck) {
                        $refs[] = ['type' => 'CHECK', 'value' => $refColClean];
                    }
                }
                if ($direction === 'DR') {
                    $debits += self::paise($amount);
                } else {
                    $credits += self::paise($amount);
                }
                $isInFileDuplicate = false;
                if ($id !== '' && $balance !== null) {
                    $postingKey = $id.'|'.$date.'|'.preg_replace('/\s+/', ' ', $posted).'|'.preg_replace('/\s+/', ' ', $narration).'|'.$direction.'|'.$amount.'|'.$balance;
                    if (isset($seenPostings[$postingKey])) {
                        $isInFileDuplicate = true;
                        $inFileDuplicates[] = [
                            'row' => $sourceRow,
                            'duplicate_of_row' => $seenPostings[$postingKey],
                            'statement_transaction_id' => $id,
                            'direction' => $direction,
                            'amount' => $amount,
                        ];
                        if ($direction === 'DR') {
                            $dupDebits += self::paise($amount);
                        } else {
                            $dupCredits += self::paise($amount);
                        }
                        $dupAdjacentRows[$seenPostings[$postingKey]] = true;
                        $dupAdjacentRows[$sourceRow] = true;
                        $dupAdjacentRows[$sourceRow + 1] = true;
                    } else {
                        $seenPostings[$postingKey] = $sourceRow;
                    }
                }
                if (! $isInFileDuplicate) {
                    $ym = substr($date, 0, 7);
                    $monthCounts[$ym] = ($monthCounts[$ym] ?? 0) + 1;
                }
                $lines[] = ['source_sequence' => $sequence === '' ? null : $sequence, 'source_row' => $sourceRow, 'statement_transaction_id' => $id ?: null, 'value_date' => $date, 'posted_at_text' => $posted ?: null,
                    'narration' => $narration, 'direction' => $direction, 'amount' => $amount, 'balance' => $balance, 'references' => $refs,
                    'status' => StatementReferences::category($narration, $direction, $refs)];
                if (count($lines) > 10000) {
                    throw new \RuntimeException('Limit: 10,000 statement entries per file.');
                }
            } catch (\Throwable $e) {
                throw new \RuntimeException('Row '.$sourceRow.': '.$e->getMessage(), 0, $e);
            }
        }
        if (! $lines) {
            throw new \RuntimeException('The statement contains no transactions.');
        }

        // Verify running balances and sequence gaps in canonical chronological order without rewriting source_row.
        $dupRowSet = array_fill_keys(array_column($inFileDuplicates, 'row'), true);
        $orderedResult = BankStatementOrder::orderRows($lines, $dupRowSet);
        $orderBasis = $orderedResult['basis'];
        $orderedLines = $orderedResult['rows'];
        $previousBalance = null;
        $previousOrdered = null;
        $closingBalance = null;
        foreach ($orderedLines as $entry) {
            if ($orderBasis !== 'source_row' && isset($dupRowSet[$entry['source_row']])) {
                continue;
            }
            $rowNo = $entry['source_row'];
            $entryDate = $entry['value_date'];
            $entrySeq = (string) ($entry['source_sequence'] ?? '');
            $change = self::paise($entry['amount']) * ($entry['direction'] === 'CR' ? 1 : -1);
            if ($entry['balance'] !== null) {
                $current = self::paise($entry['balance']);
                if ($previousBalance !== null) {
                    $balanceChecks++;
                    $balanceDiffPaise = $current - $previousBalance - $change;
                    if ($balanceDiffPaise !== 0) {
                        $balanceErrors[] = $rowNo;
                        $isDisplayRounding = abs($balanceDiffPaise) <= 10 && max(abs($previousBalance), abs($current)) >= 1000000000;
                        if (! $isDisplayRounding) {
                            $balanceReviewRows[] = $rowNo;
                            if ($previousOrdered !== null) {
                                $balanceReviewRows[] = $previousOrdered['source_row'];
                            }
                        }
                        $balanceDifferences[] = ['row' => $rowNo, 'expected' => self::decimal($previousBalance + $change), 'actual' => self::decimal($current), 'difference' => self::decimal($balanceDiffPaise)];
                    }
                }
                if ($previousOrdered === null) {
                    $firstOpening = self::decimal($current - $change);
                }
                $previousBalance = $current;
            } else {
                $previousBalance = null;
            }
            if ($previousOrdered !== null && ctype_digit($entrySeq) && strlen($entrySeq) <= 9) {
                $prevSeq = (string) ($previousOrdered['source_sequence'] ?? '');
                if ($previousOrdered['value_date'] === $entryDate && ctype_digit($prevSeq) && strlen($prevSeq) <= 9 && (int) $entrySeq > (int) $prevSeq + 1) {
                    $sequenceGaps[] = ['row' => $rowNo, 'from' => $prevSeq, 'to' => $entrySeq];
                }
            }
            $closingBalance = $entry['balance'];
            $previousOrdered = $entry;
        }

        $dates = array_column($lines, 'value_date');
        arsort($monthCounts);
        $dominantMonth = array_key_first($monthCounts);
        $spilloverDates = [];
        if ($dominantMonth && count($monthCounts) > 1) {
            foreach ($dates as $d) {
                if (substr($d, 0, 7) !== $dominantMonth) {
                    $spilloverDates[$d] = ($spilloverDates[$d] ?? 0) + 1;
                }
            }
        }
        $unexplainedBalanceBreaks = array_values(array_filter(
            $balanceErrors,
            fn (int $row) => ! isset($dupAdjacentRows[$row])
        ));

        return ['account_number' => $account, 'date_from' => min($dates), 'date_to' => max($dates), 'row_count' => count($lines),
            'debit_total' => self::decimal($debits), 'credit_total' => self::decimal($credits), 'lines' => $lines,
            'controls' => ['account_source' => $accounts ? 'statement_header' : 'user_entered', 'balance_checks' => $balanceChecks,
                'balance_break_rows' => $balanceErrors, 'unexplained_balance_break_rows' => $unexplainedBalanceBreaks,
                'balance_differences' => $balanceDifferences, 'derived_opening_balance' => $firstOpening, 'closing_balance' => $closingBalance,
                'balance_review_rows' => array_values(array_unique($balanceReviewRows)), 'sequence_gaps' => $sequenceGaps,
                'in_file_duplicate_rows' => $inFileDuplicates, 'in_file_duplicate_debit' => self::decimal($dupDebits), 'in_file_duplicate_credit' => self::decimal($dupCredits),
                'unique_debit_total' => self::decimal($debits - $dupDebits), 'unique_credit_total' => self::decimal($credits - $dupCredits),
                'dominant_month' => $dominantMonth, 'spillover_dates' => $spilloverDates, 'detected_ifsc' => $detectedIfsc,
                'detected_bank_type' => $detectedIfsc && str_starts_with($detectedIfsc, 'SBIN') ? 'SBI' : ($detectedIfsc && str_starts_with($detectedIfsc, 'ICIC') ? 'ICICI' : null),
                'order_basis' => $orderBasis,
                'parser_version' => 3]];
    }

    public static function money($value): string
    {
        // Excel numeric cells carry binary floating-point residue; round to currency precision only for numeric cells.
        if (is_float($value) || is_int($value)) {
            if (! is_finite((float) $value) || abs($value) > 999999999999.99 || abs($value * 100 - round($value * 100)) > 0.001) {
                throw new \RuntimeException('Invalid amount or more than two decimal places.');
            }
            $value = number_format($value, 2, '.', '');
        }
        $parsed = Money::parse($value);
        if ($parsed === null) {
            throw new \RuntimeException('Invalid currency value. Use up to 12 whole digits and two decimals.');
        }

        return $parsed;
    }

    public static function paise(string $value): int
    {
        $parsed = Money::parse($value);
        if ($parsed === null || strlen(ltrim(explode('.', $parsed)[0], '-')) > 12) {
            throw new \InvalidArgumentException('Invalid monetary value; exact paise cannot be established.');
        }

        return (int) str_replace('.', '', $parsed);
    }

    public static function decimal(int $paise): string
    {
        return ($paise < 0 ? '-' : '').intdiv(abs($paise), 100).'.'.str_pad((string) (abs($paise) % 100), 2, '0', STR_PAD_LEFT);
    }
}
