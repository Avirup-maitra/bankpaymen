import Chart from 'chart.js/auto';
import { attachBarNavigation, compactInr as compact, createGradient, executiveAnimation, executiveTooltipOptions, moneyFmt as money, syncChartsTheme } from './chart-theme';

const charts = [];

const palette = {
    collections: '#178c82',
    transfers: '#596ec7',
    vendors: '#c18232',
    profit: '#1e9a6c',
    loss: '#c24653',
    balance: '#286490',
    brs: '#6a58b8',
};

const baseOptions = (horizontal = false) => {
    const narrow = window.innerWidth < 640;

    return {
        responsive: true,
        maintainAspectRatio: false,
        animation: executiveAnimation(horizontal),
        indexAxis: horizontal ? 'y' : 'x',
        interaction: { mode: 'index', intersect: false },
        plugins: {
            legend: { position: 'bottom', labels: { usePointStyle: true, boxWidth: 8, padding: 14, font: { size: narrow ? 10.5 : 11.5, weight: '600' } } },
            tooltip: executiveTooltipOptions(c => c.dataset.label + ': ' + money.format(horizontal ? c.parsed.x : c.parsed.y)),
        },
        scales: {
            x: {
                beginAtZero: horizontal,
                border: { display: false },
                grid: { display: horizontal, tickLength: 0 },
                ticks: {
                    maxRotation: 0,
                    maxTicksLimit: narrow ? 5 : 8,
                    font: { size: narrow ? 10 : 11 },
                    callback: horizontal ? (v => '₹' + compact(v)) : function (v) { return this.getLabelForValue(v); },
                },
            },
            y: {
                beginAtZero: true,
                border: { display: false },
                grid: { display: !horizontal, tickLength: 0 },
                ticks: {
                    font: { size: narrow ? 10 : 11 },
                    callback: horizontal
                        ? function (v) { const s = this.getLabelForValue(v); const max = narrow ? 16 : 26; return s.length > max ? s.slice(0, max - 1) + '…' : s; }
                        : (v => '₹' + compact(v)),
                },
            },
        },
    };
};

const addChart = (id, type, data, options) => {
    const canvas = document.getElementById(id);
    if (canvas) {
        charts.push(new Chart(canvas, { type, data, options }));
    }
};

