<section class="report-panel ceo-search-panel" data-ceo-search-root data-search-url="{{ route('ceo.search') }}">
    <div class="ceo-search-head">
        <div>
            <p class="eyebrow">INSTANT JOB LOOKUP</p>
            <h2>Search any job for P&amp;L, Client Receipts, Zonal Transfers &amp; Vendor Payouts</h2>
        </div>
        @if(!empty($showBackLink))
            <a class="button secondary" href="{{ route('ceo.index') }}">← All Jobs Portfolio</a>
        @endif
    </div>
    <form method="GET" action="{{ route('ceo.index') }}" class="cf-search-form" role="search">
        <div class="cf-search-input-wrap">
            <label for="ceo-job-search-input" class="sr-only">Search job code, name or SBU</label>
            <input
                id="ceo-job-search-input"
                name="q"
                value="{{ $searchValue ?? request('q') }}"
                maxlength="100"
                autocomplete="off"
                placeholder="Type Job Code (e.g. 71001) or Project Name…"
                data-ceo-search-input
                role="combobox"
                aria-autocomplete="list"
                aria-expanded="false"
                aria-controls="ceo-search-results"
            >
            <div id="ceo-search-results" class="cf-search-dropdown" data-ceo-search-results role="listbox" hidden></div>
        </div>
        <button class="button primary" type="submit">Filter portfolio</button>
        @if(request()->filled('q') || request()->filled('filter') || request()->filled('sbu'))
            <a class="button secondary" href="{{ route('ceo.index') }}">Reset</a>
        @endif
    </form>
</section>
