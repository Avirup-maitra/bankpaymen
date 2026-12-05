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
    const dark = typeof document !== 'undefined' && document.documentElement.classList.contains('dark');

    return {
        enabled: true,
        padding: 12,
        cornerRadius: 8,
        borderWidth: 1,
        backgroundColor: dark ? 'rgba(15, 28, 46, 0.96)' : 'rgba(255, 255, 255, 0.97)',
        titleColor: dark ? '#f1f5f9' : '#0f172a',
        bodyColor: dark ? '#cbd5e1' : '#334155',
        borderColor: dark ? '#324865' : '#cbd5e1',
        titleFont: { size: 12, weight: '700' },
        bodyFont: { size: 12, weight: '500' },
        boxPadding: 5,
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
        const dark = document.documentElement.classList.contains('dark');
        const tickColor = dark ? '#c2d1e4' : '#526479';
        const gridColor = dark ? 'rgba(56, 78, 108, 0.55)' : 'rgba(203, 213, 225, 0.65)';
        const legendColor = dark ? '#d2dfef' : '#3d4f63';

        charts.forEach(chart => {
            if (chart.options.plugins?.legend?.labels) {
                chart.options.plugins.legend.labels.color = legendColor;
            }
            if (chart.options.plugins?.tooltip) {
                Object.assign(chart.options.plugins.tooltip, {
                    backgroundColor: dark ? 'rgba(15, 28, 46, 0.96)' : 'rgba(255, 255, 255, 0.97)',
                    titleColor: dark ? '#f1f5f9' : '#0f172a',
                    bodyColor: dark ? '#cbd5e1' : '#334155',
                    borderColor: dark ? '#324865' : '#cbd5e1',
                });
            }
            Object.values(chart.options.scales || {}).forEach(scale => {
                if (scale.ticks) scale.ticks.color = tickColor;
                if (scale.grid) scale.grid.color = gridColor;
            });
            if (typeof onChartThemeHook === 'function') {
                onChartThemeHook(chart, dark);
            }
            chart.update('none');
        });
    };

    apply();
    new MutationObserver(apply).observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
}
