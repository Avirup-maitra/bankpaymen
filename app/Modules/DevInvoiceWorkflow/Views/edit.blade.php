@extends('devInvoice::layout')
@section('title', $i?->ref??'Invoice workbench')
@section('invoice')
@php
$tax=\App\Modules\DevInvoiceWorkflow\Tax::class;
$admin=\App\Modules\DevInvoiceWorkflow\Scope::admin();
$entry=\App\Modules\DevInvoiceWorkflow\Entry::class;
$chart=\App\Modules\DevInvoiceWorkflow\Chart::class;
$label=fn($k)=>$chart::LABELS[$k]??match($k){
    'pan'=>'Supplier PAN','recipient_gstin'=>'Recipient GSTIN','itc_eligible'=>'ITC eligible','gst_tds_section'=>'GST TDS section',
    'tds_base'=>'TDS taxable base','tds_rate'=>'TDS rate (%)','tds_amount'=>'TDS amount','tds_certificate'=>'TDS certificate',
    'gst_tds_base'=>'GST TDS base','gst_tds_rate'=>'GST TDS rate (%)','gst_tds_amount'=>'GST TDS amount',
    'gst_base'=>'GST taxable base','gst_component'=>'GST component','gst_rate'=>'GST rate (%)','gst_category'=>'GST category',
    'utgst'=>'UTGST','tds_category'=>'TDS category','awt_group_id'=>'AWT group ID','legal_entity_id'=>'Legal entity ID',
    'voucher_num'=>'Voucher number','pay_alone_flag'=>'Pay alone','doc_category_code'=>'Document category code',
    'invoice_num'=>'Invoice number', 'gl_date'=>'GL date', 'po_match_type'=>'PO match type',
    'cgst','sgst','igst','gstin','irn'=>strtoupper($k),
    'hsn_sac'=>'HSN / SAC', 'tds_section'=>'TDS section', 'tds_applicable'=>'TDS applicable',
    'tds_code'=>'TDS code', 'wht'=>'Withholding tax (Y/N)', 'ack_no'=>'Acknowledgement number',
    'token'=>'e-Token reference', 'terms_id'=>'Terms ID', 'liability_gl'=>'Liability CCID', 'attribute_category'=>'Oracle flexfield context','dff_voucher_number'=>'VAT voucher number','dff_voucher_date'=>'VAT voucher date','dff_po_number'=>'VAT PO number','dff_po_value'=>'VAT PO value','original_invoice_tds'=>'Original invoice for TDS',
    'po_number'=>'PO number', 'po_shipment'=>'PO shipment', 'po_line'=>'PO line',
    default=>ucfirst(str_replace('_',' ',$k)),
};
@endphp
<form method="post" action="{{route('devinv.save',$i?->ref)}}" enctype="multipart/form-data" id="entry" novalidate autocomplete="off">
@csrf
@if(isset($h['erp']))
<input type="hidden" name="erp" value="{{$h['erp']}}">
<div class="bar"><b>Oracle TEST · {{$chart::UNITS[$h['erp']]}}</b><span class="state">Local MOCK draft</span>
<span class="subtle">Payment terms and liability default from the selected pay site.</span>
<span>{{$jobs->count()}} jobs · {{number_format($gl->count())}} accounts as of {{$h['gl_date']}}</span>
<a href="{{route('devinv.accounting',['org'=>$h['erp']])}}">Periods and accounts</a></div>
@elseif(!$i && $admin && config('devInvoice.mode')==='MOCK')
<div class="bar"><b>Use Oracle TEST master</b>
@foreach($units as $unit)
@if(isset($chart::UNITS[$unit->org_id]) && (!$batch || $batch->unit_id==$unit->id))
<a href="{{route('devinv.create',['erp'=>$unit->org_id,'unit_id'=>$unit->id,'batch_id'=>$batch?->id])}}">{{$chart::UNITS[$unit->org_id]}} · {{$unit->label}}</a>
@endif
@endforeach</div>
@endif
<input type="hidden" name="version" value="{{$i?->version}}">
@include('devInvoice::workbench')
<style>
#entry label:has(> :required:enabled)::before,.inv .needed{content:'* ';color:#a12f36;font-weight:800}
#entry label:has(> input:read-only:not([type=file]))::after{content:'From master';font-size:12px;color:#345979}
#entry input[readonly]{background:var(--wash)}
#entry .field-guide{margin:8px 0 14px;font-size:13px}
</style>
<div class="field-guide"><b class="needed">*</b> Required to save · Unmarked fields are optional unless a selection makes them required.
<details><summary>What do I need to enter?</summary>
<p>Choose a unit, supplier and pay site. Check invoice type, matching, dates and currency. Enter the invoice number and total. Makers need an open batch. Admins can save standalone vouchers.</p>
<p>Enter a description and amount for each line, or use quantity and price. Choose a GL account per distribution and balance the allocations. A blank distribution date uses the header GL date.</p>
<p>For OUs 103–105, every distribution needs GST rate code, HSN and SAC. Keep CGST, SGST and IGST at zero when unused. India VAT requires both GSTINs. Withholding requires the applicable section, base, rate and amount. The portal accepts invoices without attachments.</p>
<p>These are portal checks. Oracle validation and local Forms rules may require more.</p></details></div>
<div data-panel="0">
<div id="mapping-warning" hidden class="flag">No active GL combinations for the selected SBU jobs. @if($admin)<a href="{{route('devinv.setup')}}#accounts">Configure accounts</a>@else Contact the SBU administrator. @endif</div>
<div id="supplier-warning" hidden class="flag">No active supplier pay sites in this operating unit. @if($admin)<a href="{{route('devinv.suppliers')}}">Import suppliers and sites</a>@endif</div>
<section><h2>Invoice header</h2><div class="gridform">
<label>Voucher batch<select name="batch_id" @required(!$admin)>
@if($admin && !$batch)<option value="">Standalone voucher</option>@endif
@foreach($batches as $b)
@if(!$i || $batch?->id===$b->id)
<option value="{{$b->id}}" data-unit="{{$b->unit_id}}" data-currency="{{$b->currency}}" @selected(old('batch_id',$batch?->id)==$b->id)>{{$b->name}} · {{$b->currency}}</option>
@endif
@endforeach</select><a href="{{route('devinv.batches')}}">Manage batches</a></label>
<label>Operating unit / SBU<select name="unit_id" required>@foreach($units as $u)<option data-org="{{$u->org_id}}" value="{{$u->id}}" @selected(old('unit_id',$h['unit_id']??$batch?->unit_id)==$u->id)>{{$u->org_id}} · {{$chart::UNITS[$u->org_id]??"Demo"}} · {{$u->label}}</option>@endforeach</select></label>
@foreach(['vendor_id'=>['Vendor',$vendors],'vendor_site_id'=>['Vendor site',$sites]] as $k=>[$title,$list])
<label>{{$title}} ID · search<input required list="{{$k}}" name="{{$k}}" value="{{old($k,$h[$k]??(in_array($k,['cgst','sgst','igst'])?'0':''))}}"  autocomplete="off"><datalist id="{{$k}}">@foreach($list as $v)<option value="{{$v->id}}" data-org="{{$v->org_id}}" data-supplier="{{$v->vendor_id}}" data-gstin="{{$v->gstin??''}}" data-pan="{{$v->pan??''}}">{{$v->vendor_num??''}} {{$v->label}} @if($k==='vendor_site_id'){{implode(', ',array_filter([$v->address,$v->city,$v->state,$v->pin],fn($part)=>filled($part)))}}@endif</option>@endforeach</datalist><span id="{{$k}}_name" class="subtle"></span></label>
@endforeach
@foreach(['invoice_type'=>$entry::TYPES,'po_match_type'=>$entry::PO] as $k=>$values)<label>{{$label($k)}}<select required name="{{$k}}">@foreach($values as $value)<option value="{{$value}}" @selected(old($k,$h[$k]??null)===$value)>{{$value}}</option>@endforeach</select></label>@endforeach
@foreach(['invoice_num'=>'','invoice_date'=>today()->toDateString(),'gl_date'=>today()->toDateString(),'currency'=>'INR','amount'=>'','exchange_rate'=>'','rate_type'=>'','rate_date'=>''] as $k=>$default)
<label>{{$label($k)}}<input name="{{$k}}" type="{{str_ends_with($k,'date')?'date':'text'}}" value="{{old($k,$h[$k]??$default)}}" @required(!in_array($k,['exchange_rate','rate_date','rate_type'])) @if(in_array($k,['amount','cgst','sgst','igst'])) pattern="-?[0-9]{1,16}(\.[0-9]{1,2})?" @endif></label>
@endforeach
</div><p class="subtle" style="margin-top:14px">For separately stated GST use TAX lines. For a net ITEM split, enter signed distributions in Amount mode and omit any withholding already included. Enter negative prices and totals for credit and debit memos. Blank distribution dates use the header GL date.</p></section>
@foreach([
'Payables and matching'=>['token','terms_id','terms_name','pay_group','payment_method','liability_gl','po_number',...$tax::AP,'description','remarks'],
'GST and e-invoice'=>['cgst','sgst','igst','gstin','place_of_supply','hsn_sac','irn','ack_no',...$tax::GST],
'TDS and withholding'=>['tds_applicable','tds_section',...$tax::TDS]
] as $group=>$fields)
@if($loop->index===1)</div><div data-panel="3" hidden>@endif
<section>
@if($loop->first)<details id="payables-extra" @if($errors->any()) open @endif><summary>Payables and matching · Terms, liability, PO and other fields</summary>
@else<h2>{{$group}}</h2>@endif
@if($loop->index===1)<p class="subtle">Keep CGST, SGST and IGST at zero when unused. India VAT requires both GSTINs. For India Original Invoice for TDS, enter the original invoice reference.</p>@endif
<div class="gridform">
@foreach($fields as $k)
<label>{{$label($k)}}
@if($k==='attribute_category')
<select name="{{$k}}"><option value="">No context</option>@foreach(['India VAT','India Original Invoice for TDS'] as $ctx)<option @selected(old($k,$h[$k]??null)===$ctx)>{{$ctx}}</option>@endforeach</select>
@elseif(in_array($k,['tds_applicable','pay_alone_flag','reverse_charge','itc_eligible']))
<select name="{{$k}}"><option value="">Select</option>@foreach(['Y'=>'Yes','N'=>'No'] as $v=>$text)<option value="{{$v}}" @selected(old($k,$h[$k]??null)===$v)>{{$text}}</option>@endforeach</select>
@else
<input type="{{str_ends_with($k,'date')?'date':'text'}}" maxlength="240" name="{{$k}}" value="{{old($k,$h[$k]??(in_array($k,['cgst','sgst','igst'])?'0':''))}}" >
@endif
</label>
@endforeach
</div>
@if(str_starts_with($group,'TDS'))<p class="subtle">Only enter additional withholding here. Signed ITEM deductions are already included in the invoice amount.</p>@endif
@if($loop->first)</details>@endif
</section>
@endforeach
</div>
<section data-panel="1" class="wb-panel" hidden><h2>Invoice lines</h2>
<p class="subtle">Enter each item, tax, freight or miscellaneous charge. Choose Distribute to allocate it to one or more accounts.</p>
<div id="lines"></div><button type="button" id="add">+ Add line</button></section>
@include('devInvoice::distribution-editor')
<section data-panel="4" hidden><h2>Supporting documents · Optional</h2>PDF, JPG or PNG · up to {{$entry::uploadKB()}} KB each. Up to 10 files. Total request limit {{ini_get('post_max_size')}}. Existing documents are retained.
<input type="hidden" name="line_data"><input id="documents" type="file" multiple name="uploads[]" accept=".pdf,.jpg,.jpeg,.png"></section>
<div class="bar totals"><strong id="total" aria-live="polite"></strong><button type="button" class="secondary" id="next-panel">Next · Lines</button><button>Save draft</button></div>
</form>
<template id="line">
<article><div class="bar"><strong></strong><button type="button" data-open>Distribute</button><button type="button" data-copy class="secondary">Duplicate</button><button type="button" class="danger" data-remove>Remove</button><b class="amount"></b></div>
<div class="gridform">
<label>Line type<select required data-key="type">@foreach($entry::LINES as $type)<option value="{{$type}}">{{$type}}</option>@endforeach</select></label>
<label>Entry method<select data-method><option value="manual">Line amount</option><option value="qty">Quantity × unit price</option></select></label>
<label>Line amount<input required data-key="manual_amount" pattern="-?[0-9]{1,16}(\.[0-9]{1,2})?"></label>
@foreach(['description','quantity','price'] as $k)
<label>{{$k==='price'?'Unit price':$label($k)}}<input required data-key="{{$k}}" @if(in_array($k,['quantity','price'])) pattern="-?[0-9]+(\.[0-9]{1,6})?" @endif></label>
@endforeach</div>
<details><summary>PO, receipt, GST and TDS details</summary><div class="gridform">@foreach([...$entry::DETAILS,...$tax::LINE] as $k)<label>{{$label($k)}}
@if(in_array($k,['wht','itc_eligible','reverse_charge','gst_component']))
<select data-key="{{$k}}"><option value="">Select</option>@foreach($k==='gst_component'?['CGST','SGST','IGST','UTGST','CESS']:['Y','N'] as $v)<option>{{$v}}</option>@endforeach</select>
@else<input data-key="{{$k}}">@endif</label>@endforeach</div></details></article>
</template>
<script>
(()=>{
const form=document.querySelector('#entry'), box=form.querySelector('#lines'), fields=form.elements;
const erp=fields.erp?.value;
if(erp)for(const key of ['terms_id','terms_name','liability_gl'])fields[key].readOnly=true;
const vendorOptions=[...document.getElementById('vendor_id').options], siteOptions=[...document.getElementById('vendor_site_id').options];
const remoteMaster={{Js::from($remote)}};
let masterTimer,masterVersion=0;
async function lookupMaster(version){
 const query={supplier_lookup:1,unit_id:fields.unit_id.value};
 if(erp)query.erp=erp;
 const vendor=fields.vendor_id.value,site=fields.vendor_site_id.value;
 const load=async args=>{
 const res=await fetch({{Js::from(route('devinv.index',[],false))}}+'?'+new URLSearchParams({...query,...args}),{headers:{Accept:'application/json'}});
 if(!res.ok)throw Error();
 return res.json();
 };
 try{
 const list=await load({term:vendor});
 if(version!==masterVersion)return;
 const selected=list.find(v=>String(v.id)===vendor);
 document.getElementById('vendor_id').replaceChildren(...list.map(v=>new Option((v.vendor_num||'')+' '+v.label,v.id)));
 document.getElementById('vendor_id_name').textContent=selected?.label||(vendor?'Select a matching supplier':'');
 document.getElementById('supplier-warning').hidden=!!vendor||!!list.length;
 if(!selected)return;
 const sites=await load({term:site,supplier:vendor});
 if(version!==masterVersion)return;
 document.getElementById('vendor_site_id').replaceChildren(...sites.map(v=>new Option(v.label,v.id)));
 const found=sites.find(v=>String(v.id)===site);
 document.getElementById('vendor_site_id_name').textContent=found?[found.label,found.address,found.city,found.state,found.pin].filter(Boolean).join(' · '):(site?'Select a matching site':'');
 if(erp){fields.terms_id.value=found?.terms??'';fields.terms_name.value=found?.terms_name??'';fields.liability_gl.value=found?.liability??''}
 for(const key of ['gstin','pan']){
 if(found?.[key])fields[key].value=found[key];
 fields[key].readOnly=!!found?.[key];
 }
 }catch{if(version===masterVersion)document.getElementById('vendor_id_name').textContent='Lookup unavailable. Retry the supplier search.'}
}
function refreshMaster(reset=false){
 const org=fields.unit_id.selectedOptions[0]?.textContent.split(' · ')[0];
 if(remoteMaster){
 clearTimeout(masterTimer);const version=++masterVersion;
 document.getElementById('vendor_site_id').replaceChildren();
 for(const id of ['vendor_id_name','vendor_site_id_name'])document.getElementById(id).textContent='';
 if(reset&&erp){fields.terms_id.value='';fields.terms_name.value='';fields.liability_gl.value=''}
 if(reset)for(const key of ['gstin','pan']){fields[key].readOnly=false;fields[key].value=''}
 masterTimer=setTimeout(()=>lookupMaster(version),200);
 return;
 }
 const vendors=vendorOptions.filter(v=>v.dataset.org===org);
 document.getElementById('supplier-warning').hidden=siteOptions.some(v=>v.dataset.org===org);
 fields.liability_gl.placeholder=org==='105'?'159914 · INVOICE LIABILITY':'Leave blank unless configured';
 const sites=siteOptions.filter(v=>v.dataset.org===org && v.dataset.supplier===fields.vendor_id.value);
 document.getElementById('vendor_id').replaceChildren(...vendors);
 document.getElementById('vendor_site_id').replaceChildren(...sites);
 const site=sites.find(v=>v.value===fields.vendor_site_id.value);
 document.getElementById('vendor_id_name').textContent=vendors.find(v=>v.value===fields.vendor_id.value)?.textContent||'';
 document.getElementById('vendor_site_id_name').textContent=site?.textContent||'';
 for(const key of ['gstin','pan']){
  if(reset || site?.dataset[key])fields[key].value=site?.dataset[key]||'';
  fields[key].readOnly=!!site?.dataset[key];
 }
}
function batchChanged(){
 const batch=fields.batch_id.selectedOptions[0]?.dataset;
 if(batch?.unit){fields.unit_id.value=batch.unit;fields.currency.value=batch.currency}
}
fields.batch_id.onchange=()=>{batchChanged();refreshMaster(true);update()};
fields.unit_id.onchange=()=>{batchChanged();refreshMaster(true)};
fields.vendor_id.oninput=()=>{fields.vendor_site_id.value='';refreshMaster(true)};
fields.vendor_site_id.oninput=()=>refreshMaster(true);
batchChanged();refreshMaster();
const scaled=(s,n)=>{if(!/^-?\d+(\.\d+)?$/.test(s))return 0n;
 const [a,b='']=s.replace('-','').split('.');
 return BigInt(a+b.padEnd(n,'0').slice(0,n))*(s.startsWith('-')?-1n:1n)};
const money=v=>(v<0n?'-':'')+(v<0n?-v:v)/100n+'.'+String((v<0n?-v:v)%100n).padStart(2,'0');
@include('devInvoice::distribution-script')
function update(){
 const vat=fields.attribute_category.value==='India VAT';
 fields.gstin.required=fields.recipient_gstin.required=vat;
 fields.original_invoice_tds.required=fields.attribute_category.value==='India Original Invoice for TDS';
 const oracle=['103','104','105'].includes(fields.unit_id.selectedOptions[0]?.dataset.org);
 for(const key of ['cgst','sgst','igst'])fields[key].required=true;
 for(const key of ['gst_tds_base','gst_tds_rate','gst_tds_amount'])fields[key].required=!!fields.gst_tds_section.value.trim();
 allocations.querySelectorAll('[data-flex]').forEach(el=>el.required=oracle);
 let sum=0n,distributed=0n;
 [...box.children].forEach((row,i)=>{
 row.querySelector('strong').textContent='Line '+(i+1);

 const lineField=k=>row.querySelector('[data-key='+k+']');
 const rated=!!(lineField('gst_base').value||lineField('gst_rate').value);
 for(const key of ['gst_component','gst_base','gst_rate'])lineField(key).required=rated;
 const withholding=['tds_base','tds_rate','tds_amount'].some(k=>lineField(k).value);
 for(const key of ['wht','tds_base','tds_rate','tds_amount'])lineField(key).required=withholding;
 lineField('tds_section').required=withholding&&!fields.tds_section.value.trim();
 const manual=row.querySelector('[data-method]').value==='manual';
 for(const key of ['manual_amount','quantity','price']){
 const input=row.querySelector('[data-key='+key+']');
 input.disabled=input.closest('label').hidden=(key==='manual_amount')!==manual;
 }
 const raw=scaled(row.querySelector('[data-key=quantity]').value,6)*scaled(row.querySelector('[data-key=price]').value,6);
 const value=manual?scaled(row.querySelector('[data-key=manual_amount]').value,2):(raw+(raw<0n?-5000000000n:5000000000n))/10000000000n;
 sum+=value;row.querySelector('b').textContent=money(value);
 distributed+=recalculate(row,i,value);
 });
 const gross=scaled(fields.amount.value,2),diff=gross-sum;
 [gross,sum,distributed,gross-distributed].forEach((v,i)=>{
 const el=document.getElementById('balance-'+i);el.textContent=money(v);
 el.classList.toggle('mismatch',i===3 && v!==0n);
 });
 refreshPicker();
 document.querySelector('#total').textContent='Lines '+money(sum)+' · Difference '+money(diff)+' · Net payable '+money(scaled(fields.amount.value,2)-scaled(fields.tds_amount.value,2)-scaled(fields.gst_tds_amount.value,2));
 fields.amount.setCustomValidity(diff!==0n||!sum?'Reconcile the nonzero header amount with all lines.':'');
 for(const key of ['tds_section','tds_base','tds_rate','tds_amount'])fields[key].required=fields.tds_applicable.value==='Y';
 fields.po_number.required=fields.po_match_type.value!=='NON_PO';
 if(fields.po_number.required&&!fields.po_number.value)document.getElementById('payables-extra').open=true;
 for(const key of ['rate_type','rate_date','exchange_rate']){
 const el=fields[key];el.required=fields.currency.value!=='INR';
 el.closest('label').hidden=!el.required&&!el.value;
 }
}
function readLine(row){
 return {...Object.fromEntries([...row.querySelectorAll('[data-key]:enabled')].map(el=>[el.dataset.key,el.value])),
 allocation:row.alloc.querySelector('[data-mode]').value,distributions:readAccounts(row.alloc)};
}
function add(data={}){
 checks.hidden=true;
 if(box.children.length>=200){alert('An invoice can contain up to 200 lines.');return}
 const row=document.querySelector('#line').content.firstElementChild.cloneNode(true);
 row.querySelectorAll('[data-key]').forEach(el=>el.value=data[el.dataset.key]??(el.dataset.key==='quantity'?'1':el.value));
 row.querySelector('[data-method]').value=data.price&&!data.manual_amount?'qty':'manual';
 createAllocation(row,data);
 row.querySelector('[data-open]').onclick=()=>{active=row;switchTo(2)};
 row.querySelector('[data-copy]').onclick=()=>{add(readLine(row));update()};
 row.querySelector('[data-remove]').onclick=()=>{if(box.children.length>1){checks.hidden=true;row.alloc.remove();row.remove();if(active===row)active=box.firstElementChild}update()};
 box.append(row);if(!active)active=row;
}
function calculate(base,rate,target){
 if(!/^-?\d{1,16}(\.\d{1,2})?$/.test(base.value)||!/^\d{1,3}(\.\d{1,4})?$/.test(rate.value))return;
 const raw=scaled(base.value,2)*scaled(rate.value,4);
 target.value=money((raw+(raw<0n?-500000n:500000n))/1000000n);
}
form.addEventListener('input',e=>{
 const el=e.target,row=el.closest('#lines article');
 for(const prefix of ['tds_','gst_tds_']){
 if([prefix+'base',prefix+'rate'].includes(el.name))calculate(fields[prefix+'base'],fields[prefix+'rate'],fields[prefix+'amount']);
 }
 if(!row)return;
 const get=k=>row.querySelector('[data-key='+k+']');
 if(['tds_rate','tds_base'].includes(el.dataset.key))calculate(get('tds_base'),get('tds_rate'),get('tds_amount'));
 if(['gst_rate','gst_base'].includes(el.dataset.key)&&get('type').value==='TAX'&&row.querySelector('[data-method]').value==='manual')calculate(get('gst_base'),get('gst_rate'),get('manual_amount'));
},true);
const initial={{Js::from(old('lines',$lines))}};
const files=document.querySelector('#documents');
const maxFile={{$entry::uploadKB()*1024}}, maxPost={{ini_parse_quantity(ini_get('post_max_size'))}};
function prepare(){
 fields.line_data.value=JSON.stringify([...box.children].map(readLine));
 const selection=[...files.files];
 const bytes=selection.reduce((sum,file)=>sum+file.size,0)+new Blob([fields.line_data.value]).size+65536;
 files.setCustomValidity(selection.length>10?'Select up to 10 documents.':
   selection.some(file=>file.size>maxFile)?'A document exceeds the displayed size limit.':
   maxPost>0 && bytes>maxPost?'Save fewer files together. You can attach additional files by editing the draft.':'');
}
files.addEventListener('change',prepare);
form.addEventListener('submit',event=>{if(!checkInput())event.preventDefault()});
form.addEventListener('input',()=>files.setCustomValidity(''));
(Array.isArray(initial)&&initial.length?initial:[{}]).forEach(data=>add(data));
document.querySelector('#add').onclick=()=>{add();update();box.lastElementChild.querySelector('[data-key=description]').focus()};
form.oninput=e=>{checks.hidden=true;if(e.target!==picker)update()};
refreshSets();update();switchTo(0);
})();
</script>
@endsection
