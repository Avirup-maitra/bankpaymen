<?php

namespace App\Services;

use App\Models\BankAccountMapping;
use App\Models\BankStatement;
use App\Models\DirectBrsSession;
use App\Models\ErpCashBook;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Aggregates per-bank, per-period BRS progress (done, left, pending statements, latest run)
 * using grouped SQL queries (zero N+1 calls across sessions).
 */
class BrsBankDashboardService
{
    /**
     * @return array{summary: array<string, int|float>, banks: list<array<string, mixed>>}
     */
    public function build(User $user): array
    {
        $mappings = BankAccountMapping::visible($user)
            ->orderBy('bank_type')->orderBy('erp_bank_name')->get();

        $books = ErpCashBook::visible($user)
            ->orderByDesc('date_to')
            ->orderByDesc('id')
            ->get(['id', 'user_id', 'erp_bank_name', 'bank_type', 'account_number', 'original_filename', 'date_from', 'date_to', 'payment_side']);

        $statements = BankStatement::visible($user)
            ->where('status', '<>', 'superseded')
            ->orderByDesc('date_to')
            ->orderByDesc('id')
            ->get(['id', 'user_id', 'bank_type', 'account_number', 'original_filename', 'date_from', 'date_to', 'row_count', 'status']);

        $sessions = DirectBrsSession::visible($user)
            ->whereHas('statement', fn ($q) => $q->where('status', '<>', 'superseded'))
            ->with([
                'cashBook:id,erp_bank_name,bank_type,account_number,original_filename,date_from,date_to,closing_balance',
                'statement:id,original_filename,bank_type,account_number,date_from,date_to,status',
            ])
            ->orderByRaw("CASE WHEN close_status IN ('APPROVED','EXPORTED_TO_ORACLE','POSTED') THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->get();

        $shareAccounts = $user->canViewAllData();
        $bankKeyFn = static function (int $ownerId, string $bankType, ?string $account, ?string $erpName = null) use ($shareAccounts): string {
            $bankType = strtoupper(trim($bankType));
            $account = trim((string) $account);
            $prefix = $shareAccounts ? 'ORG' : (string) $ownerId;
            if ($account !== '') {
                $variants = DirectBrsPaymentBridge::accountNumbersForBank($bankType, $account);
                sort($variants);
                $canonical = $variants[0] ?? $account;

                return $prefix.'|'.$bankType.'|'.$canonical;
            }

            return $prefix.'|'.$bankType.'|NAME:'.BankAccountMapping::normalizeLedgerKey($erpName);
        };

        $banks = [];
        $registerBank = static function (int $ownerId, string $bankType, string $account, string $erpName) use (&$banks, $bankKeyFn): string {
            $key = $bankKeyFn($ownerId, $bankType, $account, $erpName);
            if (! isset($banks[$key])) {
                $banks[$key] = [
                    'key' => $key,
                    'user_id' => $ownerId,
                    'bank_type' => strtoupper(trim($bankType ?: 'BANK')),
                    'account_number' => trim($account),
                    'erp_bank_name' => trim($erpName) ?: trim($bankType).' '.$account,
                    'latest_book_id' => null,
                    'latest_statement_id' => null,
                    'periods_map' => [],
                    'latest_session' => null,
                    'erp_total' => 0,
                    'erp_matched' => 0,
                    'erp_matched_auto' => 0,
                    'erp_matched_manual' => 0,
                    'erp_open' => 0,
                    'bank_ops_total' => 0,
                    'bank_matched' => 0,
                    'bank_open' => 0,
                    'periods_done' => 0,
                    'periods_approved' => 0,
                    'periods_review' => 0,
                    'periods_all_matched' => 0,
                    'periods_pending_run' => 0,
                    'statement_ids_covered' => [],
                ];
            } elseif ($erpName !== '' && str_starts_with($banks[$key]['erp_bank_name'], $banks[$key]['bank_type'].' ')) {
                $banks[$key]['erp_bank_name'] = trim($erpName);
            }

            return $key;
        };

        foreach ($mappings as $m) {
            $registerBank((int) $m->user_id, $m->bank_type, $m->account_number, $m->erp_bank_name);
        }

        foreach ($books as $b) {
            if (! in_array($b->bank_type, ['ICICI', 'SBI'], true) && $b->account_number === '') {
                continue;
            }
            $k = $registerBank((int) $b->user_id, $b->bank_type, $b->account_number, $b->erp_bank_name);
            $banks[$k]['latest_book_id'] ??= $b->id;
        }

        foreach ($statements as $st) {
            $k = $registerBank((int) $st->user_id, $st->bank_type, $st->account_number, '');
            $banks[$k]['latest_statement_id'] ??= $st->id;
        }

        // Group sessions by bank + period, keeping newest session per period while counting total runs.
        $latestSessionIds = [];
        foreach ($sessions as $sess) {
            if (! $sess->cashBook || ! $sess->statement) {
                continue;
            }
            $k = $registerBank((int) $sess->user_id, $sess->statement->bank_type, $sess->statement->account_number, $sess->cashBook->erp_bank_name);
            $pFrom = $sess->summary['period_from'] ?? $sess->statement->date_from->toDateString();
            $pTo = $sess->summary['period_to'] ?? $sess->statement->date_to->toDateString();
            $periodKey = $pFrom.'|'.$pTo;

            $banks[$k]['statement_ids_covered'][$sess->bank_statement_id] = true;
            $banks[$k]['latest_session'] ??= $sess;

            if (! isset($banks[$k]['periods_map'][$periodKey])) {
                $banks[$k]['periods_map'][$periodKey] = [
                    'has_session' => true,
                    'period_from' => $pFrom,
                    'period_to' => $pTo,
                    'month_label' => self::periodLabel($pFrom, $pTo),
                    'session' => $sess,
                    'statement' => $sess->statement,
                    'runs_count' => 1,
                ];
                $latestSessionIds[] = $sess->id;
            } else {
                $banks[$k]['periods_map'][$periodKey]['runs_count']++;
            }
        }

        // Mark uploaded non-superseded statements whose period has no BRS run yet.
        $pendingStmtIds = [];
        foreach ($statements as $st) {
            $k = $bankKeyFn((int) $st->user_id, $st->bank_type, $st->account_number, '');
            if (! isset($banks[$k]) || isset($banks[$k]['statement_ids_covered'][$st->id])) {
                continue;
            }
            $pFrom = $st->date_from->toDateString();
            $pTo = $st->date_to->toDateString();
            $periodKey = $pFrom.'|'.$pTo;
            // Another upload for the same dates still needs a run.
            $periodKey .= '|pending:'.$st->id;
            $pendingStmtIds[] = $st->id;
            $banks[$k]['periods_map'][$periodKey] = [
                'has_session' => false,
                'period_from' => $pFrom,
                'period_to' => $pTo,
                'month_label' => self::periodLabel($pFrom, $pTo),
                'session' => null,
                'statement' => $st,
                'runs_count' => 0,
            ];
        }

        // Chunked grouped queries for all latest-session progress counts (SQLite-safe, zero N+1).
        $erpStats = [];
        $bankStats = [];
        $staleStats = [];
        $staleCutoff = Carbon::now('Asia/Kolkata')->subDays(90)->toDateString();
        foreach (array_chunk(array_values(array_unique($latestSessionIds)), 500) as $idChunk) {
            foreach (DB::table('direct_brs_erp_states as s')
                ->join('erp_cash_book_entries as e', 'e.id', '=', 's.erp_cash_book_entry_id')
                ->whereIn('s.direct_brs_session_id', $idChunk)
                ->whereNotIn('s.brs_status', ['matched', 'batch_matched', 'out_of_period'])
                ->whereDate('e.entry_date', '<=', $staleCutoff)
                ->selectRaw('s.direct_brs_session_id, COUNT(*) as stale_cnt')
                ->groupBy('s.direct_brs_session_id')
                ->get() as $sr) {
                $staleStats[(int) $sr->direct_brs_session_id] = (int) $sr->stale_cnt;
            }
            $erpRows = DB::table('direct_brs_erp_states')
                ->whereIn('direct_brs_session_id', $idChunk)
                ->where('brs_status', '<>', 'out_of_period')
                ->selectRaw("
                    direct_brs_session_id,
                    COUNT(*) as total_cnt,
                    SUM(CASE WHEN brs_status IN ('matched','batch_matched') THEN 1 ELSE 0 END) as matched_cnt,
                    SUM(CASE WHEN brs_status IN ('matched','batch_matched') AND match_rule = 'manual_side_by_side' THEN 1 ELSE 0 END) as manual_cnt
                ")
                ->groupBy('direct_brs_session_id')
                ->get();
            foreach ($erpRows as $r) {
                $total = (int) $r->total_cnt;
                $matched = (int) $r->matched_cnt;
                $manual = (int) $r->manual_cnt;
                $erpStats[(int) $r->direct_brs_session_id] = [
                    'total' => $total,
                    'matched' => $matched,
                    'auto' => max(0, $matched - $manual),
                    'manual' => $manual,
                    'open' => max(0, $total - $matched),
                ];
            }

            $bankRows = DB::table('direct_brs_line_states')
                ->whereIn('direct_brs_session_id', $idChunk)
                ->whereNotIn('brs_status', ['out_of_period', 'duplicate', 'unbooked_sweep'])
                ->selectRaw("
                    direct_brs_session_id,
                    COUNT(*) as total_cnt,
                    SUM(CASE WHEN brs_status IN ('matched','batch_matched') THEN 1 ELSE 0 END) as matched_cnt
                ")
                ->groupBy('direct_brs_session_id')
                ->get();
            foreach ($bankRows as $r) {
                $total = (int) $r->total_cnt;
                $matched = (int) $r->matched_cnt;
                $bankStats[(int) $r->direct_brs_session_id] = [
                    'total' => $total,
                    'matched' => $matched,
                    'open' => max(0, $total - $matched),
                ];
            }
        }

        // Exclude duplicate rows from pending-statement row counts.
        $pendingUniqueCounts = [];
        foreach (array_chunk(array_values(array_unique($pendingStmtIds)), 500) as $stChunk) {
            foreach (DB::table('bank_statement_lines')
                ->whereIn('bank_statement_id', $stChunk)
                ->whereNull('duplicate_of_id')
                ->selectRaw('bank_statement_id, COUNT(*) as cnt')
                ->groupBy('bank_statement_id')
                ->get() as $sr) {
                $pendingUniqueCounts[(int) $sr->bank_statement_id] = (int) $sr->cnt;
            }
        }

        // Batch-load actor user names/employee codes for latest period runs.
        $makerIds = [];
        foreach ($banks as $bk) {
            foreach ($bk['periods_map'] as $pm) {
                if ($pm['has_session']) {
                    $mid = (int) ($pm['session']->summary['maker_id'] ?? $pm['session']->user_id);
                    if ($mid > 0) {
                        $makerIds[$mid] = $mid;
                    }
                }
            }
        }
        $makerUsers = $makerIds
            ? User::whereIn('id', array_values($makerIds))->get(['id', 'name', 'employee_no'])->keyBy('id')
            : collect();

        $totalPeriodsDone = $totalPeriodsAllMatched = $totalPeriodsPending = 0;
        $totalErp = $totalErpMatched = $totalErpOpen = $totalBankOpen = $totalStale90 = 0;
        $iciciCount = $sbiCount = 0;
        $statusCounts = ['warn' => 0, 'pending' => 0, 'ok' => 0, 'muted' => 0, 'stale' => 0];

        $finalBanks = [];
        foreach ($banks as $bank) {
            if ($bank['bank_type'] === 'ICICI') {
                $iciciCount++;
            } elseif ($bank['bank_type'] === 'SBI') {
                $sbiCount++;
            }

            $periods = self::markCoverage(array_values($bank['periods_map']));
            $bank['stale_90_count'] = 0;
            usort($periods, fn (array $a, array $b) => strcmp($b['period_to'], $a['period_to']) ?: strcmp($b['period_from'], $a['period_from']));

            foreach ($periods as &$p) {
                if ($p['has_session']) {
                    $sess = $p['session'];
                    $es = $erpStats[$sess->id] ?? ['total' => 0, 'matched' => 0, 'auto' => 0, 'manual' => 0, 'open' => 0];
                    $bs = $bankStats[$sess->id] ?? ['total' => 0, 'matched' => 0, 'open' => 0];
                    $pct = $es['total'] > 0 ? round(100 * $es['matched'] / $es['total'], 2) : 0.0;
                    $adjDiff = $sess->summary['adjusted_proof_difference'] ?? null;
                    $adjParsed = $adjDiff !== null ? \App\Support\Money::parse((string) $adjDiff) : null;
                    $isMathBalanced = $adjParsed !== null && BankStatementParser::paise($adjParsed) === 0;
                    $approved = BrsReviewPack::closed($sess);
                    $inReview = $sess->close_status === 'REVIEW';
                    $isComplete = $sess->status === 'TALLIED' && $isMathBalanced && $es['open'] === 0 && $bs['open'] === 0 && empty($sess->summary['source_checks']);

                    $makerId = (int) ($sess->summary['maker_id'] ?? $sess->user_id);
                    $maker = $makerUsers->get($makerId);
                    $staleCnt = $staleStats[$sess->id] ?? 0;
                    $p += [
                        'erp_total' => $es['total'],
                        'stale_90_count' => $staleCnt,
                        'run_by_id' => $makerId ?: null,
                        'run_by_name' => $maker?->name ?? ($makerId ? 'User #'.$makerId : 'System'),
                        'run_by_emp' => $maker?->employee_no ?: null,
                        'erp_matched' => $es['matched'],
                        'erp_auto' => $es['auto'],
                        'erp_manual' => $es['manual'],
                        'erp_open' => $es['open'],
                        'erp_pct' => $pct,
                        'bank_ops_total' => $bs['total'],
                        'bank_matched' => $bs['matched'],
                        'bank_open' => $bs['open'],
                        'adj_diff' => $adjDiff,
                        'is_math_balanced' => $isMathBalanced,
                        'is_complete' => $approved,
                        'is_tallied' => $isComplete,
                        'source_checks_count' => count($sess->summary['source_checks'] ?? []),
                        'balance_breaks_count' => count($sess->summary['balance_breaks'] ?? []),
                        'close_status' => strtoupper((string) ($sess->close_status ?: 'OPEN')),
                        'status_label' => match (true) {
                            $approved => 'Completed & Approved',
                            $inReview => 'Pending Approval',
                            $isComplete => 'Ready for review',
                            !$isMathBalanced || $sess->status === 'CRITICAL_VARIANCE' => 'Needs Check',
                            default => 'In Progress',
                        },
                        'status_tone' => $approved ? 'ok' : ($inReview || ($isMathBalanced && $sess->status !== 'CRITICAL_VARIANCE') ? 'warn' : 'critical'),
                    ];

                    if (!$p['included']) {
                        $p['status_label'] = 'History · overlaps run #'.$p['overlap_run'];
                        $p['status_tone'] = 'muted';
                        continue;
                    }
                    $bank['periods_done']++;
                    $bank['periods_approved'] += (int) $approved;
                    $bank['periods_review'] += (int) $inReview;
                    if ($isComplete) {
                        $bank['periods_all_matched']++;
                    }
                    $bank['erp_total'] += $es['total'];
                    $bank['erp_matched'] += $es['matched'];
                    $bank['erp_matched_auto'] += $es['auto'];
                    $bank['erp_matched_manual'] += $es['manual'];
                    $bank['erp_open'] += $es['open'];
                    $bank['bank_ops_total'] += $bs['total'];
                    $bank['bank_matched'] += $bs['matched'];
                    $bank['bank_open'] += $bs['open'];
                    $bank['stale_90_count'] += $staleCnt;
                } else {
                    $uniqueRows = $pendingUniqueCounts[$p['statement']->id] ?? (int) $p['statement']->row_count;
                    $p += [
                        'erp_total' => 0,
                        'stale_90_count' => 0,
                        'erp_matched' => 0,
                        'erp_auto' => 0,
                        'erp_manual' => 0,
                        'erp_open' => 0,
                        'erp_pct' => 0.0,
                        'bank_ops_total' => $uniqueRows,
                        'bank_matched' => 0,
                        'bank_open' => $uniqueRows,
                        'adj_diff' => null,
                        'is_math_balanced' => false,
                        'is_complete' => false,
                        'source_checks_count' => 0,
                        'balance_breaks_count' => 0,
                        'close_status' => 'NOT RUN',
                        'status_label' => 'Statement Ready',
                        'status_tone' => 'pending',
                    ];
                    $bank['periods_pending_run']++;
                }
            }
            unset($p);

            $bank['periods'] = $periods;
            $bank['total_periods'] = count($periods);
            $bank['erp_pct'] = $bank['erp_total'] > 0 ? round(100 * $bank['erp_matched'] / $bank['erp_total'], 2) : 0.0;
            $bank['erp_auto_pct'] = $bank['erp_total'] > 0 ? round(100 * $bank['erp_matched_auto'] / $bank['erp_total'], 2) : 0.0;
            $bank['erp_manual_pct'] = $bank['erp_total'] > 0 ? round(100 * $bank['erp_matched_manual'] / $bank['erp_total'], 2) : 0.0;

            if ($bank['periods_done'] === 0 && $bank['periods_pending_run'] > 0) {
                $bank['headline_status'] = 'Statement Ready';
                $bank['headline_tone'] = 'pending';
            } elseif ($bank['periods_done'] === 0) {
                $bank['headline_status'] = 'No BRS Yet';
                $bank['headline_tone'] = 'muted';
            } elseif ($bank['periods_review'] > 0) {
                $bank['headline_status'] = 'Pending Approval';
                $bank['headline_tone'] = 'warn';
            } elseif ($bank['periods_pending_run'] === 0 && $bank['periods_approved'] === $bank['periods_done']) {
                $bank['headline_status'] = 'Up to Date';
                $bank['headline_tone'] = 'ok';
            } else {
                $bank['headline_status'] = 'Action Pending';
                $bank['headline_tone'] = 'warn';
            }

            unset($bank['periods_map'], $bank['statement_ids_covered']);

            $totalPeriodsDone += $bank['periods_done'];
            $totalPeriodsAllMatched += $bank['periods_all_matched'];
            $totalPeriodsPending += $bank['periods_pending_run'];
            $totalErp += $bank['erp_total'];
            $totalErpMatched += $bank['erp_matched'];
            $totalErpOpen += $bank['erp_open'];
            $totalBankOpen += $bank['bank_open'];
            $totalStale90 += $bank['stale_90_count'];
            $statusCounts[$bank['headline_tone']] = ($statusCounts[$bank['headline_tone']] ?? 0) + 1;
            if ($bank['stale_90_count'] > 0) {
                $statusCounts['stale']++;
            }

            $finalBanks[] = $bank;
        }

        return [
            'summary' => [
                'banks_total' => count($finalBanks),
                'icici_count' => $iciciCount,
                'sbi_count' => $sbiCount,
                'periods_done' => $totalPeriodsDone,
                'periods_approved' => array_sum(array_column($finalBanks, 'periods_approved')),
                'periods_review' => array_sum(array_column($finalBanks, 'periods_review')),
                'periods_all_matched' => $totalPeriodsAllMatched,
                'periods_pending_run' => $totalPeriodsPending,
                'erp_total' => $totalErp,
                'erp_matched' => $totalErpMatched,
                'erp_open' => $totalErpOpen,
                'erp_pct' => $totalErp > 0 ? round(100 * $totalErpMatched / $totalErp, 2) : 0.0,
                'bank_open' => $totalBankOpen,
                'stale_90_count' => $totalStale90,
                'status_counts' => $statusCounts,
            ],
            'banks' => $finalBanks,
        ];
    }

    private static function periodLabel(string $from, string $to): string
    {
        $cFrom = Carbon::parse($from);
        $cTo = Carbon::parse($to);

        return ($cFrom->year === $cTo->year && $cFrom->month === $cTo->month)
            ? $cFrom->format('F Y')
            : $cFrom->format('d M Y').' – '.$cTo->format('d M Y');
    }

    /** Count whole periods once. Closed evidence wins, then the newest run.
     * Keep overlapping alternatives visible without adding their figures.
     */
    public static function markCoverage(array $periods): array
    {
        $rank = static fn ($p) => [
            in_array($p['session']?->close_status, ['APPROVED', 'EXPORTED_TO_ORACLE', 'POSTED'], true),
            $p['session']?->id ?? 0,
        ];
        usort($periods, static fn ($a, $b) => $rank($b) <=> $rank($a));
        $included = [];
        foreach ($periods as &$period) {
            $period['included'] = false;
            if (!$period['has_session']) continue;
            foreach ($included as $prior) {
                if ($period['period_from'] <= $prior['period_to'] && $period['period_to'] >= $prior['period_from']) {
                    $period['overlap_run'] = $prior['session']->id;
                    continue 2;
                }
            }
            $period['included'] = true;
            $included[] = $period;
        }
        unset($period);
        return $periods;
    }
}
