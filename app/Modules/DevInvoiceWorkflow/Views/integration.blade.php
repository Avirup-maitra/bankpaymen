@extends('devInvoice::layout')
@section('title','ERP integration control centre')
@section('invoice')
@include('devInvoice::supplier-style')
@php
$last=$snapshot['last']??null;
$history=$snapshot['history']??[];
$selected=$snapshot['selected']??null;
$groups=['suppliers'=>'Suppliers','sites'=>'Supplier sites','banks'=>'Bank assignments','gst'=>'GST lines'];
$stamp=fn($value)=>$value?\Carbon\CarbonImmutable::parse($value)->setTimezone('Asia/Kolkata')->format('d M Y, H:i:s').' IST':'—';
$cmd='bash /var/www/pay_transaction/app/Modules/DevInvoiceWorkflow/Integration/refresh_test.sh --all';
@endphp
<style>
.sync .sync-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(178px,100%),1fr));gap:1px;background:var(--line)}
.sync .sync-grid>div{padding:12px 16px;background:white;overflow-wrap:anywhere}
.sync .sync-grid span{display:block;color:#4a6279;font-size:12px}
.sync .sync-grid b{display:block;font-size:21px;color:var(--navy)}
.sync code{display:block;white-space:pre-wrap;overflow-wrap:anywhere;background:#102b43;color:#e4f6ff;padding:12px;border-radius:5px;margin:10px 0;user-select:all}
.sync .sm-body{padding:14px 16px}
.sync .sm-body p{margin:4px 0}
.sync .sm-bar span{color:white}
.sync .sm-scroll{max-height:355px}
.sync .sm-group input{max-width:380px}
.sync summary{padding:12px 16px}
.sync .sm-row{overflow-wrap:anywhere}
</style>
<div class="sm sync">
@include('devInvoice::erp-units',['target'=>'devinv.integration'])
<div class="sm-box">
<div class="sm-bar"><h2>Oracle EBS · TEST</h2><span>CDBDEV / DEV / dev &nbsp; · &nbsp; {{\App\Modules\DevInvoiceWorkflow\Chart::UNITS[$org]}} {{$org}}</span><a class="sm-outline" href="{{route('devinv.accounting',['org'=>$org])}}">Accounting &amp; ageing →</a></div>
<div class="sm-row">
<div><b>Last verified session</b> &nbsp; {{$stamp(collect($history)->first(fn($r)=>isset($r['verified']))['verified']??$last['verified']??null)}}</div>
<div><b>Last successful refresh</b> &nbsp; {{$stamp($last['finish']??null)}}</div>
<a class="sm-outline" href="{{route('devinv.integration',array_filter(['org'=>$org,'q'=>$term,'vendor'=>$vendor]))}}">Reload status</a>
</div>
@if($snapshot===null)
<div class="sm-body"><span class="bad">Unable to read local TEST storage. Check the viewer and file permissions.</span></div>
@elseif(($history[0]['status']??'')==='Failed')
<div class="sm-body"><span class="bad">Refresh failed · {{$history[0]['stage']}} · {{$history[0]['error']}}</span> Previous data preserved.</div>
@elseif(($history[0]['status']??'')==='Running')
<div class="sm-body"><span class="flag">Refresh started · {{$stamp($history[0]['start'])}}</span> Check the terminal for progress.</div>
@elseif(!$last)
<div class="sm-body"><b>Waiting for the first supplier refresh</b><p>The connectivity check did not import data. Run the command below to load TEST suppliers.</p></div>
@endif
<div class="sync-grid">
@foreach($groups as $key=>$label)
<div><span>{{$label}}</span><b>{{$last?number_format($last['counts'][$key]):'—'}}</b></div>
@endforeach
<div><span>Eligible pay sites</span><b>{{$last?number_format($last['eligible']):'—'}}</b></div>
<div><span>MSME registration present</span><b>{{$last?number_format($last['msme_present']):'—'}}</b></div>
</div>
<div class="sm-tools"><span>Read-only ERP access · TEST master available for local MOCK entry</span><span class="state">Manual refresh · Schedule off</span></div>
</div>
<details class="sm-box" @if(!$last) open @endif>
<summary>Refresh supplier master from ERP TEST</summary>
<div class="sm-body">
<p>Run in a private terminal on the portal server. Confirm the DEV endpoint and enter the TEST password only at the hidden prompt.</p>
<code id="sync-cmd">{{$cmd}}</code>
<div class="sm-group"><button type="button" id="sync-copy">Copy command</button><span id="sync-msg" role="status">Once the command finishes, reload status.</span></div>
</div>
</details>
@if($last)
<div class="sm-box">
<div class="sm-bar"><h2>Latest refresh</h2><span>{{$last['seconds']}} s · {{number_format($last['missing_address'])}} sites without an address</span></div>
<div class="sm-scroll"><table><thead><tr><th>Dataset</th><th>Added</th><th>Updated</th><th>Unchanged</th><th>Absent from latest</th></tr></thead><tbody>
@foreach($groups as $key=>$label)
<tr><td>{{$label}}</td>@foreach($last['changes'][$key] as $value)<td>{{number_format($value)}}</td>@endforeach</tr>
@endforeach
</tbody></table></div>
</div>
<div class="sm-box">
<div class="sm-bar"><h2>TEST supplier directory</h2>@if($org===105)<a class="sm-outline" href="{{route('devinv.integration',['org'=>$org,'q'=>'87701'])}}">Find 87701</a>@endif</div>
<form class="sm-row" action="{{route('devinv.integration')}}"><input type="hidden" name="org" value="{{$org}}"><label class="sm-find"><input name="q" type="search" aria-label="Find TEST supplier" placeholder="Supplier name, number or ID" maxlength="100" value="{{$term}}"></label><button>Search</button><a href="{{route('devinv.integration',['org'=>$org])}}">Reset</a></form>
<div class="sm-scroll"><table><thead><tr><th>Number</th><th>Supplier</th><th>Vendor ID</th><th>Active</th><th>MSME category</th><th>Payment hold</th></tr></thead><tbody>
@forelse(array_slice($snapshot['suppliers'],0,25) as $v)
<tr><td><a href="{{route('devinv.integration',['org'=>$org,'q'=>$term,'vendor'=>$v['vendor_id']])}}#record">{{$v['number']}}</a></td><td>{{$v['name']}}</td><td>{{$v['vendor_id']}}</td><td>{{$v['active']}}</td><td>{{$v['msme']??'Unknown'}}</td><td>{{$v['hold']??'—'}}</td></tr>
@empty<tr><td colspan="6">No matching suppliers.</td></tr>@endforelse
</tbody></table></div>
@if(count($snapshot['suppliers'])>25)<div class="sm-tools">First 25 results shown. Refine your search for more specific matches.</div>@endif
</div>
@if($selected)
<div id="record" class="sm-box">
<div class="sm-bar"><h2>{{$selected['number']}} · {{$selected['name']}}</h2><a class="sm-outline" href="{{route('devinv.accounting',['org'=>$org,'supplier'=>$selected['number']])}}">Invoice workbench</a><span>Vendor ID {{$selected['vendor_id']}}</span></div>
<div class="sync-grid">
@foreach(['party_id'=>'Party ID','registry'=>'Registry','terms'=>'Terms ID','priority'=>'Payment priority','registration'=>'MSME registration','category'=>'Vendor category','subcategory'=>'Subcategory','msme'=>'MSME category','women'=>'Women Y/N'] as $key=>$label)
<div><span>{{$label}}</span><strong>{{$selected[$key]??'—'}}</strong></div>
@endforeach
</div>
@foreach(['sites'=>['code'=>'Code','site_id'=>'Site ID','active'=>'Active','pay'=>'Pay','address'=>'Address','city'=>'City','state'=>'State','pin'=>'PIN','liability'=>'Liability CCID','prepay'=>'Prepay CCID'],'banks'=>['preference'=>'Preference','masked'=>'Account','bank'=>'Bank','branch'=>'Branch','account_id'=>'Account ID','assignment_id'=>'Assignment ID','site_id'=>'Site ID','owners'=>'Owner rows','end'=>'Assignment end'],'gst'=>['state'=>'State code','line_id'=>'Line ID','reg_id'=>'Registration ID','site_id'=>'Oracle site reference','org'=>'OU','start'=>'Effective from','end'=>'Effective to']] as $key=>$columns)
<div class="sm-tools"><b>{{$groups[$key]}}</b>@if(count($snapshot[$key])>100)First 100 rows shown @endif</div>
<div class="sm-scroll"><table><thead><tr>@foreach($columns as $label)<th>{{$label}}</th>@endforeach</tr></thead><tbody>
@forelse(array_slice($snapshot[$key],0,100) as $record)
<tr>@foreach($columns as $column=>$label)<td>{{$record[$column]??'—'}}</td>@endforeach</tr>
@empty<tr><td colspan="{{count($columns)}}">No rows in TEST.</td></tr>@endforelse
</tbody></table></div>
@endforeach
</div>
@endif
@endif
<div class="sm-box">
<div class="sm-bar"><h2>Refresh history</h2><span>Latest 30 attempts</span></div>
<div class="sm-scroll"><table><thead><tr><th>Started</th><th>Status</th><th>Suppliers</th><th>Sites</th><th>Details</th></tr></thead><tbody>
@forelse($history as $run)
<tr><td>{{$stamp($run['start'])}}</td><td>{{$run['status']}}</td><td>{{$run['counts']['suppliers']??'—'}}</td><td>{{$run['counts']['sites']??'—'}}</td><td>{{$run['error']??$run['stage']}}</td></tr>
@empty<tr><td colspan="5">No refresh attempts recorded.</td></tr>@endforelse
</tbody></table></div>
</div>
</div>
<script>
document.getElementById('sync-copy').onclick=async()=>{
 const message=document.getElementById('sync-msg');
 try{await navigator.clipboard.writeText(document.getElementById('sync-cmd').textContent);message.textContent='Copied. Run in the server terminal.'}
 catch{message.textContent='Select the command above and copy it manually.'}
};
</script>
@endsection
