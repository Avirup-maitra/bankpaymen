const mappedJobs={{Js::from($jobs->values())}};
const accountList={{Js::from($gl->values())}};
const sets={{Js::from($sets->map(fn($s)=>array_intersect_key((array)$s,array_flip(['id','unit_id','name','kind','accounts'])))->values())}};
const segments={{Js::from(config('devInvoice.segments'))}};
const byId=id=>document.getElementById(id), allocations=byId('allocations'), picker=byId('line-picker'), checks=byId('checks');
const tabs=[...form.querySelectorAll('[data-tab]')], next=byId('next-panel');
const distRows=group=>[...group.querySelector('[data-rows]').children];
const readAccounts=group=>distRows(group).map(row=>Object.fromEntries([...row.querySelectorAll('[data-d]')].map(el=>[el.dataset.d,el.value.trim()])));
let active,current=0;
function message(text,success=false){
 checks.className=success?'ok':'bad';checks.hidden=false;checks.textContent=text;checks.focus();
}
function switchTo(n){
 current=n;
 form.querySelectorAll('[data-panel]').forEach(panel=>panel.hidden=Number(panel.dataset.panel)!==n);
 tabs.forEach((tab,i)=>tab.setAttribute('aria-pressed',String(i===n)));
 next.hidden=n===4;next.textContent=n<4?'Next · '+tabs[n+1].textContent:'';
 update();
}
tabs.forEach((tab,i)=>tab.onclick=()=>switchTo(i));
next.onclick=()=>switchTo(current+1);
byId('back-lines').onclick=()=>switchTo(1);
picker.onchange=()=>{active=box.children[Number(picker.value)];refreshPicker()};
function refreshPicker(){
 const options=[...box.children].map((row,i)=>new Option((i+1)+' · '+(row.querySelector('[data-key=description]').value||row.querySelector('[data-key=type]').value)+' · '+row.querySelector('b').textContent,String(i),false,row===active));
 picker.replaceChildren(...options);
 for(const row of box.children) row.alloc.hidden=row!==active;
}
function refreshSets(){
 const currentJobs=mappedJobs.filter(j=>String(j.unit_id)===fields.unit_id.value);
 const ready=new Set(accountList.filter(a=>String(a.unit_id)===fields.unit_id.value).map(a=>a.label.split('-')[segments.indexOf('project')]));
 byId('mapping-warning').hidden=ready.size>0;
 byId('mapped-jobs').replaceChildren(...currentJobs.map(j=>new Option(ready.has(j.code)?'Active account':'No CCID',j.code)));
 byId('job-status').textContent=currentJobs.length?currentJobs[0].source+' · '+currentJobs.length+' jobs · '+ready.size+' with active GL accounts. Choose a mapped job or a GL combination.':'No jobs mapped to this SBU. Check SBU setup.';
 const options=sets.filter(s=>String(s.unit_id)===fields.unit_id.value).map(s=>new Option(s.name+' · '+s.kind,s.id));
 byId('set-choice').replaceChildren(new Option('Choose a set',''),...options);
 const matched=fields.po_match_type.value!=='NON_PO';
 byId('apply-set').disabled=matched;
 byId('set-choice').disabled=matched;
 if(byId('new-set'))byId('new-set').hidden=matched;
}
const itemRoles=['material','igst_credit','igst_tds','purchase_tds'];
const itemAccounts=()=>itemRoles.map(role=>accountList.find(a=>String(a.unit_id)===fields.unit_id.value&&a.item_role===role));
byId('item-template').onclick=()=>{
 const accounts=itemAccounts();
 if(!accounts.every(Boolean)||fields.po_match_type.value!=='NON_PO'||active.querySelector('[data-key=type]').value!=='ITEM')return;
 if(!confirm('Replace the distributions for this line with four blank amounts? Enter the GST rate code, HSN, SAC and asset flag for this voucher.'))return;
 const group=active.alloc;
 group.querySelector('[data-rows]').replaceChildren();
 group.querySelector('[data-mode]').value='AMOUNT';
 accounts.forEach(a=>{
 const parts=a.label.split('-');
 addDist(group,Object.fromEntries(segments.map((key,i)=>[key,parts[i]])));
 });
 update();
};
function accountOptions(row){
 const select=row.querySelector('[data-combination]');
 const accounts=accountList.filter(a=>String(a.unit_id)===fields.unit_id.value);
 const inputs=segments.map(k=>row.querySelector('[data-d='+k+']'));
 const project=inputs[segments.indexOf('project')];
 const ccid=row.querySelector('[data-ccid]');
 const sync=()=>{
 const matches=accounts.filter(a=>!project.value||a.label.split('-')[segments.indexOf('project')]===project.value);
 const exact=inputs.map(el=>el.value).join('-');
 const visible=matches.length>150?matches.filter(a=>a.label===exact||inputs.every((el,i)=>!el.value||a.label.split('-')[i]===el.value)).slice(0,150):matches;
 if(!visible.some(a=>a.label===exact)&&matches.some(a=>a.label===exact))visible.push(matches.find(a=>a.label===exact));
 select.replaceChildren(new Option(matches.length>150?'First 150 · narrow by segments':matches.length?'Enter segments or select CCID':'No active CCID for this job',''),...visible.map(a=>new Option((a.account_description?a.account_description+' · ':'')+a.label+' · '+a.id,a.label)));
 select.value=inputs.map(el=>el.value).join('-');if(select.selectedIndex<0)select.selectedIndex=0;
 row.account=matches.find(a=>a.label===select.value);
 ccid.value=row.account?.id??'';
 ccid.setCustomValidity('');
 row.querySelector('[data-account-name]').textContent=row.account?.account_description||'';
 };
 sync();
 inputs.forEach(el=>el.oninput=sync);
 ccid.oninput=()=>{
 const value=ccid.value.trim();
 const selected=accounts.find(a=>String(a.id)===value);
 const parts=selected?.label.split('-')??[];
 inputs.forEach((el,i)=>el.value=parts[i]||'');
 sync();
 if(!selected&&value){
 ccid.value=value;ccid.setCustomValidity('Choose an active CCID for this job and operating unit.');
 row.querySelector('[data-account-name]').textContent='No matching CCID in this job scope';
 }
 update();
 };
 select.onchange=()=>{
 if(!select.value)return;
 const parts=select.value.split('-');
 inputs.forEach((el,i)=>el.value=parts[i]||'');sync();update();
 };
}
for(const el of [fields.unit_id,fields.batch_id,fields.po_match_type]){
 el.addEventListener('change',()=>{
 refreshSets();for(const group of allocations.children)distRows(group).forEach(accountOptions);update();
 });
}
function addDist(group,data={}){
 checks.hidden=true;
 const box=group.querySelector('[data-rows]');
 if(box.children.length>=100)return message('Limit each line to 100 distributions.');
 const row=byId('distribution').content.firstElementChild.cloneNode(true);
 row.querySelectorAll('[data-d]').forEach(el=>el.value=data[el.dataset.d]??'');
 row.querySelector('[data-d=gl_date]').placeholder=fields.gl_date.value;
 row.querySelector('[data-d=gl_date]').title='Leave blank to use the header GL date';
 row.querySelector('[data-copy]').onclick=()=>{
 const copy=readAccounts(group)[[...box.children].indexOf(row)];
 addDist(group,{...copy,amount:'',percentage:''});update();
 };
 row.querySelector('[data-remove]').onclick=()=>{if(box.children.length>1){checks.hidden=true;row.remove();update()}};
 accountOptions(row);box.append(row);
}
function createAllocation(row,data){
 const group=byId('allocation').content.firstElementChild.cloneNode(true);
 row.alloc=group;allocations.append(group);
 const mode=group.querySelector('[data-mode]');mode.value=data.allocation||(data.price?'PERCENT':'AMOUNT');
 const initialRows=Array.isArray(data.distributions)&&data.distributions.length?data.distributions:[{...data,percentage:'100'}];
 initialRows.forEach(d=>addDist(group,d));
 group.querySelector('[data-remainder]').onclick=()=>{
 const pct=mode.value==='PERCENT',rows=distRows(group);
 const inputs=rows.map(r=>r.querySelector(pct?'[data-d=percentage]':'[data-d=amount]'));
 checks.hidden=true;
 const remaining=inputs.slice(0,-1).reduce((v,el)=>v-scaled(el.value,pct?4:2),pct?1000000n:row.valuePaise);
 inputs.at(-1).value=pct?(Number(remaining)/10000).toFixed(4):money(remaining);
 update();
 };
}
byId('add-dist').onclick=()=>{addDist(active.alloc);update()};
function shares(value,weights){
 const size=value<0n?-value:value;
 const raw=weights.map(w=>w*size);
 const out=raw.map(x=>x/1000000n);
 const order=raw.map((v,i)=>({i,r:v%1000000n})).sort((a,b)=>Number(b.r-a.r));
 const remaining=size-out.reduce((a,b)=>a+b,0n);
 for(const {i} of order.slice(0,Number(remaining)))out[i]++;
 return out.map(v=>value<0n?-v:v);
}
function recalculate(row,i,value){
 row.valuePaise=value;
 const group=row.alloc,rows=distRows(group),pct=group.querySelector('[data-mode]').value==='PERCENT';
 const weights=rows.map(d=>scaled(d.querySelector('[data-d=percentage]').value,4));
 const percent=weights.reduce((a,b)=>a+b,0n);
 const valid=percent===1000000n&&weights.every(v=>v>0n);
 const values=pct?(valid?shares(value,weights):weights.map(w=>value*w/1000000n)):rows.map(d=>scaled(d.querySelector('[data-d=amount]').value,2));
 const total=values.reduce((a,b)=>a+b,0n);
 rows.forEach((d,j)=>{
 d.querySelector('[data-number]').textContent='Distribution '+(i+1)+'.'+(j+1);
 d.querySelector('[data-d=percentage]').required=pct;
 d.querySelector('[data-d=amount]').required=!pct;
 d.querySelector('[data-percent]').hidden=!pct;
 d.querySelector('[data-fixed]').hidden=pct;
 d.querySelector('[data-remove]').disabled=rows.length===1;
 d.querySelector('[data-share]').textContent=money(values[j]);
 if(pct)d.querySelector('[data-d=amount]').value=money(values[j]);
 });
 const item=row.querySelector('[data-key=type]').value==='ITEM';
 if(row===active){
 const template=byId('item-template'),accounts=itemAccounts();
 template.hidden=!item||fields.po_match_type.value!=='NON_PO'||!accounts.every(Boolean);
 if(!template.hidden)template.textContent='Use '+accounts[0].label.split('-')[segments.indexOf('project')]+' material, IGST and TDS accounts';
 }
 const panel=group.querySelector('[data-postings]');
 panel.replaceChildren();
 if(item)for(const role of itemRoles){
 const indexes=rows.map((d,j)=>d.account?.item_role===role?j:-1).filter(j=>j>=0);
 if(!indexes.length)continue;
 const cell=document.createElement('div'),amount=document.createElement('b');
 cell.textContent=rows[indexes[0]].account.account_description;
 amount.textContent=money(indexes.reduce((total,j)=>total+values[j],0n));
 cell.append(amount);panel.append(cell);
 }
 panel.hidden=!panel.childElementCount;
 const result=group.querySelector('[data-result]');
 result.textContent=(pct?(Number(percent)/10000).toFixed(4)+'% · ':'')+'Allocated '+money(total)+' · Difference '+money(value-total);
 const signed=!pct&&value>0n&&row.querySelector('[data-key=type]').value==='ITEM'&&[fields.tds_amount,fields.gst_tds_amount,row.querySelector('[data-key=tds_amount]')].every(el=>scaled(el.value,2)===0n);
 const ok=(!pct||valid)&&value!==0n&&value===total&&values.every(v=>v!==0n&&(signed||(v<0n)===(value<0n)));
 result.className='amount '+(ok?'ok':'bad');
 group.balanced=ok;
 return total;
}
byId('apply-set').onclick=()=>{
 const set=sets.find(s=>String(s.id)===byId('set-choice').value && String(s.unit_id)===fields.unit_id.value);
 if(!set)return message('Choose a distribution set for this SBU.');
 if(!confirm('Replace the current line distributions with '+set.name+'?'))return;
 const group=active.alloc;group.querySelector('[data-rows]').replaceChildren();
 group.querySelector('[data-mode]').value=set.kind==='FULL'?'PERCENT':'AMOUNT';
 JSON.parse(set.accounts).forEach(d=>addDist(group,d));update();checks.hidden=true;
};
async function send(url,data){
 const response=await fetch(url,{method:'POST',body:data,headers:{Accept:'application/json','X-CSRF-TOKEN':fields._token.value}});
 const json=await response.json().catch(()=>({}));
 if(!response.ok)throw Error(json.errors?Object.values(json.errors).flat().join('\n'):json.message||'Unable to complete request. Check the session and try again.');
 return json;
}
if(byId('save-set'))byId('save-set').onclick=async()=>{
 const body=new FormData();
 body.set('unit_id',fields.unit_id.value);body.set('name',byId('set-name').value);body.set('kind',byId('set-kind').value);
 readAccounts(active.alloc).forEach((d,i)=>[...segments,'description','percentage'].forEach(k=>body.set('accounts['+i+']['+k+']',d[k])));
 try{const set=await send({{Js::from(route('devinv.sets',[],false))}},body);
 sets.push(set);refreshSets();byId('set-choice').value=String(set.id);message('Distribution set saved.',true);
 }catch(e){message(e.message)}
};
function checkInput(){
 update();prepare();
 const invalid=form.querySelector(':invalid');
 if(invalid){
 const panel=invalid.closest('[data-panel]');
 const group=invalid.closest('#allocations > div');
 if(group)active=[...box.children].find(r=>r.alloc===group);
 if(panel)switchTo(Number(panel.dataset.panel));
 const details=invalid.closest('details');if(details)details.open=true;
 invalid.reportValidity();return false;
 }
 for(const row of box.children){
 if(!row.alloc.balanced||distRows(row.alloc).some(d=>!d.querySelector('[data-combination]').value)){
 active=row;switchTo(2);message('Choose active GL accounts and balance every distribution for this line.');return false;
 }
 }
 return true;
}
byId('validate-entry').onclick=async()=>{
 if(!checkInput())return;
 const body=new FormData(form);
 @if($i)body.set('editing',{{Js::from($i->ref)}});@endif
 try{const fingerprint=()=>JSON.stringify([...new FormData(form)].map(([k,v])=>[k,typeof v==='string'?v:[v.name,v.size,v.lastModified]]));
 const submitted=fingerprint();
 const result=await send({{Js::from(route('devinv.preflight',[],false))}},body);
 prepare(); if(submitted!==fingerprint())return message('Invoice changed during validation. Validate it again.');
 message('Local checks passed · '+result.count+' lines · '+result.distributions+' distributions · Net payable '+result.net+(result.periods?' · AP/GL snapshot: '+result.periods:'')+'. Live Oracle checks pending.',true);
 }catch(e){message(e.message)}
};
