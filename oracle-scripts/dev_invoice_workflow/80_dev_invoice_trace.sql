-- APPS@DEV F9. Read-only. Distinguish the original portal voucher from the separate proof.
-- Match independently by supplier/invoice number and by reference, including a lost key.
with targets as (
 select 'PORTAL MOCK' origin,'WEB-DEV-PILOT-261230-01' num,'INVREQ-20261230-727E60D070EA37DF' ref_key from dual
 union all
 select 'DISABLED PROOF','WEB-DEV-SAIL-28310104','INVREQ-20261231-7D51A963CB028FE4' from dual
), hits as (
 select t.origin,'INTERFACE' location_code,i.invoice_id,i.org_id,i.vendor_id,i.invoice_num,
        i.reference_key5,i.source,i.status interface_status
 from targets t join apps.ap_invoices_interface i on
 (i.vendor_id=5872354 and i.invoice_num=t.num) or i.reference_key5=t.ref_key
 union all
 select t.origin,'AP',a.invoice_id,a.org_id,a.vendor_id,a.invoice_num,a.reference_key5,a.source,null
 from targets t join apps.ap_invoices_all a on
 (a.vendor_id=5872354 and a.invoice_num=t.num) or a.reference_key5=t.ref_key
)
select t.origin,t.num invoice_num,
 case when h.location_code is null then 'NO MATCHING ROW'
      when h.org_id=105 and h.vendor_id=5872354 and h.invoice_num=t.num and h.reference_key5=t.ref_key
       and h.source='WEB_INVOICE_PORTAL' then 'IDENTITY MATCH'
      else 'REVIEW KEY OR NUMBER' end result,
 h.location_code,h.invoice_id,h.interface_status
from targets t left join hits h on h.origin=t.origin
where sys_context('USERENV','SESSION_USER')='APPS'
 and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV'
 and sys_context('USERENV','SERVICE_NAME')='dev'
order by t.origin,h.location_code,h.invoice_id;
