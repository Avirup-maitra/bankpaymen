@if($jobContext)
    <div class="cf-job-live"><span><b>{{ $report->is_consolidated ? 'Combined multi-period timeline' : 'Newest reporting period' }}</b> · Last cash activity {{ $report->activity_to->format('d M Y') }}</span><span>{{ $report->is_consolidated ? 'Updated' : 'Source uploaded' }} {{ $report->updated_at->format('d M Y H:i') }} {{ config('app.timezone') }}</span></div>
    <p class="muted cf-job-live-note">Uploading any period (new, earlier, or overlapping) automatically deduplicates rows and merges unique entries across the full timeline while keeping each source snapshot in Upload history.</p>
    <div class="notice cf-update-notice" data-cash-flow-update hidden role="status">A new upload is available. Your current selection has been kept. <a class="text-link" href="{{ route('cash-flow.job',$report->job_code) }}">Show updated job figures</a></div>
    @if(session('uploaded_cash_flow_report') && (int)session('uploaded_cash_flow_report')!==$report->id)
        @if($report->is_consolidated)
            <div class="notice">Uploaded report merged into the combined timeline ({{ $report->period_from->format('d M Y') }} – {{ $report->period_to->format('d M Y') }}, {{ number_format($report->line_count) }} unique rows) without duplicate entries. <a class="text-link" href="{{ route('cash-flow.show',session('uploaded_cash_flow_report')) }}">Inspect uploaded snapshot</a></div>
        @else
            <div class="notice">The uploaded file is saved in history. This dashboard remains on the newest reporting period. <a class="text-link" href="{{ route('cash-flow.show',session('uploaded_cash_flow_report')) }}">Open the uploaded report</a></div>
        @endif
    @endif
    @can('cash-flow.import')
    <details id="job-upload" class="report-panel cf-job-upload" @if($errors->has('file')) open @endif><summary>Upload a report for job {{ $report->job_code }}</summary>
        <p class="muted">The workbook must contain job code {{ $report->job_code }}. A report for another job will be rejected. Uploading different or overlapping periods automatically merges unique entries across all periods.</p>
        <form class="cf-upload" method="POST" action="{{ route('cash-flow.job.store',$report->job_code) }}" enctype="multipart/form-data">@csrf
            <label for="job-report-file">Job report workbook<input id="job-report-file" name="file" type="file" accept=".xlsx,.xls" required></label>
            <small>Original XLSX / XLS, one worksheet, maximum 25 MB.</small>
            <button class="button primary">Upload and refresh job</button>
        </form>
    </details>
    @endcan
@else
    <p class="muted">Saved report snapshot · Uploaded {{ $report->created_at->format('d M Y H:i') }} {{ config('app.timezone') }}. <a class="text-link" href="{{ route('cash-flow.job',$report->job_code) }}">Open the current job dashboard</a></p>
@endif
