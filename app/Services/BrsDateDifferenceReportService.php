<?php

namespace App\Services;

use App\Models\DirectBrsLineState;
use App\Models\DirectBrsSession;
use App\Models\ErpCashBookEntry;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Builds the read-only Date Difference Report for matched Two-Book BRS pairs
 * where ERP payment/entry date differs from Bank statement value date.
 */
class BrsDateDifferenceReportService
{
    public const LAG_FILTERS = [
        'all' => 'All date gaps',
        'bank_later' => 'Bank cleared later (+1d or more)',
        'bank_earlier' => 'Bank posted earlier (-1d or more)',
        '2plus' => '2+ days apart',
        '4plus' => '4+ days apart (delayed)',
    ];

    public const SOURCE_FILTERS = [
        'all' => 'Auto + Manual matches',
        'auto' => 'Auto-reconciled only',
        'manual' => 'Manual side-by-side only',
    ];

    /**
     * Lightweight count of matched groups with ERP vs Bank date differences for tab badges.
     */
    public function countGroups(DirectBrsSession $session): int
    {
        $hash = $session->summary['approval_state_hash'] ?? null;
        $compute = fn () => count($this->loadGroups($session)['all']);
        return $hash ? \Illuminate\Support\Facades\Cache::remember(
            'brs:date-differences:'.$session->id.':'.$hash, 1800, $compute
        ) : $compute();
    }

    /**
     * Build filtered (and optionally paginated) Date Difference Report with summary stats.
     *
     * @param  array{date_lag?: string, match_source?: string, q?: string}  $filters
     * @return array{all: Collection, paginator: LengthAwarePaginator|null, stats: array<string, mixed>}
     */
    public function build(DirectBrsSession $session, array $filters = [], bool $paginate = true, int $perPage = 40): array
    {
        $all = $this->loadGroups($session)['all'];

        $dateLag = (string) ($filters['date_lag'] ?? 'all');
        $source = (string) ($filters['match_source'] ?? 'all');
        $q = strtolower(trim((string) ($filters['q'] ?? '')));

        $filtered = $all->filter(function (array $grp) use ($dateLag, $source, $q): bool {
            if ($source === 'auto' && $grp['is_manual']) {
                return false;
            }
            if ($source === 'manual' && ! $grp['is_manual']) {
                return false;
            }
            if ($dateLag === 'bank_later' && $grp['lag_kind'] !== 'bank_later') {
                return false;
            }
            if ($dateLag === 'bank_earlier' && $grp['lag_kind'] !== 'bank_earlier') {
                return false;
            }
            if ($dateLag === '2plus' && $grp['max_abs_lag'] < 2) {
                return false;
            }
            if ($dateLag === '4plus' && $grp['max_abs_lag'] < 4) {
                return false;
            }
            if ($q !== '' && ! str_contains($grp['search_blob'], $q)) {
                return false;
            }

            return true;
        })->values();

        $stats = $this->summarize($filtered);

        $paginator = null;
        if ($paginate) {
            $page = LengthAwarePaginator::resolveCurrentPage('dd_page');
            $paginator = new LengthAwarePaginator(
                $filtered->forPage($page, $perPage)->values(),
                $filtered->count(),
                $perPage,
                $page,
                ['path' => request()->url(), 'pageName' => 'dd_page', 'query' => request()->except('dd_page')]
            );
        }

        return [
            'all' => $filtered,
            'paginator' => $paginator,
            'stats' => $stats,
        ];
    }

