<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Modules\JobCashFlow\Models\CashFlowDeltaLog;
use App\Modules\JobCashFlow\Models\CashFlowJobProfile;
use App\Modules\JobCashFlow\Models\CashFlowLine;
use App\Modules\JobCashFlow\Models\CashFlowReport;
use App\Modules\JobCashFlow\Models\CashFlowSyncState;
use App\Modules\JobCashFlow\Models\JobSbuMapping;
use App\Modules\JobCashFlow\Services\CashFlowAnalytics;
use App\Modules\JobCashFlow\Services\CashFlowBaselineImport;
use App\Modules\JobCashFlow\Services\CashFlowBatchImport;
use App\Modules\JobCashFlow\Services\CashFlowConsolidatedImport;
use App\Modules\JobCashFlow\Services\CashFlowImport;
use App\Modules\JobCashFlow\Services\IncrementalSyncService;
use App\Modules\JobCashFlow\Services\JobSbuMappingImport;
use App\Services\JobModuleLinkService;
use App\Services\StreamingXlsx;
use App\Support\SafeCsv;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Reader\Exception;

class JobCashFlowController extends Controller
{
    public function index(Request $request, CashFlowAnalytics $analytics)
    {
        $request->validate(['job' => 'nullable|string|max:60', 'q' => 'nullable|string|max:100']);
        $version = $this->version($request);
        $jobsQuery = CashFlowReport::currentJobs($request->user());
        if ($request->filled('job')) {
            $jobsQuery->where('job_code', $request->job);
        }
        if ($request->filled('q')) {
            $search = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($request->q)).'%';
            $mappedCodes = JobSbuMapping::whereRaw("sbu_name LIKE ? ESCAPE '!'", [$search])
                ->orWhereRaw("location LIKE ? ESCAPE '!'", [$search])
                ->orWhereRaw("client_name LIKE ? ESCAPE '!'", [$search])
                ->pluck('job_code')
                ->all();
            $jobsQuery->where(function ($q) use ($search, $mappedCodes) {
                $q->whereRaw("job_code LIKE ? ESCAPE '!'", [$search])
                    ->orWhereRaw("job_name LIKE ? ESCAPE '!'", [$search])
                    ->orWhereRaw("sbu LIKE ? ESCAPE '!'", [$search]);
                if ($mappedCodes !== []) {
                    $q->orWhereIn('job_code', $mappedCodes);
                }
            });
        }

        $jobs = $jobsQuery->orderBy('job_code')->paginate(12)->withQueryString();
        $jobSummaries = $analytics->summarizeReports($jobs->getCollection());
        $sbuMap = JobSbuMapping::forJobCodes($jobs->pluck('job_code')->unique());

        $profilesByOwnerJob = collect();
        if ($jobs->isNotEmpty()) {
            $profilesByOwnerJob = CashFlowJobProfile::whereIn('job_code', $jobs->pluck('job_code')->unique())
                ->whereIn('user_id', $jobs->pluck('user_id')->unique())
                ->get()
                ->keyBy(fn (CashFlowJobProfile $p) => $p->user_id.':'.$p->job_code);
        }

        $selectedReport = null;
        $selectedData = null;
        $selectedDates = null;
        $selectedProfile = null;
        if (($request->filled('job') || $request->filled('q') || $jobs->total() === 1) && $jobs->total() === 1) {
            $selectedReport = $jobs->first();
            $selectedDates = $this->filters($request, $selectedReport);
            $selectedData = $analytics->build($selectedReport, $selectedDates['from'], $selectedDates['to']);
            $selectedProfile = $profilesByOwnerJob->get($selectedReport->user_id.':'.$selectedReport->job_code);
            $selectedData['executive'] = $analytics->buildExecutiveMetrics($selectedReport, $selectedData, $selectedProfile);
        }

        $portfolioData = null;
        $ceoPortfolio = null;
        if ($selectedReport === null && $jobs->isNotEmpty()) {
            $allPortfolioReports = $jobs->total() === $jobs->count()
                ? $jobs->getCollection()
                : (clone $jobsQuery)->orderBy('job_code')->get();
            $allPortfolioSummaries = $jobs->total() === $jobs->count()
                ? $jobSummaries
                : $analytics->summarizeReports($allPortfolioReports);
            $portfolioData = $analytics->buildPortfolioSummary($allPortfolioReports, $allPortfolioSummaries);
            $ceoPortfolio = $analytics->buildCeoPortfolioExecutive($request->user(), $allPortfolioReports);
        }

