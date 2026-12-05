import Chart from 'chart.js/auto';
import { attachBarNavigation, compactInr as compact, createGradient, executiveAnimation, executiveTooltipOptions, moneyFmt as money, syncChartsTheme } from './chart-theme';

const charts = [];
const colors = {
    collections: '#258c84',
    transfers: '#6578c8',
    invoiced: '#d47c32',
    expense: '#c18a3a',
    adjustments: '#956fb8',
    balance: '#2b638e',
    deficit: '#c2515a',
};

const base = (currency = true, horizontal = false) => {
    const narrow = window.innerWidth < 640;

    return {
        responsive: true,
        maintainAspectRatio: false,
        animation: executiveAnimation(horizontal),
        indexAxis: horizontal ? 'y' : 'x',
        interaction: { mode: 'index', intersect: false },
        plugins: {
            legend: { position: 'bottom', labels: { usePointStyle: true, boxWidth: 8, padding: 14, font: { size: narrow ? 10.5 : 11.5, weight: '600' } } },
            tooltip: executiveTooltipOptions(c => c.dataset.label + ': ' + (currency ? money.format(horizontal ? c.parsed.x : c.parsed.y) : (horizontal ? c.parsed.x : c.parsed.y))),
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
                    callback: horizontal ? (v => currency ? '₹' + compact(v) : v) : function (v) { return this.getLabelForValue(v); },
                },
            },
            y: {
                beginAtZero: true,
                border: { display: false },
                grid: { display: !horizontal, tickLength: 0 },
                ticks: {
                    precision: currency ? undefined : 0,
                    font: { size: narrow ? 10 : 11 },
                    callback: horizontal
                        ? function (v) { const s = this.getLabelForValue(v); const max = narrow ? 16 : 25; return s.length > max ? s.slice(0, max - 1) + '…' : s; }
                        : (v => currency ? '₹' + compact(v) : v),
                },
            },
        },
    };
};

const add = (id, type, chartData, options) => {
    const canvas = document.getElementById(id);
    if (canvas) {
        charts.push(new Chart(canvas, { type, data: chartData, options }));
    }
};

