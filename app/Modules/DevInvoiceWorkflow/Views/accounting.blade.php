@extends('devInvoice::layout')
@section('title','TEST accounting workbench')
@section('invoice')
@include('devInvoice::supplier-style')
@php
$url=route('devinv.accounting');
$last=$data['last']??null;
$run=$data['history'][0]??null;
$unitLabels=$units->pluck('label','id');
$missingJobs=array_keys(array_diff_key($jobMap,$data['jobs']??[]));
$age=collect($data['ageing']??[]);
$over90=$age->where('band',5)->sum('n');
$totalItems=$age->where('band',0)->sum('n');
$fractional=$age->contains(fn($a)=>$a['currency']==='INR' && preg_match('/[.][0-9]{2}[0-9]*[1-9]|[eE]/',$a['balance']));
$bands=['Net outstanding','Current / due today','1–30 days','31–60 days','61–90 days','Over 90 days','No due date'];
$lines=$input['lines']??[['amount'=>'','splits'=>[['ccid'=>'','amount'=>'']]]];
$stamp=fn($value)=>\Carbon\CarbonImmutable::parse($value)->setTimezone('Asia/Kolkata')->format('d M Y · H:i').' IST';
@endphp
<style>
.ac .sm-scroll table{width:100%;table-layout:auto!important}
.ac .sm-scroll td,.ac .sm-scroll th{width:auto!important;white-space:nowrap!important}
.ac .sm-row{justify-content:start;align-items:end}
.ac .sm-row label{flex:1 1 130px}
.ac .sm-row select{width:100%;height:41px!important;margin-top:6px!important}
.ac .sm-body{padding:14px 16px}
.ac .sm-body p{margin:4px 0}
.ac .sm-bar span{color:white}
.ac .sm-group{padding:10px 15px}
.ac summary{padding:12px 16px}
.ac code{display:block;user-select:all;white-space:pre-wrap;overflow-wrap:anywhere;background:#132f49;color:#e8f4ff;border-radius:6px;padding:12px;margin:10px 0}
.ac .ac-pair{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(440px,100%),1fr));gap:14px}
.ac .ac-line{margin:12px 14px;border:1px solid var(--line);border-radius:6px}
.ac .ac-line>.sm-row{background:#eef4fa}
.ac .ac-line .sm-row{padding:8px 12px}
.ac .ac-line .sm-row input{height:34px!important;min-height:34px!important}
.ac .ac-split{display:grid;grid-template-columns:minmax(100px,2fr) minmax(94px,1fr) auto;gap:9px;align-items:end;padding:8px 12px}
.ac .ac-split button{padding:4px 8px}
.ac .ac-line .sm-tools{margin-top:6px}
.ac .money{text-align:right}
</style>
<div class="sm ac">
@include('devInvoice::erp-units',['target'=>'devinv.accounting'])
<div class="sm-box"><div class="sm-tools"><b>AP invoice workbench</b>
<a href="{{route('devinv.batches')}}">Batch controls</a>
@if(!$last)<span class="flag">Waiting for TEST accounting refresh</span>
@elseif(!$jobMap)<a href="{{route('devinv.setup')}}">Map SBU jobs to enable invoice entry</a>
@else
@foreach($units as $u)
<a class="sm-outline" href="{{route('devinv.create',['erp'=>$org,'unit_id'=>$u->id,'vendor_id'=>$data['supplier']['vendor_id']??null,'gl_date'=>$input['date']])}}">New TEST draft · {{$u->label}}</a>
@endforeach
@endif
</div></div>
<div class="sm-box">
<div class="sm-bar"><h2>{{\App\Modules\DevInvoiceWorkflow\Chart::UNITS[$org]}} {{$org}} · Ledger 1001 · Chart 101</h2><a class="sm-outline" href="{{route('devinv.integration',['org'=>$org])}}">Supplier refresh</a></div>
<div class="sm-tools">
<span>Oracle TEST · Read only</span>
@if($last)<b>{{number_format($last['counts']['combinations'])}} {{Str::plural('combination',$last['counts']['combinations'])}} · {{$stamp($last['finish'])}}</b>@endif
<a href="{{$url}}?org={{$org}}">Reload status</a>
</div>
@if($data===null)<div class="sm-body"><span class="bad">Local accounting viewer unavailable.</span></div>
@elseif(($run['status']??'')==='Failed')<div class="sm-body"><span class="bad">Refresh failed · {{$run['stage']}} · {{$run['error']}}</span> Previous snapshot preserved.</div>
@elseif(($run['status']??'')==='Running')<div class="sm-body"><span class="flag">Reading {{$run['stage']}} · {{number_format($run['counts']['combinations']??0)}} combinations</span></div>
@endif
<details @if(!$last) open @endif><summary>{{$last?'Refresh Oracle TEST accounting data':'First accounting refresh required'}}</summary>
<div class="sm-body">Run in a private server terminal. Check the TEST endpoint before entering the password at the hidden prompt.
<code>bash /var/www/pay_transaction/app/Modules/DevInvoiceWorkflow/Integration/refresh_test.sh --all</code>
Supplier data stays in its separate snapshot. Refresh the page after the command completes.</div></details>
</div>
<div class="sm-box">
<div class="sm-bar"><h2>Account and supplier lookup</h2><span>Exact codes · Keep leading zeros</span></div>
<form class="sm-row" method="get" action="{{$url}}"><input type="hidden" name="org" value="{{$org}}">
@foreach(['date'=>'GL date','supplier'=>'Supplier number','job'=>'Project / job','account'=>'Account code','ccid'=>'Oracle CCID'] as $key=>$label)
<label>{{$label}}<input type="{{$key==='date'?'date':'text'}}" name="{{$key}}" value="{{$input[$key]??''}}" placeholder="{{['supplier'=>'87701','job'=>'71160','account'=>'10001','ccid'=>'8253705'][$key]??''}}"></label>
@endforeach
<button>Look up</button>
</form>
@if(!empty($input['supplier']))
<div class="sm-tools">
@if(isset($data['supplier']))
<b>{{$data['supplier']['name']}} · {{$data['supplier']['number']}}</b><span>{{count($data['sites'])}} {{Str::plural('site',count($data['sites']))}} · GST states {{implode(', ',$data['gst_states'])?:'—'}}</span>
<a href="{{route('devinv.integration',['org'=>$org,'vendor'=>$data['supplier']['vendor_id'],'q'=>$data['supplier']['number']])}}#record">View supplier</a>
@else Supplier number not found in the TEST snapshot.
@endif
</div>
@endif
@if($last)
<div class="sm-group">
<span class="{{$data['calendar']['open']?'ok':'bad'}}">{{$input['date']}} · {{$data['calendar']['open']?'AP and GL open':'Blocked · check both periods'}}</span>
@if(!$data['calendar']['open'] && !empty($data['latest_open']))
<span>Latest common open period · {{$data['latest_open']['name']}} ({{$data['latest_open']['start']}} to {{$data['latest_open']['end']}})</span>
@endif
@foreach($data['calendar']['matches'] as $period)<b>{{$period['app']===101?'GL':'AP'}} · {{$period['name']}} · {{$period['status']}}</b>@endforeach
</div>
<div class="sm-scroll"><table><thead><tr><th>CCID</th><th>Eight segments</th><th>Account description</th><th>SBU</th><th>Distribution check</th></tr></thead><tbody>
@forelse(array_slice($data['accounts'],0,100) as $account)
@php
$mapping=$jobMap[$account['job']]??[];
$valid=$account['valid'] && \App\Modules\DevInvoiceWorkflow\Chart::valid($account['segments']) && count($mapping)===1;
@endphp
<tr><td>{{$account['ccid']}}</td><td>{{$account['segments']}}</td><td>{{$account['label']??'Unresolved'}}</td>
<td>{{count($mapping)===1?$unitLabels[$mapping[0]['unit_id']]:($mapping?'Ambiguous':'Unmapped')}}</td>
<td><span class="{{$valid?'ok':'bad'}}">{{$valid?'Account valid':'Blocked'}}</span></td></tr>
@empty<tr><td colspan="5">Enter an exact job, account code or CCID to find a combination.</td></tr>@endforelse
</tbody></table></div>
@if(count($data['accounts'])>100)<div class="sm-tools">Showing the first 100. Refine the lookup to narrow the results.</div>@endif
@endif
</div>
@if($last)
<div class="ac-pair">
<div class="sm-box">
<div class="sm-bar"><h2>Accounting periods · {{substr($input['date'],0,4)}}</h2><span>O = open</span></div>
<div class="sm-scroll"><table><thead><tr><th>Period</th><th>From</th><th>To</th><th>AP</th><th>GL</th></tr></thead><tbody>
@foreach($data['periods'] as $p)
<tr><td>{{$p['name']}}</td><td>{{$p['start']}}</td><td>{{$p['end']}}</td><td>{{$p['ap']??'—'}}</td><td>{{$p['gl']??'—'}}</td></tr>
@endforeach
</tbody></table></div>
</div>
<div class="sm-box">
<div class="sm-bar"><h2>Payables ageing</h2><span>As of {{$last['asof']}}</span></div>
<div class="sm-scroll"><table><thead><tr><th>Due bucket</th><th>Currency</th><th>Instalments</th><th>Held</th><th class="money">Balance</th></tr></thead><tbody>
@foreach($data['ageing'] as $a)
<tr style="font-weight:{{$a['band']?400:700}}"><td>{{$bands[$a['band']]}}</td><td>{{$a['currency']}}</td><td>{{number_format($a['n'])}}</td><td>{{number_format($a['held'])}}</td><td class="money">{{$a['balance']}}</td></tr>
@endforeach
</tbody></table></div>
@foreach($age->where('band',0) as $summary)
@if(isset($summary['fractional']))
<div class="sm-body"><b>{{$summary['currency']}} · Credits {{$summary['credits']}}</b>
@if($summary['currency']==='INR') · {{$summary['fractional']}} instalments with fractional paise @endif
<p>Due dates {{$summary['earliest']??'—'}} to {{$summary['latest']??'—'}} · Latest invoice {{$summary['invoice']??'—'}}</p>
<p>Latest schedule change {{$summary['changed']??'—'}}</p></div>
@endif
@endforeach
@if($totalItems && $over90===$totalItems)
<div class="sm-group"><span class="flag">All {{number_format($totalItems)}} instalments show over 90 days overdue. This reflects the due dates in TEST. Check clone freshness before using these figures.</span></div>
@endif
@if($fractional)<div class="sm-group"><span class="flag">The ERP balance contains fractions of a paise. Full precision is shown.</span></div>@endif
<div class="sm-tools">Open instalments including credits. Held counts use the payment schedule hold flag.</div>
</div>
</div>
<details class="sm-box"><summary>Job coverage · {{count(array_intersect_key($jobMap,$data['jobs']))}} of {{count($jobMap)}} configured jobs found on chart 101 · {{count($missingJobs)}} missing</summary>
@if($missingJobs)<div class="sm-group"><span class="flag">No GL combination · {{implode(', ',$missingJobs)}}</span></div>@endif
<div class="sm-scroll"><table><thead><tr><th>Portal job</th><th>Project value</th><th>Job source</th><th>Combinations</th><th>Mapping</th></tr></thead><tbody>
@foreach($jobMap as $code=>$links)
@php
$project=$data['projects'][$code]??null;
$problem=isset($data['projects'])?(!$project?'Project value missing':(!$project['valid']?'Project inactive or summary':null)):null;
@endphp
<tr><td><a href="{{$url}}?{{http_build_query(['org'=>$org,'date'=>$input['date'],'supplier'=>$input['supplier']??'','job'=>$code])}}">{{$code}}</a></td><td>{{$project['label']??(isset($data['projects'])?'—':'Refresh to check')}}</td><td>{{implode(', ',array_column($links,'source'))}}</td><td>{{number_format($data['jobs'][$code]??0)}}</td><td>{{count($links)!==1?'Ambiguous':($problem??(isset($data['jobs'][$code])?'Matched':'No combination'))}}</td></tr>
@endforeach
</tbody></table></div></details>
@endif
<div class="sm-box" id="voucher">
<div class="sm-bar"><h2>Invoice check · Standard · INR</h2><span>Preview only</span></div>
@if($issues!==null)
<div class="sm-body" role="status">
@forelse($issues as $issue)<p class="bad">{{$issue}}</p>@empty<span class="ok">Period, supplier, SBU, distribution accounts and totals passed.</span>@endforelse
</div>
@endif
@if($last && $jobMap && isset($data['supplier']))
<div class="sm-tools">Supplier snapshot {{$stamp($data['master_time'])}} · Check site, job and signed splits. No tax calculation, duplicate invoice check or posting.</div>
<form method="post" action="{{$url}}#voucher">@csrf<input type="hidden" name="org" value="{{$org}}">
<input type="hidden" name="supplier" value="{{$data['supplier']['number']}}">
<div class="sm-row">
<label>{{ $org===104?'Operating unit':'SBU' }}<select required name="unit"><option value="">Choose SBU</option>@foreach($units as $unit)<option value="{{$unit->id}}" @selected(($input['unit']??'')==$unit->id)>{{$unit->label}}</option>@endforeach</select></label>
<label>Pay site<select required name="site"><option value="">Choose site</option>@foreach($data['sites'] as $site)@if($site['active']==='Y' && $site['pay']==='Y')<option value="{{$site['site_id']}}" @selected(($input['site']??'')==$site['site_id'])>{{$site['code']}} · {{$site['site_id']}}</option>@endif @endforeach</select></label>
<label>GL date<input name="date" type="date" required value="{{$input['date']}}"></label>
<label>Invoice amount<input name="amount" required inputmode="decimal" value="{{$input['amount']??''}}"></label>
</div>
<div id="ac-lines">
@foreach($lines as $line)
<div class="ac-line">
<div class="sm-row"><b data-number>Item line</b><label>Line amount<input required data-line value="{{$line['amount']}}"></label><button type="button" class="sm-outline" data-remove>Remove line</button></div>
<div class="ac-splits">
@foreach($line['splits'] as $split)
<div class="ac-split"><label>Distribution CCID<input required inputmode="numeric" data-id value="{{$split['ccid']}}"></label><label>Signed amount<input required inputmode="decimal" data-sum value="{{$split['amount']}}"></label><button type="button" class="sm-outline" data-delete aria-label="Remove distribution">×</button></div>
@endforeach
</div>
<div class="sm-tools"><button class="sm-outline" type="button" data-add>Add distribution</button></div>
</div>
@endforeach
</div>
<div class="sm-tools"><button class="sm-outline" type="button" id="ac-more">Add item line</button><button>Validate invoice</button></div>
</form>
@else<div class="sm-body">Load accounting data and look up a TEST supplier number to check invoice lines and distributions.</div>@endif
</div>
</div>
<script>
(()=>{
 const root=document.querySelector('#ac-lines');
 if(!root)return;
 function reset(){
  [...root.children].forEach((line,i)=>{
   const key='lines['+i+']';
   line.querySelector('[data-number]').textContent='Item line '+(i+1);
   line.querySelector('[data-line]').name=key+'[amount]';
   line.querySelector('[data-remove]').disabled=root.children.length===1;
   const splits=line.querySelectorAll('.ac-split');
   splits.forEach((row,j)=>{
    const sub=key+'[splits]['+j+']';
    row.querySelector('[data-id]').name=sub+'[ccid]';
    row.querySelector('[data-sum]').name=sub+'[amount]';
    row.querySelector('[data-delete]').disabled=splits.length===1;
   });
   line.querySelector('[data-add]').disabled=splits.length>=30;
  });
  document.querySelector('#ac-more').disabled=root.children.length>=30;
 }
 function duplicate(el){
  const copy=el.cloneNode(true);
  copy.querySelectorAll('input').forEach(input=>input.value='');
  el.parentNode.append(copy);
  return copy;
 }
 document.querySelector('#ac-more').onclick=()=>{
  const copy=duplicate(root.firstElementChild);
  copy.querySelectorAll('.ac-split:not(:first-child)').forEach(row=>row.remove());
  reset();
 };
 root.onclick=e=>{
  const line=e.target.closest('.ac-line');
  if(!line)return;
  if(e.target.matches('[data-add]'))duplicate(line.querySelector('.ac-split'));
  if(e.target.matches('[data-delete]'))e.target.closest('.ac-split').remove();
  if(e.target.matches('[data-remove]'))line.remove();
  reset();
 };
 reset();
})();
</script>
@endsection
