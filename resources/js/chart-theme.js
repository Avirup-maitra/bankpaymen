export const moneyFmt = new Intl.NumberFormat('en-IN', {
    style: 'currency',
    currency: 'INR',
    maximumFractionDigits: 2,
});

export const compactInr = v => {
    const abs = Math.abs(v);
    if (abs >= 1e7) return (v / 1e7).toFixed(1) + ' Cr';
    if (abs >= 1e5) return (v / 1e5).toFixed(1) + ' L';

    return new Intl.NumberFormat('en-IN').format(v);
};

export function createGradient(ctx, area, topColor, bottomColor) {
    if (!area) return topColor;
    const g = ctx.createLinearGradient(0, area.top, 0, area.bottom);
    g.addColorStop(0, topColor);
    g.addColorStop(1, bottomColor);

    return g;
}

export function executiveAnimation(isHorizontal = false) {
    if (typeof window !== 'undefined' && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        return false;
    }

    return {
        duration: 720,
        easing: 'easeOutCubic',
        delay(ctx) {
            if (ctx.type !== 'data' || ctx.mode !== 'default') {
                return 0;
            }
            return Math.min(480, ctx.dataIndex * 22 + ctx.datasetIndex * 65);
        },
        ...(isHorizontal ? { x: { duration: 720, easing: 'easeOutCubic' } } : { y: { duration: 720, easing: 'easeOutCubic' } }),
    };
}

export function executiveTooltipOptions(valueFormatter) {
    const comfort = typeof document !== 'undefined' && document.documentElement.classList.contains('dark');

    return {
        enabled: true,
        padding: 12,
        cornerRadius: 8,
        borderWidth: 1,
        backgroundColor: comfort ? 'rgba(255, 255, 255, 0.98)' : 'rgba(255, 255, 255, 0.98)',
        titleColor: comfort ? '#14283e' : '#0f172a',
        bodyColor: comfort ? '#27405b' : '#1e293b',
        borderColor: comfort ? '#b7c9de' : '#cbd5e1',
        titleFont: { size: 13.5, weight: '700' },
        bodyFont: { size: 13, weight: '600' },
        boxPadding: 6,
        usePointStyle: true,
        callbacks: {
            label: valueFormatter,
        },
    };
}

export function attachBarNavigation(options, onSelectIndex) {
    if (typeof onSelectIndex !== 'function') {
        return options;
    }

    options.onClick = (_, elements) => {
        if (elements && elements.length > 0) {
            onSelectIndex(elements[0].index);
        }
    };
    options.onHover = (event, elements) => {
        if (event?.native?.target) {
            event.native.target.style.cursor = elements && elements.length > 0 ? 'pointer' : 'default';
        }
    };

    return options;
}

export function syncChartsTheme(charts, onChartThemeHook = null) {
    const apply = () => {
        // .dark activates the Crisp Sky & Royal Navy Eye-Care Comfort theme (light canvas).
        const comfort = document.documentElement.classList.contains('dark');
        const tickColor = comfort ? '#1d3652' : '#334155';
        const gridColor = comfort ? 'rgba(148, 175, 204, 0.42)' : 'rgba(148, 163, 184, 0.42)';
        const legendColor = comfort ? '#14283e' : '#1e293b';

        charts.forEach(chart => {
            if (chart.options.plugins?.legend?.labels) {
                chart.options.plugins.legend.labels.color = legendColor;
                chart.options.plugins.legend.labels.font = {
                    ...(chart.options.plugins.legend.labels.font || {}),
                    size: 13,
                    weight: '600',
                };
            }
            if (chart.options.plugins?.tooltip) {
                Object.assign(chart.options.plugins.tooltip, {
                    backgroundColor: comfort ? 'rgba(255, 255, 255, 0.98)' : 'rgba(255, 255, 255, 0.98)',
                    titleColor: comfort ? '#14283e' : '#0f172a',
                    bodyColor: comfort ? '#27405b' : '#1e293b',
                    borderColor: comfort ? '#b7c9de' : '#cbd5e1',
                    titleFont: { size: 13.5, weight: '700' },
                    bodyFont: { size: 13, weight: '600' },
                });
            }
            Object.values(chart.options.scales || {}).forEach(scale => {
                if (scale.ticks) {
                    scale.ticks.color = tickColor;
                    scale.ticks.font = {
                        ...(scale.ticks.font || {}),
                        size: 12.5,
                        weight: '600',
                    };
                }
                if (scale.grid) scale.grid.color = gridColor;
            });
            if (typeof onChartThemeHook === 'function') {
                onChartThemeHook(chart, false);
            }
            chart.update('none');
        });
    };

    apply();
    new MutationObserver(apply).observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
}