try {
    const source = document.getElementById('job-cash-flow-data');
    if (source) {
        const data = JSON.parse(source.textContent);
        const monthLabels = data.months.map(m => new Date(m.month + '-01T00:00:00').toLocaleDateString('en-IN', { month: 'short', year: '2-digit' }));
        const displayDate = value => new Date(value + 'T00:00:00').toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' });
        const monthlyOptions = (balance = false) => {
            const options = base();
            options.plugins.tooltip.callbacks.title = items => {
                if (!items.length) return '';
                const month = data.months[items[0].dataIndex];
                return balance ? 'Balance as at ' + displayDate(month.to) : displayDate(month.from) + ' – ' + displayDate(month.to);
            };
            return options;
        };
        const series = (field, label, color) => ({
            label,
            data: data.months.map(m => Number(m[field])),
            backgroundColor: color,
            borderColor: color,
            borderWidth: 1,
            borderRadius: 3,
            maxBarThickness: 22,
        });

        const rpValues = [
            Number(data.totals.collections),
            Number(data.totals.transfers),
            Number(data.payables ? data.payables.invoiced_gross : 0),
            Number(data.totals.positive_expenses),
            Number(data.totals.expenses),
            Number(data.closing),
        ];
        const rpOptions = base(true, true);
        rpOptions.plugins.legend.display = false;
        add('cf-rp-status', 'bar', {
            labels: ['Corporate collections', 'HO to zone transfers', 'Gross invoiced payables', 'Positive cheque payouts', 'Net site expenses', 'Closing balance'],
            datasets: [{
                label: 'Amount (INR)',
                data: rpValues,
                backgroundColor: [colors.collections, colors.transfers, colors.invoiced, colors.expense, colors.adjustments, Number(data.closing) >= 0 ? colors.balance : colors.deficit],
                borderRadius: 4,
            }],
        }, rpOptions);

        add('cf-monthly', 'bar', {
            labels: monthLabels,
            datasets: [
                series('collections', 'Corporate collections', colors.collections),
                series('transfers', 'HO to zone transfers', colors.transfers),
                series('invoiced_payables', 'Invoiced payables', colors.invoiced),
                series('expenses', 'Net site expenses', colors.expense),
            ],
        }, monthlyOptions());

        add('cf-balance', 'line', {
            labels: monthLabels,
            datasets: [{
                label: 'Calculated report balance',
                data: data.months.map(m => Number(m.closing)),
                borderColor: colors.balance,
                backgroundColor: ctx => createGradient(ctx.chart.ctx, ctx.chart.chartArea, 'rgba(43,99,142,0.28)', 'rgba(43,99,142,0.01)'),
                fill: true,
                borderWidth: 2.5,
                tension: 0.25,
                pointRadius: data.months.length > 24 ? 0 : 3,
                pointHoverRadius: 6,
            }],
        }, monthlyOptions(true));

        add('cf-expenses', 'bar', {
            labels: monthLabels,
            datasets: [
                series('positive_expenses', 'Positive site expenses', colors.expense),
                series('negative_expenses', 'Signed negative adjustments', colors.adjustments),
            ],
        }, monthlyOptions());

        let running = 0;
        const ranges = data.bridge.map(item => {
            const value = Number(item.amount);
            if (item.total) {
                running = value;
                return [0, value];
            }
            const start = running;
            running += value;
            return [start, running];
        });
        const bridgeOptions = base();
        bridgeOptions.plugins.legend.display = false;
        bridgeOptions.plugins.tooltip.callbacks.label = c => data.bridge[c.dataIndex].label + ': ' + money.format(Number(data.bridge[c.dataIndex].amount));
        bridgeOptions.scales.x.ticks = { maxRotation: 0, font: { size: 10 } };
        add('cf-bridge', 'bar', {
            labels: [['Opening', 'report balance'], ['Corporate', 'collections'], ['HO to zone', 'transfers'], ['Positive', 'expenses'], ['Negative', 'adjustments'], ['Closing', 'report balance']],
            datasets: [{
                label: 'Contribution',
                data: ranges,
                backgroundColor: data.bridge.map(v => v.total ? colors.balance : (Number(v.amount) >= 0 ? colors.collections : colors.expense)),
                borderRadius: 3,
            }],
        }, bridgeOptions);

        const vendorOptions = base(true, true);
        vendorOptions.plugins.legend.display = false;
        add('cf-vendors', 'bar', {
            labels: data.vendors.map(v => v.name),
            datasets: [{ label: 'Positive cheque amounts', data: data.vendors.map(v => Number(v.positive)), backgroundColor: colors.collections, borderRadius: 3 }],
        }, vendorOptions);

        const lagOptions = base(false, true);
        lagOptions.plugins.legend.display = false;
        add('cf-lag', 'bar', {
            labels: Object.keys(data.lag),
            datasets: [{ label: 'Positive expense entries', data: Object.values(data.lag), backgroundColor: colors.transfers, borderRadius: 3 }],
        }, lagOptions);

        if (data.executive && data.executive.configured) {
            const ex = data.executive;
            const pnlLabels = [];
            const pnlValues = [];
            const pnlColors = [];
            if (ex.contract_value !== null) {
                pnlLabels.push('Contract value');
                pnlValues.push(Number(ex.contract_value));
                pnlColors.push(colors.collections);
            }
            if (ex.budgeted_cost !== null) {
                pnlLabels.push('Budgeted cost');
                pnlValues.push(Number(ex.budgeted_cost));
                pnlColors.push(colors.transfers);
            }
            pnlLabels.push('Actual invoiced cost');
            pnlValues.push(Number(ex.actual_cost));
            pnlColors.push(colors.expense);
            if (ex.eac !== null) {
                pnlLabels.push('Forecast final cost (EAC)');
                pnlValues.push(Number(ex.eac));
                pnlColors.push(ex.projected_extra_cost !== null && Number(ex.projected_extra_cost) > 0 ? colors.deficit : colors.balance);
            }
            if (ex.projected_pnl !== null) {
                pnlLabels.push(Number(ex.projected_pnl) >= 0 ? 'Projected profit' : 'Projected loss');
                pnlValues.push(Number(ex.projected_pnl));
                pnlColors.push(Number(ex.projected_pnl) >= 0 ? colors.collections : colors.deficit);
            }
            const execPnlOpts = base();
            execPnlOpts.plugins.legend.display = false;
            add('cf-exec-pnl', 'bar', {
                labels: pnlLabels,
                datasets: [{ label: 'Amount (INR)', data: pnlValues, backgroundColor: pnlColors, borderRadius: 4, maxBarThickness: 36 }],
            }, execPnlOpts);

            const recOpts = base();
            recOpts.plugins.legend.display = false;
            add('cf-exec-recovery', 'bar', {
                labels: ['Collected so far', 'Remaining contract receivable', 'Claimable / retention', 'Total recoverable', 'Actual invoiced cost'],
                datasets: [{
                    label: 'Amount (INR)',
                    data: [
                        Number(data.totals.collections),
                        Number(ex.remaining_receivable || 0),
                        Number(ex.recoverable_claims || 0),
                        Number(ex.total_recoverable || 0),
                        Number(ex.actual_cost || 0),
                    ],
                    backgroundColor: [colors.collections, colors.transfers, colors.adjustments, colors.balance, colors.expense],
                    borderRadius: 4,
                    maxBarThickness: 36,
                }],
            }, recOpts);
        }
    }

    const portfolioSource = document.getElementById('job-cash-flow-portfolio-data');
    if (portfolioSource) {
        const portfolio = JSON.parse(portfolioSource.textContent);
        const jobLabels = portfolio.jobs.map(j => j.job_code + ' · ' + (j.job_name.length > 16 ? j.job_name.slice(0, 15) + '…' : j.job_name));
        const portfolioOptions = attachBarNavigation(base(), idx => {
            const job = portfolio.jobs[idx];
            if (job?.job_url) window.location.assign(job.job_url);
        });
        portfolioOptions.plugins.tooltip.callbacks.title = items => {
            if (!items.length) return '';
            const job = portfolio.jobs[items[0].dataIndex];
            return job.job_code + ' · ' + job.job_name;
        };

        add('cf-portfolio-rp', 'bar', {
            labels: jobLabels,
            datasets: [
                { label: 'Corporate collections (Receiving)', data: portfolio.jobs.map(j => Number(j.collections)), backgroundColor: colors.collections, borderRadius: 4, maxBarThickness: 22 },
                { label: 'HO to zone transfers', data: portfolio.jobs.map(j => Number(j.transfers)), backgroundColor: colors.transfers, borderRadius: 4, maxBarThickness: 22 },
                { label: 'Positive cheque payouts (Payables)', data: portfolio.jobs.map(j => Number(j.positive_expenses)), backgroundColor: colors.expense, borderRadius: 4, maxBarThickness: 22 },
            ],
        }, portfolioOptions);

        const balanceOptions = attachBarNavigation(base(), idx => {
            const job = portfolio.jobs[idx];
            if (job?.job_url) window.location.assign(job.job_url);
        });
        balanceOptions.plugins.legend.display = false;
        balanceOptions.plugins.tooltip.callbacks.title = portfolioOptions.plugins.tooltip.callbacks.title;
        add('cf-portfolio-balance', 'bar', {
            labels: jobLabels,
            datasets: [{
                label: 'Closing report balance',
                data: portfolio.jobs.map(j => Number(j.closing)),
                backgroundColor: portfolio.jobs.map(j => Number(j.closing) >= 0 ? colors.balance : colors.deficit),
                borderRadius: 5,
                maxBarThickness: 28,
            }],
        }, balanceOptions);
    }

    const ceoSource = document.getElementById('job-cash-flow-ceo-data');
    if (ceoSource) {
        const ceo = JSON.parse(ceoSource.textContent);
        const topJobs = ceo.jobs.slice(0, 12);
        const ceoLabels = topJobs.map(j => j.job_code + ' · ' + (j.job_name.length > 16 ? j.job_name.slice(0, 15) + '…' : j.job_name));
        const ceoOpts = attachBarNavigation(base(), idx => {
            const job = topJobs[idx];
            if (job?.job_url) window.location.assign(job.job_url);
        });
        ceoOpts.plugins.tooltip.callbacks.title = items => {
            if (!items.length) return '';
            const job = topJobs[items[0].dataIndex];
            return job.job_code + ' · ' + job.job_name;
        };
        add('cf-portfolio-pnl', 'bar', {
            labels: ceoLabels,
            datasets: [
                {
                    label: 'Job Profit / (Loss)',
                    data: topJobs.map(j => Number(j.effective_pnl)),
                    backgroundColor: topJobs.map(j => Number(j.effective_pnl) >= 0 ? colors.collections : colors.deficit),
                    borderRadius: 4,
                    maxBarThickness: 24,
                },
                {
                    label: 'Vendor Paid (ERP)',
                    data: topJobs.map(j => Number(j.paid_vendors)),
                    backgroundColor: colors.expense,
                    borderRadius: 4,
                    maxBarThickness: 24,
                },
                {
                    label: 'Bank Paid (ICICI/SBI)',
                    data: topJobs.map(j => Number(j.bank_paid)),
                    backgroundColor: colors.transfers,
                    borderRadius: 4,
                    maxBarThickness: 24,
                },
            ],
        }, ceoOpts);
    }

    if (charts.length) {
        syncChartsTheme(charts, (chart, dark) => {
            if (chart.canvas.id === 'cf-balance') {
                chart.data.datasets[0].borderColor = dark ? '#73bce9' : colors.balance;
                chart.data.datasets[0].backgroundColor = ctx => createGradient(
                    ctx.chart.ctx,
                    ctx.chart.chartArea,
                    dark ? 'rgba(115,188,233,0.28)' : 'rgba(43,99,142,0.24)',
                    dark ? 'rgba(115,188,233,0.01)' : 'rgba(43,99,142,0.01)'
                );
            }
            if (chart.canvas.id === 'cf-bridge') {
                const sourceEl = document.getElementById('job-cash-flow-data');
                if (sourceEl) {
                    const parsed = JSON.parse(sourceEl.textContent);
                    chart.data.datasets[0].backgroundColor = parsed.bridge.map(v => v.total ? (dark ? '#73bce9' : colors.balance) : (Number(v.amount) >= 0 ? colors.collections : colors.expense));
                }
            }
        });
    }
} catch (error) {
    charts.forEach(chart => chart.destroy());
    const err = document.getElementById('cf-chart-error');
    if (err) err.hidden = false;
    console.error('Cash-flow chart rendering failed', error);
}
