<?php

namespace App\Modules\JobCashFlow\Services;

use App\Models\BankTransaction;
use App\Models\User;
use App\Modules\JobCashFlow\Models\CashFlowJobProfile;
use App\Modules\JobCashFlow\Models\CashFlowLine;
use App\Modules\JobCashFlow\Models\CashFlowReport;
use App\Modules\JobCashFlow\Models\JobSbuMapping;
use App\Services\BankStatementParser as Currency;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class CashFlowAnalytics
{
    public function build(CashFlowReport $report, string $from, string $to): array
    {
        $opening = Currency::paise($report->opening_balance);
        $totals = ['collections' => 0, 'transfers' => 0, 'expenses' => 0, 'positive_expenses' => 0, 'negative_expenses' => 0];
        $months = [];
        $vendors = [];
        $customers = [];
        $zones = [];
        $invoices = [];
        $expenseGroups = [];
        $counts = ['collection' => 0, 'transfer' => 0, 'expense' => 0];
        $outside = 0;
        $invoicedGross = 0;
        $invoicedCredits = 0;
        $latestDates = ['collection' => null, 'transfer' => null, 'expense' => null];
        $lag = ['Before invoice' => 0, 'Same day' => 0, '1–7 days' => 0, '8–30 days' => 0, '31–90 days' => 0, 'Over 90 days' => 0];

        $cursor = CarbonImmutable::parse($from)->startOfMonth();
        $end = CarbonImmutable::parse($to)->startOfMonth();
        while ($cursor <= $end) {
            $monthStart = $cursor->toDateString();
            $monthEnd = $cursor->endOfMonth()->toDateString();
            $months[$cursor->format('Y-m')] = [
                'month' => $cursor->format('Y-m'),
                'from' => max($from, $monthStart),
                'to' => min($to, $monthEnd),
                'partial' => $from > $monthStart || $to < $monthEnd,
                'collections' => 0,
                'transfers' => 0,
                'expenses' => 0,
                'positive_expenses' => 0,
                'negative_expenses' => 0,
                'invoiced_payables' => 0,
                'entries' => 0,
            ];
            $cursor = $cursor->addMonth();
        }

        foreach ($report->lines()->orderBy('source_row')->cursor() as $line) {
            $date = $line->flow_date->toDateString();
            $value = Currency::paise($line->amount);
            $change = $line->kind === 'collection' ? $value : -$value;

            if ($line->kind === 'expense') {
                $groupKey = $line->invoice_source_row;
                if (! isset($expenseGroups[$groupKey])) {
                    $expenseGroups[$groupKey] = [
                        'invoice_number' => $line->invoice_number,
                        'invoice_date' => $line->invoice_date->toDateString(),
                        'party_name' => $line->party_name,
                        'invoice_amount' => null,
                        'full_cheque_sum' => 0,
                        'cheque_count' => 0,
                        'in_window' => false,
                    ];
                }
                if ($line->invoice_amount !== null) {
                    $expenseGroups[$groupKey]['invoice_amount'] = Currency::paise($line->invoice_amount);
                }
                $expenseGroups[$groupKey]['full_cheque_sum'] += $value;
                $expenseGroups[$groupKey]['cheque_count']++;
            }

            if ($date < $from) {
                $opening += $change;

                continue;
            }
            if ($date > $to) {
                continue;
            }

            $field = ['collection' => 'collections', 'transfer' => 'transfers', 'expense' => 'expenses'][$line->kind];
            $month = substr($date, 0, 7);
            $totals[$field] += $value;
            $months[$month][$field] += $value;
            $months[$month]['entries']++;
            $counts[$line->kind]++;
            if ($latestDates[$line->kind] === null || $date > $latestDates[$line->kind]) {
                $latestDates[$line->kind] = $date;
            }
            if ($date < $report->period_from->toDateString() || $date > $report->period_to->toDateString()) {
                $outside++;
            }

            if ($line->kind === 'collection') {
                $name = $line->party_name;
                $customers[$name] ??= ['name' => $name, 'amount' => 0, 'entries' => 0, 'last_date' => $date];
                $customers[$name]['amount'] += $value;
                $customers[$name]['entries']++;
                if ($date > $customers[$name]['last_date']) {
                    $customers[$name]['last_date'] = $date;
                }
            } elseif ($line->kind === 'transfer') {
                $zone = $line->zone_bank_code ?: 'Unspecified';
                $zones[$zone] ??= ['zone_bank_code' => $zone, 'amount' => 0, 'entries' => 0, 'last_date' => $date];
                $zones[$zone]['amount'] += $value;
                $zones[$zone]['entries']++;
                if ($date > $zones[$zone]['last_date']) {
                    $zones[$zone]['last_date'] = $date;
                }
            } elseif ($line->kind === 'expense') {
                $invoices[$line->invoice_source_row] = true;
                $expenseGroups[$line->invoice_source_row]['in_window'] = true;

                if ($line->invoice_amount !== null) {
                    $invAmount = Currency::paise($line->invoice_amount);
                    $months[$month]['invoiced_payables'] += $invAmount;
                    if ($invAmount >= 0) {
                        $invoicedGross += $invAmount;
                    } else {
                        $invoicedCredits += $invAmount;
                    }
                }

                $name = $line->party_name;
                $vendors[$name] ??= ['name' => $name, 'positive' => 0, 'adjustments' => 0, 'net' => 0, 'invoiced' => 0, 'entries' => 0];
                $vendors[$name]['net'] += $value;
                $vendors[$name]['entries']++;
                if ($line->invoice_amount !== null) {
                    $vendors[$name]['invoiced'] += Currency::paise($line->invoice_amount);
                }
                $sign = $value < 0 ? 'negative_expenses' : 'positive_expenses';
                $totals[$sign] += $value;
                $months[$month][$sign] += $value;
                $vendors[$name][$value < 0 ? 'adjustments' : 'positive'] += $value;
                if ($value > 0) {
                    $days = (int) $line->invoice_date->diffInDays($line->flow_date, false);
                    $bucket = match (true) {
                        $days < 0 => 'Before invoice',
                        $days === 0 => 'Same day',
                        $days <= 7 => '1–7 days',
                        $days <= 30 => '8–30 days',
                        $days <= 90 => '31–90 days',
                        default => 'Over 90 days',
                    };
                    $lag[$bucket]++;
                }
            }
        }

        $balance = $opening;
        foreach ($months as &$month) {
            $month['change'] = $month['collections'] - $month['transfers'] - $month['expenses'];
            $balance += $month['change'];
            $month['closing'] = $balance;
            foreach (['collections', 'transfers', 'expenses', 'positive_expenses', 'negative_expenses', 'invoiced_payables', 'change', 'closing'] as $field) {
                $month[$field] = Currency::decimal($month[$field]);
            }
        }
        unset($month);

        uasort($vendors, fn ($a, $b) => $b['positive'] <=> $a['positive'] ?: strcmp($a['name'], $b['name']));
        $top = array_slice(array_values(array_filter($vendors, fn ($v) => $v['positive'] > 0)), 0, 10);
        foreach ($top as &$vendor) {
            foreach (['positive', 'adjustments', 'net', 'invoiced'] as $field) {
                $vendor[$field] = Currency::decimal($vendor[$field]);
            }
        }
        unset($vendor);

        uasort($customers, fn ($a, $b) => $b['amount'] <=> $a['amount'] ?: strcmp($a['name'], $b['name']));
        $topCustomers = array_slice(array_values($customers), 0, 10);
        foreach ($topCustomers as &$customer) {
            $customer['amount'] = Currency::decimal($customer['amount']);
        }
        unset($customer);

        uasort($zones, fn ($a, $b) => $b['amount'] <=> $a['amount'] ?: strcmp($a['zone_bank_code'], $b['zone_bank_code']));
        $zoneList = array_values($zones);
        foreach ($zoneList as &$zone) {
            $zone['amount'] = Currency::decimal($zone['amount']);
        }
        unset($zone);

        $settlement = $this->buildSettlement($expenseGroups);

        $bridge = [
            ['label' => 'Opening report balance', 'amount' => Currency::decimal($opening), 'total' => true],
            ['label' => 'Corporate collections', 'amount' => Currency::decimal($totals['collections']), 'total' => false],
            ['label' => 'HO to zone transfers', 'amount' => Currency::decimal(-$totals['transfers']), 'total' => false],
            ['label' => 'Positive site expenses', 'amount' => Currency::decimal(-$totals['positive_expenses']), 'total' => false],
            ['label' => 'Negative expense adjustments', 'amount' => Currency::decimal(-$totals['negative_expenses']), 'total' => false],
            ['label' => 'Closing report balance', 'amount' => Currency::decimal($balance), 'total' => true],
        ];

        $retainedAtHo = $totals['collections'] - $totals['transfers'];
        $invoicedNet = $invoicedGross + $invoicedCredits;
        $zoneFundingBalance = $totals['transfers'] - $totals['positive_expenses'];
        $zoneNetBalance = $totals['transfers'] - $totals['expenses'];

        $receiving = [
            'collections' => Currency::decimal($totals['collections']),
            'transfers' => Currency::decimal($totals['transfers']),
            'retained_at_ho' => Currency::decimal($retainedAtHo),
            'transfer_coverage_pct' => $totals['collections'] > 0 ? round(($totals['transfers'] / $totals['collections']) * 100, 1) : null,
            'collection_count' => $counts['collection'],
            'transfer_count' => $counts['transfer'],
            'latest_collection_date' => $latestDates['collection'],
            'latest_transfer_date' => $latestDates['transfer'],
            'customers' => $topCustomers,
            'zones' => $zoneList,
        ];

        $payables = [
            'invoiced_gross' => Currency::decimal($invoicedGross),
            'invoiced_credits' => Currency::decimal($invoicedCredits),
            'invoiced_net' => Currency::decimal($invoicedNet),
            'paid_positive' => Currency::decimal($totals['positive_expenses']),
            'paid_adjustments' => Currency::decimal($totals['negative_expenses']),
            'paid_net' => Currency::decimal($totals['expenses']),
            'zone_funding_balance' => Currency::decimal($zoneFundingBalance),
            'zone_net_balance' => Currency::decimal($zoneNetBalance),
            'collection_to_payout_pct' => $totals['collections'] > 0 ? round(($totals['positive_expenses'] / $totals['collections']) * 100, 1) : null,
            'latest_expense_date' => $latestDates['expense'],
            'settlement' => $settlement,
        ];

        $status = $this->statusAssessment($totals, $balance, $settlement, $counts);

        return [
            'from' => $from,
            'to' => $to,
            'opening' => Currency::decimal($opening),
            'closing' => Currency::decimal($balance),
            'net_change' => Currency::decimal($balance - $opening),
            'totals' => array_map([Currency::class, 'decimal'], $totals),
            'counts' => $counts,
            'invoice_groups' => count($invoices),
            'outside_period' => $outside,
            'months' => array_values($months),
            'vendors' => $top,
            'lag' => $lag,
            'bridge' => $bridge,
            'receiving' => $receiving,
            'payables' => $payables,
            'status' => $status,
            'cross_module' => $this->buildCrossModuleReconciliation($report, $from, $to),
        ];
    }

    /**
     * Exact-paise summary for a collection of CashFlowReport snapshots (1 query for all reports).
     *
     * @param  Collection<int, CashFlowReport>  $reports
     * @return array<int, array<string, mixed>>
     */
    public function summarizeReports(Collection $reports): array
    {
        if ($reports->isEmpty()) {
            return [];
        }

        $acc = [];
        foreach ($reports as $report) {
            $acc[$report->id] = [
                'opening' => Currency::paise($report->opening_balance),
                'collections' => 0,
                'transfers' => 0,
                'positive_expenses' => 0,
                'negative_expenses' => 0,
                'expenses' => 0,
                'invoiced_gross' => 0,
                'invoiced_net' => 0,
                'collection_count' => 0,
                'transfer_count' => 0,
                'expense_count' => 0,
                'invoice_groups' => 0,
                'latest_collection_date' => null,
                'bank_paid' => 0,
                'bank_rejected' => 0,
                'brs_cleared' => 0,
                'brs_review' => 0,
                'erp_linked' => 0,
                'active_months_map' => [],
                'expense_groups' => [],
            ];
        }

        $lines = CashFlowLine::whereIn('report_id', array_keys($acc))
            ->select(['report_id', 'kind', 'amount', 'invoice_amount', 'invoice_source_row', 'flow_date', 'link_status'])
            ->cursor();

        foreach ($lines as $line) {
            $id = (int) $line->report_id;
            $val = Currency::paise($line->amount);
            $fDate = $line->flow_date ? $line->flow_date->toDateString() : null;
            if ($fDate) {
                $acc[$id]['active_months_map'][substr($fDate, 0, 7)] = true;
            }
            if ($line->kind === 'collection') {
                $acc[$id]['collections'] += $val;
                $acc[$id]['collection_count']++;
                if ($fDate && ($acc[$id]['latest_collection_date'] === null || $fDate > $acc[$id]['latest_collection_date'])) {
                    $acc[$id]['latest_collection_date'] = $fDate;
                }
            } elseif ($line->kind === 'transfer') {
                $acc[$id]['transfers'] += $val;
                $acc[$id]['transfer_count']++;
            } elseif ($line->kind === 'expense') {
                $acc[$id]['expenses'] += $val;
                $acc[$id]['expense_count']++;
                if ($val < 0) {
                    $acc[$id]['negative_expenses'] += $val;
                } else {
                    $acc[$id]['positive_expenses'] += $val;
                }
                $gk = (int) $line->invoice_source_row;
                $acc[$id]['expense_groups'][$gk] ??= ['inv' => null, 'chq' => 0];
                $acc[$id]['expense_groups'][$gk]['chq'] += $val;
                if ($line->invoice_amount !== null) {
                    $inv = Currency::paise($line->invoice_amount);
                    $acc[$id]['expense_groups'][$gk]['inv'] = $inv;
                    $acc[$id]['invoiced_net'] += $inv;
                    if ($inv > 0) {
                        $acc[$id]['invoiced_gross'] += $inv;
                    }
                    $acc[$id]['invoice_groups']++;
                }
            }

            if ($val > 0 && in_array($line->kind, ['expense', 'transfer'], true)) {
                $ls = (string) ($line->link_status ?? 'unlinked');
                if ($ls === 'brs_cleared') {
                    $acc[$id]['brs_cleared'] += $val;
                    $acc[$id]['bank_paid'] += $val;
                } elseif ($ls === 'brs_review') {
                    $acc[$id]['brs_review'] += $val;
                    $acc[$id]['bank_paid'] += $val;
                } elseif ($ls === 'bank_paid') {
                    $acc[$id]['bank_paid'] += $val;
                } elseif ($ls === 'bank_rejected') {
                    $acc[$id]['bank_rejected'] += $val;
                } elseif ($ls === 'erp_only') {
                    $acc[$id]['erp_linked'] += $val;
                }
            }
        }

        $out = [];
        foreach ($reports as $report) {
            $s = $acc[$report->id];
            $closing = $s['opening'] + $s['collections'] - $s['transfers'] - $s['expenses'];
            $retained = $s['collections'] - $s['transfers'];
            $zoneBalance = $s['transfers'] - $s['positive_expenses'];

            $receivingTone = $s['collections'] > 0 ? 'matched' : 'review';
            $receivingText = $s['collections'] > 0
                ? ($s['transfers'] > 0 ? 'Receipts & HO transfers active' : 'Received at corporate (pending HO transfer)')
                : 'No collections recorded';

            if ($closing < 0) {
                $payablesTone = 'rejected';
                $payablesText = 'Closing balance deficit';
            } elseif ($zoneBalance < 0) {
                $payablesTone = 'review';
                $payablesText = 'Site payouts exceed HO transfers';
            } elseif ($s['expense_count'] > 0) {
                $payablesTone = 'matched';
                $payablesText = 'Payables funded';
            } else {
                $payablesTone = 'pending';
                $payablesText = 'No site payables';
            }

            $erpVariancePool = 0;
            foreach ($s['expense_groups'] as $grp) {
                if ($grp['inv'] === null) {
                    continue;
                }
                $diff = $grp['inv'] - $grp['chq'];
                if (($grp['inv'] > 0 && $diff > 0) || $diff < 0) {
                    $erpVariancePool += abs($diff);
                }
            }

            $out[$report->id] = [
                'collections' => Currency::decimal($s['collections']),
                'transfers' => Currency::decimal($s['transfers']),
                'retained_at_ho' => Currency::decimal($retained),
                'positive_expenses' => Currency::decimal($s['positive_expenses']),
                'negative_expenses' => Currency::decimal($s['negative_expenses']),
                'expenses' => Currency::decimal($s['expenses']),
                'invoiced_gross' => Currency::decimal($s['invoiced_gross']),
                'invoiced_net' => Currency::decimal($s['invoiced_net']),
                'closing' => Currency::decimal($closing),
                'collection_count' => $s['collection_count'],
                'transfer_count' => $s['transfer_count'],
                'expense_count' => $s['expense_count'],
                'invoice_groups' => $s['invoice_groups'],
                'active_months' => max(1, count($s['active_months_map'])),
                'erp_variance_pool' => Currency::decimal($erpVariancePool),
                'receiving_status' => $receivingText,
                'receiving_tone' => $receivingTone,
                'payables_status' => $payablesText,
                'payables_tone' => $payablesTone,
                'latest_collection_date' => $s['latest_collection_date'],
                'bank_paid' => Currency::decimal($s['bank_paid']),
                'bank_rejected' => Currency::decimal($s['bank_rejected']),
                'brs_cleared' => Currency::decimal($s['brs_cleared']),
                'brs_review' => Currency::decimal($s['brs_review']),
                'erp_linked' => Currency::decimal($s['erp_linked']),
            ];
        }

        return $out;
    }

    /**
     * Portfolio totals & comparison chart payload across multiple jobs.
     *
     * @param  Collection<int, CashFlowReport>  $reports
     * @param  array<int, array<string, mixed>>  $summaries
     */
    public function buildPortfolioSummary(Collection $reports, array $summaries): array
    {
        $totals = [
            'collections' => 0,
            'transfers' => 0,
            'retained_at_ho' => 0,
            'invoiced_gross' => 0,
            'invoiced_net' => 0,
            'positive_expenses' => 0,
            'negative_expenses' => 0,
            'expenses' => 0,
            'closing' => 0,
        ];
        $jobSeries = [];

        foreach ($reports as $report) {
            $sum = $summaries[$report->id] ?? null;
            if (! $sum) {
                continue;
            }
            foreach ($totals as $key => $val) {
                $totals[$key] += Currency::paise($sum[$key]);
            }
            $jobSeries[] = [
                'job_code' => $report->job_code,
                'job_name' => $report->job_name,
                'collections' => $sum['collections'],
                'transfers' => $sum['transfers'],
                'invoiced_net' => $sum['invoiced_net'],
                'positive_expenses' => $sum['positive_expenses'],
                'expenses' => $sum['expenses'],
                'closing' => $sum['closing'],
                'job_url' => route('cash-flow.job', $report->job_code),
            ];
        }

        return [
            'job_count' => $reports->count(),
            'totals' => array_map([Currency::class, 'decimal'], $totals),
            'jobs' => $jobSeries,
        ];
    }

    private function buildSettlement(array $expenseGroups): array
    {
        $matched = ['count' => 0, 'amount' => 0];
        $underpaid = ['count' => 0, 'variance' => 0];
        $overCheque = ['count' => 0, 'variance' => 0];
        $credit = ['count' => 0, 'amount' => 0];
        $zeroCheque = 0;
        $multiCheque = 0;
        $variances = [];

        foreach ($expenseGroups as $group) {
            if (! $group['in_window'] || $group['invoice_amount'] === null) {
                continue;
            }
            $inv = $group['invoice_amount'];
            $chq = $group['full_cheque_sum'];
            $diff = $inv - $chq;

            if ($inv < 0) {
                $credit['count']++;
                $credit['amount'] += $inv;
            }
            if ($chq === 0) {
                $zeroCheque++;
            }
            if ($group['cheque_count'] > 1) {
                $multiCheque++;
            }

            if ($diff === 0) {
                $matched['count']++;
                $matched['amount'] += $inv;
            } elseif ($inv > 0 && $diff > 0) {
                $underpaid['count']++;
                $underpaid['variance'] += $diff;
                $variances[] = $this->formatVariance($group, $inv, $chq, $diff, 'Short / Unpaid');
            } elseif ($diff < 0) {
                $overCheque['count']++;
                $overCheque['variance'] += abs($diff);
                $variances[] = $this->formatVariance($group, $inv, $chq, $diff, 'Combined / Over-cheque');
            } else {
                $variances[] = $this->formatVariance($group, $inv, $chq, $diff, 'Credit / Adjustment variance');
            }
        }

        usort($variances, fn ($a, $b) => abs((float) $b['difference']) <=> abs((float) $a['difference']));

        return [
            'matched_count' => $matched['count'],
            'matched_amount' => Currency::decimal($matched['amount']),
            'underpaid_count' => $underpaid['count'],
            'underpaid_variance' => Currency::decimal($underpaid['variance']),
            'over_cheque_count' => $overCheque['count'],
            'over_cheque_variance' => Currency::decimal($overCheque['variance']),
            'credit_count' => $credit['count'],
            'credit_amount' => Currency::decimal($credit['amount']),
            'zero_cheque_count' => $zeroCheque,
            'multi_cheque_count' => $multiCheque,
            'variances' => array_slice($variances, 0, 15),
        ];
    }

    private function formatVariance(array $group, int $inv, int $chq, int $diff, string $label): array
    {
        return [
            'invoice_number' => $group['invoice_number'],
            'invoice_date' => $group['invoice_date'],
            'party_name' => $group['party_name'],
            'invoice_amount' => Currency::decimal($inv),
            'cheque_sum' => Currency::decimal($chq),
            'difference' => Currency::decimal($diff),
            'cheque_count' => $group['cheque_count'],
            'label' => $label,
        ];
    }

    private function statusAssessment(array $totals, int $balance, array $settlement, array $counts): array
    {
        $receivingTone = $totals['collections'] > 0 ? 'matched' : 'review';
        if ($totals['collections'] > 0 && $totals['transfers'] > 0) {
            $receivingLabel = 'Collections & HO transfers active';
        } elseif ($totals['collections'] > 0) {
            $receivingLabel = 'Collected at corporate (no HO transfer)';
        } else {
            $receivingLabel = 'No collections in selected window';
        }

        $zoneGap = $totals['transfers'] - $totals['positive_expenses'];
        if ($balance < 0) {
            $payablesTone = 'rejected';
            $payablesLabel = 'Closing balance deficit';
        } elseif ($zoneGap < 0) {
            $payablesTone = 'review';
            $payablesLabel = 'Payouts exceed HO transfers';
        } elseif ($settlement['underpaid_count'] > 0) {
            $payablesTone = 'review';
            $payablesLabel = 'Funded with invoice variances';
        } elseif ($counts['expense'] > 0) {
            $payablesTone = 'matched';
            $payablesLabel = 'Payables funded & settled';
        } else {
            $payablesTone = 'pending';
            $payablesLabel = 'No site payables in window';
        }

        return [
            'receiving_label' => $receivingLabel,
            'receiving_tone' => $receivingTone,
            'payables_label' => $payablesLabel,
            'payables_tone' => $payablesTone,
            'surplus_deficit' => Currency::decimal($totals['collections'] - $totals['expenses']),
        ];
    }

    /**
     * Higher-management P&L, schedule, extra-cost overrun and recovery outlook.
     */
    public function buildExecutiveMetrics(CashFlowReport $report, array $data, ?CashFlowJobProfile $profile = null): array
    {
        $collections = Currency::paise($data['totals']['collections']);
        $paidPositive = Currency::paise($data['totals']['positive_expenses']);
        $paidNet = Currency::paise($data['totals']['expenses']);
        $invoicedNet = Currency::paise($data['payables']['invoiced_net']);
        $closing = Currency::paise($data['closing']);
        $cashMargin = $collections - $paidNet;

        $activeMonths = max(1, count(array_filter($data['months'], fn ($m) => ($m['entries'] ?? 0) > 0)));
        $monthlyBurn = intdiv($paidPositive, $activeMonths);

        $erpVariancePool = Currency::paise($data['payables']['settlement']['underpaid_variance'])
            + Currency::paise($data['payables']['settlement']['over_cheque_variance']);

        $contract = $profile?->contract_value !== null ? Currency::paise($profile->contract_value) : null;
        $budget = $profile?->budgeted_cost !== null ? Currency::paise($profile->budgeted_cost) : null;
        $progress = $profile?->progress_percent !== null ? (float) $profile->progress_percent : null;
        $claims = $profile?->recoverable_claims !== null ? Currency::paise($profile->recoverable_claims) : 0;

        $actualCost = $invoicedNet;
        $budgetToDate = ($budget !== null && $progress !== null) ? (int) round($budget * ($progress / 100)) : null;
        $costOverrunToDate = $budgetToDate !== null ? ($actualCost - $budgetToDate) : null;

        if ($progress !== null && $progress > 0 && $actualCost > 0) {
            $eac = $progress >= 100.0 ? $actualCost : (int) round($actualCost / ($progress / 100));
        } elseif ($budget !== null) {
            $eac = max($budget, $actualCost);
        } elseif ($contract !== null) {
            $eac = $actualCost;
        } else {
            $eac = null;
        }

        $projectedExtraCost = ($eac !== null && $budget !== null) ? ($eac - $budget) : null;
        $projectedPnl = ($contract !== null && $eac !== null) ? ($contract - $eac) : null;
        $projectedMarginPct = ($contract !== null && $contract > 0 && $projectedPnl !== null)
            ? round(($projectedPnl / $contract) * 100, 1)
            : null;
        $plannedMargin = ($contract !== null && $budget !== null) ? ($contract - $budget) : null;

        if ($projectedPnl !== null) {
            $pnlLabel = $projectedPnl > 0 ? 'Running in Profit' : ($projectedPnl < 0 ? 'Running in Loss' : 'Breakeven');
            $pnlTone = $projectedPnl > 0 ? 'matched' : ($projectedPnl < 0 ? 'rejected' : 'pending');
        } else {
            $pnlLabel = $cashMargin >= 0 ? 'Cash Operating Surplus (Baseline Pending)' : 'Cash Operating Deficit (Baseline Pending)';
            $pnlTone = $cashMargin >= 0 ? 'review' : 'rejected';
        }

        $plannedStart = $profile?->planned_start_date ? CarbonImmutable::parse($profile->planned_start_date) : null;
        $plannedEnd = $profile?->planned_end_date ? CarbonImmutable::parse($profile->planned_end_date) : null;
        $manualForecastEnd = $profile?->forecast_end_date ? CarbonImmutable::parse($profile->forecast_end_date) : null;
        $actualEnd = $profile?->actual_end_date ? CarbonImmutable::parse($profile->actual_end_date) : null;

        $autoForecastEnd = null;
        if ($plannedStart && $progress !== null && $progress > 0 && $progress < 100) {
            $refDate = CarbonImmutable::parse($report->activity_to);
            if ($refDate->lte($plannedStart)) {
                $refDate = $plannedStart->addDay();
            }
            $elapsedDays = max(1, (int) $plannedStart->diffInDays($refDate));
            $projectedTotalDays = max($elapsedDays, (int) round($elapsedDays / ($progress / 100)));
            $autoForecastEnd = $plannedStart->addDays($projectedTotalDays);
        }

        $effectiveForecastEnd = $actualEnd ?? $manualForecastEnd ?? $autoForecastEnd;
        $scheduleVarianceDays = ($plannedEnd && $effectiveForecastEnd)
            ? (int) $plannedEnd->diffInDays($effectiveForecastEnd, false)
            : null;

        if ($actualEnd !== null) {
            $scheduleStatus = $scheduleVarianceDays !== null && $scheduleVarianceDays > 0
                ? 'Completed '.$scheduleVarianceDays.' days late'
                : 'Completed on time';
            $scheduleTone = $scheduleVarianceDays !== null && $scheduleVarianceDays > 0 ? 'review' : 'matched';
        } elseif ($scheduleVarianceDays !== null) {
            if ($scheduleVarianceDays > 0) {
                $scheduleStatus = 'Delayed by '.$scheduleVarianceDays.' days';
                $scheduleTone = 'rejected';
            } elseif ($scheduleVarianceDays < 0) {
                $scheduleStatus = 'Ahead by '.abs($scheduleVarianceDays).' days';
                $scheduleTone = 'matched';
            } else {
                $scheduleStatus = 'On schedule';
                $scheduleTone = 'matched';
            }
        } elseif ($plannedEnd !== null) {
            $scheduleStatus = 'Planned end set · awaiting forecast/progress';
            $scheduleTone = 'review';
        } else {
            $scheduleStatus = 'Schedule baseline not configured';
            $scheduleTone = 'pending';
        }

        $remainingReceivable = $contract !== null ? max(0, $contract - $collections) : null;
        $totalRecoverable = ($remainingReceivable ?? 0) + $claims;
        $recoveryCoveragePct = ($projectedExtraCost !== null && $projectedExtraCost > 0)
            ? round(min(100, ($claims / $projectedExtraCost) * 100), 1)
            : null;

        $today = CarbonImmutable::today();
        $startRef = $plannedStart ?? CarbonImmutable::parse($report->period_from);
        $endRef = $actualEnd ?? $today;
        $timeLapsedDays = max(0, (int) $startRef->diffInDays($endRef, false));
        $activitySpanDays = max(0, (int) CarbonImmutable::parse($report->activity_from)->diffInDays(CarbonImmutable::parse($report->activity_to), false));
        $daysSinceActivity = max(0, (int) CarbonImmutable::parse($report->activity_to)->diffInDays($today, false));
        $latestCollectionDate = $data['receiving']['latest_collection_date'] ?? null;
        $daysSinceLastCollection = $latestCollectionDate !== null
            ? max(0, (int) CarbonImmutable::parse($latestCollectionDate)->diffInDays($today, false))
            : null;

        $remainingCostPaise = $eac !== null
            ? max(0, $eac - $actualCost)
            : ($budget !== null ? max(0, $budget - $actualCost) : null);
        $estimatedMonthsRemaining = ($remainingCostPaise !== null && $remainingCostPaise > 0 && $monthlyBurn > 0)
            ? round($remainingCostPaise / $monthlyBurn, 1)
            : ($remainingCostPaise === 0 ? 0.0 : null);
        $remainingScheduleDays = ($effectiveForecastEnd && $actualEnd === null)
            ? max(0, (int) CarbonImmutable::parse($report->activity_to)->diffInDays($effectiveForecastEnd, false))
            : ($actualEnd !== null ? 0 : null);
        $netCashNeededPaise = $remainingCostPaise !== null
            ? max(0, $remainingCostPaise - max(0, $closing) - $totalRecoverable)
            : null;

        $ageing = $this->assessOldJob(
            $plannedEnd,
            $actualEnd,
            $scheduleVarianceDays,
            $timeLapsedDays,
            $daysSinceLastCollection,
            $paidPositive,
            $today
        );
        $isOldJob = $ageing['is_old'];
        $ageingLabel = $ageing['label'];
        $ageingTone = $ageing['tone'];

        $zoneFundingGap = Currency::paise($data['payables']['zone_funding_balance'] ?? '0.00');
        $lossDrivers = $this->buildLossDrivers(
            $projectedPnl,
            $cashMargin,
            $projectedExtraCost,
            $costOverrunToDate,
            $zoneFundingGap,
            $erpVariancePool,
            $scheduleVarianceDays
        );

        return [
            'configured' => $profile !== null && ($contract !== null || $budget !== null || $plannedEnd !== null || $progress !== null || $claims > 0),
            'cash_margin' => Currency::decimal($cashMargin),
            'closing_balance' => Currency::decimal($closing),
            'monthly_burn_rate' => Currency::decimal($monthlyBurn),
            'active_months' => $activeMonths,
            'contract_value' => $contract !== null ? Currency::decimal($contract) : null,
            'budgeted_cost' => $budget !== null ? Currency::decimal($budget) : null,
            'planned_margin' => $plannedMargin !== null ? Currency::decimal($plannedMargin) : null,
            'progress_percent' => $progress,
            'actual_cost' => Currency::decimal($actualCost),
            'budget_to_date' => $budgetToDate !== null ? Currency::decimal($budgetToDate) : null,
            'cost_overrun_to_date' => $costOverrunToDate !== null ? Currency::decimal($costOverrunToDate) : null,
            'eac' => $eac !== null ? Currency::decimal($eac) : null,
            'projected_extra_cost' => $projectedExtraCost !== null ? Currency::decimal($projectedExtraCost) : null,
            'projected_pnl' => $projectedPnl !== null ? Currency::decimal($projectedPnl) : null,
            'projected_margin_pct' => $projectedMarginPct,
            'pnl_label' => $pnlLabel,
            'pnl_tone' => $pnlTone,
            'planned_start_date' => $plannedStart?->toDateString(),
            'planned_end_date' => $plannedEnd?->toDateString(),
            'forecast_end_date' => $manualForecastEnd?->toDateString(),
            'auto_forecast_end_date' => $autoForecastEnd?->toDateString(),
            'actual_end_date' => $actualEnd?->toDateString(),
            'effective_forecast_date' => $effectiveForecastEnd?->toDateString(),
            'schedule_variance_days' => $scheduleVarianceDays,
            'schedule_status' => $scheduleStatus,
            'schedule_tone' => $scheduleTone,
            'remaining_receivable' => $remainingReceivable !== null ? Currency::decimal($remainingReceivable) : null,
            'recoverable_claims' => Currency::decimal($claims),
            'total_recoverable' => Currency::decimal($totalRecoverable),
            'erp_variance_pool' => Currency::decimal($erpVariancePool),
            'recovery_coverage_pct' => $recoveryCoveragePct,
            'time_lapsed_days' => $timeLapsedDays,
            'activity_span_days' => $activitySpanDays,
            'days_since_activity' => $daysSinceActivity,
            'days_since_last_collection' => $daysSinceLastCollection,
            'remaining_cost_to_complete' => $remainingCostPaise !== null ? Currency::decimal($remainingCostPaise) : null,
            'estimated_months_remaining' => $estimatedMonthsRemaining,
            'remaining_schedule_days' => $remainingScheduleDays,
            'net_cash_needed_to_finish' => $netCashNeededPaise !== null ? Currency::decimal($netCashNeededPaise) : null,
            'is_old_job' => $isOldJob,
            'ageing_label' => $ageingLabel,
            'ageing_tone' => $ageingTone,
            'loss_drivers' => $lossDrivers,
            'notes' => $profile?->notes,
        ];
    }

    /**
     * Cross-module disbursement verification across Job Cash Flow <-> Expected Payments <-> Bank Transactions <-> Auto-BRS.
     */
    public function buildCrossModuleReconciliation(CashFlowReport $report, string $from, string $to): array
    {
        $totals = [
            'erp_disbursed' => 0,
            'vendor_disbursed' => 0,
            'transfer_disbursed' => 0,
            'erp_register_matched' => 0,
            'bank_paid' => 0,
            'bank_rejected' => 0,
            'bank_pending' => 0,
            'brs_cleared' => 0,
            'brs_review' => 0,
        ];
        $counts = [
            'brs_cleared' => 0,
            'brs_review' => 0,
            'bank_paid' => 0,
            'bank_rejected' => 0,
            'bank_pending' => 0,
            'erp_only' => 0,
            'unlinked' => 0,
        ];
        $linkedItems = [];

        $lines = $report->lines()
            ->whereBetween('flow_date', [$from, $to])
            ->whereIn('kind', ['expense', 'transfer'])
            ->where('amount', '>', 0)
            ->with([
                'bankTransaction:id,bank_file_id,payment_ref_no,transaction_id,instrument_no,bank_status,import_status,liquidation_date,transaction_date,amount,beneficiary_name,job_code',
                'bankTransaction.file:id,bank_type,original_filename',
                'statementLine:id,bank_statement_id,source_row,value_date,status,approved_at,amount',
                'statementLine.statement:id,original_filename,bank_type,account_number',
                'expectedPayment:id,reference,status,expected_date,amount,job_code',
            ])
            ->orderByDesc('amount')
            ->orderBy('source_row')
            ->cursor();

        foreach ($lines as $line) {
            $val = Currency::paise($line->amount);
            if ($val <= 0) {
                continue;
            }
            $totals['erp_disbursed'] += $val;
            if ($line->kind === 'expense') {
                $totals['vendor_disbursed'] += $val;
            } else {
                $totals['transfer_disbursed'] += $val;
            }
            if ($line->expected_payment_id !== null) {
                $totals['erp_register_matched'] += $val;
            }

            $status = (string) ($line->link_status ?? 'unlinked');
            if (! isset($counts[$status])) {
                $status = 'unlinked';
            }
            $counts[$status]++;

            if ($status === 'brs_cleared') {
                $totals['brs_cleared'] += $val;
                $totals['bank_paid'] += $val;
            } elseif ($status === 'brs_review') {
                $totals['brs_review'] += $val;
                $totals['bank_paid'] += $val;
            } elseif ($status === 'bank_paid') {
                $totals['bank_paid'] += $val;
            } elseif ($status === 'bank_rejected') {
                $totals['bank_rejected'] += $val;
            } elseif ($status === 'bank_pending') {
                $totals['bank_pending'] += $val;
            }

            if ($status !== 'unlinked' && count($linkedItems) < 20) {
                $linkedItems[] = [
                    'line_id' => $line->id,
                    'kind' => CashFlowLine::KINDS[$line->kind] ?? $line->kind,
                    'invoice_number' => $line->invoice_number,
                    'cheque_number' => $line->cheque_number !== null ? ltrim($line->cheque_number, '`') : null,
                    'party_name' => $line->party_name,
                    'flow_date' => $line->flow_date->toDateString(),
                    'amount' => Currency::decimal($val),
                    'link_status' => $status,
                    'link_status_label' => CashFlowLine::LINK_STATUSES[$status] ?? $status,
                    'bank_transaction_id' => $line->bank_transaction_id,
                    'bank_ref' => $line->bankTransaction?->payment_ref_no ?: $line->bankTransaction?->transaction_id ?: $line->bankTransaction?->instrument_no,
                    'bank_type' => $line->bankTransaction?->file?->bank_type,
                    'bank_status' => $line->bankTransaction?->bank_status,
                    'bank_statement_id' => $line->statementLine?->bank_statement_id,
                    'statement_name' => $line->statementLine?->statement?->original_filename,
                    'statement_row' => $line->statementLine?->source_row,
                    'statement_value_date' => $line->statementLine?->value_date?->toDateString(),
                    'expected_payment_ref' => $line->expectedPayment?->reference,
                ];
            }
        }

        $brsFloat = max(0, $totals['erp_disbursed'] - $totals['brs_cleared'] - $totals['bank_rejected']);

        return [
            'erp_disbursed' => Currency::decimal($totals['erp_disbursed']),
            'vendor_disbursed' => Currency::decimal($totals['vendor_disbursed']),
            'transfer_disbursed' => Currency::decimal($totals['transfer_disbursed']),
            'erp_register_matched' => Currency::decimal($totals['erp_register_matched']),
            'bank_paid' => Currency::decimal($totals['bank_paid']),
            'bank_rejected' => Currency::decimal($totals['bank_rejected']),
            'bank_pending' => Currency::decimal($totals['bank_pending']),
            'brs_cleared' => Currency::decimal($totals['brs_cleared']),
            'brs_review' => Currency::decimal($totals['brs_review']),
            'brs_float' => Currency::decimal($brsFloat),
            'bank_coverage_pct' => $totals['erp_disbursed'] > 0 ? round(($totals['bank_paid'] / $totals['erp_disbursed']) * 100, 1) : null,
            'brs_coverage_pct' => $totals['erp_disbursed'] > 0 ? round(($totals['brs_cleared'] / $totals['erp_disbursed']) * 100, 1) : null,
            'counts' => $counts,
            'linked_items' => $linkedItems,
        ];
    }

    /**
     * CEO-level portfolio rankings across all visible jobs: Profit leaders, Loss makers, Old jobs, Completion & Bank links.
     *
     * @param  Collection<int, CashFlowReport>  $allReports
     */
    public function buildCeoPortfolioExecutive(User $user, Collection $allReports): array
    {
        $summaries = $this->summarizeReports($allReports);
        $profiles = $allReports->isEmpty()
            ? collect()
            : CashFlowJobProfile::whereIn('job_code', $allReports->pluck('job_code')->unique())
                ->whereIn('user_id', $allReports->pluck('user_id')->unique())
                ->get()
                ->keyBy(fn (CashFlowJobProfile $p) => $p->user_id.':'.$p->job_code);
        $sbuMap = JobSbuMapping::forJobCodes($allReports->pluck('job_code')->unique());

        $bankByJob = [];
        $txnQuery = BankTransaction::query()
            ->whereNotNull('job_code')
            ->where('job_code', '<>', '')
            ->whereHas('file', function ($q) use ($user) {
                $q->where(fn ($s) => $s->whereNull('source_type')->orWhere('source_type', '<>', 'DEMO'));
                if (! $user->canViewAllData()) {
                    $q->where('created_by', $user->id);
                }
            })
            ->select(['job_code', 'amount', 'bank_status', 'import_status'])
            ->selectRaw(\App\Services\PaymentReport::outcomeSql().' as settlement_status');
        foreach ($txnQuery->cursor() as $txn) {
            $code = (string) $txn->job_code;
            $bankByJob[$code] ??= ['paid' => 0, 'rejected' => 0, 'invalid' => 0, 'count' => 0];
            $bankByJob[$code]['count']++;
            $paise = Currency::paise($txn->amount);
            if ($txn->settlement_status === 'paid') {
                $bankByJob[$code]['paid'] += $paise;
            } elseif ($txn->settlement_status === 'rejected') {
                $bankByJob[$code]['rejected'] += $paise;
            } elseif ($txn->settlement_status === 'invalid') {
                $bankByJob[$code]['invalid'] += $paise;
            }
        }

        $today = CarbonImmutable::today();
        $totals = [
            'collections' => 0,
            'transfers' => 0,
            'retained_at_ho' => 0,
            'paid_vendors' => 0,
            'paid_net' => 0,
            'closing' => 0,
            'contract_value' => 0,
            'budgeted_cost' => 0,
            'projected_pnl' => 0,
            'baselined_count' => 0,
            'cash_margin' => 0,
            'projected_extra_cost' => 0,
            'remaining_cost_to_complete' => 0,
            'net_cash_needed_to_finish' => 0,
            'total_recoverable' => 0,
            'bank_paid' => 0,
            'bank_rejected' => 0,
            'brs_cleared' => 0,
            'old_jobs_count' => 0,
            'loss_jobs_count' => 0,
            'profit_jobs_count' => 0,
        ];

        $rows = [];
        foreach ($allReports as $report) {
            $sum = $summaries[$report->id] ?? null;
            if (! $sum) {
                continue;
            }
            $profile = $profiles->get($report->user_id.':'.$report->job_code);

            $collections = Currency::paise($sum['collections']);
            $transfers = Currency::paise($sum['transfers']);
            $paidVendors = Currency::paise($sum['positive_expenses']);
            $paidNet = Currency::paise($sum['expenses']);
            $invoicedNet = Currency::paise($sum['invoiced_net']);
            $closing = Currency::paise($sum['closing']);
            $cashMargin = $collections - $paidNet;
            $zoneGap = $transfers - $paidVendors;

            $contract = $profile?->contract_value !== null ? Currency::paise($profile->contract_value) : null;
            $budget = $profile?->budgeted_cost !== null ? Currency::paise($profile->budgeted_cost) : null;
            $progress = $profile?->progress_percent !== null ? (float) $profile->progress_percent : null;
            $claims = $profile?->recoverable_claims !== null ? Currency::paise($profile->recoverable_claims) : 0;

            if ($progress !== null && $progress > 0 && $invoicedNet > 0) {
                $eac = $progress >= 100.0 ? $invoicedNet : (int) round($invoicedNet / ($progress / 100));
            } elseif ($budget !== null) {
                $eac = max($budget, $invoicedNet);
            } elseif ($contract !== null) {
                $eac = $invoicedNet;
            } else {
                $eac = null;
            }

            $extraCost = ($eac !== null && $budget !== null) ? ($eac - $budget) : null;
            $projectedPnl = ($contract !== null && $eac !== null) ? ($contract - $eac) : null;
            $budgetToDate = ($budget !== null && $progress !== null) ? (int) round($budget * ($progress / 100)) : null;
            $overrunToDate = $budgetToDate !== null ? ($invoicedNet - $budgetToDate) : null;
            $remainingCost = $eac !== null ? max(0, $eac - $invoicedNet) : ($budget !== null ? max(0, $budget - $invoicedNet) : null);
            $remainingReceivable = $contract !== null ? max(0, $contract - $collections) : null;
            $recoverable = ($remainingReceivable ?? 0) + $claims;
            $netCashNeeded = $remainingCost !== null ? max(0, $remainingCost - max(0, $closing) - $recoverable) : null;

            $plannedStart = $profile?->planned_start_date ? CarbonImmutable::parse($profile->planned_start_date) : null;
            $plannedEnd = $profile?->planned_end_date ? CarbonImmutable::parse($profile->planned_end_date) : null;
            $manualForecastEnd = $profile?->forecast_end_date ? CarbonImmutable::parse($profile->forecast_end_date) : null;
            $actualEnd = $profile?->actual_end_date ? CarbonImmutable::parse($profile->actual_end_date) : null;
            $autoForecastEnd = null;
            if ($plannedStart && $progress !== null && $progress > 0 && $progress < 100) {
                $refDate = CarbonImmutable::parse($report->activity_to);
                if ($refDate->lte($plannedStart)) {
                    $refDate = $plannedStart->addDay();
                }
                $elapsed = max(1, (int) $plannedStart->diffInDays($refDate));
                $autoForecastEnd = $plannedStart->addDays(max($elapsed, (int) round($elapsed / ($progress / 100))));
            }
            $effectiveForecastEnd = $actualEnd ?? $manualForecastEnd ?? $autoForecastEnd;
            $scheduleVar = ($plannedEnd && $effectiveForecastEnd) ? (int) $plannedEnd->diffInDays($effectiveForecastEnd, false) : null;

            $timeLapsedDays = max(0, (int) ($plannedStart ?? CarbonImmutable::parse($report->period_from))->diffInDays($actualEnd ?? $today, false));
            $latestColDate = $sum['latest_collection_date'] ?? null;
            $daysSinceCol = $latestColDate ? max(0, (int) CarbonImmutable::parse($latestColDate)->diffInDays($today, false)) : null;
            $ageing = $this->assessOldJob($plannedEnd, $actualEnd, $scheduleVar, $timeLapsedDays, $daysSinceCol, $paidVendors, $today);
            $isOld = $ageing['is_old'];

            $activeSpanMonths = max(1, (int) ($sum['active_months'] ?? 1));
            $monthlyBurn = intdiv($paidVendors, $activeSpanMonths);
            $monthsRemaining = ($remainingCost !== null && $remainingCost > 0 && $monthlyBurn > 0) ? round($remainingCost / $monthlyBurn, 1) : ($remainingCost === 0 ? 0.0 : null);

            $effectivePnl = $projectedPnl ?? $cashMargin;
            $isLoss = $effectivePnl < 0;
            $isProfit = $effectivePnl > 0;

            $lineBankPaid = Currency::paise($sum['bank_paid'] ?? '0.00');
            $attrBankPaid = $bankByJob[$report->job_code]['paid'] ?? 0;
            $bankPaid = max($lineBankPaid, $attrBankPaid);
            $brsCleared = Currency::paise($sum['brs_cleared'] ?? '0.00');
            $bankRejected = max(Currency::paise($sum['bank_rejected'] ?? '0.00'), $bankByJob[$report->job_code]['rejected'] ?? 0);

            $totals['collections'] += $collections;
            $totals['transfers'] += $transfers;
            $totals['retained_at_ho'] += ($collections - $transfers);
            $totals['paid_vendors'] += $paidVendors;
            $totals['paid_net'] += $paidNet;
            $totals['closing'] += $closing;
            $totals['cash_margin'] += $cashMargin;
            $totals['total_recoverable'] += $recoverable;
            $totals['bank_paid'] += $bankPaid;
            $totals['bank_rejected'] += $bankRejected;
            $totals['brs_cleared'] += $brsCleared;
            if ($contract !== null) {
                $totals['contract_value'] += $contract;
            }
            if ($budget !== null) {
                $totals['budgeted_cost'] += $budget;
            }
            if ($projectedPnl !== null) {
                $totals['projected_pnl'] += $projectedPnl;
                $totals['baselined_count']++;
            }
            if ($extraCost !== null && $extraCost > 0) {
                $totals['projected_extra_cost'] += $extraCost;
            }
            if ($remainingCost !== null) {
                $totals['remaining_cost_to_complete'] += $remainingCost;
            }
            if ($netCashNeeded !== null) {
                $totals['net_cash_needed_to_finish'] += $netCashNeeded;
            }
            if ($isOld) {
                $totals['old_jobs_count']++;
            }
            if ($isLoss) {
                $totals['loss_jobs_count']++;
            } elseif ($isProfit) {
                $totals['profit_jobs_count']++;
            }

            $erpVariancePool = Currency::paise($sum['erp_variance_pool'] ?? '0.00');
            $drivers = $this->buildLossDrivers($projectedPnl, $cashMargin, $extraCost, $overrunToDate, $zoneGap, $erpVariancePool, $scheduleVar);
            $marginPct = ($contract !== null && $contract > 0 && $projectedPnl !== null)
                ? round(($projectedPnl / $contract) * 100, 1)
                : ($collections > 0 ? round(($cashMargin / $collections) * 100, 1) : null);

            $mapped = $sbuMap[$report->job_code] ?? null;

            $rows[] = [
                'job_code' => $report->job_code,
                'job_name' => $report->job_name,
                'sbu' => $mapped?->sbu_name ?: $report->sbu,
                'location' => $mapped?->location,
                'client' => $mapped?->client_name,
                'collections' => Currency::decimal($collections),
                'transfers' => Currency::decimal($transfers),
                'paid_vendors' => Currency::decimal($paidVendors),
                'paid_net' => Currency::decimal($paidNet),
                'closing' => Currency::decimal($closing),
                'cash_margin' => Currency::decimal($cashMargin),
                'contract_value' => $contract !== null ? Currency::decimal($contract) : null,
                'projected_pnl' => $projectedPnl !== null ? Currency::decimal($projectedPnl) : null,
                'effective_pnl' => Currency::decimal($effectivePnl),
                'effective_pnl_paise' => $effectivePnl,
                'margin_pct' => $marginPct,
                'projected_extra_cost' => $extraCost !== null ? Currency::decimal($extraCost) : null,
                'remaining_cost_to_complete' => $remainingCost !== null ? Currency::decimal($remainingCost) : null,
                'net_cash_needed_to_finish' => $netCashNeeded !== null ? Currency::decimal($netCashNeeded) : null,
                'estimated_months_remaining' => $monthsRemaining,
                'time_lapsed_days' => $timeLapsedDays,
                'schedule_variance_days' => $scheduleVar,
                'effective_forecast_date' => $effectiveForecastEnd?->toDateString(),
                'is_old_job' => $isOld,
                'is_loss' => $isLoss,
                'is_baselined' => $projectedPnl !== null,
                'loss_drivers' => $drivers,
                'bank_paid' => Currency::decimal($bankPaid),
                'brs_cleared' => Currency::decimal($brsCleared),
                'activity_to' => $report->activity_to->toDateString(),
                'job_url' => route('cash-flow.job', $report->job_code),
            ];
        }

        $profitLeaders = array_values(array_filter($rows, fn ($r) => $r['effective_pnl_paise'] > 0));
        usort($profitLeaders, fn ($a, $b) => $b['effective_pnl_paise'] <=> $a['effective_pnl_paise']);

        $lossMakers = array_values(array_filter($rows, fn ($r) => $r['is_loss'] || ($r['projected_extra_cost'] !== null && (float) $r['projected_extra_cost'] > 0)));
        usort($lossMakers, fn ($a, $b) => $a['effective_pnl_paise'] <=> $b['effective_pnl_paise']);

        $oldJobs = array_values(array_filter($rows, fn ($r) => $r['is_old_job']));
        usort($oldJobs, fn ($a, $b) => ($b['schedule_variance_days'] ?? 0) <=> ($a['schedule_variance_days'] ?? 0) ?: $b['time_lapsed_days'] <=> $a['time_lapsed_days']);

        $decimalTotals = [];
        foreach ($totals as $k => $v) {
            $decimalTotals[$k] = str_ends_with($k, '_count') ? $v : Currency::decimal($v);
        }

        return [
            'job_count' => count($rows),
            'totals' => $decimalTotals,
            'jobs' => $rows,
            'profit_leaders' => array_slice($profitLeaders, 0, 8),
            'loss_makers' => array_slice($lossMakers, 0, 8),
            'old_jobs' => array_slice($oldJobs, 0, 8),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function buildLossDrivers(
        ?int $projectedPnl,
        int $cashMargin,
        ?int $projectedExtraCost,
        ?int $costOverrunToDate,
        int $zoneFundingGap,
        int $erpVariancePool,
        ?int $scheduleVarianceDays
    ): array {
        $drivers = [];
        if ($projectedExtraCost !== null && $projectedExtraCost > 0) {
            $drivers[] = 'Budget cost overrun: +₹'.\App\Support\Money::format(Currency::decimal($projectedExtraCost));
        }
        if ($costOverrunToDate !== null && $costOverrunToDate > 0) {
            $drivers[] = 'To-date burn ahead of progress: +₹'.\App\Support\Money::format(Currency::decimal($costOverrunToDate));
        }
        if ($cashMargin < 0) {
            $drivers[] = 'Expenses exceed client receipts by ₹'.\App\Support\Money::format(Currency::decimal(abs($cashMargin)));
        }
        if ($zoneFundingGap < 0) {
            $drivers[] = 'Zone payouts exceed HO transfers by ₹'.\App\Support\Money::format(Currency::decimal(abs($zoneFundingGap)));
        }
        if ($scheduleVarianceDays !== null && $scheduleVarianceDays > 0) {
            $drivers[] = 'Schedule delay: '.$scheduleVarianceDays.' days behind plan';
        }
        if ($erpVariancePool > 0 && ($projectedPnl !== null && $projectedPnl < 0 || $cashMargin < 0)) {
            $drivers[] = 'ERP invoice/cheque variances: ₹'.\App\Support\Money::format(Currency::decimal($erpVariancePool));
        }

        return $drivers;
    }

    /**
     * @return array{is_old: bool, label: string, tone: string}
     */
    private function assessOldJob(
        ?CarbonImmutable $plannedEnd,
        ?CarbonImmutable $actualEnd,
        ?int $scheduleVarianceDays,
        int $timeLapsedDays,
        ?int $daysSinceLastCollection,
        int $paidPositive,
        CarbonImmutable $today
    ): array {
        if ($actualEnd !== null) {
            return ['is_old' => false, 'label' => 'Completed', 'tone' => 'matched'];
        }

        $pastPlannedEnd = $plannedEnd !== null && $today->gt($plannedEnd);
        if (($scheduleVarianceDays !== null && $scheduleVarianceDays > 0) || $pastPlannedEnd) {
            return ['is_old' => true, 'label' => 'Old & Overdue', 'tone' => 'rejected'];
        }

        if ($plannedEnd === null) {
            if ($timeLapsedDays >= 365) {
                return ['is_old' => true, 'label' => 'Aged Job (>1 yr)', 'tone' => 'review'];
            }
            if ($daysSinceLastCollection !== null && $daysSinceLastCollection >= 90 && $paidPositive > 0) {
                return ['is_old' => true, 'label' => 'Collections Stalled', 'tone' => 'review'];
            }
        }

        return ['is_old' => false, 'label' => 'Active Job', 'tone' => 'matched'];
    }
}
