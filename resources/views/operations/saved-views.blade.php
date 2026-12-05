<section class="saved-view-bar"><details><summary>Saved filter views</summary>@include('operations.messages')<div class="quick-ranges">@foreach($savedViews as $saved)<div><a class="button secondary" href="{{ route('dashboard',json_decode($saved->filters,true)) }}">{{ $saved->name }}</a>
@can('dashboard.save')
<form method="POST" action="{{ route('saved-views.destroy',$saved->id) }}">@csrf @method('DELETE')<button type="submit" class="text-link">Remove {{ $saved->name }}</button></form>
@endcan
</div>@endforeach</div>
@can('dashboard.save')
<form method="POST" action="{{ route('saved-views.store') }}">@csrf @foreach($filters as $key=>$value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach<label>Save this filter selection<input name="name" required maxlength="100" placeholder="e.g. SBI monthly review"></label><button class="button primary">Save view</button></form>
@endcan
</details></section>
