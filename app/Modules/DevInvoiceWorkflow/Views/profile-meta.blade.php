@csrf
<input type="hidden" name="operation" value="stage">
<input type="hidden" name="entity" value="{{$entity}}">
<input type="hidden" name="base_hash" value="{{$versions[$entity]}}">
@if(in_array($entity,[$profile::SITE,'FORM']))<input type="hidden" name="site" value="{{$site->vendor_site_id}}">@endif
