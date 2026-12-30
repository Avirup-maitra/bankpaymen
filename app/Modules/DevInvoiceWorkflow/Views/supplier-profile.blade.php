@extends('devInvoice::layout')
@section('title','Supplier details')
@section('invoice')
@include('devInvoice::supplier-style')
<style>
.inv .pf{display:grid;grid-template-columns:185px minmax(0,1fr);gap:14px;align-items:start}
.pf aside.pf-menu{display:block;position:sticky;top:12px;width:auto;height:auto;background:white;color:var(--ink);border:1px solid var(--line);border-radius:6px;padding:5px;z-index:2}
.pf .pf-menu a{display:block;padding:9px 10px;font-size:13px;font-weight:550;color:#244968;border-radius:4px}
.pf .pf-menu a:is(:hover,.chosen){text-decoration:none;background:#e3efff;box-shadow:inset 3px 0 #145897;color:#104e87}
.pf .pf-menu small{display:block;padding:10px;color:#526b83;font-size:10px;text-transform:uppercase;letter-spacing:1px;font-weight:700}
.pf .sm-box{scroll-margin-top:18px}
.pf .pf-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(185px,100%),1fr));gap:10px 14px;padding:12px 15px}
.inv .pf label{font-size:12px}
.inv .pf .pf-grid input:not([type=hidden]):not([type=checkbox]),.inv .pf .pf-grid select{margin-top:3px;font-size:13px;min-height:34px;height:34px;border-radius:4px;padding:5px 9px}
.inv .pf .pf-grid select{padding-right:28px}
.pf .pf-grid div,.pf .pf-grid label{min-width:0;overflow-wrap:anywhere}
.pf .pf-grid div span{display:block;color:#50677d;font-size:12px;margin-bottom:3px}
.pf .pf-grid div b{font-weight:650}
.pf .pf-body{min-width:0}
.pf #bank .sm-scroll{max-height:480px}
.pf #bank table{min-width:1020px}
.pf #bank td{white-space:normal;vertical-align:top}
.pf #bank td:nth-child(3){min-width:175px}
.pf #bank td:nth-child(6){min-width:152px}
.pf .pf-body h3{font-weight:700;color:#284661;margin:9px 15px 0;font-size:13px}
.pf details{margin:10px 15px}
.pf details summary{padding:5px 0}
.pf .pf-info{font-size:12px;color:#465e75;padding:9px 15px;overflow-wrap:anywhere}
.pf .pf-body .sm-tools{padding:8px 14px}
.pf .pf-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.pf .pf-actions button{padding:5px 12px}
.pf .pf-body h2{font-size:14px}
.pf .pf-actions input[type=text]:not([type=checkbox]):not([type=hidden]){margin:0;max-width:240px;min-height:33px;font-size:13px;padding:6px}
.sm .pf-head{background:white;border:1px solid var(--line);border-radius:6px;margin-bottom:12px}
.sm .pf-head b{font-size:16px;overflow-wrap:anywhere}
.sm .pf-head p{font-size:12px;color:#445d70;margin-top:4px}
.pf .pf-body .sm-scroll{max-height:255px}
.pf .pf-list{padding:10px 14px;border-bottom:1px solid var(--line)}
.pf .pf-list .pf-grid{padding:10px 0}
.pf .pf-list .sm-group{justify-content:space-between}
.pf .pf-list p{overflow-wrap:anywhere;margin:5px 0}
.pf .pf-grid .pf-wide{grid-column:1/-1}
@container invoices (min-width:720px){.pf .pf-long{grid-column:span 2}}
@container invoices (max-width:950px){
.inv .pf{grid-template-columns:minmax(0,1fr)}
.pf aside.pf-menu{display:flex;position:static;flex-wrap:wrap}
.pf .pf-menu small{display:none}
.pf .pf-menu a{padding:6px 9px;font-size:12px}
}
</style>
@php
$action=route('devinv.profile.update',$vendor);
$section=['company'=>'Quick update','address'=>'Address book','contacts'=>'Vendor details','classification'=>'MSME details','tax'=>'GST by state','bank'=>'Banking details','controls'=>'Terms & controls','exchange'=>'Approvals & exchange'];
$selectedId=$site?->vendor_site_id;
@endphp
<div class="sm">
<div class="sm-row pf-head">
<div><b>{{$header->vendor_name}} · {{$supplier->vendor_num}}</b>
<p>Vendor ID {{$vendor}} &nbsp; · &nbsp; Party ID {{$header->party_id??'—'}} &nbsp; · &nbsp; Registry ID {{$registry??"—"}} &nbsp; · &nbsp; PAN {{$supplier->pan??'—'}}</p></div>
<div class="sm-group"><span class="sm-dot {{$supplier->active?'yes':''}}">{{$supplier->active?'Active':'Inactive'}}</span>
<a class="sm-reset" href="{{route('devinv.suppliers',['search'=>$supplier->vendor_num,'supplier'=>$vendor])}}">← Supplier list</a></div>
</div>
<div class="pf">
<aside class="pf-menu" aria-label="Supplier sections">
<small>Company profile</small>
@foreach($section as $anchor=>$title)
<a href="#{{$anchor}}" @class(['chosen'=>$loop->first])>{{$title}}</a>
@endforeach
</aside>
<div class="pf-body">
<div class="sm-box" id="company">
<div class="sm-bar"><h2>Quick update</h2><span>Oracle supplier · AP_SUPPLIERS</span></div>
<div class="pf-info">Save a change for review. Approvals update this MOCK profile only. Blank hold flags mean the setting has not been imported.</div>
<form method="post" action="{{$action}}">
@include('devInvoice::profile-meta',['entity'=>$profile::HEADER])
@include('devInvoice::profile-fields',['labels'=>$profile::COMPANY,'record'=>(array)$header])
<h3>Purchasing and payment holds</h3>
@include('devInvoice::profile-fields',['labels'=>$profile::HOLDS,'record'=>(array)$header])
<details><summary>Payment terms and accounting</summary>
@include('devInvoice::profile-fields',['labels'=>$profile::PAY,'record'=>(array)$header])
</details>
<div class="sm-tools"><span class="sm-caption">Active from {{substr($header->start_date_active??'',0,10)?:'—'}}</span><button>Save for review</button></div>
</form>
</div>
<div class="sm-box" id="address">
<div class="sm-bar"><h2>Address book · {{$sites->count()}} sites</h2><a class="sm-outline" href="{{route('devinv.suppliers',['search'=>$supplier->vendor_num,'supplier'=>$vendor])}}#site-detail">Manage sites</a></div>
@if($site)
<div class="sm-row">
<label class="sm-find"><input id="pf-site" type="search" placeholder="Filter by code, address, ID or OU" aria-label="Find a supplier site"></label>
<label><select id="pf-status" aria-label="Site status"><option value="">All sites</option><option value="1">Active</option><option value="0">Inactive</option></select></label>
</div>
<div class="sm-scroll"><table><thead><tr><th>Site code</th><th>Site ID</th><th>OU</th><th>Address</th><th>Ship to / Bill to</th><th>Status</th><th>Pay site</th></tr></thead><tbody>
@foreach($sites as $s)
<tr data-active="{{$s->active}}" @if($s->vendor_site_id===$selectedId)style="background:#e1efff"@endif>
<td><a href="{{route('devinv.profile',['vendor'=>$vendor,'site'=>$s->vendor_site_id])}}#contacts">{{$s->vendor_site_code}}</a></td><td>{{$s->vendor_site_id}}</td><td>{{$s->org_id}}</td>
<td class="sm-text">{{implode(', ',array_filter([$s->address_line1,$s->city,$s->state,$s->zip],fn($x)=>filled($x)))}}</td><td>{{$s->ship_code??$s->ship_to_location_id??'—'}}<br>{{$s->bill_code??$s->bill_to_location_id??'—'}}</td><td>{{$s->active?'Active':'Inactive'}}</td><td>{{$s->pay_site?'Yes':'No'}}</td>
</tr>
@endforeach
</tbody></table></div>
<p class="pf-info">Select a site code to view its contacts, purchasing and payment setups.</p>
@else<p class="sm-blank">No Oracle sites linked.</p>@endif
</div>
<div class="sm-box" id="contacts">
<div class="sm-bar"><h2>Vendor details and relationship</h2><span>Site {{$site?->vendor_site_code??'—'}}</span></div>
@if($site)
<div class="pf-grid">
@foreach(['Operating unit'=>$site->org_id.' · '.(\App\Modules\DevInvoiceWorkflow\Chart::UNITS[$site->org_id]??''),'Party site ID'=>$site->party_site_id,'Location ID'=>$site->location_id,'State'=>$site->state,'City'=>$site->city,'Address'=>$site->address_line1] as $key=>$value)<div><span>{{$key}}</span><b>{{$value?:'—'}}</b></div>@endforeach
</div>
<form method="post" action="{{$action}}">
@include('devInvoice::profile-meta',['entity'=>'FORM'])
@include('devInvoice::profile-fields',['labels'=>$profile::DETAILS,'record'=>$details])
<h3>Relationship @if($related) · {{$related}} @endif</h3>
@include('devInvoice::profile-fields',['labels'=>$profile::RELATED,'record'=>$details])
<div class="sm-tools"><span class="sm-caption">XXBNR Supplier Master · site ID {{$site->vendor_site_id}}</span><button>Save vendor details</button></div>
</form>
@else<p class="pf-info">A linked Oracle site is required for contact and relationship fields.</p>@endif
</div>
<div class="sm-box" id="classification">
<div class="sm-bar"><h2>MSME details</h2><span>{{str_replace('_',' ',$msme['classification']??'Unknown')}}</span></div>
<form method="post" action="{{$action}}">
@include('devInvoice::profile-meta',['entity'=>'MSME'])
<div class="pf-grid"><label>MSME status<select name="fields[classification]">
@foreach(['UNKNOWN'=>'Unknown','MICRO'=>'Micro','SMALL'=>'Small','MEDIUM'=>'Medium','NON_MSME'=>'Non-MSME'] as $k=>$text)
<option value="{{$k}}" @selected(($msme['classification']??'UNKNOWN')===$k)>{{$text}}</option>
@endforeach
</select></label>
<div><span>AP small business flag</span><b>{{$header->small_business_flag??'—'}}</b></div>
<div><span>AP women owned flag</span><b>{{$header->women_owned_flag??'—'}}</b></div>
<div><span>Source</span><b>{{$msme['source']??'Not supplied'}}</b></div>
@if(($msme['source']??null)==='PO_VENDORS_DFV' && empty($msme['udyam_number']))
<div><span>Oracle registration</span><b>Blank in ERP extract</b></div>
@endif</div>
@include('devInvoice::profile-fields',['labels'=>$profile::CLASSIFICATION,'record'=>$msme])
<div class="sm-tools"><span class="sm-caption">Verify against XXCUST_SUPPLIER_MASTER or PO_VENDORS_DFV.</span><button>Save classification</button></div>
</form>
</div>
<div class="sm-box" id="tax">
<div class="sm-bar"><h2>GST registrations by state</h2><span>{{count($gst)}} registrations</span></div>
<div class="sm-scroll"><table><thead><tr><th>State</th><th>GSTIN</th><th>Source</th><th>Site link</th></tr></thead><tbody>
@forelse($gst as $reg)
<tr><td>{{$reg->state_code}} · {{$profile::STATES[$reg->state_code]??'Unmapped'}}</td><td class="sm-code">{{$reg->gstin}}</td><td>{{$reg->source}}</td><td>Unconfirmed</td></tr>
@empty<tr><td colspan="4">No GST registrations supplied.</td></tr>@endforelse
</tbody></table></div>
<form class="sm-row" method="post" action="{{$action}}">
@include('devInvoice::profile-meta',['entity'=>'GST'])
<label class="sm-find"><input name="fields[gstin]" required minlength="15" maxlength="15" placeholder="GSTIN · 15 characters" aria-label="New GSTIN"></label><button>Add registration for review</button>
</form>
@if($taxLines->isNotEmpty())
<h3>Oracle GST registration lines · {{$taxLines->count()}}</h3>
<p class="pf-info">Site references apply to Oracle registration lines. A state match alone cannot confirm a GSTIN.</p>
@foreach($comparisons as $comparison)
<p class="pf-info"><b>Same GSTIN confirmed by Oracle</b> · Site line {{$comparison->site_line}} and supplier line {{$comparison->unscoped_line}} share one registration number.</p>
@endforeach
<div class="sm-scroll"><table><thead><tr><th>State</th><th>Registration / line ID</th><th>Site</th><th>OU</th><th>Effective from</th><th>Effective to</th></tr></thead><tbody>
@foreach($taxLines as $line)
@php
$taxSite=$line->party_site_id ? $sites->where('org_id',$line->org_id)->firstWhere('vendor_site_id',$line->party_site_id) : null;
@endphp
<tr><td>{{$line->state_code}} · {{$profile::STATES[$line->state_code]??'Unknown'}}</td><td>{{$line->party_reg_id}} / {{$line->party_reg_line_id}}</td><td>@if($taxSite){{$taxSite->vendor_site_code}} · {{$taxSite->active?'Active':'Inactive'}}@elseif($line->party_site_id)Unresolved@else No site listed @endif</td><td>{{$line->org_id??'—'}}</td><td>{{substr($line->effective_from??'',0,10)}}</td><td>{{substr($line->effective_to??'',0,10)?:'—'}}</td></tr>
@endforeach
</tbody></table></div>
@endif
<p class="pf-info">State comes from the GSTIN prefix. Confirm the supplier site in Oracle before using a registration on an invoice.</p>
</div>
<div class="sm-box" id="bank">
<div class="sm-bar"><h2>Banking details</h2><span>{{$banks->count()}} assignments</span></div>
<p class="pf-info">Preference ranks payment assignments. Primary identifies the owner of each account. An ownership end date applies only to that owner.</p>
<div class="sm-scroll"><table><thead><tr><th>Pref.</th><th>Account / ID</th><th>Bank / branch</th><th>IFSC / MICR</th><th>Scope / payee</th><th>Owner ID / status</th><th>Assignment ID / dates</th><th>Account dates</th></tr></thead><tbody>
@forelse($banks as $b)
<tr>
<td>{{$b->order_of_preference??'—'}}</td>
<td><b>{{$b->masked_bank_account_num}}</b> {{$b->currency_code}}<br>{{$b->ext_bank_account_id}} {{$b->account_type}}</td>
<td>{{$b->bank_name?:($b->bank_id?'Bank #'.$b->bank_id:'—')}}<br>{{$b->branch_name?:($b->branch_id?'Branch #'.$b->branch_id:'—')}}
@if($b->bank_name && $b->bank_id)<br><small>IDs {{$b->bank_id}} / {{$b->branch_id??'—'}}</small>@endif</td>
<td>{{$b->ifsc?:'—'}}<br>{{$b->micr?:'—'}}</td>
<td>{{$b->supplier_site_id?'Site '.$b->supplier_site_id:'Supplier'}}<br>{{$b->ext_payee_id}}</td>
<td>
@forelse($owners->get($b->ext_bank_account_id,[]) as $owner)
<div><b>{{$owner->account_owner_id}}</b> · {{match($owner->primary_flag){'Y'=>'Primary owner','N'=>'Non-primary',default=>'Flag unknown'} }}
@if($owner->end_date)
<br><strong style="color:#933512">Owner end · {{substr($owner->end_date,0,10)}}</strong>
@endif
</div>
@empty
{{$b->matching_owner_rows===null?'Unconfirmed':$b->matching_owner_rows.' matching row(s)'}}
@endforelse
</td>
<td>{{$b->instrument_payment_use_id}}<br>{{$b->assignment_from??'—'}} / {{$b->assignment_to??'—'}}</td>
<td>{{$b->account_start??$b->start_date??'—'}} / {{$b->account_end??$b->end_date??'—'}}</td></tr>
@empty<tr><td colspan="8">No Oracle bank assignments supplied.</td></tr>@endforelse
</tbody></table></div>
@if(isset($versions[$profile::BANK]))
<details><summary>Add a masked bank assignment</summary>
<p class="pf-info">Use existing Oracle IDs and the last four digits only. These references cannot change payment instructions.</p>
<form method="post" action="{{$action}}">
@include('devInvoice::profile-meta',['entity'=>$profile::BANK])
<div class="pf-grid"><label>Scope<select name="fields[supplier_site_id]"><option value="">Supplier level</option>@foreach($sites as $s)<option value="{{$s->vendor_site_id}}">{{$s->vendor_site_code}} · OU {{$s->org_id}}</option>@endforeach</select></label></div>
@include('devInvoice::profile-fields',['labels'=>$profile::BANK_FIELDS,'record'=>['currency_code'=>'INR']])
<div class="sm-tools"><span>Masked references only</span><button>Save assignment for review</button></div>
</form></details>
@endif
</div>
<div class="sm-box" id="controls">
<div class="sm-bar"><h2>Site terms and controls</h2><span>Site {{$site?->vendor_site_code??'—'}}</span></div>
@if($site)
<form method="post" action="{{$action}}">
@include('devInvoice::profile-meta',['entity'=>$profile::SITE])
<h3>Key purchasing setups</h3>
@include('devInvoice::profile-fields',['labels'=>$profile::BUY,'record'=>(array)$site])
<h3>Key payment setups</h3>
@include('devInvoice::profile-fields',['labels'=>$profile::PAY,'record'=>(array)$site])
<div class="sm-tools"><span class="sm-caption">OU {{$site->org_id}} · Site ID {{$selectedId}}</span><button>Save site settings</button></div>
</form>
@else<p class="pf-info">No Oracle sites linked.</p>@endif
</div>
<div class="sm-box" id="exchange">
<div class="sm-bar"><h2>Approvals and exchange</h2><span>MOCK · Oracle disconnected</span></div>
<p class="pf-info">Review each request before simulating final approval. Profile changes remain separate from payment and invoice records.</p>
<details><summary>Import a MOCK response or download a message template</summary>
<p class="pf-info">FORM and MSME templates include Oracle column maps. To use Oracle names, set oracle_object to a listed source and enter its columns under fields. For MSME, add classification at the top level. Omitted fields retain their values.</p>
<div class="pf-actions">@foreach($versions as $entity=>$hash)
<a href="{{route('devinv.profile.packet',['vendor'=>$vendor,'entity'=>$entity,'site'=>in_array($entity,[$profile::SITE,'FORM'])?$selectedId:null])}}">{{$entity}}</a>
@endforeach</div>
<form class="bar" method="post" enctype="multipart/form-data" action="{{$action}}">@csrf<input type="hidden" name="operation" value="import"><label>Inbound JSON file<input name="packet" type="file" accept=".json" required></label><button>Import MOCK file</button></form>
</details>
@forelse($history as $event)
<div class="pf-list">
<div class="sm-group"><strong>{{$event->entity}} · {{$event->record_key}} · {{$event->direction}}</strong><span class="sm-dot {{$event->status==='PENDING'?'wait':''}}">{{$event->status}}</span></div>
<p class="sm-caption">{{$event->created_at}} UTC · {{$event->actor}}</p>
<div class="pf-grid">@foreach(json_decode($event->payload,true) as $field=>$value)<div><span>{{ucfirst(str_replace('_',' ',$field))}}</span><b>{{$value}}</b></div>@endforeach</div>
@foreach($decisions->get($event->message_id,[]) as $decision)
<p class="sm-caption">{{$decision->created_at}} UTC · {{$decision->action}} · {{$decision->actor}} {{$decision->remarks}}</p>
@endforeach
@if(in_array($event->status,['PENDING','REVIEWED']))
<form class="pf-actions" method="post" action="{{$action}}">@csrf<input type="hidden" name="message_id" value="{{$event->message_id}}">
<input type="text" name="remarks" aria-label="Decision remarks" placeholder="Remarks required for rejection" maxlength="500">
<button name="operation" value="{{$event->status==='PENDING'?'review':'simulate'}}">{{$event->status==='PENDING'?'Simulate approval 1':'Simulate final approval'}}</button>
<button class="danger" name="operation" value="reject">Reject</button><button class="sm-outline" name="operation" value="cancel">Cancel request</button>
</form>
@elseif($event->status==='SIMULATED')
<a href="{{route('devinv.profile.packet',['vendor'=>$vendor,'message_id'=>$event->message_id])}}">Download outbound MOCK JSON</a>
@endif
</div>
@empty<p class="pf-info">No profile changes submitted.</p>@endforelse
{{$history->links()}}
</div>
</div>
</div>
</div>
<script>
(()=>{
 const links=document.querySelectorAll('.pf-menu a');
 function focusSection(){links.forEach(a=>a.classList.toggle('chosen',a.hash===(location.hash||'#company')))}
 window.addEventListener('hashchange',focusSection);focusSection();
 const search=document.getElementById('pf-site'),status=document.getElementById('pf-status');
 if(search)search.oninput=status.onchange=()=>document.querySelectorAll('#address [data-active]').forEach(row=>row.hidden=!!((status.value&&row.dataset.active!==status.value)||!row.textContent.toLowerCase().includes(search.value.toLowerCase())));
})();
</script>
@endsection
