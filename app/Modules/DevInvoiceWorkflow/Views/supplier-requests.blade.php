@extends('devInvoice::layout')
@section('title','New supplier request')
@section('invoice')
@include('devInvoice::supplier-style')
@php
$profile=\App\Modules\DevInvoiceWorkflow\SupplierProfile::class;
$url=route('devinv.requests.save');
@endphp
<style>
.sm .sr .pf-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(205px,100%),1fr));gap:12px;margin:14px 0}
.sm .sr h3{font-weight:700;margin-top:20px;border-bottom:1px solid var(--edge);padding-bottom:5px}
.sm .sr .pf-grid select{margin-top:6px;min-height:41px}
.sm .sr .pf-grid div{overflow-wrap:anywhere}
.sm .sr .pf-grid div small{display:block;color:var(--muted)}
.sm .sr .bar label{flex:1 1 160px}
</style>
<div class="sm">
<div class="sm-box">
<div class="sm-bar"><h2>Vendor master</h2><a class="sm-outline" href="{{route('devinv.suppliers')}}">Supplier list</a></div>
<form class="sm-body sr" method="post" action="{{$url}}" autocomplete="off">@csrf<input type="hidden" name="operation" value="create">
<p class="subtle">Oracle assigns vendor and site IDs. This form prepares a request for review in MOCK.</p>
<div class="pf-grid">
<label>Operating unit<select name="fields[org_id]" required><option value="">Choose OU</option>@foreach($orgs as $org)<option value="{{$org}}" @selected(old('fields.org_id')==$org)>{{$org}} · {{\App\Modules\DevInvoiceWorkflow\Chart::UNITS[$org]??'Demo'}}</option>@endforeach</select></label>
<label>MSME status<select name="fields[classification]">@foreach(['UNKNOWN','MICRO','SMALL','MEDIUM','NON_MSME'] as $value)<option value="{{$value}}" @selected(old('fields.classification')===$value)>{{str_replace('_',' ',$value)}}</option>@endforeach</select></label>
</div>
@foreach(['Supplier and site'=>\App\Modules\DevInvoiceWorkflow\SupplierRequestController::LABELS,'MSME details'=>$profile::CLASSIFICATION,'Bank reference · masked only'=>array_intersect_key($profile::BANK_FIELDS,array_flip(['bank_name','branch_name','account_type','masked_bank_account_num','ifsc','micr']))] as $title=>$labels)
<h3>{{$title}}</h3>
@include('devInvoice::profile-fields',['labels'=>$labels,'record'=>old('fields',[]),'newRequest'=>true])
@endforeach
<div class="bar"><button>Save for review</button><a href="{{route('devinv.requests')}}">Clear</a><a href="#requests">View requests</a></div>
</form>
</div>
<div id="requests" class="sm-box sr">
<div class="sm-bar"><h2>Supplier requests · {{$requests->total()}}</h2></div>
@forelse($requests as $row)
@php
$fields=json_decode($row->payload,true);
@endphp
<div class="sm-body">
<div class="sm-group"><b>{{$fields['vendor_name']}} · OU {{$fields['org_id']}}</b><span class="sm-dot">{{$row->status}}</span></div>
<details><summary>Review request · {{$row->created_at}} UTC</summary>
<div class="pf-grid">@foreach($fields as $k=>$value)@if(filled($value))<div><small>{{ucfirst(str_replace('_',' ',$k))}}</small>{{$value}}</div>@endif @endforeach</div>
@foreach($decisions->get($row->message_id,[]) as $d)<p>{{$d->created_at}} UTC · {{$d->action}} · {{$d->actor}} · {{$d->remarks}}</p>@endforeach
</details>
@if(in_array($row->status,['PENDING','REVIEWED']))
<form method="post" action="{{$url}}" class="bar">@csrf<input type="hidden" name="message_id" value="{{$row->message_id}}">
<label>Decision remarks<input name="decision" maxlength="500"></label>
<button name="operation" value="{{$row->status==='PENDING'?'review':'final'}}">{{$row->status==='PENDING'?'Simulate approval 1':'Simulate final approval'}}</button>
<button name="operation" value="reject" class="danger">Reject</button>
</form>
@elseif($row->status==='AWAITING_ERP')
<a href="{{route('devinv.requests',['download'=>$row->message_id])}}">Download MOCK creation request</a>
<form method="post" action="{{$url}}" class="bar">@csrf<input type="hidden" name="message_id" value="{{$row->message_id}}">
<label>Returned vendor ID<input name="vendor_id" required></label><label>Returned site ID<input name="vendor_site_id" required></label>
<button name="operation" value="match">Link imported Oracle IDs</button></form>
@elseif($row->status==='LINKED')<a href="{{route('devinv.profile',$row->vendor_id)}}">View supplier</a>@endif
</div>
@empty<div class="sm-blank">No supplier requests yet.</div>@endforelse
{{$requests->links()}}
</div>
</div>
@endsection
