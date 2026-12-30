@extends('devInvoice::layout')
@section('title','Bulk invoice entry')
@section('invoice')
<section>
<div class="bar"><h2 style="margin:0">Import into an empty INR batch</h2><span class="flag">DEV master · MOCK drafts only</span></div>
<p>Use one CSV record per distribution. Repeat identical invoice and line fields for every split. Number lines from 1 per invoice and distributions from 1 per line.</p>
<div class="bar">
<a class="primary" href="{{route('devinv.bulk.template')}}">Download CSV template</a>
<a href="{{route('devinv.batches')}}">Create or inspect batches</a>
<a href="{{route('devinv.accounting')}}">Find CCIDs and periods</a>
</div>
<details><summary>File rules and example</summary>
<p>UTF-8 CSV · up to {{min(2048,\App\Modules\DevInvoiceWorkflow\Entry::uploadKB())}} KB · 200 invoices · 1,000 distributions total. Use text formatting for codes and dates in Excel. Dates must use YYYY-MM-DD. Enter signed amounts without grouping commas.</p>
<p>Use Oracle vendor and pay-site IDs. The batch identifies the operating unit and job permissions. Enter non-PO invoices only. All columns through sac_code are required. Keep GST, ITC, HSN and SAC values from the actual invoice. Enter GST as TAX lines for separately billed amounts. Exclude deductions already included in signed ITEM splits from additional withholding.</p>
<p>Example for one ITEM of 100.00 split between two accounts</p>
<table><thead><tr><th>Line</th><th>Line amount</th><th>Distribution</th><th>CCID</th><th>Distribution amount</th></tr></thead>
<tbody><tr><td>1</td><td>100.00</td><td>1</td><td>First account</td><td>60.00</td></tr><tr><td>1</td><td>100.00</td><td>2</td><td>Second account</td><td>40.00</td></tr></tbody></table>
</details>
@if($batches->isEmpty())<div class="bar"><span class="flag">No empty DEV batch available</span><a href="{{route('devinv.batches')}}">Create an INR batch with count and signed control total</a></div>@endif
<form method="post" id="bulk-ap" enctype="multipart/form-data">@csrf
<div class="gridform">
<label>Batch and controls<select name="batch_id" required><option value="">Select a batch</option>
@foreach($batches as $batch)
<option value="{{$batch->id}}" @selected(request('batch_id')==$batch->id)>{{$batch->name}} · {{$units[$batch->unit_id]->label}} · OU {{$units[$batch->unit_id]->org_id}} · {{$batch->control_count}} invoices · INR {{$batch->control_total}}</option>
@endforeach
</select></label>
<label>Invoice CSV<input type="file" name="csv" required accept=".csv"></label>
</div>
<div class="bar"><button name="operation" value="preview" @disabled($batches->isEmpty())>Preview and validate</button>
<button name="operation" value="import" disabled>Create drafts</button></div>
</form>
<p id="bulk-state" role="status">The preview checks the portal and current snapshots. Oracle Forms rules and live Oracle duplicate checks are pending. No Oracle submission occurs here.</p>
<ul id="bulk-errors" class="bad"></ul>
</section>
<section id="bulk-results" hidden><h2>Validated invoices</h2>
<table><thead><tr>@foreach(['Record','Invoice','Supplier','Site','Lines','Splits','Amount','Net'] as $label)<th>{{$label}}</th>@endforeach</tr></thead>
<tbody></tbody></table>
<p>After import, open drafts to add documents. Submit the controlled batch from Batches when ready.</p>
</section>
<script>
(()=>{
 const form=document.getElementById('bulk-ap'),status=document.getElementById('bulk-state'),errors=document.getElementById('bulk-errors'),results=document.getElementById('bulk-results'),body=results.querySelector('tbody');
 const [preview,save]=form.querySelectorAll('button');
 let proof='';
 function reset(){proof='';save.disabled=true;results.hidden=true;body.replaceChildren();errors.replaceChildren()}
 form.onchange=()=>{reset();status.textContent='Ready to preview.'};
 form.onsubmit=async e=>{
  e.preventDefault();
  const op=e.submitter?.value||'preview',data=new FormData(form);
  data.set('operation',op);if(proof)data.set('proof',proof);
  reset();for(const el of form.elements)el.disabled=true;
  status.textContent=op==='preview'?'Validating invoice headers, lines and distributions…':'Rechecking batch and saving drafts…';
  try{
   const res=await fetch(form.action,{method:'POST',body:data,headers:{Accept:'application/json'}});
   const json=await res.json();
   if(json.redirect){location.assign(json.redirect);return}
   const problems=Object.values(json.errors||{}).flat();
   if(!res.ok&&!problems.length)throw Error();
   for(const issue of problems){const li=document.createElement('li');li.textContent=issue;errors.append(li)}
   for(const row of json.rows||[]){
    const tr=body.insertRow();
    for(const k of ['record','number','supplier','site','lines','splits','amount','net'])tr.insertCell().textContent=row[k];
   }
   results.hidden=!body.children.length;
   proof=json.proof||'';
   status.textContent=proof?body.children.length+' invoices · INR '+json.total+' · Controls balanced. Review before creating drafts.':'Correct the errors and preview again. No drafts saved.';
  }catch{status.textContent=op==='preview'?'Preview failed. Check the file size and your session.':'Import outcome unknown. Check the batch before retrying.'}
  finally{for(const el of form.elements)el.disabled=false;save.disabled=!proof}
 };
})();
</script>
@endsection
