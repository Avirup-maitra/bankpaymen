@php($case=$cases->get($type.':'.$id))
<span class="panel-tag">{{ $case->status ?? 'open' }}</span>
@if($case)<p>{{ $case->note }}</p>@endif
@can('exceptions.update')
<details><summary>Assign / resolve</summary><form method="POST" action="{{ route('exceptions.update',[$type,$id]) }}">@csrf
<label>Status<select name="status">@foreach(['open','in_review','resolved'] as $status)<option value="{{ $status }}" @selected(($case->status??'open')===$status)>{{ str_replace('_',' ',$status) }}</option>@endforeach</select></label>
<label>Owner<select name="assigned_to"><option value="">Unassigned</option>@foreach($assignees as $user)<option value="{{ $user->id }}" @selected(($case->assigned_to??null)===$user->id)>{{ $user->name }}</option>@endforeach</select></label>
<label>Resolution / investigation note<textarea name="note" required maxlength="4000">{{ $case->note ?? '' }}</textarea></label><button class="button primary">Save case</button></form></details>
@endcan
