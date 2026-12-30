@extends('devInvoice::layout')
@section('title','SBU administration')
@section('invoice')
<style>.inv form.bar{align-items:end}.inv form.bar label{max-width:100%}.inv #jobs summary{padding:10px 0}.inv #jobs details{border-top:1px solid var(--edge)}</style>
@include('devInvoice::job-master')
<section>
<h2>Operating units and SBUs</h2>
<p class="subtle">Use a unique internal SBU ID and the Oracle operating unit ID. A new SBU starts with Reviewer → Finance Checker → Final Approver for all invoice types.</p>
<form method="post" class="bar">@csrf<input type="hidden" name="operation" value="unit">
<label>SBU ID<input name="unit_id" type="number" min="1" required></label>
<label>SBU code<input name="sbu" pattern="[A-Z0-9_\-]{1,30}" placeholder="EAST" required></label>
<label>Oracle ORG_ID<select name="org_id" required><option value="">Select OU</option>@foreach(\App\Modules\DevInvoiceWorkflow\Chart::UNITS as $id=>$name)@if($id===105 || !$units->contains('org_id',$id))<option value="{{$id}}">{{$id}} · {{$name}}</option>@endif @endforeach</select></label><label>Master SBU<select name="source" required><option value="">Select a group</option>@foreach($groups as $group)<option value="{{$group->sbu_name}}">{{$group->sbu_name}} · {{$group->jobs}}</option>@endforeach</select></label><button>Add SBU</button></form>
@foreach($units as $u)<p><b>{{$u->label}}</b> · @if((int)$u->org_id===104)No SBU · job 99999 @else SBU {{$u->id}} @endif · OU {{$u->org_id}} · {{$members->where('unit_id',$u->id)->count()}} makers</p>@endforeach
</section>
<section><h2>Voucher makers</h2>
<p class="subtle">{{config('devInvoice.team')?'Assigned makers can access their SBU.':'Admin-only rollout. Assignments are saved without granting live access.'}} Makers share their SBU register. Each maker edits and submits their own vouchers.</p>
<form method="post" class="bar">@csrf<input type="hidden" name="operation" value="assign">
<label>SBU<select name="unit_id" required>@foreach($units as $u)<option value="{{$u->id}}">{{$u->label}}</option>@endforeach</select></label>
<label>Portal account email<input name="email" type="email" required></label><button>Assign maker</button></form>
@foreach($members as $member)
<form method="post" class="bar">@csrf<input name="operation" type="hidden" value="revoke"><input name="user_id" type="hidden" value="{{$member->user_id}}">
<b>{{$units[$member->unit_id]->label??'Inactive'}}</b> {{$member->email}} <button class="danger">Revoke assignment</button></form>
@endforeach
</section>
<section id="accounts"><h2>Accounting combinations</h2>
<p class="subtle">Ledger 1001 · INR · COA 101 · Suspense disabled. Select the mapped job and enter the matching Oracle CCID. Keep leading zeroes in every segment.</p>
<form method="post" id="account-entry" action="{{route('devinv.configure')}}">@csrf<input type="hidden" name="operation" value="gl">
<div class="bar">
<label>SBU / operating unit<select name="unit_id" required>@foreach($units as $u)<option value="{{$u->id}}">{{$u->label}} · OU {{$u->org_id}}</option>@endforeach</select></label>
<label>Job order<select name="job_code" required></select></label>
<label>Oracle CCID<input name="ccid" type="number" min="1" required></label></div>
<div class="gridform">
@foreach(\App\Modules\DevInvoiceWorkflow\Chart::LABELS as $key=>$label)
<label>{{$label}}<input data-segment="{{$key}}" pattern="{{\App\Modules\DevInvoiceWorkflow\Chart::PATTERNS[$key]}}" required @readonly($key==='project')></label>
@endforeach
</div><input type="hidden" name="segments"><div class="bar"><button>Add combination</button><output></output></div></form>
@forelse($gl as $g)<p>{{$units[$g->unit_id]->label}} · OU {{$g->org_id}} · CCID {{$g->id}} · <b>{{$g->label}}</b> {{$g->account_description??''}}</p>
@empty<p class="subtle">No active CCIDs match the linked jobs.</p>@endforelse
</section>
<script>
(()=>{
const form=document.getElementById('account-entry'), fields=form.elements, jobs={{Js::from($jobs->values())}};
const segments=[...form.querySelectorAll('[data-segment]')];
function preview(){
 form.querySelector('[data-segment=project]').value=fields.job_code.value;
 fields.segments.value=segments.map(e=>e.value.trim()).join('-');
 form.querySelector('output').textContent=fields.segments.value;
}
function refresh(){
 const list=jobs.filter(j=>String(j.unit_id)===fields.unit_id.value);
 fields.job_code.replaceChildren(new Option(list.length?'Select job':'Link a master first',''),...list.map(j=>new Option(j.code,j.code)));
 preview();
}
fields.unit_id.onchange=refresh;
form.oninput=preview;form.onsubmit=preview;
document.querySelectorAll('[data-use]').forEach(a=>a.onclick=()=>{
 fields.unit_id.value=a.dataset.unit;refresh();fields.job_code.value=a.dataset.use;preview();
});
refresh();
})();
</script>
@endsection
