import Chart from 'chart.js/auto';
import { compactInr as compact, createGradient, executiveAnimation, executiveTooltipOptions, moneyFmt as money, syncChartsTheme } from './chart-theme';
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
    const shortDate = value => new Date(`${value}T00:00:00`).toLocaleDateString('en-IN', {day:'numeric', month:'short'});
    const navigate = filters => {
        if (!data.transactionUrl) return;
        const url = new URL(data.transactionUrl, window.location.href);
        Object.entries({...data.filters, ...filters}).forEach(([key, value]) => { if (value !== null && value !== '') url.searchParams.set(key, value); });
        window.location.assign(url);
    };
    const narrow = window.innerWidth < 640;
    const options = (currency = false, click = null) => ({
        responsive:true, maintainAspectRatio:false,
        animation: executiveAnimation(false),
        interaction:{mode:'index', intersect:false},
        plugins:{legend:{display:false}, tooltip: executiveTooltipOptions(context => `${context.dataset.label}: ${currency ? money.format(context.parsed.y) : number.format(context.parsed.y)}`)},
        scales:{x:{grid:{display:false}, border:{display:false}, ticks:{maxTicksLimit: narrow ? 5 : 8, maxRotation:0, font:{size: narrow ? 11 : 12.5, weight:'600'}}}, y:{beginAtZero:true, border:{display:false}, ticks:{precision:0, font:{size: narrow ? 11 : 12.5, weight:'600'}, callback: value => currency ? `₹${compact(value)}` : number.format(value)}}},
        onClick: click ? (_, elements) => {if (elements.length) click(elements[0]);} : undefined,
        onHover: click ? (event, elements) => {event.native.target.style.cursor = elements.length ? 'pointer' : 'default';} : undefined
    });
    const create = (id, config) => {
        const canvas = document.getElementById(id);
        if (canvas) charts.push(new Chart(canvas, config));
    };
    create('paymentTrend', {type:'line', data:{labels:data.daily.map(d => shortDate(d.date)), datasets:[{label:'Successful value', data:data.daily.map(d => d.amount), borderColor:colors.paid, backgroundColor: ctx => createGradient(ctx.chart.ctx, ctx.chart.chartArea, 'rgba(36,138,115,0.28)', 'rgba(36,138,115,0.01)'), fill:true, tension:.3, pointRadius:data.daily.length > 60 ? 0 : 2.5, pointHoverRadius:6, borderWidth:2.5}]}, options:options(true, item => navigate({date_from:data.daily[item.index].date, date_to:data.daily[item.index].date, outcome:'paid'}))});
    create('bankShare', {type:'doughnut',data:{labels:data.banks.map(b=>b.bank),datasets:[{data:data.banks.map(b=>Number(b.amount)),backgroundColor:['#3c7ea4','#248a73'],borderWidth:0,hoverOffset:8}]},options:{responsive:true,maintainAspectRatio:false,cutout:'72%',animation: executiveAnimation(false),plugins:{legend:{display:true,position:'bottom',labels:{usePointStyle:true,padding:14}},tooltip:executiveTooltipOptions(c=>`${c.label}: ${money.format(c.parsed)}`)},onClick:(_,items)=>{if(items.length) navigate({bank_type:data.banks[items[0].index].bank,outcome:'paid'});},onHover:(e,els)=>{e.native.target.style.cursor=els.length?'pointer':'default';}}});
    create('paymentVolume',{type:'bar',data:{labels:data.daily.map(d=>shortDate(d.date)),datasets:[{label:'Successful payments',data:data.daily.map(d=>d.paid),backgroundColor:colors.paid,maxBarThickness:26}]},options:options(false,item=>navigate({date_from:data.daily[item.index].date,date_to:data.daily[item.index].date,outcome:'paid'}))});
    create('bankComparison',{type:'bar',data:{labels:data.banks.map(b => b.bank),datasets:[{label:'Successful value',data:data.banks.map(b => Number(b.amount)),backgroundColor:['#3c7ea4','#248a73'],borderRadius:4,maxBarThickness:42}]},options:options(true,item => navigate({bank_type:data.banks[item.index].bank,outcome:'paid'}))});
    const horizontal = (currency, click) => {
        const config = options(false, click);
        config.indexAxis = 'y';
        config.scales = {x:{beginAtZero:true, border:{display:false},ticks:{precision:0, maxTicksLimit: narrow ? 5 : 8, font:{size: narrow ? 11 : 12.5, weight:'600'}, callback:value => currency ? `₹${compact(value)}` : number.format(value)}}, y:{border:{display:false},grid:{display:false},ticks:{font:{size: narrow ? 11 : 12.5, weight:'600'}, callback:function(value){const label = this.getLabelForValue(value); const max = narrow ? 16 : 26; return label.length > max ? label.slice(0,max - 1)+'…' : label;}}}};
        config.plugins.tooltip.callbacks.label = context => `${context.dataset.label}: ${currency ? money.format(context.parsed.x) : number.format(context.parsed.x)}`;
        return config;
    };
    create('rejectionReasons',{type:'bar',data:{labels:data.reasons.map(r => r.reason),datasets:[{label:'Responses',data:data.reasons.map(r => Number(r.count)),backgroundColor:colors.rejected,borderRadius:3,maxBarThickness:24}]},options:horizontal(false,item => navigate({outcome:'rejected',rejection_reason:data.reasons[item.index].reason}))});
    create('vendorPayments',{type:'bar',data:{labels:data.vendors.map(v => v.name),datasets:[{label:'Successful value',data:data.vendors.map(v => Number(v.amount)),backgroundColor:'#458b9a',borderRadius:3,maxBarThickness:24}]},options:horizontal(true,item => navigate({outcome:'paid',beneficiary:data.vendors[item.index].name}))});
    (data.advancedCharts || []).forEach((chart, index) => {
        const palette = ['#248a73', '#3c7ea4', '#d56363', '#9172bb'];
        const config = options(chart.currency);
        config.plugins.legend = {display:chart.datasets.length > 1, position:'bottom',labels:{boxWidth:12,font:{size:12.5, weight:'600'}}};
        create(chart.id,{type:chart.type || 'bar',data:{labels:chart.labels,datasets:chart.datasets.map((set,i)=>({...set,backgroundColor:palette[i%palette.length],borderColor:palette[i%palette.length],borderWidth:2,pointRadius:chart.type === 'line' ? 3 : 0,pointHoverRadius:5,maxBarThickness:40,borderRadius:3}))},options:config});
    });
    if (charts.length) {
        syncChartsTheme(charts);
    }
})();
