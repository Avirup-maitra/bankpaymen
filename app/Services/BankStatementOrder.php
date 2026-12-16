<?php

namespace App\Services;

use App\Models\BankStatementLine;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Restores the bank's true chronological sequence without rewriting source_row, dates, amounts, or balances.
 * Never sorts blindly by value_date when doing so would introduce running-balance breaks.
 */
class BankStatementOrder
{
    /**
     * @param  array<int, bool>  $duplicateRows  source_row => true
     * @return array{lines: Collection, basis: string}
     */
    public static function orderLines(Collection $lines, array $duplicateRows = []): array
    {
        $items = [];
        foreach ($lines as $idx => $line) {
            $row = (int) $line->source_row;
            if (isset($duplicateRows[$row])) {
                continue;
            }
            $items[] = [
                'idx' => $idx,
                'row' => $row,
                'date' => $line->value_date instanceof \DateTimeInterface
                    ? $line->value_date->format('Y-m-d')
                    : (string) $line->value_date,
                'seq' => $line->source_sequence !== null ? trim((string) $line->source_sequence) : '',
                'posted' => $line->posted_at_text !== null ? trim((string) $line->posted_at_text) : '',
                'direction' => (string) $line->direction,
                'amount' => (string) $line->amount,
                'balance' => $line->balance === null ? null : (string) $line->balance,
            ];
        }

        $result = self::chooseOrder($items);
        if ($result['basis'] === 'source_row') {
            return ['lines' => $lines->values(), 'basis' => 'source_row'];
        }

        $values = $lines->values()->all();
        $orderedActive = [];
        $usedIdx = [];
        foreach ($result['indices'] as $idx) {
            $orderedActive[] = $values[$idx];
            $usedIdx[$idx] = true;
        }
        // Append excluded duplicates at the end so downstream callers skipping duplicate_rows remain exact.
        foreach ($values as $idx => $line) {
            if (! isset($usedIdx[$idx])) {
                $orderedActive[] = $line;
            }
        }

        return ['lines' => collect($orderedActive), 'basis' => $result['basis']];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows  Zero-indexed parsed statement row arrays.
     * @param  array<int, bool>  $duplicateRows  source_row => true
     * @return array{rows: array<int, array<string, mixed>>, basis: string}
     */
    public static function orderRows(array $rows, array $duplicateRows = []): array
    {
        $values = array_values($rows);
        $items = [];
        foreach ($values as $idx => $row) {
            $sourceRow = (int) $row['source_row'];
            if (isset($duplicateRows[$sourceRow])) {
                continue;
            }
            $items[] = [
                'idx' => $idx,
                'row' => $sourceRow,
                'date' => (string) $row['value_date'],
                'seq' => isset($row['source_sequence']) ? trim((string) $row['source_sequence']) : '',
                'posted' => isset($row['posted_at_text']) ? trim((string) $row['posted_at_text']) : '',
                'direction' => (string) $row['direction'],
                'amount' => (string) $row['amount'],
                'balance' => $row['balance'] === null ? null : (string) $row['balance'],
            ];
        }

        $result = self::chooseOrder($items);
        if ($result['basis'] === 'source_row') {
            return ['rows' => $values, 'basis' => 'source_row'];
        }

        $ordered = [];
        $usedIdx = [];
        foreach ($result['indices'] as $idx) {
            $ordered[] = $values[$idx];
            $usedIdx[$idx] = true;
        }
        foreach ($values as $idx => $row) {
            if (! isset($usedIdx[$idx])) {
                $ordered[] = $row;
            }
        }

        return ['rows' => $ordered, 'basis' => $result['basis']];
    }

    /**
     * @param  array<int, array{idx: int, row: int, date: string, seq: string, posted: string, direction: string, amount: string, balance: ?string}>  $items
     * @return array{indices: list<int>, basis: string}
     */
    private static function chooseOrder(array $items): array
    {
        $rawIndices = array_column($items, 'idx');
        if (count($items) <= 1) {
            return ['indices' => $rawIndices, 'basis' => 'source_row'];
        }

        $rawScore = self::score($items);
        if ($rawScore['breaks'] === 0 && $rawScore['inversions'] === 0) {
            return ['indices' => $rawIndices, 'basis' => 'source_row'];
        }

        $bestBasis = 'source_row';
        $bestItems = $items;
        $bestScore = $rawScore;

        $consider = function (string $basis, array $candidate, bool $allowEqualBreaks) use (&$bestBasis, &$bestItems, &$bestScore, $rawScore): void {
            $score = self::score($candidate);
            if ($score['breaks'] > $rawScore['breaks']) {
                return;
            }
            if ($score['breaks'] < $bestScore['breaks']) {
                $bestBasis = $basis;
                $bestItems = $candidate;
                $bestScore = $score;

                return;
            }
            if ($score['breaks'] === $bestScore['breaks'] && $score['inversions'] < $bestScore['inversions']) {
                if ($allowEqualBreaks || $score['breaks'] === 0) {
                    $bestBasis = $basis;
                    $bestItems = $candidate;
                    $bestScore = $score;
                }
            }
        };

        // 1. Unique numeric bank-issued sequence number (exact intraday order).
        $seqMap = [];
        $allNumericSeq = true;
        foreach ($items as $item) {
            if (! ctype_digit($item['seq']) || strlen($item['seq']) > 9) {
                $allNumericSeq = false;
                break;
            }
            $seqInt = (int) $item['seq'];
            if (isset($seqMap[$seqInt])) {
                $allNumericSeq = false;
                break;
            }
            $seqMap[$seqInt] = true;
        }
        if ($allNumericSeq) {
            $bySeq = $items;
            usort($bySeq, fn (array $a, array $b) => ((int) $a['seq'] <=> (int) $b['seq']) ?: ($a['row'] <=> $b['row']));
            $consider('source_sequence', $bySeq, true);
        }

        // 2. Complete posted timestamp (handles scrambled exports without unique sequence numbers).
        $timestamps = [];
        $allTimestamps = true;
        foreach ($items as $item) {
            $ts = self::parseTimestamp($item['posted']);
            if ($ts === null) {
                $allTimestamps = false;
                break;
            }
            $timestamps[$item['idx']] = $ts;
        }
        if ($allTimestamps) {
            $byPosted = $items;
            usort($byPosted, function (array $a, array $b) use ($timestamps) {
                $cmp = $timestamps[$a['idx']] <=> $timestamps[$b['idx']];
                if ($cmp !== 0) {
                    return $cmp;
                }
                if (ctype_digit($a['seq']) && strlen($a['seq']) <= 9 && ctype_digit($b['seq']) && strlen($b['seq']) <= 9) {
                    $seqCmp = (int) $a['seq'] <=> (int) $b['seq'];
                    if ($seqCmp !== 0) {
                        return $seqCmp;
                    }
                }

                return $a['row'] <=> $b['row'];
            });
            $consider('posted_timestamp', $byPosted, true);
        }

        // 3. Exact reverse of source order (handles newest-first portal exports).
        $consider('reversed_source', array_reverse($items), true);

        // 4. Stable value_date ascending (accepted only if it reduces breaks or reaches zero breaks).
        $byDate = $items;
        usort($byDate, fn (array $a, array $b) => strcmp($a['date'], $b['date']) ?: ($a['row'] <=> $b['row']));
        $consider('value_date', $byDate, false);

        return ['indices' => array_column($bestItems, 'idx'), 'basis' => $bestBasis];
    }

    /**
     * @param  array<int, array{date: string, direction: string, amount: string, balance: ?string}>  $items
     * @return array{breaks: int, inversions: int}
     */
    private static function score(array $items): array
    {
        $breaks = 0;
        $inversions = 0;
        $prevBalance = null;
        $prevDate = null;

        foreach ($items as $item) {
            if ($prevDate !== null && $item['date'] < $prevDate) {
                $inversions++;
            }
            $movement = BankStatementParser::paise($item['amount']) * ($item['direction'] === 'CR' ? 1 : -1);
            $balance = $item['balance'] === null ? null : BankStatementParser::paise($item['balance']);
            if ($prevBalance !== null && $balance !== null && $balance !== $prevBalance + $movement) {
                $breaks++;
            }
            $prevBalance = $balance;
            $prevDate = $item['date'];
        }

        return ['breaks' => $breaks, 'inversions' => $inversions];
    }

    private static function parseTimestamp(string $raw): ?int
    {
        if ($raw === '') {
            return null;
        }
        $normalized = preg_replace('/\s+/', ' ', trim($raw));
        foreach (['!d/m/Y h:i:s A', '!d/m/Y H:i:s', '!d-m-Y h:i:s A', '!d-m-Y H:i:s', '!Y-m-d H:i:s', '!Y-m-d\TH:i:s'] as $format) {
            $parsed = \DateTimeImmutable::createFromFormat($format, $normalized);
            if ($parsed instanceof \DateTimeImmutable && strcasecmp($parsed->format(ltrim($format, '!')), $normalized) === 0) {
                return $parsed->getTimestamp();
            }
        }

        return null;
    }

    /**
     * Order a BankStatementLine query chronologically: value_date -> numeric source_sequence -> source_row -> id.
     */
    public static function applyLineChronologicalOrder($query, string $direction = 'asc')
    {
        $dir = strtolower($direction) === 'desc' ? 'desc' : 'asc';
        $seqExpr = self::sequenceSortSql($dir);

        return $query->reorder()
            ->orderBy('value_date', $dir)
            ->orderByRaw($seqExpr.' '.$dir)
            ->orderBy('source_row', $dir)
            ->orderBy('id', $dir);
    }

    /**
     * Order a DirectBrsLineState query chronologically using a single JOIN on bank_statement_lines
     * instead of correlated per-row scalar subqueries.
     */
    public static function applyStateChronologicalOrder($query, string $direction = 'asc')
    {
        $dir = strtolower($direction) === 'desc' ? 'desc' : 'asc';
        $seqExpr = self::sequenceSortSql($dir, '_bsl.source_sequence');

        $joins = $query->getQuery()->joins ?? [];
        $alreadyJoined = false;
        foreach ($joins as $j) {
            if (is_string($j->table) && str_contains($j->table, '_bsl')) {
                $alreadyJoined = true;
                break;
            }
        }
        if (! $alreadyJoined) {
            $query->join('bank_statement_lines as _bsl', '_bsl.id', '=', 'direct_brs_line_states.bank_statement_line_id');
        }
        if (empty($query->getQuery()->columns)) {
            $query->select('direct_brs_line_states.*');
        }

        return $query->reorder()
            ->orderBy('_bsl.value_date', $dir)
            ->orderByRaw($seqExpr.' '.$dir)
            ->orderBy('_bsl.source_row', $dir)
            ->orderBy('direct_brs_line_states.id', $dir);
    }

    private static function sequenceSortSql(string $dir, string $column = 'source_sequence'): string
    {
        $missing = $dir === 'desc' ? -1 : 999999999;

        return DB::connection()->getDriverName() === 'sqlite'
            ? "CASE WHEN {$column} GLOB '[0-9]*' AND {$column} NOT GLOB '*[^0-9]*' AND length({$column}) <= 9 THEN CAST({$column} AS INTEGER) ELSE {$missing} END"
            : "CASE WHEN {$column} REGEXP '^[0-9]{1,9}$' THEN CAST({$column} AS UNSIGNED) ELSE {$missing} END";
    }
}