// Live instant search bar across jobs
document.querySelectorAll('[data-ceo-search-root]').forEach(root => {
    const input = root.querySelector('[data-ceo-search-input]');
    const dropdown = root.querySelector('[data-ceo-search-results]');
    const searchUrl = root.getAttribute('data-search-url');
    if (!input || !dropdown || !searchUrl) return;

    let timer = null;
    let controller = null;
    let activeIndex = -1;
    let items = [];

    const closeDropdown = () => {
        dropdown.hidden = true;
        dropdown.innerHTML = '';
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
        activeIndex = -1;
        items = [];
    };

    const renderResults = jobs => {
        dropdown.innerHTML = '';
        items = [];
        activeIndex = -1;
        input.removeAttribute('aria-activedescendant');
        if (!jobs.length) {
            const empty = document.createElement('div');
            empty.className = 'cf-search-empty';
            empty.setAttribute('role', 'status');
            empty.textContent = 'No matching jobs found.';
            dropdown.appendChild(empty);
            dropdown.hidden = false;
            input.setAttribute('aria-expanded', 'true');
            return;
        }
        jobs.forEach((job, idx) => {
            const link = document.createElement('a');
            link.href = job.job_url;
            link.id = 'ceo-search-opt-' + idx;
            link.className = 'cf-search-item';
            link.setAttribute('role', 'option');
            link.setAttribute('aria-selected', 'false');

            const main = document.createElement('span');
            main.className = 'cf-search-item-main';
            const title = document.createElement('strong');
            title.textContent = job.job_code + ' · ' + job.job_name;
            const sub = document.createElement('small');
            sub.textContent = job.sbu + ' · ' + job.verdict;
            main.append(title, sub);

            const metrics = document.createElement('span');
            metrics.className = 'cf-search-item-metrics';
            const rec = document.createElement('span');
            rec.textContent = 'Client: ₹' + compact(Number(job.collections));
            const pay = document.createElement('span');
            pay.textContent = 'Vendors: ₹' + compact(Number(job.paid_vendors));
            const pnl = document.createElement('b');
            pnl.textContent = 'P&L: ₹' + compact(Number(job.effective_pnl));
            metrics.append(rec, pay, pnl);

            link.append(main, metrics);
            dropdown.appendChild(link);
            items.push(link);
        });
        dropdown.hidden = false;
        input.setAttribute('aria-expanded', 'true');
    };

    const fetchJobs = async q => {
        if (controller) controller.abort();
        controller = new AbortController();
        try {
            const resp = await fetch(searchUrl + '?q=' + encodeURIComponent(q), {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                signal: controller.signal,
            });
            if (!resp.ok) return;
            const payload = await resp.json();
            renderResults(payload.jobs || []);
        } catch (err) {
            if (err.name !== 'AbortError') {
                console.error('Management Dashboard search lookup failed', err);
            }
        }
    };

    input.addEventListener('input', () => {
        clearTimeout(timer);
        const val = input.value.trim();
        if (!val) {
            closeDropdown();
            return;
        }
        timer = setTimeout(() => fetchJobs(val), 180);
    });

    input.addEventListener('focus', () => {
        const val = input.value.trim();
        if (val && dropdown.hidden) {
            fetchJobs(val);
        }
    });

    input.addEventListener('keydown', e => {
        if (dropdown.hidden || !items.length) return;
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            activeIndex = (activeIndex + 1) % items.length;
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            activeIndex = activeIndex <= 0 ? items.length - 1 : activeIndex - 1;
        } else if (e.key === 'Enter' && activeIndex >= 0 && items[activeIndex]) {
            e.preventDefault();
            items[activeIndex].click();
            return;
        } else if (e.key === 'Escape') {
            closeDropdown();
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

    document.addEventListener('click', e => {
        if (!root.contains(e.target)) closeDropdown();
    });
});

// Charts rendering
try {
    const portfolioEl = document.getElementById('ceo-portfolio-payload');
    if (portfolioEl) {
        const brief = JSON.parse(portfolioEl.textContent);
        const jobs = (Array.isArray(brief.filtered_jobs) ? brief.filtered_jobs : (brief.jobs || [])).slice(0, 14);
        const labels = jobs.map(j => j.job_code + ' · ' + (j.job_name.length > 15 ? j.job_name.slice(0, 14) + '…' : j.job_name));
        const jobTitleCallback = items => {
            if (!items.length) return '';
            const j = jobs[items[0].dataIndex];
            return j ? j.job_code + ' · ' + j.job_name : '';
        };

        const pnlOpts = attachBarNavigation(baseOptions(true), idx => {
            if (jobs[idx]?.ceo_job_url) window.location.assign(jobs[idx].ceo_job_url);
        });
        pnlOpts.plugins.legend.display = false;
        pnlOpts.plugins.tooltip.callbacks.title = jobTitleCallback;
        addChart('ceo-portfolio-pnl', 'bar', {
            labels,
            datasets: [{
                label: 'Profit / (Loss)',
                data: jobs.map(j => Number(j.effective_pnl)),
                backgroundColor: jobs.map(j => Number(j.effective_pnl) >= 0 ? palette.profit : palette.loss),
                borderRadius: 5,
            }],
        }, pnlOpts);

        const flowOpts = attachBarNavigation(baseOptions(false), idx => {
            if (jobs[idx]?.ceo_job_url) window.location.assign(jobs[idx].ceo_job_url);
        });
        flowOpts.plugins.tooltip.callbacks.title = jobTitleCallback;
        addChart('ceo-portfolio-flow', 'bar', {
            labels,
            datasets: [
                { label: 'Client Received', data: jobs.map(j => Number(j.collections)), backgroundColor: palette.collections, borderRadius: 4, maxBarThickness: 22 },
                { label: 'HO → Zonal Transfer', data: jobs.map(j => Number(j.transfers)), backgroundColor: palette.transfers, borderRadius: 4, maxBarThickness: 22 },
                { label: 'Vendor Paid', data: jobs.map(j => Number(j.paid_vendors)), backgroundColor: palette.vendors, borderRadius: 4, maxBarThickness: 22 },
            ],
        }, flowOpts);

        const sbus = (brief.sbu_summary || []).slice(0, 10);
        const sbuOpts = attachBarNavigation(baseOptions(false), idx => {
            if (sbus[idx]?.sbu) {
                const url = new URL(window.location.href);
                url.searchParams.set('sbu', sbus[idx].sbu);
                window.location.assign(url.toString());
            }
        });
        addChart('ceo-sbu-chart', 'bar', {
            labels: sbus.map(s => s.sbu),
            datasets: [
                { label: 'Client Received', data: sbus.map(s => Number(s.collections)), backgroundColor: palette.collections, borderRadius: 4, maxBarThickness: 22 },
                { label: 'Vendor Paid', data: sbus.map(s => Number(s.paid_vendors)), backgroundColor: palette.vendors, borderRadius: 4, maxBarThickness: 22 },
                { label: 'Net P&L / Surplus', data: sbus.map(s => Number(s.effective_pnl)), backgroundColor: sbus.map(s => Number(s.effective_pnl) >= 0 ? palette.profit : palette.loss), borderRadius: 4, maxBarThickness: 22 },
            ],
        }, sbuOpts);

        const brsOpts = attachBarNavigation(baseOptions(false), idx => {
            if (jobs[idx]?.ceo_job_url) window.location.assign(jobs[idx].ceo_job_url);
        });
        brsOpts.plugins.tooltip.callbacks.title = jobTitleCallback;
        addChart('ceo-bank-brs-chart', 'bar', {
            labels,
            datasets: [
                { label: 'ERP Vendor Paid', data: jobs.map(j => Number(j.paid_vendors)), backgroundColor: palette.vendors, borderRadius: 4, maxBarThickness: 22 },
                { label: 'Bank Paid (ICICI/SBI)', data: jobs.map(j => Number(j.bank_paid)), backgroundColor: palette.transfers, borderRadius: 4, maxBarThickness: 22 },
                { label: 'Auto-BRS Cleared', data: jobs.map(j => Number(j.brs_cleared)), backgroundColor: palette.brs, borderRadius: 4, maxBarThickness: 22 },
            ],
        }, brsOpts);
    }

    const jobEl = document.getElementById('ceo-job-payload');
    if (jobEl) {
        const brief = JSON.parse(jobEl.textContent);
        const months = brief.data.months || [];
        const monthLabels = months.map(m => new Date(m.month + '-01T00:00:00').toLocaleDateString('en-IN', { month: 'short', year: '2-digit' }));

        addChart('ceo-job-monthly', 'bar', {
            labels: monthLabels,
            datasets: [
                { label: 'Received from Client', data: months.map(m => Number(m.collections)), backgroundColor: palette.collections, borderRadius: 3, maxBarThickness: 22 },
                { label: 'HO → Zone Transfer', data: months.map(m => Number(m.transfers)), backgroundColor: palette.transfers, borderRadius: 3, maxBarThickness: 22 },
                { label: 'Vendor Paid', data: months.map(m => Number(m.expenses)), backgroundColor: palette.vendors, borderRadius: 3, maxBarThickness: 22 },
            ],
        }, baseOptions(false));

        const cum = brief.cumulative_cash || [];
        addChart('ceo-job-cumulative', 'line', {
            labels: cum.map(c => new Date(c.month + '-01T00:00:00').toLocaleDateString('en-IN', { month: 'short', year: '2-digit' })),
            datasets: [
                {
                    label: 'Cumulative Client Receipts',
                    data: cum.map(c => Number(c.cum_collections)),
                    borderColor: palette.collections,
                    backgroundColor: ctx => createGradient(ctx.chart.ctx, ctx.chart.chartArea, 'rgba(23,140,130,0.28)', 'rgba(23,140,130,0.01)'),
                    fill: true,
                    tension: 0.25,
                    pointRadius: cum.length > 24 ? 0 : 2.5,
                    pointHoverRadius: 6,
                    borderWidth: 2.5,
                },
                {
                    label: 'Cumulative Vendor Payouts',
                    data: cum.map(c => Number(c.cum_expenses)),
                    borderColor: palette.vendors,
                    backgroundColor: ctx => createGradient(ctx.chart.ctx, ctx.chart.chartArea, 'rgba(193,130,50,0.24)', 'rgba(193,130,50,0.01)'),
                    fill: true,
                    tension: 0.25,
                    pointRadius: cum.length > 24 ? 0 : 2.5,
                    pointHoverRadius: 6,
                    borderWidth: 2.5,
                },
                {
                    label: 'Net Job Cash Balance',
                    data: cum.map(c => Number(c.balance)),
                    borderColor: palette.balance,
                    borderDash: [5, 4],
                    tension: 0.25,
                    pointRadius: cum.length > 24 ? 0 : 2,
                    pointHoverRadius: 5,
                    borderWidth: 2,
                },
            ],
        }, baseOptions(false));

        const ex = brief.executive || {};
        const outlookLabels = [];
        const outlookVals = [];
        const outlookColors = [];
        if (ex.contract_value !== null) {
            outlookLabels.push('Contract Value');
            outlookVals.push(Number(ex.contract_value));
            outlookColors.push(palette.collections);
        }
        if (ex.budgeted_cost !== null) {
            outlookLabels.push('Budget Cost');
            outlookVals.push(Number(ex.budgeted_cost));
            outlookColors.push(palette.transfers);
        }
        outlookLabels.push('Invoiced Cost');
        outlookVals.push(Number(ex.actual_cost || 0));
        outlookColors.push(palette.vendors);
        if (ex.eac !== null) {
            outlookLabels.push('Forecast EAC Cost');
            outlookVals.push(Number(ex.eac));
            outlookColors.push(ex.projected_extra_cost !== null && Number(ex.projected_extra_cost) > 0 ? palette.loss : palette.balance);
        }
        outlookLabels.push('Total Recoverable');
        outlookVals.push(Number(ex.total_recoverable || 0));
        outlookColors.push(palette.brs);

        const outOpts = baseOptions(false);
        outOpts.plugins.legend.display = false;
        addChart('ceo-job-outlook', 'bar', {
            labels: outlookLabels,
            datasets: [{ label: 'INR', data: outlookVals, backgroundColor: outlookColors, borderRadius: 4, maxBarThickness: 36 }],
        }, outOpts);

        const topVendors = (brief.vendor_leaderboard || []).filter(v => Number(v.paid_positive) > 0).slice(0, 10);
        const vOpts = baseOptions(true);
        vOpts.plugins.legend.display = false;
        addChart('ceo-job-vendors', 'bar', {
            labels: topVendors.map(v => v.name),
            datasets: [{ label: 'Vendor Paid (INR)', data: topVendors.map(v => Number(v.paid_positive)), backgroundColor: palette.vendors, borderRadius: 3 }],
        }, vOpts);
    }

    if (charts.length) {
        syncChartsTheme(charts, (chart, dark) => {
            if (chart.canvas.id === 'ceo-job-cumulative' && chart.data.datasets[2]) {
                chart.data.datasets[2].borderColor = dark ? '#73bce9' : palette.balance;
            }
        });
    }
} catch (error) {
    charts.forEach(c => c.destroy());
    const err = document.getElementById('ceo-chart-error');
    if (err) err.hidden = false;
    console.error('Management Dashboard chart rendering failed', error);
}
