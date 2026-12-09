<x-app-layout>
@push('styles')<link rel="stylesheet" href="{{ asset('css/job-cash-flow.css') }}?v={{ filemtime(public_path('css/job-cash-flow.css')) }}">@endpush
<div class="payment-overview cash-flow-workspace">
    <div class="overview-heading">
        <div>
            <p class="eyebrow">ORGANISATION STRUCTURE · MASTER REGISTRY</p>
            <h1>Job &amp; SBU Master Mapping ({{ number_format($totalMapped) }} Jobs)</h1>
            <p class="muted">Assign every Job Code to its governing SBU, Location and Client so Management Dashboard &amp; Job Cash Flow roll up Business Unit P&amp;L accurately.</p>
        </div>
        <div class="cf-actions">
            <a class="button secondary" href="{{ route('cash-flow.index') }}">← Job Cash Flow</a>
            @can('ceo.view')<a class="button primary" href="{{ route('ceo.index') }}">Open Management Dashboard ↗</a>@endcan
        </div>
    </div>

    @include('operations.messages')

    <div class="cf-intro">
        <section class="report-panel">
            <p class="eyebrow">BULK IMPORT · EXCEL / CSV</p>
            <h2>Upload Job &amp; SBU Master Workbook</h2>
            <p class="muted">Supports your exact <code>JOB, SBU, LOCATION, CLIENT</code> workbook (<code>.xls</code>, <code>.xlsx</code>, or <code>.csv</code>). Combined cells like <code>51251 &amp; 51252</code> are split automatically.</p>
            @can('cash-flow.import')
                <form method="POST" action="{{ route('cash-flow.sbu.import') }}" enctype="multipart/form-data" class="cf-upload">
                    @csrf
                    <label for="sbu-master-file">Job &amp; SBU file (.xls / .xlsx / .csv)
                        <input id="sbu-master-file" name="file" type="file" accept=".xls,.xlsx,.csv" required>
                    </label>
                    @error('sbu_file')<small class="cf-neg">{{ $message }}</small>@enderror
                    <div class="template-links">
                        <a href="{{ route('cash-flow.template', ['kind' => 'sbu', 'format' => 'csv']) }}">Sample CSV ↓</a>
                        <a href="{{ route('cash-flow.template', ['kind' => 'sbu', 'format' => 'xlsx']) }}">Sample Excel ↓</a>
                    </div>
                    <button class="button primary">Import &amp; update SBU mappings</button>
                </form>
            @else
                <p class="notice">An administrator can grant cash-flow import access to update mappings.</p>
            @endcan
        </section>

        <section class="report-panel">
            <p class="eyebrow">SINGLE JOB ASSIGNMENT</p>
            <h2>Add or Update One Job → SBU Mapping</h2>
            <p class="muted">Quickly map a new project code to an existing or new SBU without editing Excel.</p>
            @can('cash-flow.import')
                <form method="POST" action="{{ route('cash-flow.sbu.store') }}" class="cf-sbu-form">
                    @csrf
                    <label>Job Code
                        <input name="job_code" value="{{ old('job_code') }}" maxlength="60" placeholder="e.g. 71136" required>
                    </label>
                    <label>SBU / Business Unit
                        <input name="sbu_name" value="{{ old('sbu_name') }}" list="existing-sbus" maxlength="190" placeholder="Select or type SBU" required>
                        <datalist id="existing-sbus">
                            @foreach($sbuCounts as $sc)
                                <option value="{{ $sc->sbu_name }}">{{ $sc->sbu_name }} ({{ $sc->jobs_count }})</option>
                            @endforeach
                        </datalist>
                    </label>
                    <label>Location / Site
                        <input name="location" value="{{ old('location') }}" maxlength="255" placeholder="e.g. IOCL Vallur">
                    </label>
                    <label>Client Name
                        <input name="client_name" value="{{ old('client_name') }}" maxlength="255" placeholder="e.g. Indian Oil Corp. Ltd.">
                    </label>
                    <div class="cf-exec-submit">
                        <button class="button secondary" type="submit">Save job → SBU mapping</button>
                    </div>
                </form>
            @else
                <p class="notice">View-only access. Contact Finance/Admin to edit Job → SBU assignments.</p>
            @endcan
        </section>
    </div>

    @if($sbuCounts->isNotEmpty())
        <section class="report-panel">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">BUSINESS UNIT COVERAGE</p>
                    <h2>Mapped Jobs by SBU ({{ $sbuCounts->count() }} SBUs)</h2>
                </div>
                @if(request()->filled('sbu') || request()->filled('q'))
                    <a class="text-link" href="{{ route('cash-flow.sbu.index') }}">Clear filters</a>
                @endif
            </div>
            <div class="cf-settlement-chips">
                @foreach($sbuCounts as $sc)
                    <a class="cf-chip {{ request('sbu') === $sc->sbu_name ? 'cf-chip-ok' : '' }}" href="{{ route('cash-flow.sbu.index', ['sbu' => $sc->sbu_name]) }}">
                        <b>{{ $sc->jobs_count }}</b> {{ $sc->sbu_name }}
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    <section class="report-panel">
        <div class="panel-heading">
            <div>
                <h2>Master Job Directory ({{ number_format($mappings->total()) }})</h2>
                <p class="muted">Shows whether each job already has an uploaded Cash Flow snapshot.</p>
            </div>
            <form method="GET" action="{{ route('cash-flow.sbu.index') }}" class="cf-inline">
                @if(request()->filled('sbu'))<input type="hidden" name="sbu" value="{{ request('sbu') }}">@endif
                <label for="sbu-master-q" class="sr-only">Search job code, SBU, location or client</label>
                <input id="sbu-master-q" name="q" value="{{ request('q') }}" placeholder="Search job, SBU, location, client…" maxlength="100">
                <button class="button primary">Filter</button>
            </form>
        </div>

        <div class="table-scroll">
            <table class="enterprise-table">
                <thead>
                    <tr>
                        <th>Job Code</th>
                        <th>SBU / Business Unit</th>
                        <th>Location</th>
                        <th>Client</th>
                        <th>Cash Flow Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($mappings as $m)
                        <tr>
                            <td><strong>{{ $m->job_code }}</strong></td>
                            <td>{{ $m->sbu_name }}</td>
                            <td>{{ $m->location ?: '—' }}</td>
                            <td>{{ $m->client_name ?: '—' }}</td>
                            <td>
                                @if(isset($activeJobCodes[$m->job_code]))
                                    <a class="status-badge status-matched" href="{{ route('cash-flow.job', $m->job_code) }}">Cash Flow Active ↗</a>
                                @else
                                    <span class="status-badge status-pending">Awaiting Cash Flow Feed</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="empty-results">No Job → SBU mappings match this filter. Upload your Excel above to populate all SBUs.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="pagination-bar">{{ $mappings->links() }}</div>
    </section>
</div>
</x-app-layout>
