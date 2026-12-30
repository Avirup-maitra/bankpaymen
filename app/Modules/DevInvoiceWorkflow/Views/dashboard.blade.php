@extends('devInvoice::layout')
@section('title','Payables dashboard')
@section('invoice')
@include('devInvoice::supplier-style')
@php
$master=$data['master']??null;
$accounts=$data['accounts']??null;
$age=collect($data['age']??[])->groupBy('currency');
$stamp=fn($meta)=>$meta?\Carbon\CarbonImmutable::parse($meta['finish'])->setTimezone('Asia/Kolkata')->format('d M Y, H:i').' IST':'Awaiting refresh';
$bands=['Outstanding','Current','1–30 days','31–60 days','61–90 days','Over 90 days','Undated'];
@endphp
<style>
.inv .apdev .metrics,.inv .apdev .pair{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,180px),1fr));gap:12px}
.inv .apdev .pair{grid-template-columns:repeat(auto-fit,minmax(min(100%,420px),1fr))}
.inv .apdev .metrics a{padding:14px 16px;background:var(--surface);border:1px solid var(--edge);border-radius:9px;color:var(--muted);font-weight:500}
.inv .apdev .metrics b{display:block;font-size:24px;color:var(--ink);font-variant-numeric:tabular-nums}
.inv .apdev .amount{text-align:right;font-variant-numeric:tabular-nums}
.inv .apdev .track{min-width:70px;background:#e2ecf3;border-radius:4px;overflow:hidden}
.inv .apdev .track i{display:block;background:#167e75;height:8px}
.inv .apdev .track i.late{background:#ad540e}
.inv .apdev section{margin:12px 0}
.inv .apdev details{margin-top:12px}
.inv .apdev code{overflow-wrap:anywhere;user-select:all}
</style>
<div class="apdev">
<div class="sm">@include('devInvoice::erp-units',['target'=>'devinv.dashboard'])</div>
<div class="bar"><b>Oracle DEV · {{\App\Modules\DevInvoiceWorkflow\Chart::UNITS[$org]}}</b>
<a href="{{route('devinv.integration',['org'=>$org])}}">Suppliers</a>
<a href="{{route('devinv.accounting',['org'=>$org])}}">Accounts and periods</a>
<a href="{{route('devinv.batches',['org'=>$org])}}">Batches</a>
<a href="{{route('devinv.bulk')}}">Upload invoices</a>
@foreach($units as $unit)
@if($master && $accounts)<a class="primary" href="{{route('devinv.create',['erp'=>$org,'unit_id'=>$unit->id])}}">New draft · {{$unit->label}}</a>@endif
@endforeach
</div>
@if($data===null)<p class="bad">Snapshot unavailable. Check access and refresh status.</p>@endif
<p class="subtle">Suppliers · {{$stamp($master)}} ({{$data['master_status']??'No run'}}) &nbsp; Accounting · {{$stamp($accounts)}} ({{$data['accounts_status']??'No run'}})</p>
<div class="bar"><span class="{{($data['period']['open']??false)?'ok':'flag'}}">{{$date}} · {{($data['period']['open']??false)?'AP and GL open':'Posting date unavailable'}}</span>
@foreach($data['period']['matches']??[] as $p)<b>{{$p['app']==101?'GL':'AP'}} · {{$p['name']}} · {{$p['status']}}</b>@endforeach
<span class="flag">Oracle submission disabled · Forms rules pending review</span></div>
<div class="metrics">
@foreach(['suppliers'=>'Suppliers','sites'=>'Supplier sites','eligible'=>'Active pay sites','banks'=>'Bank assignments','gst'=>'GST registrations','msme_present'=>'MSME details present'] as $k=>$caption)
<a href="{{route('devinv.integration',['org'=>$org])}}">{{$caption}}<b>{{$master?number_format($master['counts'][$k]??$master[$k]??0):'—'}}</b></a>
@endforeach</div>
<div class="pair">
<section><h2>Open instalments · {{$accounts['asof']??'No snapshot'}}</h2>
@forelse($age as $currency=>$rows)
@php($tot=$rows->firstWhere('band',0))
<div class="bar"><b>{{$currency}} {{$tot['balance']}}</b><span>{{number_format($tot['n'])}} open · {{number_format($tot['held'])}} held</span></div>
<table><thead><tr><th>Due</th><th>Share by count</th><th class="amount">Count</th><th class="amount">Balance</th></tr></thead><tbody>
@foreach($rows->where('band','>',0) as $row)
<tr><td>{{$bands[$row['band']]}}</td><td><div class="track"><i class="{{$row['band']==5?'late':''}}" style="width:{{100*$row['n']/max(1,$tot['n'])}}%"></i></div></td><td class="amount">{{number_format($row['n'])}}</td><td class="amount">{{$row['balance']}}</td></tr>
@endforeach</tbody></table>
@empty<p>{{$accounts?'No outstanding instalments.':'Accounting refresh required.'}}</p>@endforelse
</section>
<section><h2>Portal drafts and approvals · MOCK</h2>
<div class="metrics">
@foreach(['DRAFT'=>'Draft','PENDING_APPROVAL'=>'Awaiting approval','RETURNED'=>'Returned','APPROVED'=>'Approved','STAGED'=>'Staged','EBS_ERROR'=>'Simulation errors'] as $status=>$label)
<a href="{{route('devinv.index',['org'=>$org,'status'=>$status])}}">{{$label}}<b>{{number_format($states[$status]??0)}}</b></a>
@endforeach</div>
<div class="bar"><a href="{{route('devinv.accounting',['org'=>$org])}}">{{$covered}} / {{$jobs->count()}} mapped jobs on chart</a>
<a href="{{route('devinv.index',['org'=>$org])}}">Invoice register →</a></div>
</section>
</div>
<section><h2>Oracle invoice activity · Last 12 months through {{$accounts['asof']??'—'}}</h2>
@if(isset($data['activity']))
<p class="subtle">Non-cancelled invoices by invoice month and currency. Payment flags reflect the refresh date.</p>
<table><thead><tr><th>Month</th><th>Currency</th><th>Invoices</th><th>Paid</th><th>Part paid</th><th>Other</th><th class="amount">Signed invoice amount</th></tr></thead><tbody>
@forelse($data['activity'] as $row)
<tr><td>{{$row['month']}}</td><td>{{$row['currency']}}</td><td>{{$row['n']}}</td><td>{{$row['paid']}}</td><td>{{$row['partial']}}</td><td>{{$row['n']-$row['paid']-$row['partial']}}</td><td class="amount">{{$row['amount']}}</td></tr>
@empty<tr><td colspan="7">No invoices in this window.</td></tr>@endforelse
</tbody></table>
<h2>Oracle interface · All sources</h2><div class="bar">
@forelse($data['interface'] as $row)<span class="state">{{$row['status']}} · {{number_format($row['n'])}}</span>@empty No retained rows. @endforelse</div>
@else<p>Refresh accounting to load monthly invoices and retained interface statuses.</p>@endif
<div class="bar"><b>Standard Invoice Workbench · APXINWKB</b>
@if(isset($forms['enabled_rules']))
<span>{{$forms['enabled_rules']}} / {{$forms['rules']}} rules enabled · {{$forms['enabled_actions']}} enabled actions · {{$forms['scopes']}} scope rows</span>
<span>{{$forms['captured']}} · Review only</span>
@else<span>Waiting for the DEV personalization inventory.</span>@endif
</div>
<details>
<summary>DEV integration setup · All operating units · Oracle submission disabled</summary>
@if(isset($setup['captured'], $setup['edition']))
<p>Last successful check · {{$setup['edition']}} · {{$setup['captured']}}</p>
<table><thead><tr><th>Check</th><th>Observed</th><th>Expected</th></tr></thead><tbody>
@foreach([
    ['Import source entries','source_rows',1],['Active portal source','active_source',1],
    ['Enabled APXIIMPT program','import_program',1],['Active Sites responsibility 50272','sites_resp',1],
    ['Operating units on ledger 1001','ledger_units',3],['Valid XXBNR objects visible','base_valid',5],
    ['APPS naming conflicts','apps_collisions',0],['Correct APPS synonyms','mapped',5],['Valid package parts','valid_parts',2],
    ['Visible disabled switches','disabled',3]
] as [$label,$key,$target])
<tr><td>{{$label}}</td><td @class(['bad'=>($setup[$key]??null)!==$target])>{{$setup[$key]??'Unknown'}}</td><td>{{$target}}</td></tr>
@endforeach
</tbody></table>
@if(($setup['apps_collisions']??0)>0)
<p class="bad">Installation paused. APPS objects occupy names reserved for synonyms. Review script 48 with the DEV DBA before making changes.</p>
@endif
<p>APPS visibility only. Check actual responsibility access in EBS. Missing objects require an owner check before installation.</p>
@else<p>No setup snapshot yet. Run this command in the private portal terminal.</p>@endif
<code>bash /var/www/pay_transaction/app/Modules/DevInvoiceWorkflow/Integration/refresh_test.sh --setup</code>
</details>
<details @if(!isset($data['activity'])) open @endif><summary>Refresh DEV from a private terminal</summary>
<code>bash /var/www/pay_transaction/app/Modules/DevInvoiceWorkflow/Integration/refresh_test.sh --ap</code></details>
</section></div>
@endsection
