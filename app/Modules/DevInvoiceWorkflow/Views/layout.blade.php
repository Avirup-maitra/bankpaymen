<x-app-layout>
@push('styles')
<style>
/* The portal's Royal Navy and Emerald Teal themes both use light work surfaces. */
.inv {
    --ink:#142d42; --muted:#445d70; --edge:#d4dee6; --accent:#106052; --wash:#e7f4f0;
    --surface:#fff; --soft:#f4f8fa;
    max-width:1460px; margin:auto; padding:clamp(16px,2.4vw,34px);
    color:var(--ink); color-scheme:light; font-size:14px; line-height:1.5;
    container:invoices / inline-size;
}
html.dark .inv {--accent:#174f91; --wash:#e9f2ff; --edge:#c9d8e7; --soft:#f2f6fb}
.inv section,.inv .sheet {
    background:var(--surface); color:var(--ink); border:1px solid var(--edge);
    border-radius:13px; margin:18px 0; box-shadow:0 2px 5px #16374e09;
}
.inv section {padding:22px; overflow:auto}
.inv h1 {color:var(--ink); font-size:clamp(23px,2vw,30px); line-height:1.25; font-weight:750; letter-spacing:-.7px; overflow-wrap:anywhere}
.inv h2 {color:var(--ink);font-size:17px;margin-bottom:14px;font-weight:700}
.inv .gridform {display:grid;grid-template-columns:repeat(auto-fit,minmax(min(200px,100%),1fr));gap:16px}
.inv .bar,.inv .heading,.inv .actions,.inv .tabs {display:flex;align-items:center;gap:12px;flex-wrap:wrap}
.inv .bar {margin:14px 0}
.inv .heading {justify-content:space-between; margin-bottom:18px}
.inv .eyebrow {display:flex;align-items:center;gap:8px;font-size:11px;letter-spacing:1.4px;text-transform:uppercase;font-weight:750;color:var(--accent);margin-bottom:7px}
.inv svg {flex-shrink:0}
.inv label {display:block; min-width:0; font-weight:650; color:#30495f; font-size:13px}
.inv input:not([type=checkbox]):not([type=hidden]),.inv select,.inv textarea {
    display:block; width:100%; min-width:0; max-width:100%; min-height:41px;
    color:#132f49!important; background-color:#fff!important; border:1px solid #91a8bd;
    padding:8px 10px; border-radius:7px; font-family:inherit;line-height:1.45; font-size:14px; font-weight:400; margin-top:6px;
}
.inv select {padding-right:34px}
.inv input::placeholder,.inv textarea::placeholder {color:#587085;opacity:1}
.inv :is(input,textarea,select,a,button,summary):focus-visible {outline:3px solid var(--accent);outline-offset:2px}
.inv a,.inv summary {color:var(--accent);font-weight:650;cursor:pointer}
.inv a:hover,.inv summary:hover {text-decoration:underline}
.inv button,.inv .primary {
    display:inline-flex; gap:7px; align-items:center; justify-content:center; min-height:40px;
    background:var(--accent); color:white; padding:9px 16px; border-radius:8px; font-weight:650;
}
.inv button:hover,.inv .primary:hover {filter:brightness(.9);text-decoration:none}
.inv button.danger {background:#a13142}
.inv .flag,.inv .ok,.inv .bad,.inv .state {display:inline-flex;align-items:center;gap:7px;font-size:12px;line-height:1.4;padding:5px 10px;border-radius:7px;font-weight:650}
.inv .flag {background:#fff5d9;color:#794504;border:1px solid #e9c977}
.inv .ok {color:#0b5d41;background:#dcfce7}
.inv .bad {background:#ffe4e6;color:#9f1239}
.inv .state {background:var(--wash);color:var(--accent)}
.inv .tabs {gap:5px; padding:5px; border:1px solid var(--edge); border-radius:11px;background:white;margin-bottom:20px}
.inv .tabs a {display:flex;align-items:center;gap:8px;padding:10px 16px;color:#425970;border-radius:7px}
.inv .tabs a:hover,.inv .tabs a[aria-current] {color:var(--accent);background:var(--wash);text-decoration:none}
.inv .tabs a[aria-current] {box-shadow:inset 0 -2px var(--accent)}
.inv .filters {display:grid;grid-template-columns:1.1fr 1.25fr .75fr 1fr 1fr 1fr;gap:14px}
.inv .filter-actions,.inv .result-head {display:flex;align-items:center;gap:18px;flex-wrap:wrap}
.inv .filter-actions {margin-top:18px}
.inv .result-head {justify-content:space-between;padding:16px 22px;border-bottom:1px solid var(--edge)}
.inv .result-head h2 {margin:0}
.inv .subtle {color:var(--muted);font-size:13px}
.inv .tablebox {overflow:auto;border-radius:0 0 13px 13px}
.inv table {width:100%;text-align:left;font-variant-numeric:tabular-nums}
.inv td,.inv th {padding:14px 18px;vertical-align:middle;color:var(--ink)}
.inv th {font-size:12px;letter-spacing:.3px;color:#344d65;background:var(--soft);white-space:nowrap}
.inv td {border-top:1px solid var(--edge)}
.inv td:first-child {overflow-wrap:anywhere}
.inv td a small {display:block;margin-top:4px; font-size:12px; font-weight:400; color:var(--muted)}
.inv .number {text-align:right;white-space:nowrap}
.inv .empty {text-align:center;padding:38px 16px 42px}
.inv .empty svg {margin:0 auto 13px;color:var(--accent);background:var(--wash);padding:12px;border-radius:16px}
.inv .empty strong {font-size:17px;display:block;margin-bottom:4px}
.inv .empty p {margin:0 auto 12px;max-width:45ch;color:var(--muted)}
.inv code {font-size:12px;overflow-wrap:anywhere}
.inv article {padding:16px 0;border-top:1px solid var(--edge)}
.inv .totals {position:sticky;bottom:0;background:#fff;border-top:2px solid var(--accent);padding:14px;z-index:1;justify-content:space-between}
.inv .sheet nav {padding:16px}
@container invoices (max-width:1080px){.inv .filters{grid-template-columns:repeat(3,minmax(0,1fr))}}
@container invoices (max-width:690px){
    .inv .filters{grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
    .inv section{padding:16px}
    .inv .tabs{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:3px}
    .inv .tabs a{flex:1;padding:8px 4px;font-size:13px;justify-content:center;text-align:center}
    .inv .tabs svg{display:none}
    .inv .result-head{padding:14px 16px}
    .inv .actions{justify-content:space-between;gap:8px;width:100%}
    .inv .primary{font-size:13px;padding:8px 12px}
    .inv .actions .flag{font-size:11px;padding:5px 7px}
    .inv .actions{gap:5px}
    .inv .empty{padding:26px 12px}
    .inv .result-table :is(tbody,tr,td){display:block}
    .inv .result-table thead{display:none}
    .inv .result-table tr{padding:12px 16px;border-top:1px solid var(--edge)}
    .inv .result-table td{padding:5px 0;border:0;text-align:left;white-space:normal;overflow-wrap:anywhere}
    .inv .result-table td[data-label]{display:grid;grid-template-columns:35% 1fr;align-items:center}
    .inv .result-table td[data-label]::before{content:attr(data-label);font-size:12px;color:var(--muted)}
    .inv .result-table .empty{padding:20px 0}
}
@container invoices (max-width:335px){.inv .filters{grid-template-columns:1fr}}
@media print{aside,nav,header,.inv .tools,.sidebar-toggle{display:none!important}.workspace-shell,.workspace-content{display:block!important;margin:0!important;padding:0!important}.inv section{overflow:visible}.inv{color:black;container-type:normal}.inv article{break-inside:avoid}}
</style>
@endpush
@php
$register = request()->routeIs('devinv.index');
$monitor = $register && request()->boolean('monitor');
$queue = $register && !$monitor && request('status')==='PENDING_APPROVAL';
@endphp
<div class="inv">
    <div class="heading">
        <div>
            <div class="eyebrow">Accounts payable</div>
            <h1>@yield('title', 'Invoice workflow')</h1>
        </div>
        <div class="actions">
            <span class="flag" title="Integration mode">
                <svg aria-hidden="true" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M8 3h8M10 3v7L4 20q0 1 1 1h14q1 0 1-1l-6-10V3M8 14h8"/></svg>
                @if(\App\Modules\DevInvoiceWorkflow\Scope::admin() && config('devInvoice.sandbox') && config('devInvoice.mode')==='MOCK')Admin Sandbox Mode · @endif{{ config('devInvoice.mode') }}
            </span>
            @if(!request()->routeIs('devinv.create','devinv.edit'))
            <a class="primary tools" href="{{route('devinv.create')}}"><svg aria-hidden="true" width="17" height="17" viewBox="0 0 20 20" stroke="currentColor" stroke-width="2"><path d="M10 3v14M3 10h14"/></svg>New invoice</a>
            @endif
        </div>
    </div>
    <div class="tabs tools" role="navigation" aria-label="Invoice workflow">
        @foreach([
            ['Invoice register', [], $register && !$queue && !$monitor, 'M5 3h14v18l-3-2-4 2-4-2-3 2V3ZM9 8h6m-6 5h6'],
            ['Approval queue', ['status'=>'PENDING_APPROVAL'], $queue, 'M9 5H5v16h14V5h-4M9 3h6v4H9zM8 13l3 3 5-5'],
            ['Staging monitor', ['monitor'=>1], $monitor, 'M3 4h18v13H3zM8 21h8m-4-4v4M6 11h3l2-4 3 7 2-3h2']
        ] as [$text,$params,$selected,$path])
            <a href="{{route('devinv.index',$params)}}" @if($selected) aria-current="page" @endif>
                <svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" fill="none"><path d="{{$path}}"/></svg>{{$text}}
            </a>
        @endforeach
        <a href="{{route('devinv.batches')}}" @if(request()->routeIs('devinv.batches')) aria-current="page" @endif>Batches</a>
        @if(\App\Modules\DevInvoiceWorkflow\Scope::admin())
            <a href="{{route('devinv.suppliers')}}" @if(request()->routeIs('devinv.suppliers','devinv.requests','devinv.profile')) aria-current="page" @endif>Suppliers &amp; sites</a>
            @if(config('devInvoice.mode')==='MOCK')
            <a href="{{route('devinv.dashboard',['org'=>$org??105])}}" @if(request()->routeIs('devinv.dashboard')) aria-current="page" @endif>DEV dashboard</a>
            <a href="{{route('devinv.bulk')}}" @if(request()->routeIs('devinv.bulk')) aria-current="page" @endif>Bulk invoices</a>
            <a href="{{route('devinv.integration',isset($org)&&isset(\App\Modules\DevInvoiceWorkflow\Chart::UNITS[$org])?['org'=>$org]:[])}}" @if(request()->routeIs('devinv.integration','devinv.accounting')) aria-current="page" @endif>ERP integration</a>
            @endif
            <a href="{{route('devinv.setup')}}" @if(request()->routeIs('devinv.setup')) aria-current="page" @endif>SBU setup</a>
        @endif
    </div>
    @if(session('invoice_notice'))<p class="ok">{{session('invoice_notice')}}</p>@endif
    @foreach($errors->all() as $error)<p class="bad">{{ $error }}</p>@endforeach
    @yield('invoice')
</div>
</x-app-layout>
