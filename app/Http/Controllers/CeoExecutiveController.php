<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Modules\CeoExecutive\Services\CeoExecutiveService;
use App\Modules\JobCashFlow\Models\CashFlowReport;
use App\Support\SafeCsv;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class CeoExecutiveController extends Controller
{
    public function index(Request $request, CeoExecutiveService $service)
    {
        $request->validate([
            'filter' => 'nullable|in:all,profit,loss,old,unbaselined',
            'q' => 'nullable|string|max:100',
            'sbu' => 'nullable|string|max:100',
        ]);

        $brief = $service->buildPortfolioBrief(
            $request->user(),
            $request->input('filter'),
            $request->input('q'),
            $request->input('sbu')
        );

        return view('ceo.index', [
            'brief' => $brief,
            'activeFilter' => $request->input('filter', 'all'),
            'activeSbu' => $request->input('sbu', ''),
        ]);
    }

    public function portfolioExport(Request $request, CeoExecutiveService $service)
    {
        $request->validate([
            'filter' => 'nullable|in:all,profit,loss,old,unbaselined',
            'q' => 'nullable|string|max:100',
            'sbu' => 'nullable|string|max:100',
        ]);

        $brief = $service->buildPortfolioBrief(
            $request->user(),
            $request->input('filter'),
            $request->input('q'),
            $request->input('sbu')
        );

        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'ceo_portfolio_exported',
            'metadata' => [
                'filter' => $request->input('filter', 'all'),
                'sbu' => $request->input('sbu', ''),
                'job_count' => $brief['filtered_count'],
            ],
        ]);

        return response()->streamDownload(function () use ($brief) {
            $h = fopen('php://output', 'wb');
            fwrite($h, "\xEF\xBB\xBF");

            $pt = $brief['totals'];
            SafeCsv::write($h, ['MANAGEMENT DASHBOARD PORTFOLIO BRIEF', 'Generated At', now()->toDateTimeString()]);
            SafeCsv::write($h, [
                'Active Jobs', $brief['job_count'],
                'Client Cash Received (INR)', $pt['collections'],
                'HO to Zone Transfers (INR)', $pt['transfers'],
                'Vendor Paid (INR)', $pt['paid_vendors'],
                'Bank Confirmed Paid (INR)', $pt['bank_paid'],
                'Auto-BRS Cleared (INR)', $pt['brs_cleared'],
                'Bank Rejected (INR)', $pt['bank_rejected'],
            ]);
            SafeCsv::write($h, []);

            SafeCsv::write($h, ['SBU / BUSINESS UNIT PERFORMANCE']);
            SafeCsv::write($h, ['SBU Name', 'Active Jobs', 'Mapped Master Jobs', 'Client Received (INR)', 'HO -> Zone Transfers (INR)', 'Vendor Disbursed (INR)', 'Net Profit / (Loss) (INR)', 'Bank Paid (INR)', 'Auto-BRS Cleared (INR)', 'Loss Jobs', 'Old Jobs']);
            foreach ($brief['sbu_summary'] as $sbu) {
                SafeCsv::write($h, [
                    $sbu['sbu'],
                    $sbu['job_count'],
                    $sbu['mapped_jobs_count'],
                    $sbu['collections'],
                    $sbu['transfers'],
                    $sbu['paid_vendors'],
                    $sbu['effective_pnl'],
                    $sbu['bank_paid'],
                    $sbu['brs_cleared'],
                    $sbu['loss_count'],
                    $sbu['old_count'],
                ]);
            }
            SafeCsv::write($h, []);

            SafeCsv::write($h, ['PORTFOLIO JOB RANKING']);
            SafeCsv::write($h, ['Job Code', 'Job Name', 'SBU', 'Verdict', 'Client Received (INR)', 'HO -> Zone (INR)', 'Vendor Paid (INR)', 'Effective Profit/(Loss) (INR)', 'Margin %', 'Bank Paid (INR)', 'Bank Rejected (INR)', 'Auto-BRS Cleared (INR)', 'Days Lapsed', 'Remaining Cost (INR)', 'Fresh Cash Needed (INR)', 'Last Cash Date']);
            foreach ($brief['filtered_jobs'] as $job) {
                SafeCsv::write($h, [
                    $job['job_code'],
                    $job['job_name'],
                    $job['sbu'],
                    $job['verdict'],
                    $job['collections'],
                    $job['transfers'],
                    $job['paid_vendors'],
                    $job['effective_pnl'],
                    $job['margin_pct'] !== null ? number_format((float) $job['margin_pct'], 1) : 'N/A',
                    $job['bank_paid'],
                    $job['bank_rejected'],
                    $job['brs_cleared'],
                    $job['time_lapsed_days'],
                    $job['remaining_cost_to_complete'] ?? 'Baseline pending',
                    $job['net_cash_needed_to_finish'] ?? 'Baseline pending',
                    $job['activity_to'],
                ]);
            }

            fclose($h);
        }, 'management-portfolio-summary-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function search(Request $request, CeoExecutiveService $service)
    {
        $request->validate(['q' => 'nullable|string|max:100']);
        $brief = $service->buildPortfolioBrief($request->user(), null, $request->input('q'));

        return response()->json([
            'jobs' => array_slice(array_map(function ($job) {
                return [
                    'job_code' => $job['job_code'],
                    'job_name' => $job['job_name'],
                    'sbu' => $job['sbu'],
                    'collections' => $job['collections'],
                    'transfers' => $job['transfers'],
                    'paid_vendors' => $job['paid_vendors'],
                    'effective_pnl' => $job['effective_pnl'],
                    'verdict' => $job['verdict'],
                    'verdict_tone' => $job['verdict_tone'],
                    'job_url' => $job['ceo_job_url'],
                ];
            }, $brief['filtered_jobs']), 0, 12),
        ]);
    }

    public function job(Request $request, CeoExecutiveService $service, string $job)
    {
        $report = CashFlowReport::visible($request->user())
            ->where('job_code', $job)
            ->latestPeriod()
            ->firstOrFail();

        $dates = $this->dateRange($request, $report);
        $brief = $service->buildJobBrief($report, $dates['from'], $dates['to']);

        $allJobs = CashFlowReport::currentJobs($request->user())
            ->orderBy('job_code')
            ->limit(40)
            ->get(['job_code', 'job_name', 'sbu']);

        return view('ceo.show', [
            'report' => $report,
            'dates' => $dates,
            'brief' => $brief,
            'quickJobs' => $allJobs,
        ]);
    }

    public function export(Request $request, CeoExecutiveService $service, string $job)
    {
        $report = CashFlowReport::visible($request->user())
            ->where('job_code', $job)
            ->latestPeriod()
            ->firstOrFail();

        $dates = $this->dateRange($request, $report);
        $brief = $service->buildJobBrief($report, $dates['from'], $dates['to']);
        $exec = $brief['executive'];
        $dec = $brief['decision'];
        $xm = $brief['cross_module'];

        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'ceo_job_brief_exported',
            'entity_type' => 'job_cash_flow_report',
            'entity_id' => $report->id,
            'metadata' => ['job_code' => $report->job_code, 'from' => $dates['from'], 'to' => $dates['to']],
        ]);

        return response()->streamDownload(function () use ($report, $dates, $brief, $exec, $dec, $xm) {
            $h = fopen('php://output', 'wb');
            fwrite($h, "\xEF\xBB\xBF");

            $effectiveSbu = $brief['sbu_mapping']['sbu_name'] ?? $report->sbu;
            SafeCsv::write($h, ['MANAGEMENT DASHBOARD JOB BRIEF']);
            SafeCsv::write($h, ['Job Code', $report->job_code, 'Job Name', $report->job_name, 'SBU', $effectiveSbu]);
            SafeCsv::write($h, ['Activity Window', $dates['from'].' to '.$dates['to'], 'Executive Verdict', $dec['headline_verdict']]);
            SafeCsv::write($h, ['Guidance', $dec['recommendation']]);
            SafeCsv::write($h, ['Client Cash Received (INR)', $brief['data']['totals']['collections'], 'HO to Zone Transfers (INR)', $brief['data']['totals']['transfers'], 'Disbursed to Vendors (INR)', $brief['data']['totals']['positive_expenses']]);
            SafeCsv::write($h, ['Operating Cash Surplus (INR)', $exec['cash_margin'], 'Projected Contract P&L Without Claims (INR)', $dec['pnl_without_claims'] ?? 'Baseline pending', 'With Claims (INR)', $dec['pnl_with_claims'] ?? 'Baseline pending']);
            SafeCsv::write($h, ['Bank Confirmed Paid (INR)', $xm['bank_paid'], 'Auto-BRS Statement Cleared (INR)', $xm['brs_cleared'], 'Remaining Cost to Finish (INR)', $exec['remaining_cost_to_complete'] ?? 'Baseline pending']);
            SafeCsv::write($h, []);

            SafeCsv::write($h, ['Section', 'Date', 'Party / Customer / Vendor', 'Reference / Invoice / Cheque', 'Zone Bank', 'Amount (INR)', 'Bank / BRS Status']);
            foreach ($brief['client_receipts'] as $row) {
                SafeCsv::write($h, ['Client Receipt', $row['date'], $row['customer'], $row['invoice_number'], '', $row['amount'], 'Received']);
            }
            foreach ($brief['ho_transfers'] as $row) {
                SafeCsv::write($h, ['HO to Zone Transfer', $row['date'], $row['party_name'], $row['invoice_number'], $row['zone_bank_code'], $row['amount'], $row['link_status_label']]);
            }
            foreach ($brief['vendor_disbursements'] as $row) {
                SafeCsv::write($h, ['Vendor Disbursement', $row['date'], $row['vendor'], ($row['cheque_number'] ? $row['cheque_number'].' / ' : '').$row['invoice_number'], '', $row['amount'], $row['link_status_label']]);
            }

            fclose($h);
        }, 'management-brief-'.$report->job_code.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function dateRange(Request $request, CashFlowReport $report): array
    {
        $min = min($report->period_from->toDateString(), $report->activity_from->toDateString());
        $max = max($report->period_to->toDateString(), $report->activity_to->toDateString());

        $request->validate([
            'date_from' => 'nullable|date_format:Y-m-d|after_or_equal:'.$min.'|before_or_equal:'.$max,
            'date_to' => 'nullable|date_format:Y-m-d|after_or_equal:'.$min.'|before_or_equal:'.$max,
        ]);

        $from = $request->filled('date_from') ? $request->date_from : $min;
        $to = $request->filled('date_to') ? $request->date_to : $max;
        if ($from > $to) {
            throw ValidationException::withMessages(['date_to' => 'End date must be on or after start date.']);
        }

        return ['from' => $from, 'to' => $to, 'min' => $min, 'max' => $max];
    }
}
