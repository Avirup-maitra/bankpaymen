(() => {
 const table=document.getElementById('transaction-table'), controls=document.getElementById('transaction-columns');
 if(table && controls){
  const key='payment-columns-'+controls.dataset.user+'-'+(controls.dataset.version || '1');let hidden=[];try{hidden=JSON.parse(localStorage.getItem(key)||'[]');}catch{}
  [...table.querySelectorAll('thead th')].forEach((th,index)=>{
   const label=document.createElement('label'), input=document.createElement('input');input.type='checkbox';input.checked=!hidden.includes(index);label.append(input,document.createTextNode(th.textContent.trim()));controls.append(label);
   const apply=()=>{table.querySelectorAll('tr').forEach(row=>{if(row.children.length===table.querySelectorAll('thead th').length)row.children[index].hidden=!input.checked;});};apply();
   input.addEventListener('change',()=>{hidden=input.checked?hidden.filter(n=>n!==index):[...hidden,index];localStorage.setItem(key,JSON.stringify(hidden));apply();});
  });
 }
 const dialog=document.getElementById('transaction-drawer'),frame=document.getElementById('transaction-detail-frame');
 document.querySelectorAll('[data-transaction-drawer]').forEach(link=>link.addEventListener('click',event=>{if(!dialog?.showModal || event.ctrlKey || event.metaKey)return;event.preventDefault();frame.src=link.href;dialog.showModal();}));
 document.getElementById('close-transaction-drawer')?.addEventListener('click',()=>dialog.close());
 dialog?.addEventListener('close',()=>frame.removeAttribute('src'));
})();
