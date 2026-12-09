const workspace = document.querySelector('[data-cash-flow-workspace]');
if (workspace) {
    let dirty = false, checking = false, stopped = false;
    const openUpload = () => {
        if (location.hash === '#job-upload') {
            const upload = document.getElementById('job-upload');
            if (upload) upload.open = true;
        }
    };
    openUpload();
    window.addEventListener('hashchange', openUpload);
    workspace.addEventListener('input', event => { if (event.target.closest('form:not(.cf-search-form)')) dirty = true; });
    workspace.addEventListener('change', event => { if (event.target.closest('form:not(.cf-search-form)')) dirty = true; });

    const check = async () => {
        if (document.hidden || checking || stopped || !workspace.dataset.updatesUrl) return;
        checking = true;
        try {
            const response = await fetch(workspace.dataset.updatesUrl, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                cache: 'no-store',
                credentials: 'same-origin',
                redirect: 'manual',
            });
            if (response.type === 'opaqueredirect' || response.status === 401 || response.status === 403) { stopped = true; return; }
            if (!response.ok) return;
            const contentType = response.headers.get('content-type') || '';
            if (!contentType.includes('application/json')) return;
            const update = await response.json();
            if (typeof update.version !== 'string' || update.version === workspace.dataset.version) return;
            stopped = true;
            const selectingFile = [...workspace.querySelectorAll('input[type=file]')].some(input => input.files.length > 0);
            if (dirty || selectingFile || location.search) {
                const notice = workspace.querySelector('[data-cash-flow-update]');
                if (notice) notice.hidden = false;
            } else {
                location.replace(workspace.dataset.refreshUrl);
            }
        } catch {
            // A temporary connection failure leaves the last loaded figures visible.
        } finally {
            checking = false;
        }
    };

    if (workspace.dataset.updatesUrl) {
        const timer = setInterval(check, 30000);
        document.addEventListener('visibilitychange', () => { if (!document.hidden) check(); });
        window.addEventListener('focus', check);
        window.addEventListener('pagehide', () => { stopped = true; clearInterval(timer); }, { once: true });
    }
}

const searchRoot = document.querySelector('[data-job-search-root]');
if (searchRoot) {
    const input = searchRoot.querySelector('[data-job-search-input]');
    const dropdown = searchRoot.querySelector('[data-job-search-results]');
    const searchUrl = searchRoot.dataset.searchUrl;
    const targetMode = searchRoot.dataset.targetMode || 'index';
    const formatMoney = value => new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR', maximumFractionDigits: 2 }).format(Number(value || 0));

    let debounceTimer = null;
    let controller = null;
    let activeIndex = -1;

    const closeDropdown = () => {
        dropdown.hidden = true;
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
        activeIndex = -1;
    };

    const escapeHtml = text => String(text)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');

    const renderResults = jobs => {
        input.removeAttribute('aria-activedescendant');
        if (!jobs.length) {
            dropdown.innerHTML = '<div class="cf-search-empty" role="status">No matching jobs found. Try another job code or project name.</div>';
            dropdown.hidden = false;
            input.setAttribute('aria-expanded', 'true');
            activeIndex = -1;
            return;
        }

        dropdown.innerHTML = jobs.map((job, idx) => {
            const href = targetMode === 'job' ? job.job_url : job.index_url;
            return `<a id="cf-search-opt-${idx}" class="cf-search-item" role="option" aria-selected="false" data-index="${idx}" href="${escapeHtml(href)}">
                <div class="cf-search-item-main">
                    <strong>${escapeHtml(job.job_code)} · ${escapeHtml(job.job_name)}</strong>
                    <small>${escapeHtml(job.sbu)} · ${escapeHtml(job.period)}</small>
                </div>
                <div class="cf-search-item-metrics">
                    <span>Receiving: <b>${escapeHtml(formatMoney(job.collections))}</b></span>
                    <span>Payables: <b>${escapeHtml(formatMoney(job.positive_expenses))}</b></span>
                    <span>Closing: <b>${escapeHtml(formatMoney(job.closing))}</b></span>
                </div>
            </a>`;
        }).join('');
        dropdown.hidden = false;
        input.setAttribute('aria-expanded', 'true');
        activeIndex = -1;
    };

    const fetchJobs = async query => {
        if (controller) controller.abort();
        controller = new AbortController();
        try {
            const url = new URL(searchUrl, window.location.origin);
            if (query.trim() !== '') url.searchParams.set('q', query.trim());
            const res = await fetch(url.toString(), {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                signal: controller.signal,
            });
            if (!res.ok) return;
            const payload = await res.json();
            renderResults(Array.isArray(payload.jobs) ? payload.jobs : []);
        } catch (err) {
            if (err.name !== 'AbortError') closeDropdown();
        }
    };

    input.addEventListener('input', () => {
        clearTimeout(debounceTimer);
        debounceTimer = setTimeout(() => fetchJobs(input.value), 160);
    });

    input.addEventListener('focus', () => {
        fetchJobs(input.value);
    });

    input.addEventListener('keydown', event => {
        const items = [...dropdown.querySelectorAll('.cf-search-item')];
        if (event.key === 'Escape') {
            closeDropdown();
            return;
        }
        if (!items.length || dropdown.hidden) return;
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            activeIndex = (activeIndex + 1) % items.length;
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            activeIndex = (activeIndex - 1 + items.length) % items.length;
        } else if (event.key === 'Enter' && activeIndex >= 0 && items[activeIndex]) {
            event.preventDefault();
            window.location.assign(items[activeIndex].href);
            return;
        } else {
            return;
        }
        items.forEach((el, idx) => {
            const active = idx === activeIndex;
            el.classList.toggle('is-active', active);
            el.setAttribute('aria-selected', active ? 'true' : 'false');
            if (active) {
                input.setAttribute('aria-activedescendant', el.id);
                el.scrollIntoView({ block: 'nearest' });
            }
        });
    });

    document.addEventListener('click', event => {
        if (!searchRoot.contains(event.target)) {
            closeDropdown();
        }
    });
}
