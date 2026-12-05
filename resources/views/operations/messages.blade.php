@if(session('success'))<div class="notice" role="status">{{ session('success') }}</div>@endif
@if(session('error'))<div class="notice" role="alert">{{ session('error') }}</div>@endif
@if(session('status'))<div class="notice" role="status">{{ session('status') }}</div>@endif
@if($errors->any())<div class="notice" role="alert">{{ $errors->first() }}</div>@endif
