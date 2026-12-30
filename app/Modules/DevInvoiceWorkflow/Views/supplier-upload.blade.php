@php($upload=\App\Modules\DevInvoiceWorkflow\SupplierUpload::class)
<div class="bar"><a href="{{route('devinv.template')}}">Download ERP CSV template ↓</a> <a href="{{route('devinv.template',['sites'=>1])}}">Download site CSV template ↓</a> Up to {{number_format($upload::MAX_ROWS)}} rows and {{$upload::MAX_BYTES/1048576}} MB per file.</div>
<form method="post" action="{{route('devinv.supplierStore')}}" class="bar" id="erp-import">@csrf
<label>ERP supplier file<input type="file" name="master" accept=".csv" required></label>
<button type="button" id="preview-master" disabled>Preview CSV</button>
<button type="button" id="save-master" disabled>Import suppliers</button>
</form>
<noscript>Enable JavaScript to upload a supplier file.</noscript>
<p class="subtle">Select the complete CSV. Keep this tab open while it uploads and checks the rows. Preview leaves the master unchanged. Blank PAN and GSTIN fields preserve existing registrations.</p>
<progress id="master-progress" hidden style="width:100%"></progress>
<div id="master-report" role="status" aria-live="polite"></div>
<script>
(()=>{
 const form=document.getElementById('erp-import'),file=form.elements.master;
 const preview=document.getElementById('preview-master'),save=document.getElementById('save-master'),report=document.getElementById('master-report'),bar=document.getElementById('master-progress');
 const chunk={{$upload::CHUNK}},max={{$upload::MAX_BYTES}};
 const line=(text,style='')=>{const p=document.createElement('p');p.className=style;p.textContent=text;report.append(p)};
 const hex=bytes=>Array.from(bytes,b=>b.toString(16).padStart(2,'0')).join('');
 form.onsubmit=e=>e.preventDefault();
 file.onchange=()=>{
  report.replaceChildren();
  const f=file.files[0];
  preview.disabled=save.disabled=true;
  if(!f)return;
  if(!/\.csv$/i.test(f.name)||!f.size||f.size>max)return line('Choose a nonempty UTF-8 CSV up to '+max/1048576+' MB.','bad');
  preview.disabled=save.disabled=false;
  line((f.size/1048576).toFixed(2)+' MB · '+Math.ceil(f.size/chunk)+' upload parts');
 };
 async function run(check){
  const f=file.files[0];
  if(!f||file.disabled)return;
  preview.disabled=save.disabled=file.disabled=true;
  bar.hidden=false;bar.max=f.size;bar.value=0;
  let valid=true,processing=false;
  try{
   report.textContent='Preparing CSV…';
   const upload=hex(crypto.getRandomValues(new Uint8Array(16)));
   const digest=hex(new Uint8Array(await crypto.subtle.digest('SHA-256',await f.arrayBuffer())));
   async function post(operation,offset){
    const body=new FormData();
    for(const [k,v] of Object.entries({_token:form.elements._token.value,upload,size:f.size,operation}))body.set(k,v);
    if(operation==='part'){
     body.set('offset',offset);body.set('part',f.slice(offset,offset+chunk),'part.bin');
    }else body.set('digest',digest);
    const res=await fetch(form.action,{method:'POST',body,headers:{Accept:'application/json'}});
    if(res.status===413)throw Error('The server rejected a small upload part. No supplier records were sent for processing.');
    if(res.redirected||[401,403,404,419].includes(res.status))throw Error('Session expired. Sign in and select the CSV again.');
    if(!res.ok){
     const data=await res.json().catch(()=>null);
     throw Error(data?.errors?Object.values(data.errors).flat().join(' '):'Request failed ('+res.status+'). Please retry.');
    }
    return res;
   }
   for(let offset=0;offset<f.size;offset+=chunk){
    report.textContent='Uploading part '+(1+offset/chunk)+' of '+Math.ceil(f.size/chunk)+'…';
    const ack=await (await post('part',offset)).json();
    if(ack.received!==Math.min(f.size,offset+chunk))throw Error('Upload interrupted. Please retry.');
    bar.value=ack.received;
   }
   processing=true;bar.removeAttribute('value');
   report.textContent='Verifying the complete file…';
   const response=await post(check?'finish_preview':'finish_import');
   const reader=response.body.getReader(),decoder=new TextDecoder();
   let buffer='',data;
   while(true){
    const {done,value}=await reader.read();
    if(done)break;
    const records=(buffer+decoder.decode(value,{stream:true})).split('\n');buffer=records.pop();
    for(const row of records){
     if(!row.trim())continue;
     const event=JSON.parse(row);
     if(event.error)throw Error(event.error);
     if(event.result)data=event.result;
     else report.textContent=(check?'Checking ':'Importing ')+event.processed.toLocaleString()+' rows…';
    }
   }
   if(!data)throw Error('No completion receipt. Check the supplier list before retrying.');
   report.replaceChildren();
   if(data.errors){
    valid=false;
    line(data.errors+' invalid rows. Showing up to 30. Correct the CSV and preview again. No changes saved.','bad');
    data.issues.forEach(issue=>line(issue));return;
   }
   line(data.rows+(check?' rows checked. No changes saved.':' rows processed. Import complete.'),'ok');
   line(data.suppliers_added+' new suppliers · '+data.sites_added+' new sites · '+data.updated+' updates · '+data.unchanged+' unchanged records · '+data.duplicates+' repeated sites');
   for(const [org,count] of Object.entries(data.units))line('OU '+org+' · '+count+' sites');
   line(data.pay_sites+' active pay sites in file · '+data.missing_pan+' suppliers without PAN · '+data.missing_gstin+' sites without GSTIN');
   if(!check){
    const link=document.createElement('a');link.href=form.action;link.textContent='Refresh supplier list';report.append(link);valid=false;
   }
  }catch(e){
   report.replaceChildren();
   line(e.message||'Upload failed. Please retry.','bad');
   if(!check&&processing)line('Check the supplier list before retrying.');
  }finally{bar.hidden=true;preview.disabled=file.disabled=false;save.disabled=!valid}
 }
 preview.onclick=()=>run(true);save.onclick=()=>run(false);
})();
</script>
