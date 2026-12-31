-- APPS@DEV TOAD F9. Read only, repeatable. Compare IDs with the PROOF log.
with target as (
 select 'WEB-DEV-SAIL-28310104' num,'INVREQ-20261231-7D51A963CB028FE4' ref_key,
 'TEST-SAIL-28310104' batch_name,'WEB_INVOICE_PORTAL' src from dual
 where sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV' and sys_context('USERENV','SERVICE_NAME')='dev'
 and sys_context('USERENV','SESSION_USER')='APPS' and sys_context('USERENV','CURRENT_SCHEMA')='APPS'
), req as (
 select q.request_id,q.phase_code,q.status_code,q.argument3 group_id,
 case when q.requested_by=1361 and q.responsibility_id=50272 and q.responsibility_application_id=200
 and q.argument1='105' and regexp_like(q.argument3,'^[1-9][0-9]*$')
 and q.argument5='BNR DEV NO PAY' and q.argument6='DEV synthetic invoice - exclude from payment'
 and q.argument8='N' and q.argument15='N' then 1 else 0 end args_ok
 from target t join apps.fnd_concurrent_requests q on q.argument2=t.src and q.argument4=t.batch_name
 join apps.fnd_concurrent_programs p on p.application_id=q.program_application_id
 and p.concurrent_program_id=q.concurrent_program_id
 where p.application_id=200 and p.concurrent_program_name='APXIIMPT'
), iface as (
 select i.invoice_id,i.status,case when i.invoice_num=t.num and i.reference_key5=t.ref_key
 and i.source=t.src and i.group_id in (select group_id from req)
 and i.org_id=105 and i.vendor_id=5872354 and i.vendor_site_id=352204
 and i.invoice_amount=100 and i.invoice_currency_code='INR' then 1 else 0 end matches_pilot
 from target t join apps.ap_invoices_interface i on (i.vendor_id=5872354 and i.invoice_num=t.num)
 or i.reference_key5=t.ref_key or (i.source=t.src and i.group_id in (select group_id from req))
), rejects as (
 select r.reject_lookup_code from apps.ap_interface_rejections r
 where (r.parent_table='AP_INVOICES_INTERFACE' and r.parent_id in (select invoice_id from iface))
 or (r.parent_table='AP_INVOICE_LINES_INTERFACE' and r.parent_id in
 (select invoice_line_id from apps.ap_invoice_lines_interface where invoice_id in (select invoice_id from iface)))
), ap as (
 select a.invoice_id,case when a.invoice_num=t.num and a.reference_key5=t.ref_key
 and a.source=t.src and a.org_id=105 and a.vendor_id=5872354 and a.vendor_site_id=352204
 and a.invoice_amount=100 and a.invoice_currency_code='INR' and a.invoice_type_lookup_code='STANDARD'
 and a.invoice_date=date '2026-08-20' and a.gl_date=date '2026-08-20'
 and a.accts_pay_code_combination_id=8271514 and a.terms_id=10000 and a.attribute15 is null
 and a.payment_status_flag='N' and nvl(a.amount_paid,0)=0 and a.cancelled_date is null
 and exists (select 1 from apps.ap_batches_all b where b.batch_id=a.batch_id and b.batch_name=t.batch_name)
 then 1 else 0 end matches_pilot
 from target t join apps.ap_invoices_all a on (a.vendor_id=5872354 and a.invoice_num=t.num)
 or a.reference_key5=t.ref_key
), items as (
 select l.line_number,l.line_type_lookup_code,l.amount from apps.ap_invoice_lines_all l
 where l.invoice_id in (select invoice_id from ap)
), dists as (
 select d.invoice_line_number,d.line_type_lookup_code,d.amount,d.dist_code_combination_id,d.accounting_date
 from apps.ap_invoice_distributions_all d where d.invoice_id in (select invoice_id from ap)
), facts as (
 select (select count(*) from req) requests_found,(select max(request_id) from req) import_request_id,
 (select max(phase_code) from req) phase_code,(select max(status_code) from req) status_code,
 (select max(group_id) from req) group_id,(select max(args_ok) from req) args_ok,
 (select count(*) from iface) interface_rows,(select max(invoice_id) from iface) interface_id,
 (select max(status) from iface) interface_status,(select max(matches_pilot) from iface) interface_ok,
 (select count(*) from rejects) rejection_count,(select min(reject_lookup_code) from rejects) first_rejection,
 (select count(*) from ap) ap_rows,(select max(invoice_id) from ap) ap_invoice_id,
 (select max(matches_pilot) from ap) header_ok,
 (select count(*) from items) line_rows,
 (select count(*) from items where line_number=1 and line_type_lookup_code='ITEM' and amount=100) line_ok,
 (select count(*) from dists) dist_rows,
 (select count(*) from dists where invoice_line_number=1 and line_type_lookup_code='ITEM'
 and amount=100 and dist_code_combination_id=8253705 and accounting_date=date '2026-08-20') dist_ok,
 (select count(*) from apps.ap_holds_all where invoice_id in (select invoice_id from ap)
 and hold_lookup_code='BNR DEV NO PAY' and release_lookup_code is null) active_holds,
 (select count(*) from apps.ap_invoice_payments_all where invoice_id in (select invoice_id from ap)) payment_rows
 from target
)
select case
 when payment_rows>0 or (ap_rows>0 and active_holds<>1) then 'STOP - PAYMENT OR HOLD'
 when ap_rows>1 or interface_rows>1 or requests_found>1 then 'STOP - MULTIPLE MATCHES'
 when ap_rows=1 and header_ok=0 then 'STOP - CHECK AP HEADER'
 when rejection_count>0 or upper(interface_status)='REJECTED' then 'REJECTED - REVIEW IMPORT REPORT'
 when requests_found=0 then 'NO IMPORT REQUEST - CHECK PROOF LOG'
 when args_ok<>1 then 'STOP - CHECK REQUEST ARGUMENTS'
 when phase_code='P' then 'PENDING'
 when phase_code='R' then 'RUNNING'
 when phase_code='C' and status_code='C' and ap_rows=1 and header_ok=1
 and interface_rows=1 and interface_ok=1 and line_rows=1 and line_ok=1 and dist_rows=1 and dist_ok=1
 and active_holds=1 and payment_rows=0 then 'HELD IMPORT VERIFIED'
 else 'REVIEW REQUEST AND ROWS' end result,f.* from facts f;