        return view('cash-flow.index', [
            'jobs' => $jobs,
            'jobSummaries' => $jobSummaries,
            'sbuMap' => $sbuMap,
            'profilesByOwnerJob' => $profilesByOwnerJob,
            'selectedReport' => $selectedReport,
            'selectedData' => $selectedData,
            'selectedDates' => $selectedDates,
            'selectedProfile' => $selectedProfile,
            'portfolioData' => $portfolioData,
            'ceoPortfolio' => $ceoPortfolio,
            'updatesVersion' => $version,
        ]);
    }

    public function search(Request $request, CashFlowAnalytics $analytics)
    {
        $request->validate(['q' => 'nullable|string|max:100']);
        $query = CashFlowReport::currentJobs($request->user());
        if ($request->filled('q')) {
            $search = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($request->q)).'%';
            $mappedCodes = JobSbuMapping::whereRaw("sbu_name LIKE ? ESCAPE '!'", [$search])
                ->orWhereRaw("location LIKE ? ESCAPE '!'", [$search])
                ->orWhereRaw("client_name LIKE ? ESCAPE '!'", [$search])
                ->pluck('job_code')
                ->all();
            $query->where(function ($q) use ($search, $mappedCodes) {
                $q->whereRaw("job_code LIKE ? ESCAPE '!'", [$search])
                    ->orWhereRaw("job_name LIKE ? ESCAPE '!'", [$search])
                    ->orWhereRaw("sbu LIKE ? ESCAPE '!'", [$search]);
                if ($mappedCodes !== []) {
                    $q->orWhereIn('job_code', $mappedCodes);
                }
            });
        }

        $reports = $query->orderBy('job_code')->limit(12)->get();
        $summaries = $analytics->summarizeReports($reports);
        $sbuMap = JobSbuMapping::forJobCodes($reports->pluck('job_code')->unique());

        return response()->json([
            'jobs' => $reports->map(function (CashFlowReport $report) use ($summaries, $sbuMap) {
                $summary = $summaries[$report->id] ?? [];

                return [
                    'job_code' => $report->job_code,
                    'job_name' => $report->job_name,
                    'sbu' => ($sbuMap[$report->job_code] ?? null)?->sbu_name ?: $report->sbu,
                    'period' => $report->period_from->format('d M Y').' – '.$report->period_to->format('d M Y'),
                    'activity_to' => $report->activity_to->format('d M Y'),
                    'collections' => $summary['collections'] ?? '0.00',
                    'transfers' => $summary['transfers'] ?? '0.00',
                    'invoiced_net' => $summary['invoiced_net'] ?? '0.00',
                    'positive_expenses' => $summary['positive_expenses'] ?? '0.00',
                    'expenses' => $summary['expenses'] ?? '0.00',
                    'closing' => $summary['closing'] ?? ($report->calculated_closing ?? '0.00'),
                    'receiving_status' => $summary['receiving_status'] ?? '',
                    'payables_status' => $summary['payables_status'] ?? '',
                    'index_url' => route('cash-flow.index', ['job' => $report->job_code]),
                    'job_url' => route('cash-flow.job', $report->job_code),
                ];
            })->values(),
        ]);
    }

    private function version(Request $request, ?string $job = null): string
    {
        $stats = CashFlowReport::visible($request->user())->when($job !== null, fn ($q) => $q->where('job_code', $job))
            ->selectRaw('COUNT(*) as report_count, COALESCE(MAX(id), 0) as latest_upload')->first();
        abort_if($job !== null && (int) $stats->report_count === 0, 404);

        return $stats->report_count.':'.$stats->latest_upload;
    }

    public function updates(Request $request, ?string $job = null)
    {
        $isBrowserDocument = $request->header('Sec-Fetch-Dest') === 'document'
            || $request->header('Sec-Fetch-Mode') === 'navigate';

        if ($isBrowserDocument && ! $request->ajax()) {
            return redirect()->route($job !== null ? 'cash-flow.job' : 'cash-flow.index', $job !== null ? ['job' => $job] : []);
        }

        return response()->json(['version' => $this->version($request, $job)]);
    }

    public function job(Request $request, CashFlowAnalytics $analytics, string $job)
    {
        $version = $this->version($request, $job);
        $reports = CashFlowReport::visible($request->user())->where('job_code', $job);
        $report = (clone $reports)->latestPeriod()->firstOrFail();

        return $this->renderReport($request, $report, $analytics, [
            'jobContext' => true, 'dashboardUrl' => route('cash-flow.job', $job), 'updatesVersion' => $version,
            'jobReports' => $reports->snapshots()->latest('id')->paginate(10, ['*'], 'history_page')->withQueryString(),
        ]);
    }

    public function store(Request $request, CashFlowImport $importer, ?string $job = null)
    {
        if ($job !== null) {
            $this->version($request, $job);
        }
        $request->validate([
            'file' => 'required|file|max:25600|extensions:xlsx,xls|mimes:xlsx,xls,application/octet-stream,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/html,text/plain',
        ]);
        if (! in_array(strtolower($request->file('file')->getClientOriginalExtension()), ['xlsx', 'xls'], true)) {
            return back()->withErrors(['file' => 'Upload the original XLSX or XLS report.']);
        }
        try {
            $report = $importer->import($request->user(), $request->file('file'), $job);
        } catch (\RuntimeException|Exception $e) {
            return back()->withErrors(['file' => $e->getMessage()]);
        }

        return redirect()->route('cash-flow.job', $report->job_code)
            ->with('uploaded_cash_flow_report', $report->id)
            ->with('success', 'Upload complete for job '.$report->job_code.'. The dashboard shows the newest reporting period; previous reports remain in upload history.');
    }

    public function storeBatch(Request $request, CashFlowBatchImport $batchImporter)
    {
        $request->validate([
            'files' => 'required|array|min:1|max:200',
            'files.*' => 'required|file|max:25600|extensions:xlsx,xls,zip|mimes:xlsx,xls,zip,application/octet-stream,application/zip,application/x-zip-compressed,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/html,text/plain',
        ]);

        $res = $batchImporter->importFiles($request->user(), $request->file('files'));
        $msg = 'Batch import finished: '.$res['imported'].' imported, '.$res['reused'].' reused across '.count($res['jobs']).' job(s).';
        if ($res['failed'] > 0) {
            $firstErr = $res['errors'][0]['file'].': '.$res['errors'][0]['message'];

            return back()->with('success', $msg)->withErrors(['batch_files' => $res['failed'].' workbook(s) failed (first: '.$firstErr.').']);
        }

        return back()->with('success', $msg);
    }

    public function storeConsolidated(Request $request, CashFlowConsolidatedImport $importer, CashFlowImport $singleImporter)
    {
        try {
            $request->validate([
                'file' => 'required|file|max:25600|extensions:csv,xlsx,xls|mimes:csv,txt,xlsx,xls,html,text/html,text/plain,application/octet-stream,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ]);
        } catch (ValidationException $e) {
            return back()->withErrors(['consolidated_file' => $e->validator->errors()->first()]);
        }

        $uploaded = $request->file('file');
        try {
            if ($report = $this->tryImportStandardBnrWorkbook($request->user(), $uploaded, $singleImporter)) {
                return redirect()->route('cash-flow.job', $report->job_code)
                    ->with('uploaded_cash_flow_report', $report->id)
                    ->with('success', 'Detected standard BNR workbook and imported job '.$report->job_code.' cleanly.');
            }
            $res = $importer->import($request->user(), $uploaded);
        } catch (\Throwable $e) {
            return back()->withErrors(['consolidated_file' => $e->getMessage()]);
        }

        return back()->with('success', 'Consolidated feed processed: '.$res['jobs_created'].' job(s) created, '.$res['jobs_reused'].' reused across '.number_format($res['lines']).' detail rows.');
    }

    private function tryImportStandardBnrWorkbook(\App\Models\User $user, \Illuminate\Http\UploadedFile $uploaded, CashFlowImport $singleImporter): ?CashFlowReport
    {
        $ext = strtolower($uploaded->getClientOriginalExtension());
        if (! in_array($ext, ['xlsx', 'xls'], true)) {
            return null;
        }
        $firstRows = app(\App\Services\ErpWorkbook::class)->rows($uploaded);
        $firstCell = strtoupper(trim((string) ($firstRows[0][0] ?? '')));
        if (! str_contains($firstCell, 'BNR CASH FLOW REPORT')) {
            return null;
        }

        return $singleImporter->import($user, $uploaded);
    }

    public function storeBaselines(Request $request, CashFlowBaselineImport $importer)
    {
        try {
            $request->validate([
                'file' => 'required|file|max:10240|extensions:csv,xlsx,xls|mimes:csv,txt,xlsx,xls,html',
            ]);
        } catch (ValidationException $e) {
            return back()->withErrors(['baseline_file' => $e->validator->errors()->first()]);
        }

        try {
            $res = $importer->import($request->user(), $request->file('file'));
        } catch (\Throwable $e) {
            return back()->withErrors(['baseline_file' => $e->getMessage()]);
        }

        return back()->with('success', 'Management baselines updated for '.$res['updated'].' job(s).');
    }

    public function template(Request $request, string $kind)
    {
        abort_unless(in_array($kind, ['consolidated', 'baseline', 'sbu', 'delta'], true), 404);
        $request->validate(['format' => 'nullable|in:csv,xlsx']);

        if ($kind === 'consolidated') {
            $headers = CashFlowConsolidatedImport::REQUIRED_HEADERS;
            $sample = ['71001', 'IOCL Vallur Pipeline', 'Piping SBU', '2026-04-01', '2026-11-30', '0.00', 'collection', 'CL-2026-01', '2026-05-10', 'IOCL Chennai', '', '', '', '2026-05-12', '2500000.00'];
        } elseif ($kind === 'sbu') {
            $headers = JobSbuMappingImport::TEMPLATE_HEADERS;
            $sample = ['71001', 'Addl. GM(WORKS) / HEAD (SBU-III)', 'Vallur Pipeline', 'Indian Oil Corp. Ltd.'];
        } elseif ($kind === 'delta') {
            $headers = array_merge(['erp_line_id'], IncrementalSyncService::DELTA_HEADERS);
            $sample = ['AP-CHK-900123', '71001', 'expense', 'INV-2026-099', '2026-11-28', 'Steel Fabricators Ltd', '450000.00', 'CHQ778899', '', '2026-11-30', '450000.00'];
        } else {
            $headers = CashFlowBaselineImport::HEADERS;
            $sample = ['71001', '120000000.00', '96000000.00', '2025-04-01', '2026-12-31', '2027-02-28', '', '62.50', '4500000.00', 'Variation claim under review'];
        }

        if ($request->input('format') === 'xlsx') {
            $path = tempnam(storage_path('app'), 'cf-tpl-');
            try {
                app(StreamingXlsx::class)->write($path, $headers, [$sample]);
            } catch (\Throwable $e) {
                @unlink($path);
                throw $e;
            }

            return response()->download($path, 'cash_flow_'.$kind.'_template.xlsx', [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])->deleteFileAfterSend(true);
        }

        return response()->streamDownload(function () use ($headers, $sample) {
            $out = fopen('php://output', 'wb');
            SafeCsv::write($out, $headers);
            SafeCsv::write($out, $sample);
            fclose($out);
        }, 'cash_flow_'.$kind.'_template.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function sbuIndex(Request $request)
    {
        $request->validate(['q' => 'nullable|string|max:100', 'sbu' => 'nullable|string|max:190']);

        $query = JobSbuMapping::query();
        if ($request->filled('sbu')) {
            $query->where('sbu_name', $request->sbu);
        }
        if ($request->filled('q')) {
            $search = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($request->q)).'%';
            $query->where(fn ($q) => $q->whereRaw("job_code LIKE ? ESCAPE '!'", [$search])
                ->orWhereRaw("sbu_name LIKE ? ESCAPE '!'", [$search])
                ->orWhereRaw("location LIKE ? ESCAPE '!'", [$search])
                ->orWhereRaw("client_name LIKE ? ESCAPE '!'", [$search]));
        }

        $mappings = $query->orderBy('job_code')->paginate(50)->withQueryString();

        $sbuCounts = JobSbuMapping::selectRaw('sbu_name, COUNT(*) as jobs_count')
            ->groupBy('sbu_name')
            ->orderBy('sbu_name')
            ->get();

        $activeJobCodes = CashFlowReport::currentJobs($request->user())
            ->pluck('job_code')
            ->flip()
            ->all();

        return view('cash-flow.sbu-mappings', [
            'mappings' => $mappings,
            'sbuCounts' => $sbuCounts,
            'totalMapped' => $sbuCounts->sum('jobs_count'),
            'activeJobCodes' => $activeJobCodes,
        ]);
    }

    public function sbuStore(Request $request)
    {
        $data = $request->validate([
            'job_code' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9_-]{1,60}$/D'],
            'sbu_name' => 'required|string|max:190',
            'location' => 'nullable|string|max:255',
            'client_name' => 'nullable|string|max:255',
        ]);

        $mapping = JobSbuMapping::updateOrCreate(
            ['job_code' => trim($data['job_code'])],
            [
                'sbu_name' => trim((string) preg_replace('/\s+/u', ' ', $data['sbu_name'])),
                'location' => isset($data['location']) && trim($data['location']) !== '' ? trim($data['location']) : null,
                'client_name' => isset($data['client_name']) && trim($data['client_name']) !== '' ? trim($data['client_name']) : null,
                'updated_by' => $request->user()->id,
            ]
        );

        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'job_sbu_mapping_saved',
            'entity_type' => 'job_sbu_mapping',
            'entity_id' => $mapping->id,
            'metadata' => ['job_code' => $mapping->job_code, 'sbu_name' => $mapping->sbu_name],
        ]);

        return back()->with('success', 'Saved SBU mapping: Job '.$mapping->job_code.' → '.$mapping->sbu_name.'.');
    }

    public function sbuImport(Request $request, JobSbuMappingImport $importer)
    {
        try {
            $request->validate([
                'file' => 'required|file|max:10240|extensions:csv,xlsx,xls|mimes:csv,txt,xlsx,xls,html',
            ]);
        } catch (ValidationException $e) {
            return back()->withErrors(['sbu_file' => $e->validator->errors()->first()]);
        }

        try {
            $res = $importer->importUploaded($request->user(), $request->file('file'));
        } catch (\Throwable $e) {
            return back()->withErrors(['sbu_file' => $e->getMessage()]);
        }

        return back()->with('success', 'Imported '.$res['upserted'].' Job → SBU mappings across '.$res['sbu_count'].' SBU(s).');
    }

    public function incrementalIndex(Request $request, IncrementalSyncService $sync)
    {
        $request->validate([
            'tier' => 'nullable|in:all,high,normal,dormant',
            'q' => 'nullable|string|max:100',
        ]);

        $user = $request->user();
        if (! CashFlowSyncState::where('user_id', $user->id)->exists() && (CashFlowReport::currentJobs($user)->exists() || JobSbuMapping::exists())) {
            $sync->recomputePriorities($user);
        }

        $tierCountsRaw = CashFlowSyncState::where('user_id', $user->id)
            ->selectRaw('priority_tier, COUNT(*) as cnt')
            ->groupBy('priority_tier')
            ->pluck('cnt', 'priority_tier')
            ->all();

        $tierCounts = [
            'high' => (int) ($tierCountsRaw['high'] ?? 0),
            'normal' => (int) ($tierCountsRaw['normal'] ?? 0),
            'dormant' => (int) ($tierCountsRaw['dormant'] ?? 0),
        ];
        $totalStates = array_sum($tierCounts);

        $query = CashFlowSyncState::where('user_id', $user->id);
        $tier = $request->input('tier', 'all');
        if (in_array($tier, ['high', 'normal', 'dormant'], true)) {
            $query->where('priority_tier', $tier);
        }
        if ($request->filled('q')) {
            $search = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($request->q)).'%';
            $mappedCodes = JobSbuMapping::whereRaw("sbu_name LIKE ? ESCAPE '!'", [$search])
                ->orWhereRaw("location LIKE ? ESCAPE '!'", [$search])
                ->orWhereRaw("client_name LIKE ? ESCAPE '!'", [$search])
                ->pluck('job_code')
                ->all();
            $query->where(function ($q) use ($search, $mappedCodes) {
                $q->whereRaw("job_code LIKE ? ESCAPE '!'", [$search])
                    ->orWhereRaw("priority_reason LIKE ? ESCAPE '!'", [$search]);
                if ($mappedCodes !== []) {
                    $q->orWhereIn('job_code', $mappedCodes);
                }
            });
        }

        $states = $query->orderByRaw("CASE priority_tier WHEN 'high' THEN 1 WHEN 'normal' THEN 2 ELSE 3 END")
            ->orderBy('job_code')
            ->paginate(40)
            ->withQueryString();

        $sbuMap = JobSbuMapping::forJobCodes($states->pluck('job_code')->unique());
        $logs = CashFlowDeltaLog::where('user_id', $user->id)->latest('id')->limit(15)->get();

        return view('cash-flow.incremental', [
            'states' => $states,
            'sbuMap' => $sbuMap,
            'logs' => $logs,
            'tierCounts' => $tierCounts,
            'totalStates' => $totalStates,
            'activeTier' => $tier,
            'searchQ' => (string) $request->input('q', ''),
            'reductionPct' => $totalStates > 0 ? round((1 - ($tierCounts['high'] / $totalStates)) * 100, 1) : 0.0,
            'oracleConfigured' => trim((string) config('bankfiles.oracle_sync.endpoint', '')) !== '',
            'pipelineHealth' => app(\App\Modules\JobCashFlow\Services\AutomationHealthService::class)->inspect(),
        ]);
    }

    public function incrementalRecompute(Request $request, IncrementalSyncService $sync)
    {
        $counts = $sync->recomputePriorities($request->user());

        return back()->with('success', 'Refreshed priorities across '.$counts['total'].' jobs: '.$counts['high'].' High (Daily), '.$counts['normal'].' Normal (Weekly), '.$counts['dormant'].' Dormant.');
    }

    public function incrementalDelta(Request $request, IncrementalSyncService $sync, CashFlowImport $singleImporter)
    {
        try {
            $request->validate([
                'file' => 'required|file|max:25600|extensions:csv,xlsx,xls|mimes:csv,txt,xlsx,xls,html,text/html,text/plain,application/octet-stream,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ]);
        } catch (ValidationException $e) {
            return back()->withErrors(['delta_file' => $e->validator->errors()->first()]);
        }

        $uploaded = $request->file('file');
        try {
            if ($report = $this->tryImportStandardBnrWorkbook($request->user(), $uploaded, $singleImporter)) {
                $sync->recomputePriorities($request->user());

                return back()->with('success', 'Detected standard BNR workbook and imported job '.$report->job_code.' cleanly.');
            }
            $res = $sync->importDeltaFile($request->user(), $uploaded, 'delta_file');
        } catch (\Throwable $e) {
            return back()->withErrors(['delta_file' => $e->getMessage()]);
        }

        return back()->with('success', 'Incremental delta applied across '.$res['jobs_updated'].' job(s): '.$res['rows_inserted'].' new entries merged, '.$res['rows_skipped_duplicate'].' duplicate(s) safely skipped.');
    }

    public function incrementalSyncNow(Request $request, IncrementalSyncService $sync)
    {
        try {
            $res = $sync->pullFromConfiguredEndpoint($request->user());
        } catch (\Throwable $e) {
            return back()->withErrors(['oracle_sync' => $e->getMessage()]);
        }

        $tiers = $sync->recomputePriorities($request->user());
        if (! $res['configured']) {
            return back()->with('success', 'Oracle REST endpoint not configured yet (set ORACLE_CASH_FLOW_ENDPOINT in .env). Recomputed priorities across '.$tiers['total'].' jobs.');
        }

        return back()->with('success', 'Oracle incremental pull completed: '.$res['jobs_updated'].' job(s), '.$res['rows_inserted'].' new entries merged, '.$res['rows_skipped_duplicate'].' duplicate(s) skipped.');
    }

    public function incrementalPriorityExport(Request $request)
    {
        $request->validate(['tier' => 'nullable|in:all,high,normal,dormant']);
        $tier = $request->input('tier', 'high');
        $lookback = max(1, min(30, (int) config('bankfiles.oracle_sync.lookback_days', 3)));

        $query = CashFlowSyncState::where('user_id', $request->user()->id);
        if (in_array($tier, ['high', 'normal', 'dormant'], true)) {
            $query->where('priority_tier', $tier);
        }

        $rows = $query->orderByRaw("CASE priority_tier WHEN 'high' THEN 1 WHEN 'normal' THEN 2 ELSE 3 END")
            ->orderBy('job_code')
            ->get();
        $sbuMap = JobSbuMapping::forJobCodes($rows->pluck('job_code')->unique());

        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'cash_flow_priority_list_exported',
            'metadata' => ['tier' => $tier, 'count' => $rows->count()],
        ]);

        return response()->streamDownload(function () use ($rows, $sbuMap, $lookback) {
            $h = fopen('php://output', 'wb');
            fwrite($h, "\xEF\xBB\xBF");
            SafeCsv::write($h, ['Job Code', 'SBU', 'Location', 'Refresh Tier', 'Reason', 'Last Delta Date', 'Suggested Oracle Extract From', 'Last Synced At']);
            foreach ($rows as $row) {
                $mapped = $sbuMap[$row->job_code] ?? null;
                $extractFrom = $row->last_delta_date
                    ? $row->last_delta_date->copy()->subDays($lookback)->toDateString()
                    : now()->subDays(30)->toDateString();
                SafeCsv::write($h, [
                    $row->job_code,
                    $mapped?->sbu_name ?? '',
                    $mapped?->location ?? '',
                    CashFlowSyncState::TIERS[$row->priority_tier] ?? $row->priority_tier,
                    $row->priority_reason ?? '',
                    $row->last_delta_date?->toDateString() ?? '',
                    $extractFrom,
                    $row->last_synced_at?->format('Y-m-d H:i:s') ?? 'Never',
                ]);
            }
            fclose($h);
        }, 'priority-refresh-jobs-'.$tier.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function authorizeReport(Request $request, CashFlowReport $report): void
    {
        abort_unless($request->user()->canViewAllData() || $report->user_id === $request->user()->id, 403);
    }

    private function filters(Request $request, CashFlowReport $report): array
    {
        $min = min($report->period_from->toDateString(), $report->activity_from->toDateString());
        $max = max($report->period_to->toDateString(), $report->activity_to->toDateString());
        $request->validate(['date_from' => 'nullable|date_format:Y-m-d|after_or_equal:'.$min.'|before_or_equal:'.$max,
            'date_to' => 'nullable|date_format:Y-m-d|after_or_equal:'.$min.'|before_or_equal:'.$max,
            'kind' => 'nullable|in:collection,transfer,expense', 'sign' => 'nullable|in:positive,negative,zero', 'q' => 'nullable|string|max:100',
            'sort' => 'nullable|in:source_row,flow_date,amount,party_name', 'direction' => 'nullable|in:asc,desc']);
        $from = $request->filled('date_from') ? $request->date_from : $min;
        $to = $request->filled('date_to') ? $request->date_to : $max;
        if ($from > $to) {
            throw ValidationException::withMessages(['date_to' => 'End date must be on or after start date.']);
        }

        return ['from' => $from, 'to' => $to, 'min' => $min, 'max' => $max];
    }

    private function entries(Request $request, CashFlowReport $report, array $dates)
    {
        $query = $report->lines()->whereBetween('flow_date', [$dates['from'], $dates['to']]);
        if ($request->filled('kind')) {
            $query->where('kind', $request->kind);
        }
        if ($request->filled('sign')) {
            $query->where('amount', ['positive' => '>', 'negative' => '<', 'zero' => '='][$request->sign], 0);
        }
        if ($request->filled('q')) {
            $search = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $request->q).'%';
            $query->where(fn ($q) => $q->whereRaw("invoice_number LIKE ? ESCAPE '!'", [$search])->orWhereRaw("party_name LIKE ? ESCAPE '!'", [$search])->orWhereRaw("cheque_number LIKE ? ESCAPE '!'", [$search]));
        }

        return $query->orderBy($request->input('sort') ?: 'source_row', $request->input('direction') ?: 'asc')->orderBy('id');
    }

    public function show(Request $request, CashFlowReport $report, CashFlowAnalytics $analytics)
    {
        $this->authorizeReport($request, $report);

        return $this->renderReport($request, $report, $analytics);
    }

    public function syncLinks(Request $request, JobModuleLinkService $linker)
    {
        abort_unless($request->user()->hasAccess('cash-flow.import'), 403);
        $owners = $request->user()->canViewAllData()
            ? CashFlowReport::distinct()->pluck('user_id')->all()
            : [$request->user()->id];

        $totals = ['lines_checked' => 0, 'bank_linked' => 0, 'brs_cleared' => 0, 'erp_linked' => 0, 'jobs_tagged' => 0];
        foreach ($owners as $ownerId) {
            $res = $linker->syncOwner((int) $ownerId);
            foreach ($totals as $k => $v) {
                $totals[$k] += $res[$k] ?? 0;
            }
        }

        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'job_module_links_synced',
            'metadata' => $totals,
        ]);

        return back()->with('success', 'Cross-module sync finished: '.$totals['bank_linked'].' bank payouts and '.$totals['brs_cleared'].' BRS statement clearances linked across '.$totals['lines_checked'].' disbursement rows.');
    }

    public function saveProfile(Request $request, string $job)
    {
        $report = CashFlowReport::visible($request->user())->where('job_code', $job)->latestPeriod()->firstOrFail();
        $this->authorizeReport($request, $report);

        $validated = $request->validate([
            'contract_value' => 'nullable|numeric|min:0|max:99999999999999.99',
            'budgeted_cost' => 'nullable|numeric|min:0|max:99999999999999.99',
            'planned_start_date' => 'nullable|date_format:Y-m-d',
            'planned_end_date' => 'nullable|date_format:Y-m-d'.($request->filled('planned_start_date') ? '|after_or_equal:planned_start_date' : ''),
            'forecast_end_date' => 'nullable|date_format:Y-m-d'.($request->filled('planned_start_date') ? '|after_or_equal:planned_start_date' : ''),
            'actual_end_date' => 'nullable|date_format:Y-m-d'.($request->filled('planned_start_date') ? '|after_or_equal:planned_start_date' : ''),
            'progress_percent' => 'nullable|numeric|min:0|max:100',
            'recoverable_claims' => 'nullable|numeric|min:0|max:99999999999999.99',
            'notes' => 'nullable|string|max:2000',
        ]);

        $profile = CashFlowJobProfile::updateOrCreate(
            ['user_id' => $report->user_id, 'job_code' => $report->job_code],
            array_merge($validated, ['updated_by' => $request->user()->id])
        );

        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'cash_flow_profile_updated',
            'entity_type' => 'job_cash_flow_profile',
            'entity_id' => $profile->id,
            'metadata' => ['job_code' => $report->job_code],
        ]);

        return back()->with('success', 'Management targets, schedule and recovery baseline saved for job '.$report->job_code.'.');
    }

    private function renderReport(Request $request, CashFlowReport $report, CashFlowAnalytics $analytics, array $context = [])
    {
        $dates = $this->filters($request, $report);
        $data = $analytics->build($report, $dates['from'], $dates['to']);
        $profile = CashFlowJobProfile::where('user_id', $report->user_id)->where('job_code', $report->job_code)->first();
        $data['executive'] = $analytics->buildExecutiveMetrics($report, $data, $profile);
        $related = CashFlowReport::visible($request->user())->snapshots()->where('job_code', $report->job_code)->where('period_from', $report->period_from)->where('period_to', $report->period_to)->where('id', '<>', $report->id)->count();

        return view('cash-flow.show', array_merge([
            'report' => $report,
            'profile' => $profile,
            'dates' => $dates,
            'data' => $data,
            'entries' => $this->entries($request, $report, $dates)
                ->with(['bankTransaction:id,bank_file_id,payment_ref_no,transaction_id,instrument_no,bank_status,import_status', 'statementLine:id,bank_statement_id,source_row,value_date,status', 'expectedPayment:id,reference,status'])
                ->paginate(50)->withQueryString(),
            'kinds' => CashFlowLine::KINDS,
            'related' => $related,
            'jobContext' => false,
            'dashboardUrl' => route('cash-flow.show', $report),
            'updatesVersion' => null,
            'jobReports' => null,
        ], $context));
    }

    public function download(Request $request, CashFlowReport $report)
    {
        $this->authorizeReport($request, $report);
        abort_unless(Storage::disk('local')->exists($report->stored_path), 404);
        AuditLog::create(['user_id' => $request->user()->id, 'action' => 'cash_flow_source_downloaded', 'entity_type' => 'job_cash_flow_report', 'entity_id' => $report->id]);

        return Storage::disk('local')->download($report->stored_path, $report->original_filename);
    }

    public function export(Request $request, CashFlowReport $report)
    {
        $this->authorizeReport($request, $report);
        $dates = $this->filters($request, $report);
        $query = $this->entries($request, $report, $dates);
        AuditLog::create(['user_id' => $request->user()->id, 'action' => 'cash_flow_exported', 'entity_type' => 'job_cash_flow_report', 'entity_id' => $report->id, 'metadata' => $request->only('date_from', 'date_to', 'kind', 'sign', 'q', 'sort', 'direction')]);

        return response()->streamDownload(function () use ($query, $report) {
            $h = fopen('php://output', 'wb');
            fwrite($h, "\xEF\xBB\xBF");
            SafeCsv::write($h, ['Report', 'Job code', 'Job name', 'Declared from', 'Declared to', 'Section', 'Source row', 'Invoice source row', 'Invoice number', 'Invoice date', 'Customer / vendor', 'Invoice amount (once per group)', 'Cheque number (source text)', 'Zone bank code', 'Cash activity date', 'Signed cash amount', 'Outside declared period']);
            foreach ($query->lazy(500) as $line) {
                SafeCsv::write($h, [$report->original_filename, $report->job_code, $report->job_name, $report->period_from->toDateString(), $report->period_to->toDateString(),
                    CashFlowLine::KINDS[$line->kind], $line->source_row, $line->invoice_source_row, $line->invoice_number, $line->invoice_date->toDateString(), $line->party_name, $line->invoice_amount,
                    $line->cheque_number, $line->zone_bank_code, $line->flow_date->toDateString(), $line->amount, $line->flow_date < $report->period_from || $line->flow_date > $report->period_to ? 'Yes' : 'No']);
            }
            fclose($h);
        }, 'cash-flow-'.$report->id.'-entries.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function destroy(Request $request, CashFlowReport $report, \App\Modules\JobCashFlow\Services\CashFlowTimelineMerger $merger)
    {
        $this->authorizeReport($request, $report);
        abort_unless($request->user()->hasAccess('cash-flow.import'), 403);
        if ($report->is_consolidated) {
            return back()->withErrors(['file' => 'Remove individual uploaded snapshots from Upload history instead of the combined timeline record.']);
        }

        $ownerId = (int) $report->user_id;
        $jobCode = $report->job_code;
        $filename = $report->original_filename;
        $storedPath = $report->stored_path;
        $reportId = $report->id;

        $report->delete();

        $stillReferenced = CashFlowReport::where('stored_path', $storedPath)->exists();
        if (! $stillReferenced && $storedPath && Storage::disk('local')->exists($storedPath)) {
            Storage::disk('local')->delete($storedPath);
        }

        $merger->syncJob($ownerId, $jobCode, true);

        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'cash_flow_snapshot_deleted',
            'entity_type' => 'job_cash_flow_report',
            'entity_id' => $reportId,
            'metadata' => ['job_code' => $jobCode, 'filename' => $filename],
        ]);

        $hasMore = CashFlowReport::visible($request->user())->where('job_code', $jobCode)->exists();
        if (! $hasMore) {
            return redirect()->route('cash-flow.index')->with('success', 'Snapshot '.$filename.' deleted and job '.$jobCode.' cleared.');
        }

        return redirect()->route('cash-flow.job', $jobCode)->with('success', 'Snapshot '.$filename.' removed; job '.$jobCode.' timeline recalculated.');
    }
}