    /**
     * Pure helper to compute day-lag metadata between sorted ERP and Bank YYYY-MM-DD date lists.
     *
     * @param  list<string>  $erpDates
     * @param  list<string>  $bankDates
     * @return array<string, mixed>|null  Returns null when date sets match identically.
     */
    public static function computeLag(array $erpDates, array $bankDates): ?array
    {
        $eDates = array_values(array_unique(array_filter($erpDates)));
        $bDates = array_values(array_unique(array_filter($bankDates)));
        sort($eDates);
        sort($bDates);
        if (empty($eDates) || empty($bDates) || $eDates === $bDates) {
            return null;
        }

        $eDays = array_map(static fn (string $d): int => (int) intdiv(CarbonImmutable::createFromFormat('Y-m-d', $d, 'UTC')->startOfDay()->timestamp, 86400), $eDates);
        $bDays = array_map(static fn (string $d): int => (int) intdiv(CarbonImmutable::createFromFormat('Y-m-d', $d, 'UTC')->startOfDay()->timestamp, 86400), $bDates);

        $minLag = null;
        $maxLag = null;
        foreach ($eDays as $ed) {
            foreach ($bDays as $bd) {
                $diff = $bd - $ed;
                $minLag = $minLag === null ? $diff : min($minLag, $diff);
                $maxLag = $maxLag === null ? $diff : max($maxLag, $diff);
            }
        }

        if ($minLag === 0 && $maxLag === 0) {
            return null;
        }

        $fmtSigned = static fn (int $d): string => ($d > 0 ? '+' : '').$d.'d';
        if ($minLag === $maxLag) {
            $abs = abs($minLag);
            $unit = $abs === 1 ? 'day' : 'days';
            $lagKind = $minLag > 0 ? 'bank_later' : 'bank_earlier';
            $short = $fmtSigned($minLag);
            $label = $minLag > 0
                ? "+{$abs} {$unit} (Bank later)"
                : "-{$abs} {$unit} (Bank earlier)";
        } elseif ($minLag >= 0) {
            $lagKind = 'bank_later';
            $short = $fmtSigned($minLag).' to '.$fmtSigned($maxLag);
            $label = "{$short} (Bank later)";
        } elseif ($maxLag <= 0) {
            $lagKind = 'bank_earlier';
            $short = $fmtSigned($minLag).' to '.$fmtSigned($maxLag);
            $label = "{$short} (Bank earlier)";
        } else {
            $lagKind = 'mixed';
            $short = $fmtSigned($minLag).' to '.$fmtSigned($maxLag);
            $label = "{$short} (Mixed dates)";
        }

        return [
            'erp_dates' => $eDates,
            'bank_dates' => $bDates,
            'min_lag' => (int) $minLag,
            'max_lag' => (int) $maxLag,
            'max_abs_lag' => max(abs((int) $minLag), abs((int) $maxLag)),
            'lag_kind' => $lagKind,
            'short_lag' => $short,
            'lag_label' => $label,
            'erp_date_label' => self::formatDateRange($eDates),
            'bank_date_label' => self::formatDateRange($bDates),
        ];
    }

    /**
     * Build a clear, audit-friendly "Why It Matched" sentence including clearing-lag context.
     */
    public static function describeReason(
        string $rule,
        array $evidence,
        int $dateTolerance,
        string $shortLag,
        string $referenceHint = '',
        string $actorName = '',
        string $manualNote = ''
    ): string {
        if ($rule === 'manual_side_by_side') {
            $by = $actorName !== '' ? " by {$actorName}" : '';
            $note = trim($manualNote) !== '' ? ': '.trim($manualNote) : '.';

            return "Manually paired side-by-side{$by}{$note}";
        }

        if ($rule === 'exact_ref_amount_date') {
            $refPart = $referenceHint !== '' ? " ({$referenceHint})" : '';

            return "Exact reference{$refPart}, direction, and amount matched within the {$dateTolerance}-day clearing window ({$shortLag} between ERP date and Bank value date).";
        }

        $raw = trim((string) ($evidence['explanation'] ?? ''));
        if ($raw === '') {
            $raw = AutoBrsRuleEngine::reasonLabel($rule !== '' ? $rule : 'matched');
        }
        $normalized = preg_replace(['/^Icici\b/', '/^Sbi\b/'], ['ICICI', 'SBI'], $raw) ?? $raw;
        $normalized = str_replace(
            ['exact_ref_amount_date', 'icici_stamp_service', 'icici_statutory_GST', 'icici_statutory_DTAX', 'icici_statutory_EPFO', 'icici_statutory_STAX'],
            ['exact reference match', 'ICICI stamp duty / BG stamp paper match', 'ICICI statutory GST challan match', 'ICICI statutory direct tax match', 'ICICI statutory EPFO match', 'ICICI statutory service tax match'],
            $normalized
        );
        if (! str_ends_with($normalized, '.')) {
            $normalized .= '.';
        }

        return $normalized;
    }

