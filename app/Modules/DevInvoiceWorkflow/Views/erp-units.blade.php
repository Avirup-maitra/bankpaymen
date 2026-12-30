<nav class="sm-box" aria-label="TEST operating unit">
<div class="sm-tools"><strong>Operating unit</strong>
@foreach(\App\Modules\DevInvoiceWorkflow\Chart::UNITS as $id=>$name)
<a class="{{$org===$id?'primary':'sm-outline'}}" @if($org===$id) aria-current="page" @endif href="{{route($target,['org'=>$id])}}">{{$name}} · {{$id}}</a>
@endforeach
</div></nav>
