<section class="report-panel cf-search-bar-panel {{ !empty($compactSearch) ? 'cf-search-compact' : '' }}" data-job-search-root data-search-url="{{ route('cash-flow.search') }}" data-target-mode="{{ !empty($compactSearch) ? 'job' : 'index' }}">
    <div class="cf-search-header">
        <div>
            <p class="eyebrow">{{ !empty($compactSearch) ? 'SWITCH OR INSPECT ANY JOB' : 'JOB RECEIVING & PAYABLES LOOKUP' }}</p>
            <h2>{{ !empty($compactSearch) ? 'Jump to another job' : 'Search any job to view receiving, payables & graphs' }}</h2>
        </div>
        @if(request()->filled('q') || request()->filled('job'))
            <a class="text-link" href="{{ route('cash-flow.index') }}">Show all jobs</a>
        @endif
    </div>
    <form method="GET" action="{{ route('cash-flow.index') }}" class="cf-search-form" role="search">
        <div class="cf-search-input-wrap">
            <label for="cash-flow-job-search" class="sr-only">Search job code, project name or SBU</label>
            <input
                id="cash-flow-job-search"
                name="q"
                value="{{ request('job') ?? request('q') }}"
                maxlength="100"
                autocomplete="off"
                placeholder="Type job code (e.g. 71136) or project name (e.g. IOCL Vallur)…"
                data-job-search-input
                role="combobox"
                aria-autocomplete="list"
                aria-expanded="false"
                aria-controls="cf-search-results"
            >
            <div id="cf-search-results" class="cf-search-dropdown" data-job-search-results role="listbox" hidden></div>
        </div>
        <button class="button primary" type="submit">Show job status</button>
        @if(request()->filled('q') || request()->filled('job'))
            <a class="button secondary" href="{{ route('cash-flow.index') }}">Clear</a>
        @endif
    </form>
</section>