    /**
     * @return array{all: Collection}
     */
    private function loadGroups(DirectBrsSession $session): array
    {
        $erpRows = ErpCashBookEntry::forBrsSession($session)
            ->whereIn('result.brs_status', ['matched', 'batch_matched'])
            ->orderBy('entry_date')
            ->orderBy('source_row')
            ->get();

        if ($erpRows->isEmpty()) {
            return ['all' => collect()];
        }

        $bankStates = DirectBrsLineState::where('direct_brs_session_id', $session->id)
            ->whereIn('brs_status', ['matched', 'batch_matched'])
            ->with('statementLine')
            ->get();

        $bankStatesByLine = $bankStates->keyBy('bank_statement_line_id');
        $bankStatesByErp = [];
        foreach ($bankStates as $bs) {
            $linkedIds = is_array($bs->erp_entry_ids) ? $bs->erp_entry_ids : [];
            if ($bs->erp_cash_book_entry_id) {
                $linkedIds[] = $bs->erp_cash_book_entry_id;
            }
            foreach (array_unique(array_map('intval', $linkedIds)) as $eid) {
                $bankStatesByErp[$eid][] = $bs;
            }
        }

        $actorIds = $erpRows->map(fn ($e) => $e->match_evidence['manual_matched_by'] ?? null)
            ->filter()
            ->unique()
            ->values();
        $userNames = $actorIds->isEmpty() ? collect() : User::whereIn('id', $actorIds)->pluck('name', 'id');

        $tolerance = (int) ($session->date_tolerance ?? 3);

        $groups = $erpRows->groupBy(fn ($e) => $e->match_group_id ?: ('erp-'.$e->id))
            ->map(function (Collection $erps, string $groupId) use ($bankStatesByLine, $bankStatesByErp, $userNames, $tolerance): ?array {
                $leader = $erps->first();
                $ev = is_array($leader->match_evidence) ? $leader->match_evidence : [];

                $bankIds = collect();
                foreach ($erps as $e) {
                    if ($e->matched_statement_line_id) {
                        $bankIds->push((int) $e->matched_statement_line_id);
                    }
                    $eEv = is_array($e->match_evidence) ? $e->match_evidence : [];
                    foreach ($eEv['group_statement_line_ids'] ?? [] as $bid) {
                        if ($bid) {
                            $bankIds->push((int) $bid);
                        }
                    }
                }
                $banks = $bankIds->unique()->map(fn ($bid) => $bankStatesByLine->get($bid))->filter()->values();
                if ($banks->isEmpty()) {
                    $fallback = collect();
                    foreach ($erps as $e) {
                        foreach ($bankStatesByErp[(int) $e->id] ?? [] as $bs) {
                            $fallback->put($bs->bank_statement_line_id, $bs);
                        }
                    }
                    $banks = $fallback->values();
                }
                if ($banks->isEmpty()) {
                    return null;
                }

                $erpDates = $erps->map(fn ($e) => $e->entry_date?->toDateString())->filter()->all();
                $bankDates = $banks->map(fn ($bs) => $bs->statementLine?->value_date?->toDateString())->filter()->all();
                $lag = self::computeLag($erpDates, $bankDates);
                if ($lag === null) {
                    return null;
                }

                $erpAbsPaise = 0;
                $erpNetPaise = 0;
                foreach ($erps as $e) {
                    $p = BankStatementParser::paise((string) $e->amount);
                    $erpAbsPaise += $p;
                    $erpNetPaise += $p * ($e->bank_direction === 'DR' ? 1 : -1);
                }

                $bankAbsPaise = 0;
                $bankNetPaise = 0;
                foreach ($banks as $bs) {
                    $sl = $bs->statementLine;
                    if (! $sl) {
                        continue;
                    }
                    $p = BankStatementParser::paise((string) $sl->amount);
                    $bankAbsPaise += $p;
                    $bankNetPaise += $p * ($sl->direction === 'DR' ? 1 : -1);
                }

                $rule = (string) ($leader->match_rule ?? '');
                $isManual = $rule === 'manual_side_by_side';
                $actorId = $ev['manual_matched_by'] ?? null;
                $actorName = $actorId ? (string) ($userNames->get($actorId) ?? 'User #'.$actorId) : '';
                $manualNote = (string) ($ev['manual_note'] ?? $leader->review_note ?? '');
                $matchedAtRaw = $ev['manual_matched_at'] ?? null;
                $matchedAt = $matchedAtRaw
                    ? Carbon::parse($matchedAtRaw)->timezone('Asia/Kolkata')->format('d M Y, H:i').' IST'
                    : null;

                $refHint = trim((string) ($leader->reference ?? ''));
                if ($refHint === '' && $banks->count() === 1) {
                    $refHint = trim((string) ($banks->first()->statementLine?->statement_transaction_id ?? ''));
                }

                $whyMatched = self::describeReason($rule, $ev, $tolerance, $lag['short_lag'], $refHint, $actorName, $manualNote);
                $ruleLabel = $isManual ? 'Manual Side-by-Side' : AutoBrsRuleEngine::reasonLabel($rule !== '' ? $rule : 'matched');
                $searchParts = [
                    $groupId,
                    $rule,
                    $ruleLabel,
                    $whyMatched,
                    $actorName,
                    $manualNote,
                    $lag['short_lag'],
                    implode(' ', $lag['erp_dates']),
                    implode(' ', $lag['bank_dates']),
                ];
                foreach ($erps as $e) {
                    $searchParts[] = 'row '.$e->source_row.' '.$e->vendor_name.' '.$e->invoice_num.' '.$e->reference.' '.$e->description.' '.$e->amount;
                }
                foreach ($banks as $bs) {
                    $sl = $bs->statementLine;
                    if ($sl) {
                        $searchParts[] = 'row '.$sl->source_row.' '.$sl->statement_transaction_id.' '.$sl->narration.' '.$sl->amount;
                    }
                }

                return [
                    'group_id' => $groupId,
                    'status' => (string) $leader->brs_status,
                    'cardinality' => $erps->count().':'.$banks->count(),
                    'is_manual' => $isManual,
                    'match_rule' => $rule,
                    'rule_label' => $ruleLabel,
                    'why_matched' => $whyMatched,
                    'matched_by' => $actorName,
                    'matched_at' => $matchedAt,
                    'manual_note' => $manualNote,
                    'erp_rows' => $erps->sortBy('source_row')->values(),
                    'bank_states' => $banks->sortBy(fn ($bs) => $bs->statementLine?->source_row ?? 0)->values(),
                    'erp_abs_paise' => $erpAbsPaise,
                    'erp_net_paise' => $erpNetPaise,
                    'bank_abs_paise' => $bankAbsPaise,
                    'bank_net_paise' => $bankNetPaise,
                    'variance_paise' => $bankNetPaise - $erpNetPaise,
                    'erp_amount' => BankStatementParser::decimal($erpAbsPaise),
                    'bank_amount' => BankStatementParser::decimal($bankAbsPaise),
                    'search_blob' => strtolower(implode(' ', $searchParts)),
                ] + $lag;
            })
            ->filter()
            ->sortBy([
                ['max_abs_lag', 'desc'],
                ['erp_date_label', 'asc'],
                ['group_id', 'asc'],
            ])
            ->values();

        return ['all' => $groups];
    }

