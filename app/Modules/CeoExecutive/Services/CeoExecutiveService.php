<?php

namespace App\Modules\CeoExecutive\Services;

use App\Models\BankTransaction;
use App\Models\User;
use App\Modules\JobCashFlow\Models\CashFlowJobProfile;
use App\Modules\JobCashFlow\Models\CashFlowLine;
use App\Modules\JobCashFlow\Models\CashFlowReport;
use App\Modules\JobCashFlow\Models\JobSbuMapping;
use App\Modules\JobCashFlow\Services\CashFlowAnalytics;
use App\Services\BankStatementParser as Currency;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class CeoExecutiveService
{
    public function __construct(private readonly CashFlowAnalytics $cashFlowAnalytics) {}

    /**
     * Complete portfolio summary for CEO decision-making across all authoritative job snapshots.
     */
    public function buildPortfolioBrief(
        User $user,
        ?string $filter = null,
        ?string $search = null,
        ?string $sbuFilter = null
    ): array {
        $allReports = CashFlowReport::currentJobs($user)->orderBy('job_code')->get();
        $base = $this->cashFlowAnalytics->buildCeoPortfolioExecutive($user, $allReports);

        $controlsByJob = [];
        $today = CarbonImmutable::today();
        foreach ($allReports as $report) {
            $totalControls = count($report->controls ?? []);
            $failedControls = count(array_filter($report->controls ?? [], fn ($c) => empty($c['passed'])));
            $syncedAt = CarbonImmutable::parse($report->updated_at ?: $report->created_at);
            $ageDays = max(0, (int) $syncedAt->startOfDay()->diffInDays($today, false));
            $controlsByJob[$report->job_code] = [
                'passed' => $totalControls - $failedControls,
                'total' => $totalControls,
                'verified' => $failedControls === 0,
                'synced_at' => $syncedAt->format('d M Y'),
                'freshness_label' => $ageDays === 0 ? 'Updated today' : ($ageDays === 1 ? '1d ago' : $ageDays.'d ago'),
            ];
        }

        // Group bank rejected values per job from BankTransaction so CEO immediately flags stalled vendor payouts
        $rejectedByJob = [];
        $bankRejectedQuery = BankTransaction::query()
            ->whereNotNull('job_code')
            ->where('job_code', '<>', '')
            ->whereHas('file', function ($q) use ($user) {
                $q->where(fn ($s) => $s->whereNull('source_type')->orWhere('source_type', '<>', 'DEMO'));
                if (! $user->canViewAllData()) {
                    $q->where('created_by', $user->id);
                }
            })
            ->whereRaw("(UPPER(TRIM(COALESCE(bank_status, ''))) IN ('REJECTED', 'REJECT', 'FAILED', 'FAILURE', 'RETURNED', 'RETURN') OR import_status = 'REJECTED')")
            ->select(['job_code', 'amount']);
        foreach ($bankRejectedQuery->cursor() as $txn) {
            $code = (string) $txn->job_code;
            $rejectedByJob[$code] = ($rejectedByJob[$code] ?? 0) + Currency::paise($txn->amount);
        }

        $sbuAcc = [];
        $sbuOptions = [];
        $enrichedJobs = [];
        $unbaselinedCount = 0;

        foreach ($base['jobs'] as $job) {
            $code = $job['job_code'];
            $sbu = trim((string) ($job['sbu'] ?? '')) ?: 'Unspecified';
            $sbuOptions[$sbu] = true;

            $ctrl = $controlsByJob[$code] ?? ['passed' => 0, 'total' => 0, 'verified' => true];
            $bankRejectedPaise = $rejectedByJob[$code] ?? 0;

            $effPaise = $job['effective_pnl_paise'];
            $hasOverrun = $job['projected_extra_cost'] !== null && Currency::paise($job['projected_extra_cost']) > 0;
            if (! $job['is_baselined']) {
                $unbaselinedCount++;
            }

            if ($job['is_loss']) {
                $verdict = 'Running in Loss';
                $verdictTone = 'rejected';
            } elseif ($hasOverrun && $job['is_old_job']) {
                $verdict = 'At Risk · Overrun & Old';
                $verdictTone = 'rejected';
            } elseif ($job['is_old_job']) {
                $verdict = 'Old / Delayed Job';
                $verdictTone = 'review';
            } elseif ($hasOverrun) {
                $verdict = 'Cost Overrun Watch';
                $verdictTone = 'review';
            } elseif ($job['is_baselined']) {
                $verdict = 'Profitable';
                $verdictTone = 'matched';
            } else {
                $verdict = $effPaise >= 0 ? 'Cash Surplus (No Baseline)' : 'Cash Deficit (No Baseline)';
                $verdictTone = $effPaise >= 0 ? 'pending' : 'rejected';
            }

            $enriched = array_merge($job, [
                'verdict' => $verdict,
                'verdict_tone' => $verdictTone,
                'has_overrun' => $hasOverrun,
                'bank_rejected' => Currency::decimal($bankRejectedPaise),
                'controls_verified' => $ctrl['verified'],
                'controls_passed' => $ctrl['passed'],
                'controls_total' => $ctrl['total'],
                'synced_at' => $ctrl['synced_at'] ?? null,
                'freshness_label' => $ctrl['freshness_label'] ?? null,
                'ceo_job_url' => route('ceo.job', $code),
            ]);
            $enrichedJobs[] = $enriched;

            $sbuAcc[$sbu] ??= [
                'sbu' => $sbu,
                'job_count' => 0,
                'collections' => 0,
                'transfers' => 0,
                'paid_vendors' => 0,
                'effective_pnl' => 0,
                'bank_paid' => 0,
                'brs_cleared' => 0,
                'loss_count' => 0,
                'old_count' => 0,
            ];
            $sbuAcc[$sbu]['job_count']++;
            $sbuAcc[$sbu]['collections'] += Currency::paise($job['collections']);
            $sbuAcc[$sbu]['transfers'] += Currency::paise($job['transfers']);
            $sbuAcc[$sbu]['paid_vendors'] += Currency::paise($job['paid_vendors']);
            $sbuAcc[$sbu]['effective_pnl'] += $effPaise;
            $sbuAcc[$sbu]['bank_paid'] += Currency::paise($job['bank_paid']);
            $sbuAcc[$sbu]['brs_cleared'] += Currency::paise($job['brs_cleared']);
            if ($job['is_loss']) {
                $sbuAcc[$sbu]['loss_count']++;
            }
            if ($job['is_old_job']) {
                $sbuAcc[$sbu]['old_count']++;
            }
        }

        $sbuMappedTotals = JobSbuMapping::selectRaw('sbu_name, COUNT(*) as total')
            ->groupBy('sbu_name')
            ->pluck('total', 'sbu_name')
            ->all();

        $sbuList = [];
        foreach ($sbuAcc as $row) {
            $sbuList[] = [
                'sbu' => $row['sbu'],
                'job_count' => $row['job_count'],
                'mapped_jobs_count' => (int) ($sbuMappedTotals[$row['sbu']] ?? $row['job_count']),
                'collections' => Currency::decimal($row['collections']),
                'transfers' => Currency::decimal($row['transfers']),
                'paid_vendors' => Currency::decimal($row['paid_vendors']),
                'effective_pnl' => Currency::decimal($row['effective_pnl']),
                'bank_paid' => Currency::decimal($row['bank_paid']),
                'brs_cleared' => Currency::decimal($row['brs_cleared']),
                'loss_count' => $row['loss_count'],
                'old_count' => $row['old_count'],
            ];
        }
        usort($sbuList, fn ($a, $b) => Currency::paise($b['collections']) <=> Currency::paise($a['collections']));

        $searchNeedle = $search !== null ? mb_strtolower(trim($search)) : '';
        $hasFilter = ($sbuFilter !== null && $sbuFilter !== '')
            || $searchNeedle !== ''
            || ($filter !== null && $filter !== '' && $filter !== 'all');

        $filteredJobs = array_values(array_filter($enrichedJobs, function ($j) use ($filter, $searchNeedle, $sbuFilter) {
            if ($sbuFilter !== null && $sbuFilter !== '' && strcasecmp($j['sbu'], $sbuFilter) !== 0) {
                return false;
            }
            if ($searchNeedle !== '') {
                $hay = mb_strtolower($j['job_code'].' '.$j['job_name'].' '.$j['sbu']);
                if (! str_contains($hay, $searchNeedle)) {
                    return false;
                }
            }

            return match ($filter) {
                'profit' => $j['effective_pnl_paise'] > 0 && ! $j['is_loss'],
                'loss' => $j['is_loss'] || $j['has_overrun'],
                'old' => $j['is_old_job'],
                'unbaselined' => ! $j['is_baselined'],
                default => true,
            };
        }));

        if ($hasFilter) {
            $filteredTotalsPaise = [
                'collections' => 0,
                'transfers' => 0,
                'retained_at_ho' => 0,
                'paid_vendors' => 0,
                'paid_net' => 0,
                'closing' => 0,
                'contract_value' => 0,
                'projected_pnl' => 0,
                'baselined_count' => 0,
                'cash_margin' => 0,
                'projected_extra_cost' => 0,
                'remaining_cost_to_complete' => 0,
                'net_cash_needed_to_finish' => 0,
                'bank_paid' => 0,
                'bank_rejected' => 0,
                'brs_cleared' => 0,
                'old_jobs_count' => 0,
                'loss_jobs_count' => 0,
                'profit_jobs_count' => 0,
                'unbaselined_count' => 0,
                'verified_reports_count' => 0,
                'review_reports_count' => 0,
            ];
            $sbuFilteredAcc = [];

            foreach ($filteredJobs as $j) {
                $colP = Currency::paise($j['collections']);
                $trnP = Currency::paise($j['transfers']);
                $venP = Currency::paise($j['paid_vendors']);
                $filteredTotalsPaise['collections'] += $colP;
                $filteredTotalsPaise['transfers'] += $trnP;
                $filteredTotalsPaise['retained_at_ho'] += ($colP - $trnP);
                $filteredTotalsPaise['paid_vendors'] += $venP;
                $filteredTotalsPaise['paid_net'] += Currency::paise($j['paid_net']);
                $filteredTotalsPaise['closing'] += Currency::paise($j['closing']);
                $filteredTotalsPaise['cash_margin'] += Currency::paise($j['cash_margin']);
                $filteredTotalsPaise['bank_paid'] += Currency::paise($j['bank_paid']);
                $filteredTotalsPaise['bank_rejected'] += Currency::paise($j['bank_rejected']);
                $filteredTotalsPaise['brs_cleared'] += Currency::paise($j['brs_cleared']);
                if ($j['contract_value'] !== null) {
                    $filteredTotalsPaise['contract_value'] += Currency::paise($j['contract_value']);
                }
                if ($j['projected_pnl'] !== null) {
                    $filteredTotalsPaise['projected_pnl'] += Currency::paise($j['projected_pnl']);
                    $filteredTotalsPaise['baselined_count']++;
                } else {
                    $filteredTotalsPaise['unbaselined_count']++;
                }
                if ($j['projected_extra_cost'] !== null && Currency::paise($j['projected_extra_cost']) > 0) {
                    $filteredTotalsPaise['projected_extra_cost'] += Currency::paise($j['projected_extra_cost']);
                }
                if ($j['remaining_cost_to_complete'] !== null) {
                    $filteredTotalsPaise['remaining_cost_to_complete'] += Currency::paise($j['remaining_cost_to_complete']);
                }
                if ($j['net_cash_needed_to_finish'] !== null) {
                    $filteredTotalsPaise['net_cash_needed_to_finish'] += Currency::paise($j['net_cash_needed_to_finish']);
                }
                if ($j['is_old_job']) {
                    $filteredTotalsPaise['old_jobs_count']++;
                }
                if ($j['is_loss']) {
                    $filteredTotalsPaise['loss_jobs_count']++;
                } elseif ($j['effective_pnl_paise'] > 0) {
                    $filteredTotalsPaise['profit_jobs_count']++;
                }
                if ($j['controls_verified']) {
                    $filteredTotalsPaise['verified_reports_count']++;
                } else {
                    $filteredTotalsPaise['review_reports_count']++;
                }

                $sKey = trim((string) ($j['sbu'] ?? '')) ?: 'Unspecified';
                $sbuFilteredAcc[$sKey] ??= [
                    'sbu' => $sKey,
                    'job_count' => 0,
                    'collections' => 0,
                    'transfers' => 0,
                    'paid_vendors' => 0,
                    'effective_pnl' => 0,
                    'bank_paid' => 0,
                    'brs_cleared' => 0,
                    'loss_count' => 0,
                    'old_count' => 0,
                ];
                $sbuFilteredAcc[$sKey]['job_count']++;
                $sbuFilteredAcc[$sKey]['collections'] += $colP;
                $sbuFilteredAcc[$sKey]['transfers'] += $trnP;
                $sbuFilteredAcc[$sKey]['paid_vendors'] += $venP;
                $sbuFilteredAcc[$sKey]['effective_pnl'] += $j['effective_pnl_paise'];
                $sbuFilteredAcc[$sKey]['bank_paid'] += Currency::paise($j['bank_paid']);
                $sbuFilteredAcc[$sKey]['brs_cleared'] += Currency::paise($j['brs_cleared']);
                if ($j['is_loss']) {
                    $sbuFilteredAcc[$sKey]['loss_count']++;
                }
                if ($j['is_old_job']) {
                    $sbuFilteredAcc[$sKey]['old_count']++;
                }
            }

            $totals = $base['totals'];
            foreach ($filteredTotalsPaise as $tk => $tv) {
                $totals[$tk] = str_ends_with($tk, '_count') ? $tv : Currency::decimal($tv);
            }
            $sbuList = [];
            foreach ($sbuFilteredAcc as $row) {
                $sbuList[] = [
                    'sbu' => $row['sbu'],
                    'job_count' => $row['job_count'],
                    'mapped_jobs_count' => (int) ($sbuMappedTotals[$row['sbu']] ?? $row['job_count']),
                    'collections' => Currency::decimal($row['collections']),
                    'transfers' => Currency::decimal($row['transfers']),
                    'paid_vendors' => Currency::decimal($row['paid_vendors']),
                    'effective_pnl' => Currency::decimal($row['effective_pnl']),
                    'bank_paid' => Currency::decimal($row['bank_paid']),
                    'brs_cleared' => Currency::decimal($row['brs_cleared']),
                    'loss_count' => $row['loss_count'],
                    'old_count' => $row['old_count'],
                ];
            }
            usort($sbuList, fn ($a, $b) => Currency::paise($b['collections']) <=> Currency::paise($a['collections']));

            $profitLeaders = array_values(array_filter($filteredJobs, fn ($r) => $r['effective_pnl_paise'] > 0));
            usort($profitLeaders, fn ($a, $b) => $b['effective_pnl_paise'] <=> $a['effective_pnl_paise']);
            $lossMakers = array_values(array_filter($filteredJobs, fn ($r) => $r['is_loss'] || $r['has_overrun']));
            usort($lossMakers, fn ($a, $b) => $a['effective_pnl_paise'] <=> $b['effective_pnl_paise']);
            $oldJobs = array_values(array_filter($filteredJobs, fn ($r) => $r['is_old_job']));
            usort($oldJobs, fn ($a, $b) => ($b['schedule_variance_days'] ?? 0) <=> ($a['schedule_variance_days'] ?? 0) ?: $b['time_lapsed_days'] <=> $a['time_lapsed_days']);
            $bankRejectedJobs = array_values(array_filter($filteredJobs, fn ($j) => Currency::paise($j['bank_rejected']) > 0));
            usort($bankRejectedJobs, fn ($a, $b) => Currency::paise($b['bank_rejected']) <=> Currency::paise($a['bank_rejected']));
        } else {
            $totals = $base['totals'];
            $totals['unbaselined_count'] = $unbaselinedCount;
            $totals['verified_reports_count'] = count(array_filter($enrichedJobs, fn ($j) => $j['controls_verified']));
            $totals['review_reports_count'] = count($enrichedJobs) - $totals['verified_reports_count'];
            $profitLeaders = $base['profit_leaders'];
            $lossMakers = $base['loss_makers'];
            $oldJobs = $base['old_jobs'];
            $bankRejectedJobs = array_values(array_filter($enrichedJobs, fn ($j) => Currency::paise($j['bank_rejected']) > 0));
            usort($bankRejectedJobs, fn ($a, $b) => Currency::paise($b['bank_rejected']) <=> Currency::paise($a['bank_rejected']));
        }

        $utilization = $this->computeUtilization(
            Currency::paise($totals['collections']),
            Currency::paise($totals['transfers']),
            Currency::paise($totals['paid_vendors']),
            Currency::paise($totals['bank_paid']),
            Currency::paise($totals['brs_cleared'])
        );

        return [
            'job_count' => $hasFilter ? count($filteredJobs) : $base['job_count'],
            'total_job_count' => $base['job_count'],
            'filtered_count' => count($filteredJobs),
            'totals' => $totals,
            'utilization' => $utilization,
            'jobs' => $enrichedJobs,
            'filtered_jobs' => $filteredJobs,
            'profit_leaders' => array_slice($profitLeaders, 0, 8),
            'loss_makers' => array_slice($lossMakers, 0, 8),
            'old_jobs' => array_slice($oldJobs, 0, 8),
            'bank_rejected_jobs' => array_slice($bankRejectedJobs, 0, 8),
            'sbu_summary' => $sbuList,
            'sbu_options' => array_keys($sbuOptions),
        ];
    }

    /**
     * Exact single-job CEO decision brief with date-wise client receipts, zonal transfers,
     * vendor disbursements, recovery scenarios, runway velocity, and audit verification.
     */
    public function buildJobBrief(CashFlowReport $report, string $from, string $to): array
    {
        $data = $this->cashFlowAnalytics->build($report, $from, $to);
        $profile = CashFlowJobProfile::where('user_id', $report->user_id)
            ->where('job_code', $report->job_code)
            ->first();
        $exec = $this->cashFlowAnalytics->buildExecutiveMetrics($report, $data, $profile);
        $xm = $data['cross_module'];

        $clientReceipts = [];
        $dailyReceipts = [];
        $hoTransfers = [];
        $vendorDisbursements = [];
        $allVendors = [];
        $cumulativeCash = [];

        $lines = $report->lines()
            ->whereBetween('flow_date', [$from, $to])
            ->with([
                'bankTransaction:id,bank_file_id,payment_ref_no,transaction_id,instrument_no,bank_status,import_status',
                'statementLine:id,bank_statement_id,source_row,value_date,status',
            ])
            ->orderBy('flow_date')
            ->orderBy('source_row')
            ->cursor();

        foreach ($lines as $line) {
            $date = $line->flow_date->toDateString();
            $amtPaise = Currency::paise($line->amount);
            $amtDec = Currency::decimal($amtPaise);

            if ($line->kind === 'collection') {
                $clientReceipts[] = [
                    'date' => $date,
                    'invoice_number' => $line->invoice_number,
                    'customer' => $line->party_name,
                    'amount' => $amtDec,
                    'outside_period' => $line->flow_date < $report->period_from || $line->flow_date > $report->period_to,
                ];
                $dailyReceipts[$date] ??= ['date' => $date, 'entries' => 0, 'paise' => 0, 'customers' => []];
                $dailyReceipts[$date]['entries']++;
                $dailyReceipts[$date]['paise'] += $amtPaise;
                $dailyReceipts[$date]['customers'][$line->party_name] = true;
            } elseif ($line->kind === 'transfer') {
                $hoTransfers[] = [
                    'date' => $date,
                    'zone_bank_code' => $line->zone_bank_code ?: 'Unspecified',
                    'invoice_number' => $line->invoice_number,
                    'party_name' => $line->party_name,
                    'amount' => $amtDec,
                    'link_status' => $line->link_status ?: 'unlinked',
                    'link_status_label' => CashFlowLine::LINK_STATUSES[$line->link_status ?: 'unlinked'] ?? 'ERP cash flow only',
                ];
            } elseif ($line->kind === 'expense') {
                $status = (string) ($line->link_status ?: 'unlinked');
                $cheque = $line->cheque_number !== null ? ltrim($line->cheque_number, '`') : null;
                $vendorDisbursements[] = [
                    'date' => $date,
                    'invoice_date' => $line->invoice_date->toDateString(),
                    'invoice_number' => $line->invoice_number,
                    'cheque_number' => $cheque,
                    'vendor' => $line->party_name,
                    'invoice_amount' => $line->invoice_amount !== null ? Currency::decimal(Currency::paise($line->invoice_amount)) : null,
                    'amount' => $amtDec,
                    'amount_paise' => $amtPaise,
                    'link_status' => $status,
                    'link_status_label' => CashFlowLine::LINK_STATUSES[$status] ?? 'ERP cash flow only',
                    'bank_status' => $line->bankTransaction?->bank_status,
                ];

                $vName = $line->party_name;
                $allVendors[$vName] ??= [
                    'name' => $vName,
                    'paid_positive' => 0,
                    'adjustments' => 0,
                    'net_paid' => 0,
                    'invoiced' => 0,
                    'bank_paid' => 0,
                    'brs_cleared' => 0,
                    'entries' => 0,
                    'last_date' => $date,
                ];
                $allVendors[$vName]['entries']++;
                $allVendors[$vName]['net_paid'] += $amtPaise;
                if ($amtPaise >= 0) {
                    $allVendors[$vName]['paid_positive'] += $amtPaise;
                } else {
                    $allVendors[$vName]['adjustments'] += $amtPaise;
                }
                if ($line->invoice_amount !== null) {
                    $allVendors[$vName]['invoiced'] += Currency::paise($line->invoice_amount);
                }
                if ($amtPaise > 0) {
                    if ($status === 'brs_cleared') {
                        $allVendors[$vName]['brs_cleared'] += $amtPaise;
                        $allVendors[$vName]['bank_paid'] += $amtPaise;
                    } elseif (in_array($status, ['bank_paid', 'brs_review'], true)) {
                        $allVendors[$vName]['bank_paid'] += $amtPaise;
                    }
                }
                if ($date > $allVendors[$vName]['last_date']) {
                    $allVendors[$vName]['last_date'] = $date;
                }
            }
        }

        // Format daily client receipt ledger
        $dailyReceiptList = [];
        foreach ($dailyReceipts as $dr) {
            $dailyReceiptList[] = [
                'date' => $dr['date'],
                'entries' => $dr['entries'],
                'amount' => Currency::decimal($dr['paise']),
                'customers' => implode(', ', array_slice(array_keys($dr['customers']), 0, 3)),
            ];
        }

        // Format complete vendor leaderboard
        uasort($allVendors, fn ($a, $b) => $b['paid_positive'] <=> $a['paid_positive'] ?: strcmp($a['name'], $b['name']));
        $vendorLeaderboard = [];
        foreach ($allVendors as $v) {
            $vendorLeaderboard[] = [
                'name' => $v['name'],
                'paid_positive' => Currency::decimal($v['paid_positive']),
                'adjustments' => Currency::decimal($v['adjustments']),
                'net_paid' => Currency::decimal($v['net_paid']),
                'invoiced' => Currency::decimal($v['invoiced']),
                'bank_paid' => Currency::decimal($v['bank_paid']),
                'brs_cleared' => Currency::decimal($v['brs_cleared']),
                'entries' => $v['entries'],
                'last_date' => $v['last_date'],
            ];
        }

        // Cumulative cash trajectory across months for management clarity
        $cumCollected = 0;
        $cumTransferred = 0;
        $cumSpent = 0;
        foreach ($data['months'] as $m) {
            $cumCollected += Currency::paise($m['collections']);
            $cumTransferred += Currency::paise($m['transfers']);
            $cumSpent += Currency::paise($m['expenses']);
            $cumulativeCash[] = [
                'month' => $m['month'],
                'cum_collections' => Currency::decimal($cumCollected),
                'cum_transfers' => Currency::decimal($cumTransferred),
                'cum_expenses' => Currency::decimal($cumSpent),
                'balance' => $m['closing'],
            ];
        }

        // Exact paise scenario math for future decision-making
        $collectionsPaise = Currency::paise($data['totals']['collections']);
        $transfersPaise = Currency::paise($data['totals']['transfers']);
        $paidPositivePaise = Currency::paise($data['totals']['positive_expenses']);
        $paidNetPaise = Currency::paise($data['totals']['expenses']);
        $closingPaise = Currency::paise($data['closing']);
        $activeMonths = max(1, (int) $exec['active_months']);
        $monthlyCollectionRate = intdiv($collectionsPaise, $activeMonths);
        $monthlyBurnRate = intdiv($paidPositivePaise, $activeMonths);
        $monthlyNetCashPace = $monthlyCollectionRate - $monthlyBurnRate;
        $runwayMonths = ($monthlyBurnRate > 0 && $closingPaise > 0)
            ? round($closingPaise / $monthlyBurnRate, 1)
            : ($closingPaise <= 0 ? 0.0 : null);

        $contractPaise = $exec['contract_value'] !== null ? Currency::paise($exec['contract_value']) : null;
        $eacPaise = $exec['eac'] !== null ? Currency::paise($exec['eac']) : null;
        $claimsPaise = Currency::paise($exec['recoverable_claims']);
        $remainingCostPaise = $exec['remaining_cost_to_complete'] !== null ? Currency::paise($exec['remaining_cost_to_complete']) : null;
        $remainingRecPaise = $exec['remaining_receivable'] !== null ? Currency::paise($exec['remaining_receivable']) : null;

        $pnlWithoutClaims = ($contractPaise !== null && $eacPaise !== null) ? ($contractPaise - $eacPaise) : null;
        $pnlWithClaims = $pnlWithoutClaims !== null ? ($pnlWithoutClaims + $claimsPaise) : null;
        $futureCashOutcome = ($remainingRecPaise !== null && $remainingCostPaise !== null)
            ? ($remainingRecPaise + $claimsPaise - $remainingCostPaise)
            : null;

        $failedControls = count(array_filter($report->controls ?? [], fn ($c) => empty($c['passed'])));
        $totalControls = count($report->controls ?? []);

        [$headlineVerdict, $verdictTone, $recommendation] = $this->decisionGuidance($exec, $xm, $closingPaise, $futureCashOutcome);

        $sbuMapping = JobSbuMapping::where('job_code', $report->job_code)->first();

        return [
            'from' => $from,
            'to' => $to,
            'sbu_mapping' => $sbuMapping ? [
                'sbu_name' => $sbuMapping->sbu_name,
                'location' => $sbuMapping->location,
                'client_name' => $sbuMapping->client_name,
            ] : null,
            'data' => $data,
            'profile' => $profile,
            'executive' => $exec,
            'cross_module' => $xm,
            'client_receipts' => $clientReceipts,
            'daily_receipts' => $dailyReceiptList,
            'ho_transfers' => $hoTransfers,
            'vendor_disbursements' => $vendorDisbursements,
            'vendor_leaderboard' => $vendorLeaderboard,
            'cumulative_cash' => $cumulativeCash,
            'utilization' => $this->computeUtilization(
                Currency::paise($data['totals']['collections']),
                Currency::paise($data['totals']['transfers']),
                Currency::paise($data['totals']['positive_expenses']),
                Currency::paise($xm['bank_paid'] ?? '0.00'),
                Currency::paise($xm['brs_cleared'] ?? '0.00')
            ),
            'decision' => [
                'headline_verdict' => $headlineVerdict,
                'verdict_tone' => $verdictTone,
                'recommendation' => $recommendation,
                'monthly_collection_rate' => Currency::decimal($monthlyCollectionRate),
                'monthly_burn_rate' => Currency::decimal($monthlyBurnRate),
                'monthly_net_pace' => Currency::decimal($monthlyNetCashPace),
                'runway_months' => $runwayMonths,
                'pnl_without_claims' => $pnlWithoutClaims !== null ? Currency::decimal($pnlWithoutClaims) : null,
                'pnl_with_claims' => $pnlWithClaims !== null ? Currency::decimal($pnlWithClaims) : null,
                'future_cash_outcome' => $futureCashOutcome !== null ? Currency::decimal($futureCashOutcome) : null,
                'data_verified' => $failedControls === 0,
                'controls_passed' => $totalControls - $failedControls,
                'controls_total' => $totalControls,
            ],
        ];
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function decisionGuidance(array $exec, array $xm, int $closingPaise, ?int $futureCashOutcome): array
    {
        $projectedPnl = $exec['projected_pnl'] !== null ? Currency::paise($exec['projected_pnl']) : null;
        $extraCost = $exec['projected_extra_cost'] !== null ? Currency::paise($exec['projected_extra_cost']) : null;
        $bankRejected = Currency::paise($xm['bank_rejected'] ?? '0.00');
        $netCashNeeded = $exec['net_cash_needed_to_finish'] !== null ? Currency::paise($exec['net_cash_needed_to_finish']) : null;
        $isOld = (bool) ($exec['is_old_job'] ?? false);

        if ($projectedPnl !== null && $projectedPnl < 0) {
            $msg = 'Project is projecting a loss of ₹'.\App\Support\Money::format($exec['projected_pnl']).'.';
            if (Currency::paise($exec['recoverable_claims']) > 0) {
                $msg .= ' Fast-track claim/retention recovery of ₹'.\App\Support\Money::format($exec['recoverable_claims']).' and cap further cost overrun.';
            } else {
                $msg .= ' Freeze non-essential site expenses and review variation claims with project head immediately.';
            }

            return ['INTERVENTION · RUNNING IN LOSS', 'rejected', $msg];
        }

        if ($extraCost !== null && $extraCost > 0) {
            $msg = 'Cost overrun of +₹'.\App\Support\Money::format($exec['projected_extra_cost']).' is eroding margin.';
            if ($isOld) {
                $msg .= ' Job is also delayed/aged ('.number_format($exec['time_lapsed_days']).' days lapsed) — set weekly milestone sign-off.';
            }

            return ['AT RISK · COST OVERRUN', 'review', $msg];
        }

        if ($isOld) {
            $msg = 'Job has elapsed '.number_format($exec['time_lapsed_days']).' days';
            if ($exec['days_since_last_collection'] !== null && $exec['days_since_last_collection'] >= 90) {
                $msg .= ' with no client receipts for '.$exec['days_since_last_collection'].' days.';
            } else {
                $msg .= '. Review close-out schedule and balance recoveries.';
            }

            return ['WATCH · OLD / DELAYED JOB', 'review', $msg];
        }

        if ($bankRejected > 0) {
            return [
                'WATCH · BANK PAYOUT REJECTIONS',
                'review',
                '₹'.\App\Support\Money::format($xm['bank_rejected']).' in vendor bank payouts failed/rejected — have Finance re-verify beneficiary details before re-release.',
            ];
        }

        if ($projectedPnl !== null && $projectedPnl > 0) {
            $msg = 'Running profitably at '.$exec['projected_margin_pct'].'% projected margin.';
            if ($netCashNeeded !== null && $netCashNeeded > 0) {
                $msg .= ' Requires ₹'.\App\Support\Money::format($exec['net_cash_needed_to_finish']).' net working-capital support beyond receivables.';
            } elseif ($futureCashOutcome !== null && $futureCashOutcome >= 0) {
                $msg .= ' Remaining receivables self-fund completion cost.';
            }

            return ['ON TRACK · PROFITABLE', 'matched', $msg];
        }

        if ($closingPaise < 0) {
            return [
                'WATCH · CASH DEFICIT (BASELINE PENDING)',
                'rejected',
                'Net cash outflow exceeds receipts. Add Contract Value & Budget in Cash Flow to confirm true final P&L.',
            ];
        }

        return [
            'OPERATING SURPLUS · BASELINE PENDING',
            'pending',
            'Cash inflows exceed payouts. Add Contract Value & Budget baseline in Job Cash Flow for exact final Profit/Loss projection.',
        ];
    }

    /**
     * Exact percentage utilization metrics across client receipts, HO transfers, site spend, and bank/BRS clearance.
     *
     * @return array<int, array{label: string, pct: float, bar_pct: float, note: string, tone: string}>
     */
    private function computeUtilization(int $collections, int $transfers, int $vendorPaid, int $bankPaid, int $brsCleared): array
    {
        $pct = fn (int $num, int $den): float => $den > 0 ? round(($num / $den) * 100, 1) : 0.0;

        $hoRelease = $pct($transfers, $collections);
        $zoneSpend = $pct($vendorPaid, $transfers);
        $bankConfirm = $pct($bankPaid, $vendorPaid);
        $brsClear = $pct($brsCleared, $vendorPaid);

        return [
            [
                'label' => 'HO → Zonal Release Ratio',
                'pct' => $hoRelease,
                'bar_pct' => min(100.0, max(0.0, $hoRelease)),
                'note' => $collections > 0 ? 'Transfers released against ₹'.\App\Support\Money::format(Currency::decimal($collections)).' client receipts' : 'Awaiting client receipts',
                'tone' => 'transfers',
            ],
            [
                'label' => 'Zonal Fund Utilization',
                'pct' => $zoneSpend,
                'bar_pct' => min(100.0, max(0.0, $zoneSpend)),
                'note' => $transfers > 0 ? ($zoneSpend > 100 ? 'Site spend exceeds HO transfers (advance/credit cover)' : 'Disbursed against zonal working transfers') : 'No zonal transfers logged',
                'tone' => 'expense',
            ],
            [
                'label' => 'Bank Payout Confirmation',
                'pct' => $bankConfirm,
                'bar_pct' => min(100.0, max(0.0, $bankConfirm)),
                'note' => $vendorPaid > 0 ? 'Matched cleanly to ICICI / SBI bank response records' : 'No vendor payouts logged',
                'tone' => 'collections',
            ],
            [
                'label' => 'Auto-BRS Statement Clearance',
                'pct' => $brsClear,
                'bar_pct' => min(100.0, max(0.0, $brsClear)),
                'note' => $vendorPaid > 0 ? 'Verified cleared on imported bank account statements' : 'Awaiting vendor payouts & BRS statement',
                'tone' => 'brs',
            ],
        ];
    }
}
