@extends('devInvoice::layout')
@section('title', request()->boolean('monitor') ? 'Staging monitor' : (request('status')==='PENDING_APPROVAL' ? 'Approval queue' : 'Invoice register'))
@section('invoice')
@php
    $monitor = request()->boolean("monitor");
    $queue = !$monitor && request("status")==="PENDING_APPROVAL";
    $reset = route('devinv.index', $monitor ? ['monitor'=>1] : ($queue ? ['status'=>'PENDING_APPROVAL'] : []));
    $filtered = request()->anyFilled(['batch_id','mine','sbu','vendor_id','invoice_num','from','to','page']) || (!$queue && request()->filled('status'));
    $statuses = ['APPROVED','STAGED','PUSHED_TO_EBS','IMPORTED_IN_EBS','EBS_ERROR'];
    if (!$monitor) $statuses = ['DRAFT','PENDING_APPROVAL','RETURNED','REJECTED',...$statuses];
    $display = fn($value,$mode)=>\App\Modules\DevInvoiceWorkflow\TestStatus::label($value,$mode);
@endphp
<section>
    <form action="{{route('devinv.index')}}">
        @if($monitor)<input type="hidden" name="monitor" value="1">@endif
        @if(request('batch_id'))<input type="hidden" name="batch_id" value="{{request('batch_id')}}">@endif
        <div class="filters">
            <label>Status<select name="status"><option value="">All statuses</option>
                @foreach($statuses as $s)<option value="{{$s}}" @selected(request('status')===$s)>{{$display($s,config('devInvoice.mode'))}}</option>@endforeach
            </select></label>
            @if($vendors->count()>100)
            <label>Vendor ID or name<input name="vendor_id" list="register-vendors" value="{{request('vendor_id')}}" pattern="[0-9]+" placeholder="Select a supplier"></label>
            <datalist id="register-vendors"></datalist>
            <script>
            (()=>{
             const input=document.querySelector('[list=register-vendors]'),list=document.getElementById('register-vendors');
             let timer;
             input.oninput=()=>{
              clearTimeout(timer);const term=input.value;
              timer=setTimeout(async()=>{
               try{
                const res=await fetch({{Js::from(route('devinv.index',[],false))}}+'?'+new URLSearchParams({supplier_lookup:1,term}),{headers:{Accept:'application/json'}});
                const rows=await res.json();
                if(input.value===term&&res.ok)list.replaceChildren(...rows.map(v=>new Option((v.vendor_num||'')+' '+v.label,v.id)));
               }catch{list.replaceChildren()}
              },250);
             };
            })();
            </script>
            @else
            <label>Vendor<select name="vendor_id"><option value="">All vendors</option>
                @foreach($vendors as $v)<option value="{{$v->id}}" @selected(request('vendor_id')==$v->id)>{{$v->label}}</option>@endforeach
            </select></label>
            @endif
            <label>SBU<input type="text" name="sbu" placeholder="SBU code" value="{{request('sbu')}}"></label>
            <label>Invoice number<input type="text" name="invoice_num" placeholder="Invoice no." value="{{request('invoice_num')}}"></label>
            <label>From date<input type="date" name="from" value="{{request('from')}}"></label>
            <label>To date<input type="date" name="to" value="{{request('to')}}"></label>
        </div>
        <div class="filter-actions">
            <button><svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" stroke="currentColor" fill="none" stroke-width="2"><path d="M3 4h18l-7 9v6l-4 2v-8z"/></svg>Apply filters</button>
            <label><input type="checkbox" name="mine" value="1" @checked(request()->boolean('mine'))> My vouchers only</label>
            <a href="{{$reset}}">Reset</a>
        </div>
    </form>
</section>
<div class="sheet">
    <div class="result-head"><h2>Invoices <span class="state">{{number_format($rows->total())}}</span></h2>
        @if($rows->count())<span class="subtle">Showing {{$rows->firstItem()}}–{{$rows->lastItem()}} of {{$rows->total()}}</span>@endif
    </div>
    <div class="tablebox">
        <table class="result-table">
            <thead><tr><th>Invoice / Reference</th><th>Vendor / SBU</th><th>Invoice date</th><th class="number">Amount</th><th>Status</th><th>Chain integrity</th></tr></thead>
            <tbody>
            @forelse($rows as $i)
                @php
                    $result=\App\Modules\DevInvoiceWorkflow\Ledger::verifyInvoiceChain($i->ref)['status'];
                    $header=json_decode($i->header);
                @endphp
                <tr>
                    <td><a href="{{route('devinv.show',$i->ref)}}">{{$i->invoice_num}}<small>{{$i->ref}}</small></a></td>
                    <td>{{$header->vendors??''}}<br><span class="subtle">{{$i->sbu}} · {{$i->maker}}<br>{{$header->batch_name??''}}</span></td>
                    <td data-label="Invoice date">{{$i->invoice_date}}</td>
                    <td data-label="Amount" class="number"><b>{{$header->currency??''}} {{$i->amount}}</b></td>
                    <td data-label="Status"><span><span class="state">{{$display($i->status,$i->mode)}}</span></span>@if($i->mode==='MOCK')<small>MOCK · Oracle submission off</small>@endif</td>
                    <td data-label="Integrity"><span><span class="{{$result==='VERIFIED'?'ok':'bad'}}">{{$result}}</span></span></td>
                </tr>
            @empty
                <tr><td colspan="6" class="empty">
                    <svg aria-hidden="true" width="56" height="56" viewBox="0 0 32 32" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" fill="none"><path d="M7 3h12l6 6v20H7zM19 3v7h6M11 15h10m-10 5h10m-10 5h6"/></svg>
                    @if($filtered)
                        <strong>No matching invoices</strong><p>Try a different date range or clear the filters.</p><a href="{{$reset}}">Clear filters</a>
                    @elseif($queue)
                        <strong>No approvals pending</strong><p>Submitted invoices will appear here.</p>
                    @elseif($monitor)
                        <strong>No invoices ready for staging</strong><p>Approved invoices and their import status will appear here.</p>
                    @else
                        <strong>No invoices yet</strong><p>Create an invoice to track its approvals and verify its audit history.</p>
                        <a href="{{route('devinv.create')}}">Create first invoice →</a>
                    @endif
                </td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{$rows->links()}}
</div>
@endsection
