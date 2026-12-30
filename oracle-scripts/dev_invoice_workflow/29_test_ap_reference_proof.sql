-- Read only. Use AFTER a separately authorized CDBDEV single-invoice pilot.
-- Keep purge off. Bind org_id as NUMBER and web_ref as the original portal
-- reference (VARCHAR2). A missing result row means STOP. Verify TEST identity.
-- The AP candidate is found independently of REFERENCE_KEY5 so a lost key
-- cannot be confused with a missing AP invoice. No business values are returned.
with pilot as (
 select :org_id org_id, :web_ref web_ref, 'WEB_INVOICE_PORTAL' src
 from dual
 where sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
   and sys_context('USERENV','CON_NAME')='DEV'
   and sys_context('USERENV','SERVICE_NAME')='dev'
), retained as (
 select i.source,i.org_id,i.vendor_id,i.invoice_num,i.vendor_site_id,i.invoice_amount,
        i.invoice_currency_code,i.invoice_type_lookup_code,i.invoice_date,
        i.accts_pay_code_combination_id,i.reference_key5
 from apps.ap_invoices_interface i join pilot p
 on i.source=p.src and i.org_id=p.org_id and i.reference_key5=p.web_ref
), candidates as (
 select a.invoice_id,a.reference_key5,a.cancelled_date,
        case when a.vendor_site_id=i.vendor_site_id
          and a.invoice_amount=i.invoice_amount
          and a.invoice_currency_code=i.invoice_currency_code
          and a.invoice_type_lookup_code=i.invoice_type_lookup_code
          and a.invoice_date=i.invoice_date
          and a.accts_pay_code_combination_id=i.accts_pay_code_combination_id
          then 1 else 0 end header_ok
 from retained i join apps.ap_invoices_all a
 on a.source=i.source and a.org_id=i.org_id
 and a.vendor_id=i.vendor_id and a.invoice_num=i.invoice_num
), evidence as (
 select p.org_id,p.web_ref,
  (select count(*) from retained) retained_count,
  (select count(*) from apps.ap_invoices_interface i
   where i.source=p.src and i.reference_key5=p.web_ref) interface_uses,
  (select count(*) from apps.ap_invoices_all a
   where a.source=p.src and a.reference_key5=p.web_ref) ap_uses,
  (select count(*) from candidates) candidate_count,
  (select count(*) from candidates where cancelled_date is not null) cancelled_count,
  (select count(*) from candidates where header_ok=1) matched_headers,
  (select count(*) from candidates where reference_key5 is null) missing_keys,
  (select count(*) from retained i where dump(i.reference_key5,16)=dump(p.web_ref,16)) exact_input,
  (select count(*) from candidates a where dump(a.reference_key5,16)=dump(p.web_ref,16)) exact_output
 from pilot p
)
select org_id,retained_count,interface_uses,candidate_count,ap_uses,
 case
  when org_id is null or org_id not in (103,104,105) or web_ref is null
    or length(web_ref)<>32 or not regexp_like(web_ref,'^INVREQ-[0-9]{8}-[A-F0-9]{16}$','c')
    then 'INVALID INPUT'
  when interface_uses>1 or ap_uses>1 then 'DUPLICATE REFERENCE'
  when retained_count=0 then 'INTERFACE EVIDENCE MISSING'
  when retained_count<>1 or exact_input<>1 then 'INTERFACE KEY MISMATCH'
  when candidate_count=0 then 'AP HEADER NOT FOUND'
  when candidate_count<>1 then 'AMBIGUOUS AP HEADERS'
  when cancelled_count<>0 then 'CANCELLED'
  when matched_headers<>1 then 'HEADER MISMATCH'
  when missing_keys<>0 then 'REFERENCE DROPPED'
  when exact_output<>1 or ap_uses<>1 then 'REFERENCE CHANGED'
  else 'REFERENCE PRESERVED'
 end reference_result
from evidence;
