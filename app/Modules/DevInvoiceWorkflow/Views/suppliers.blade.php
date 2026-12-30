@extends('devInvoice::layout')
@section('title','Supplier master')
@section('invoice')
@include('devInvoice::supplier-style')
@php
    $url=route('devinv.suppliers');
    $icons=[
        'find'=>'M20 20l-5-5 M17 10.5a6.5 6.5 0 1 1-13 0 6.5 6.5 0 0 1 13 0',
        'upload'=>'M12 16V3m-5 5 5-5 5 5M4 14v6h16v-6',
        'list'=>'M8 5h13M8 12h13M8 19h13M3 5h.5M3 12h.5M3 19h.5',
        'site'=>'M12 22S4 14 4 9a8 8 0 1 1 16 0c0 5-8 13-8 13zM15 9a3 3 0 1 1-6 0 3 3 0 0 1 6 0',
        'prev'=>'M15 6l-6 6 6 6','next'=>'M9 6l6 6-6 6','add'=>'M12 4v16M4 12h16','close'=>'M6 6l12 12M6 18 18 6'
    ];
    $icon=fn($name)=>new Illuminate\Support\HtmlString('<svg aria-hidden="true" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="'.$icons[$name].'"/></svg>');
@endphp
<div class="sm" id="supplier-master">
<div class="sm-box">
    <div class="sm-row">
        <form class="sm-group" method="get" action="{{$url}}" role="search">
            <label class="sm-find">{{$icon('find')}}<input type="search" aria-label="Find supplier" placeholder="Supplier name, number, ID, PAN or GSTIN" name="search" maxlength="240" value="{{$term}}"></label>
            <label><select name="status" aria-label="Supplier status"><option value="">All statuses</option><option value="active" @selected($status==='active')>Active</option><option value="inactive" @selected($status==='inactive')>Inactive</option></select></label>
            <label><select name="gst_state" aria-label="GST state"><option value="">All GST states</option>@foreach(\App\Modules\DevInvoiceWorkflow\SupplierProfile::STATES as $code=>$region)<option value="{{$code}}" @selected($state===(string)$code)>{{$code}} · {{$region}}</option>@endforeach</select></label>
            <button>Search</button><a class="sm-reset" href="{{$url}}">Reset</a>
        </form>
        <a href="{{route('devinv.requests')}}" class="sm-outline">+ New supplier</a>
        <button type="button" class="sm-outline" data-modal="import-suppliers">{{$icon('upload')}} Import CSV</button>
    </div>
    <div class="sm-tools">
        <h2>{{$icon('list')}} Suppliers</h2>
        <div class="sm-pages">
            <span class="sm-caption">@if($suppliers->count()){{number_format($suppliers->firstItem())}}–{{number_format($suppliers->lastItem())}} of @endif{{number_format($suppliers->total())}} suppliers</span>
            @if($suppliers->hasPages())
            <div class="sm-pager">
                @foreach(['prev'=>$suppliers->previousPageUrl(),'next'=>$suppliers->nextPageUrl()] as $dir=>$page)
                    @if($page)<a aria-label="{{$dir==='prev'?'Previous':'Next'}} suppliers" href="{{$page}}">{{$icon($dir)}}</a>@else<span>{{$icon($dir)}}</span>@endif
                @endforeach
            </div>
            @endif
        </div>
    </div>
    @if($selected)
    <div class="sm-scroll sm-master" tabindex="0" aria-label="Supplier results">
        <table aria-label="Suppliers">
            <thead><tr><th>Supplier no.</th><th style="width:29%">Supplier name</th><th>Vendor ID</th><th>PAN</th><th>Status</th><th class="sm-end">Sites</th><th>MSME</th><th>GSTINs</th><th>Banks</th><th>Details</th></tr></thead>
            <tbody>
            @foreach($suppliers as $supplier)
                @php
                    $profileUrl=route('devinv.profile',$supplier->vendor_id);
                    $current=$selected->vendor_id===$supplier->vendor_id;
                    $link=route('devinv.suppliers',$params+['page'=>$suppliers->currentPage(),'supplier'=>$supplier->vendor_id]);
                @endphp
                <tr data-link="{{$link}}" aria-selected="{{$current?'true':'false'}}">
                    <td class="sm-code">{{$supplier->vendor_num}}<span class="sm-compact">{{$supplier->active?"Active":"Inactive"}}</span></td>
                    <td class="sm-text"><a href="{{$link}}" @if($current) aria-current="true" @endif>{{$supplier->vendor_name}}</a><span class="sm-compact">ID {{$supplier->vendor_id}} · PAN {{$supplier->pan??'—'}}</span></td>
                    <td>{{$supplier->vendor_id}}</td><td>{{$supplier->pan??'—'}}</td>
                    <td><span class="sm-dot {{$supplier->active?'yes':''}}">{{$supplier->active?'Active':'Inactive'}}</span></td>
                    <td class="sm-end">{{number_format($counts[$supplier->vendor_id]??0)}}</td>
                    <td><a href="{{$profileUrl}}#classification">{{$classes[$supplier->vendor_id]??'Unknown'}}</a></td>
                    <td><a href="{{$profileUrl}}#tax">{{$registrations[$supplier->vendor_id]??'—'}}</a></td>
                    <td><a href="{{$profileUrl}}#bank">{{$bankCounts[$supplier->vendor_id]??'—'}}</a></td>
                    <td><a href="{{$profileUrl}}">Open profile</a></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    @else
        <div class="sm-blank">No suppliers found. <a href="{{$url}}">Clear search</a></div>
    @endif
