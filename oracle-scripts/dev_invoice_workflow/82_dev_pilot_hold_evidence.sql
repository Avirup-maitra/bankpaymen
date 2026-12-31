-- APPS@DEV F9. Read-only evidence for a future authorized pilot. No hold is created here.
with target as (
 select 'WEB-DEV-SAIL-28310104' num, 'INVREQ-20261231-7D51A963CB028FE4' ref_key
 from dual where sys_context('USERENV','SESSION_USER')='APPS'
 and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV'
 and sys_context('USERENV','SERVICE_NAME')='dev'
), candidates as (
 select a.invoice_id,a.payment_status_flag,a.amount_paid,a.cancelled_date,
 case when a.org_id=105 and a.vendor_id=5872354 and a.vendor_site_id=352204
 and a.invoice_num=t.num and a.reference_key5=t.ref_key and a.source='WEB_INVOICE_PORTAL'
 and a.invoice_currency_code='INR' and a.invoice_amount=100 and a.invoice_date=date '2026-08-20'
 then 1 else 0 end exact_header
 from target t join apps.ap_invoices_all a on
 (a.vendor_id=5872354 and a.invoice_num=t.num) or a.reference_key5=t.ref_key
), facts as (
 select (select count(*) from candidates) header_rows,
 (select count(*) from candidates where exact_header=1 and payment_status_flag='N'
 and nvl(amount_paid,0)=0 and cancelled_date is null) unpaid_matches,
 (select count(*) from candidates a join apps.ap_holds_all h on h.invoice_id=a.invoice_id
 where h.hold_lookup_code='BNR DEV NO PAY' and h.release_lookup_code is null) active_holds,
 (select count(*) from candidates a join apps.ap_invoice_payments_all p
 on p.invoice_id=a.invoice_id) payment_rows from target
)
select case when header_rows=0 then 'NO AP INVOICE'
 when header_rows<>1 or unpaid_matches<>1 or payment_rows<>0 then 'REVIEW HEADER OR PAYMENT'
 when active_holds<>1 then 'STOP - REVIEW HOLD'
 else 'UNPAID WITH ACTIVE HOLD' end result,f.* from facts f;
