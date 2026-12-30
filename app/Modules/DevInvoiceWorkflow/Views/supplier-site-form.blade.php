<form method="post">@csrf<input type="hidden" name="operation" value="site"><input type="hidden" name="vendor_id" value="{{$selected->vendor_id}}"><input type="hidden" name="site_active" value="Y">
<div class="gridform"><label>Operating unit<select name="org_id" required>@foreach($orgs as $org)<option value="{{$org}}" @selected(old('org_id')==$org)>{{$org}} · {{\App\Modules\DevInvoiceWorkflow\Chart::UNITS[$org]??"Demo"}}</option>@endforeach</select></label>
@foreach(['vendor_site_code'=>'Site code','vendor_site_id'=>'ERP site ID (optional)','address'=>'Address','city'=>'City','state'=>'State','pin'=>'PIN / postal code','gstin'=>'GSTIN (optional)'] as $field=>$label)
<label>{{$label}}<input name="{{$field}}" value="{{old($field)}}" @required(!in_array($field,['gstin','vendor_site_id']))></label>
@endforeach
<label>Pay site<select name="pay_site"><option>Y</option><option @selected(old('pay_site')==='N')>N</option></select></label></div>
<div class="bar"><button type="button" class="sm-outline" data-dismiss>Cancel</button><button>Create local site</button></div></form>
