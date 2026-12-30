@extends('devInvoice::layout')
@section('title','Voucher batches')
@section('invoice')
<section><h2>New batch</h2>
<form method="post">@csrf
<div class="gridform">
<label>SBU / operating unit<select required name="unit_id">@foreach($units as $unit)<option value="{{$unit->id}}" @selected(request("org")==$unit->org_id)>{{$unit->label}} · {{$unit->org_id}} {{\App\Modules\DevInvoiceWorkflow\Chart::UNITS[$unit->org_id]??''}}</option>@endforeach</select></label>
<label>Batch name · 50 bytes max<input name="name" required maxlength="50" value="{{old('name')}}"></label>
<label>Batch date<input name="batch_date" type="date" required value="{{today()->toDateString()}}"></label>
<label>Currency<input name="currency" required value="INR" pattern="[A-Z]{3}"></label>
<label>Control count<input name="control_count" type="number" min="1" max="200" required></label>
<label>Control amount<input name="control_total" placeholder="0.00" required pattern="-?[0-9]+(\.[0-9]{1,2})?"></label>
</div><div class="bar"><button>Create batch and add voucher</button><span class="subtle">Enter the expected voucher count and signed gross total, including taxes.</span></div>
</form></section>
<section><h2>SBU batches</h2>
@forelse($batches as $b)
@php
$rows=$items->get($b->id,collect());
$total=$rows->reduce(fn($sum,$i)=>bcadd($sum,$i->amount,2),'0.00');
$mine=$b->maker===\App\Modules\DevInvoiceWorkflow\Scope::email();
@endphp
<article>
<div class="bar"><b>{{$b->name}}</b> <span class="state">{{$units[$b->unit_id]->label}}</span> {{$b->batch_date}} · {{$b->maker}} <span class="flag">{{$b->submitted_at?'Submitted':'Open'}}</span></div>
<p>{{$rows->count()}} / {{$b->control_count}} vouchers · {{$b->currency}} {{$total}} / {{$b->control_total}} · Difference {{bcsub($b->control_total,$total,2)}}</p>
<div class="bar">
<a href="{{route('devinv.index',['batch_id'=>$b->id])}}">View vouchers</a>
@if($mine && !$b->submitted_at)
@if($rows->count()<$b->control_count)<a href="{{route('devinv.create',['batch_id'=>$b->id])}}">+ Add voucher</a>
@if(\App\Modules\DevInvoiceWorkflow\Scope::admin() && config('devInvoice.mode')==='MOCK' && isset(\App\Modules\DevInvoiceWorkflow\Chart::UNITS[$units[$b->unit_id]->org_id]))
<a href="{{route('devinv.create',['batch_id'=>$b->id,'erp'=>$units[$b->unit_id]->org_id])}}">+ TEST master voucher</a>
@if($rows->isEmpty() && $b->currency==='INR')<a href="{{route('devinv.bulk',['batch_id'=>$b->id])}}">Upload CSV</a>@endif
@endif @endif
<form method="post" action="{{route('devinv.submitBatch',$b->id)}}">@csrf<button>Submit batch for approval</button></form>
@endif
</div></article>
@empty<p>No batches yet.</p>@endforelse
{{$batches->links()}}
</section>
@endsection