</div>
@if($selected)
@php
    $payable=fn($s)=>$selected->active && $s->active && $s->pay_site && $s->vendor_site_id;
    $eligible=$sites->filter($payable)->count();
    $inactive=$sites->where('active',0)->count();
@endphp
<div class="sm-box" id="site-detail">
    <div class="sm-bar">
        <div class="sm-group"><h2>{{$icon('site')}} Supplier sites</h2>
            <span class="sm-name">{{$selected->vendor_num}} &nbsp;·&nbsp; {{$selected->vendor_name}}</span>
        </div>
        <div class="sm-group"><a class="sm-outline" href="{{route('devinv.profile',$selected->vendor_id)}}">Supplier details</a>
        @if($selected->active)<button type="button" class="sm-outline" data-modal="create-site">{{$icon('add')}} Add site</button>@endif</div>
    </div>
    @if($sites->isNotEmpty())
    <div class="sm-row">
        <div class="sm-segments" role="group" aria-label="Site filters">
            @foreach(['all'=>['All sites',$sites->count()],'pay'=>['Eligible for payment',$eligible],'inactive'=>['Inactive sites',$inactive]] as $filter=>[$label,$count])
                <button type="button" data-filter="{{$filter}}" aria-pressed="{{$filter==='all'?'true':'false'}}">{{$label}} <b>{{$count}}</b></button>
            @endforeach
        </div>
        <label class="sm-find sm-site-search">{{$icon('find')}}<input type="search" id="find-site" aria-label="Find site" placeholder="Site code, ID, address or GSTIN"></label>
    </div>
    @if(!$selected->active)<div class="sm-row">This supplier is inactive. Its sites are unavailable for payment.</div>@endif
    <div class="sm-scroll" id="site-scroll" tabindex="0" aria-label="Site results">
        <table aria-label="Supplier sites">
            <thead><tr><th>Site code</th><th>Site ID</th><th>Operating unit</th><th style="width:36%">Address</th><th>GSTIN</th><th>Site status</th><th>Payment</th></tr></thead>
            <tbody>
            @foreach($sites as $site)
            @php
                $canPay=$payable($site);
                $payment=$canPay?'Eligible':(!$site->vendor_site_id?'Pending ERP ID':(!$site->pay_site?'Non-pay site':'Unavailable'));
                $address=implode(', ',array_filter([$site->address,$site->city,$site->state,$site->pin],fn($part)=>filled($part)));
            @endphp
            <tr data-site="{{$canPay?'pay':($site->active?'other':'inactive')}}">
                <td class="sm-code">@if($site->vendor_site_id)<a href="{{route('devinv.profile',['vendor'=>$selected->vendor_id,'site'=>$site->vendor_site_id])}}#contacts">{{$site->vendor_site_code}}</a>@else{{$site->vendor_site_code}}@endif<span class="sm-compact">ID {{$site->vendor_site_id??'Pending'}}</span><span class="sm-compact">OU {{$site->org_id}}</span></td>
                <td>{{$site->vendor_site_id??'Pending'}}</td>
                <td>{{$site->org_id}} · {{\App\Modules\DevInvoiceWorkflow\Chart::UNITS[$site->org_id]??'Demo'}}</td>
                <td class="sm-text">{{$address?:'—'}}<span class="sm-compact">GSTIN {{$site->gstin??'—'}}</span></td><td>{{$site->gstin??'—'}}</td>
                <td><span class="sm-dot {{$site->active?'yes':''}}">{{$site->active?'Active':'Inactive'}}</span><span class="sm-compact">{{$payment}}</span></td>
                <td>{{$payment}}</td>
            </tr>
            @endforeach
            </tbody>
        </table>
        <div class="sm-blank" id="no-sites" hidden>No sites match these filters.</div>
    </div>
    <div class="sm-tools"><span class="sm-caption" aria-live="polite" id="site-count">{{$sites->count()}} of {{$sites->count()}} sites</span><span class="sm-caption">Vendor ID &nbsp;{{$selected->vendor_id}}</span></div>
    @else
    <div class="sm-blank">No sites mapped to this vendor ID.</div>
    @endif
