(() => {
    const dataElement = document.getElementById('payment-report-data');
    if (!dataElement) return;
    if (typeof Chart === 'undefined') {
        document.getElementById('chart-fallback').hidden = false;
        return;
    }
    const data = JSON.parse(dataElement.textContent);
    const colors = {paid: '#248a73', pending: '#d69b29', rejected: '#d56363', invalid: '#9172bb', unknown: '#8594aa'};
    const charts = [];
    const number = new Intl.NumberFormat('en-IN');
    const money = new Intl.NumberFormat('en-IN', {style: 'currency', currency: 'INR', maximumFractionDigits: 2});
    const compact = value => Math.abs(value) >= 10000000 ? `${(value / 10000000).toFixed(1)}Cr` : Math.abs(value) >= 100000 ? `${(value / 100000).toFixed(1)}L` : number.format(value);
    const shortDate = value => new Date(`${value}T00:00:00`).toLocaleDateString('en-IN', {day:'numeric', month:'short'});
    const navigate = filters => {
        const url = new URL(data.transactionUrl, window.location.href);
        Object.entries({...data.filters, ...filters}).forEach(([key, value]) => { if (value !== null && value !== '') url.searchParams.set(key, value); });
        window.location.assign(url);
    };
    const options = (currency = false, click = null) => ({
        responsive:true, maintainAspectRatio:false,
        animation: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? false : {duration:350},
        interaction:{mode:'index', intersect:false},
        plugins:{legend:{display:false}, tooltip:{callbacks:{label: context => `${context.dataset.label}: ${currency ? money.format(context.parsed.y) : number.format(context.parsed.y)}`}}},
        scales:{x:{grid:{display:false}, border:{display:false}, ticks:{maxTicksLimit:8, maxRotation:0}}, y:{beginAtZero:true, border:{display:false}, ticks:{precision:0, callback: value => currency ? `₹${compact(value)}` : number.format(value)}}},
        onClick: click ? (_, elements) => {if (elements.length) click(elements[0]);} : undefined,
        onHover: click ? (event, elements) => {event.native.target.style.cursor = elements.length ? 'pointer' : 'default';} : undefined
    });
    const create = (id, config) => {
        const canvas = document.getElementById(id);
        if (canvas) charts.push(new Chart(canvas, config));
    };
    create('paymentTrend', {type:'line', data:{labels:data.daily.map(d => shortDate(d.date)), datasets:[{label:'Successful value', data:data.daily.map(d => d.amount), borderColor:colors.paid, backgroundColor:'rgba(36,138,115,.09)', fill:true, tension:.25, pointRadius:data.daily.length > 60 ? 0 : 2, borderWidth:2}]}, options:options(true, item => navigate({date_from:data.daily[item.index].date, date_to:data.daily[item.index].date, outcome:'paid'}))});
    create('bankShare', {type:'doughnut',data:{labels:data.banks.map(b=>b.bank),datasets:[{data:data.banks.map(b=>Number(b.amount)),backgroundColor:['#3c7ea4','#248a73'],borderWidth:0}]},options:{responsive:true,maintainAspectRatio:false,cutout:'72%',plugins:{legend:{display:true,position:'bottom'},tooltip:{callbacks:{label:c=>`${c.label}: ${money.format(c.parsed)}`}}},onClick:(_,items)=>{if(items.length) navigate({bank_type:data.banks[items[0].index].bank,outcome:'paid'});}}});
    create('paymentVolume',{type:'bar',data:{labels:data.daily.map(d=>shortDate(d.date)),datasets:[{label:'Successful payments',data:data.daily.map(d=>d.paid),backgroundColor:colors.paid,maxBarThickness:26}]},options:options(false,item=>navigate({date_from:data.daily[item.index].date,date_to:data.daily[item.index].date,outcome:'paid'}))});
    create('bankComparison',{type:'bar',data:{labels:data.banks.map(b => b.bank),datasets:[{label:'Successful value',data:data.banks.map(b => Number(b.amount)),backgroundColor:['#3c7ea4','#248a73'],borderRadius:4,maxBarThickness:42}]},options:options(true,item => navigate({bank_type:data.banks[item.index].bank,outcome:'paid'}))});
    const horizontal = (currency, click) => {
        const config = options(false, click);
        config.indexAxis = 'y';
        config.scales = {x:{beginAtZero:true, border:{display:false},ticks:{precision:0, callback:value => currency ? `₹${compact(value)}` : number.format(value)}}, y:{border:{display:false},grid:{display:false},ticks:{callback:function(value){const label = this.getLabelForValue(value); return label.length > 26 ? label.slice(0,25)+'…' : label;}}}};
        config.plugins.tooltip.callbacks.label = context => `${context.dataset.label}: ${currency ? money.format(context.parsed.x) : number.format(context.parsed.x)}`;
        return config;
    };
    create('rejectionReasons',{type:'bar',data:{labels:data.reasons.map(r => r.reason),datasets:[{label:'Responses',data:data.reasons.map(r => Number(r.count)),backgroundColor:colors.rejected,borderRadius:3,maxBarThickness:24}]},options:horizontal(false,item => navigate({outcome:'rejected',rejection_reason:data.reasons[item.index].reason}))});
    create('vendorPayments',{type:'bar',data:{labels:data.vendors.map(v => v.name),datasets:[{label:'Successful value',data:data.vendors.map(v => Number(v.amount)),backgroundColor:'#458b9a',borderRadius:3,maxBarThickness:24}]},options:horizontal(true,item => navigate({outcome:'paid',beneficiary:data.vendors[item.index].name}))});
    (data.advancedCharts || []).forEach((chart, index) => {
        const palette = ['#248a73', '#3c7ea4', '#d56363', '#9172bb'];
        const config = options(chart.currency);
        config.plugins.legend = {display:chart.datasets.length > 1, position:'bottom',labels:{boxWidth:8,font:{size:10}}};
        create(chart.id,{type:chart.type || 'bar',data:{labels:chart.labels,datasets:chart.datasets.map((set,i)=>({...set,backgroundColor:palette[i%palette.length],borderColor:palette[i%palette.length],borderWidth:2,pointRadius:chart.type === 'line' ? 3 : 0,pointHoverRadius:5,maxBarThickness:40,borderRadius:3}))},options:config});
    });
    function updateTheme() {
        const comfort = document.documentElement.classList.contains('dark');
        const tickColor = comfort ? '#1d3652' : '#334155';
        const gridColor = comfort ? 'rgba(148, 175, 204, 0.42)' : 'rgba(148, 163, 184, 0.42)';
        const legendColor = comfort ? '#14283e' : '#1e293b';
        charts.forEach(chart => {
            chart.options.color = tickColor;
            Object.values(chart.options.scales || {}).forEach(scale => {
                scale.ticks.color = tickColor;
                scale.ticks.font = {...(scale.ticks.font || {}), size: 12.5, weight: '600'};
                scale.grid.color = gridColor;
            });
            if(chart.options.plugins.legend.labels) {
                chart.options.plugins.legend.labels.color = legendColor;
                chart.options.plugins.legend.labels.font = {...(chart.options.plugins.legend.labels.font || {}), size: 13, weight: '600'};
            }
            chart.update('none');
        });
    }
    updateTheme();
    new MutationObserver(updateTheme).observe(document.documentElement,{attributes:true,attributeFilter:['class']});
})();
