<div class="pf-grid">
@foreach($labels as $key=>$label)
@php
$value=$record[$key]??'';
$date=in_array($key,['end_date_active','effective_from','effective_to','relationship_from','relationship_to','start_date','end_date']);
if($date)$value=substr((string)$value,0,10);
if($key==='payment_priority'&&$value!=='')$value=(int)$value;
@endphp
<label @class(['pf-long'=>in_array($key,['vendor_name','vendor_name_alt','remarks','hold_reason'])])>{{$label}}
@if(str_ends_with($key,'_flag'))
<select name="fields[{{$key}}]"><option value="">Unknown</option>@foreach(['Y'=>'Yes','N'=>'No'] as $flag=>$text)<option value="{{$flag}}" @selected($value===$flag)>{{$text}}</option>@endforeach</select>
@else
<input type="{{$date?'date':($key==='email'||$key==='email_address'?'email':'text')}}" name="fields[{{$key}}]" value="{{$value}}" @if($key==='masked_bank_account_num') maxlength="8" pattern="\*{4}[0-9]{4}" placeholder="****1234" @endif @required(in_array($key,($newRequest??false)?['vendor_name','vendor_type','authorized_person','pan','mobile','vendor_site_code','address','city','state','pin']:['vendor_name','bank_name','ext_bank_account_id','instrument_payment_use_id','ext_payee_id','masked_bank_account_num','currency_code']))>
@endif
</label>
@endforeach
</div>
