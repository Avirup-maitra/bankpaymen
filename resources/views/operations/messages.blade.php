@if(session('success'))<div class="notice" role="status">{{ session('success') }}</div>@endif
@if(session('error'))<div class="notice" role="alert">{{ session('error') }}</div>@endif
@if(session('status'))<div class="notice" role="status">{{ session('status') }}</div>@endif
@if($errors->any())
    @php
        $uniqueErrors = array_values(array_unique($errors->all()));
    @endphp
    <div class="notice" role="alert">
        @if(count($uniqueErrors) === 1)
            {{ $uniqueErrors[0] }}
        @else
            <ul style="margin:0;padding-left:18px;">
                @foreach($uniqueErrors as $err)
                    <li>{{ $err }}</li>
                @endforeach
            </ul>
        @endif
    </div>
@endif