    /**
     * @return array<string, mixed>
     */
    private function summarize(Collection $groups): array
    {
        $erpCount = 0;
        $bankCount = 0;
        $erpAbsPaise = 0;
        $bankAbsPaise = 0;
        $autoGroups = 0;
        $manualGroups = 0;
        $bankLater = 0;
        $bankEarlier = 0;
        $mixed = 0;
        $maxAbsLag = 0;

        foreach ($groups as $g) {
            $erpCount += $g['erp_rows']->count();
            $bankCount += $g['bank_states']->count();
            $erpAbsPaise += $g['erp_abs_paise'];
            $bankAbsPaise += $g['bank_abs_paise'];
            if ($g['is_manual']) {
                $manualGroups++;
            } else {
                $autoGroups++;
            }
            if ($g['lag_kind'] === 'bank_later') {
                $bankLater++;
            } elseif ($g['lag_kind'] === 'bank_earlier') {
                $bankEarlier++;
            } else {
                $mixed++;
            }
            $maxAbsLag = max($maxAbsLag, $g['max_abs_lag']);
        }

        return [
            'group_count' => $groups->count(),
            'erp_count' => $erpCount,
            'bank_count' => $bankCount,
            'erp_amount' => BankStatementParser::decimal($erpAbsPaise),
            'bank_amount' => BankStatementParser::decimal($bankAbsPaise),
            'auto_groups' => $autoGroups,
            'manual_groups' => $manualGroups,
            'bank_later_groups' => $bankLater,
            'bank_earlier_groups' => $bankEarlier,
            'mixed_groups' => $mixed,
            'max_abs_lag' => $maxAbsLag,
        ];
    }

    /**
     * @param  list<string>  $sortedDates
     */
    private static function formatDateRange(array $sortedDates): string
    {
        $first = Carbon::parse($sortedDates[0])->format('d M Y');
        if (count($sortedDates) === 1) {
            return $first;
        }
        $last = Carbon::parse(end($sortedDates))->format('d M Y');

        return "{$first} – {$last}";
    }
}