</div>
@if($selected->active)
<dialog id="create-site" aria-labelledby="site-title">
    <div class="sm-bar"><h2 id="site-title">Add supplier site</h2><button type="button" class="sm-outline" data-dismiss aria-label="Close">{{$icon('close')}}</button></div>
    <div class="sm-body">
        <p><b>{{$selected->vendor_num}} · {{$selected->vendor_name}}</b></p>
        <p class="subtle">A local site stays pending until a matching ERP upload supplies its Oracle ID.</p>
        @include('devInvoice::supplier-site-form')
    </div>
</dialog>
@endif
@endif
<dialog id="import-suppliers" aria-labelledby="import-title">
    <div class="sm-bar"><h2 id="import-title">Import Oracle suppliers and sites</h2><button type="button" class="sm-outline" data-dismiss aria-label="Close">{{$icon('close')}}</button></div>
    <div class="sm-body">
        <p>Use a UTF-8 CSV. Import supplier headers first or include sites in the same file. For site-only imports, match each address to an existing VENDOR_ID.</p>
        <p class="subtle">Preserve leading zeroes and use Y or N for flags. Matching IDs update the local master. Conflicts cancel the whole import.</p>
        @include('devInvoice::supplier-upload')
    </div>
</dialog>
</div>
<script>
(()=>{
 const root=document.getElementById('supplier-master');
 root.querySelectorAll('[data-modal]').forEach(b=>b.onclick=()=>document.getElementById(b.dataset.modal).showModal());
 root.querySelectorAll('[data-dismiss]').forEach(b=>b.onclick=()=>b.closest('dialog').close());
 @if($selected && $selected->active && $errors->any() && old('operation')==='site' && old('vendor_id')==$selected->vendor_id)
 document.getElementById('create-site').showModal();
 @endif
 const selected=root.querySelector('[aria-selected=true]');
 if(selected){
 const scroll=selected.closest('.sm-scroll');
 const top=selected.getBoundingClientRect().top-scroll.getBoundingClientRect().top;
 if(top+selected.offsetHeight>scroll.clientHeight)scroll.scrollTop=top-38;
 }
 root.querySelectorAll('[data-link]').forEach(row=>row.onclick=e=>{
 if(!e.target.closest('a')&&!window.getSelection().toString())location.assign(row.dataset.link);
 });
 const find=document.getElementById('find-site');
 if(!find)return;
 const rows=Array.from(root.querySelectorAll('[data-site]'),row=>({row,text:[...row.cells].map(td=>td.textContent).join(' ').toLowerCase()}));
 const buttons=root.querySelectorAll('[data-filter]');
 function filterSites(){
 const term=find.value.trim().toLowerCase(),type=root.querySelector('[data-filter][aria-pressed=true]').dataset.filter;
 let count=0;
 for(const {row,text} of rows){
 row.hidden=(type!=='all'&&row.dataset.site!==type)||!text.includes(term);
 if(!row.hidden)count++;
 }
 document.getElementById('site-count').textContent=count+' of '+rows.length+' sites';
 document.getElementById('no-sites').hidden=count>0;
 document.getElementById('site-scroll').scrollTop=0;
 }
 buttons.forEach(b=>b.onclick=()=>{buttons.forEach(other=>other.setAttribute('aria-pressed',String(other===b)));filterSites()});
 find.oninput=filterSites;
})();
</script>
@endsection
