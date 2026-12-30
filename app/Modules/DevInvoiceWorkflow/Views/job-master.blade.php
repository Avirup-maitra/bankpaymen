<section id="jobs">
<div class="result-head" style="padding:0 0 14px">
<h2>Job-wise SBU mapping <span class="state">{{$groups->sum('jobs')}} jobs · {{$groups->count()}} groups</span></h2>
@can('cash-flow.view')<a href="{{route('cash-flow.sbu.index')}}">Manage Job &amp; SBU master →</a>@endcan
</div>
<p class="subtle">The Job Cash Flow master supplies these jobs. Changes there apply here automatically. Only jobs with an active accounting combination are available for posting.</p>
@foreach($units as $unit)
@php
$source=$links->get($unit->id)?->sbu_name;
$available=$jobs->where('unit_id',$unit->id)->count();
$ready=$gl->where('unit_id',$unit->id)->map(fn($a)=>\App\Modules\DevInvoiceWorkflow\JobMaster::project($a->label))->unique()->count();
@endphp
<div class="bar">
<b>{{$unit->label}} · OU {{$unit->org_id}}</b>
@if((int)$unit->org_id===104 && $unit->label==='CORPORATE')
<span class="state">Direct job 99999 · No SBU</span>
@elseif($source)
@if((int)$unit->org_id===103)<span class="state">Job 88888 only</span>@endif
<a href="{{route('devinv.setup',['source'=>$source])}}#jobs">{{$source}}</a>
<span class="state">{{$available}} mapped</span><span class="{{$ready?'ok':'flag'}}">{{$ready}} with GL accounts</span>
@if($available>$ready)<a href="#accounts">Add accounting combination ↓</a>@endif
@else<span class="flag">No master linked</span>@endif
</div>
@endforeach
<details @if($links->isEmpty()) open @endif><summary>Link an invoice SBU to a master group</summary>
<form class="bar" action="{{route('devinv.configure')}}" method="post">@csrf<input type="hidden" name="operation" value="link">
<label>Invoice SBU<select name="unit_id" required>@foreach($units as $u)@if((int)$u->org_id!==104)<option value="{{$u->id}}">{{$u->label}} · OU {{$u->org_id}}</option>@endif @endforeach</select></label>
<label>Master SBU<select name="source" required><option value="">Select a group</option>@foreach($groups as $group)<option value="{{$group->sbu_name}}">{{$group->sbu_name}} · {{$group->jobs}}</option>@endforeach</select></label>
<button>Save link</button></form>
<p class="subtle">A link cannot be replaced once the SBU has vouchers. Update individual job assignments through the master.</p>
</details>
<form class="bar" action="{{route('devinv.setup')}}#jobs">
<label>Master SBU<select name="source"><option value="">All groups</option>@foreach($groups as $group)<option @selected(request('source')===$group->sbu_name) value="{{$group->sbu_name}}">{{$group->sbu_name}} · {{$group->jobs}}</option>@endforeach</select></label>
<label>Job, location or client<input type="search" name="q" maxlength="80" value="{{request('q')}}"></label><button>Search</button><a href="{{route('devinv.setup')}}">Reset</a>
</form>
<details @if(request()->anyFilled(['q','source','page'])) open @endif>
<summary>Browse {{$master->total()}} matching jobs</summary>
<div class="tablebox">
<table><thead><tr><th>Job</th><th>Master SBU</th><th>Location / Client</th><th>Invoice SBU · CCIDs</th></tr></thead>
<tbody>
@forelse($master as $job)
<tr><td><b>{{$job->job_code}}</b></td><td>{{$job->sbu_name}}</td><td>{{$job->location}}<br><span class="subtle">{{$job->client_name}}</span></td><td>
@forelse($links->whereStrict('sbu_name',$job->sbu_name) as $link)
@php($codes=$byJob->get($link->org_id.'|'.$job->job_code,collect())->pluck('id'))
<div>{{$units[$link->unit_id]->label}} · {{$codes->isEmpty()?'No CCID':$codes->join(', ')}} <a href="#accounts" data-use="{{$job->job_code}}" data-unit="{{$link->unit_id}}">Add GL</a></div>
@empty<span class="subtle">Unlinked</span>@endforelse
</td></tr>
@empty<tr><td colspan="4">No matching jobs.</td></tr>@endforelse
</tbody></table></div>
{{$master->fragment('jobs')->links()}}</details>
</section>
