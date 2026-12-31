-- Read-only TOAD reconciliation for Step 3 synthetic DEV proof.
-- Run each SELECT separately in CDBDEV / DEV / dev after APXIIMPT completes.
-- Also run 29_test_ap_reference_proof.sql with :org_id = 105 and :web_ref = original 32-char ref.
-- Do NOT return raw ATTRIBUTE15 values; only emptiness is checked.

-- A. Concurrent request status and submitted parameters
select r.request_id, r.phase_code, r.status_code, r.completion_text, r.requested_by,
       r.argument1 org_arg, r.argument2 source_arg, r.argument3 group_arg, r.argument4 batch_arg,
       r.argument8 purge_arg, r.argument15 skip_val_arg
from apps.fnd_concurrent_requests r
join apps.fnd_concurrent_programs p on p.application_id=r.program_application_id
 and p.concurrent_program_id=r.concurrent_program_id
where r.request_id = :request_id and p.application_id=200 and p.concurrent_program_name='APXIIMPT'
  and r.argument1='105' and r.argument2='WEB_INVOICE_PORTAL' and r.argument3=to_char(:group_id)
  and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
  and sys_context('USERENV','CON_NAME')='DEV'
  and sys_context('USERENV','SERVICE_NAME')='dev';

-- B1. AP invoice header reconciliation (exclude raw ATTRIBUTE15)
select a.invoice_id, a.org_id, a.source, a.vendor_id, a.vendor_site_id, a.invoice_num,
       a.invoice_type_lookup_code, a.invoice_amount, a.invoice_currency_code,
       to_char(a.invoice_date,'YYYY-MM-DD') invoice_date,
       a.accts_pay_code_combination_id, a.reference_key5,
       case when a.attribute15 is null then 'EMPTY' else 'POPULATED' end attr15_state,
       a.payment_status_flag, a.cancelled_date
from apps.ap_invoices_all a
where a.org_id = :org_id and a.org_id=105 and a.vendor_id=5872354 and a.invoice_num=:invoice_num
  and a.source = 'WEB_INVOICE_PORTAL'
  and a.reference_key5 = :web_ref
  and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
  and sys_context('USERENV','CON_NAME')='DEV'
  and sys_context('USERENV','SERVICE_NAME')='dev';

-- B2. AP invoice lines
select l.invoice_id, l.line_number, l.line_type_lookup_code, l.amount,
       to_char(l.accounting_date,'YYYY-MM-DD') accounting_date, l.cancelled_flag
from apps.ap_invoice_lines_all l
join apps.ap_invoices_all a on a.invoice_id = l.invoice_id
where a.org_id = :org_id and a.org_id=105 and a.vendor_id=5872354 and a.invoice_num=:invoice_num
  and a.source = 'WEB_INVOICE_PORTAL'
  and a.reference_key5 = :web_ref
  and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
  and sys_context('USERENV','CON_NAME')='DEV'
  and sys_context('USERENV','SERVICE_NAME')='dev'
order by l.line_number;

-- B3. AP invoice distributions
select d.invoice_id, d.invoice_line_number, d.distribution_line_number,
       d.line_type_lookup_code, d.amount,
       to_char(d.accounting_date,'YYYY-MM-DD') accounting_date,
       d.dist_code_combination_id, d.reversal_flag
from apps.ap_invoice_distributions_all d
join apps.ap_invoices_all a on a.invoice_id = d.invoice_id
where a.org_id = :org_id and a.org_id=105 and a.vendor_id=5872354 and a.invoice_num=:invoice_num
  and a.source = 'WEB_INVOICE_PORTAL'
  and a.reference_key5 = :web_ref
  and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
  and sys_context('USERENV','CON_NAME')='DEV'
  and sys_context('USERENV','SERVICE_NAME')='dev'
order by d.invoice_line_number, d.distribution_line_number;

-- B4. AP holds (pilot 28310104 requires active BNR DEV NO PAY, review every hold)
select h.invoice_id, h.hold_lookup_code, h.hold_reason, h.release_lookup_code
from apps.ap_holds_all h
join apps.ap_invoices_all a on a.invoice_id = h.invoice_id
where a.org_id = :org_id and a.org_id=105 and a.vendor_id=5872354 and a.invoice_num=:invoice_num
  and a.source = 'WEB_INVOICE_PORTAL'
  and a.reference_key5 = :web_ref
  and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
  and sys_context('USERENV','CON_NAME')='DEV'
  and sys_context('USERENV','SERVICE_NAME')='dev';

-- C. Interface rejections for the proof group (expect 0 rows on clean proof)
select r.parent_table, r.parent_id, r.reject_lookup_code, r.created_by
from apps.ap_interface_rejections r
where ((r.parent_table = 'AP_INVOICES_INTERFACE' and r.parent_id in (
         select i.invoice_id from apps.ap_invoices_interface i
         where i.source = 'WEB_INVOICE_PORTAL' and i.group_id = to_char(:group_id)))
   or (r.parent_table = 'AP_INVOICE_LINES_INTERFACE' and r.parent_id in (
         select l.invoice_line_id from apps.ap_invoice_lines_interface l
         join apps.ap_invoices_interface i on i.invoice_id = l.invoice_id
         where i.source = 'WEB_INVOICE_PORTAL' and i.group_id = to_char(:group_id))))
  and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
  and sys_context('USERENV','CON_NAME')='DEV'
  and sys_context('USERENV','SERVICE_NAME')='dev'
order by r.parent_table, r.parent_id, r.reject_lookup_code;

-- D. Uniqueness & duplicate-check counts (expect all eight counts to be 1 after clean proof)
select
  (select count(*) from apps.ap_invoices_interface i
    where i.org_id=105 and i.source='WEB_INVOICE_PORTAL' and i.group_id=to_char(:group_id)
      and i.invoice_id=:interface_inv and i.invoice_num=:invoice_num and i.reference_key5=:web_ref
      and i.vendor_id=5872354 and i.vendor_site_id=352204 and i.invoice_amount=100
      and i.invoice_currency_code='INR' and i.invoice_type_lookup_code='STANDARD'
      and i.invoice_date=date '2026-08-20' and i.gl_date=date '2026-08-20'
      and i.terms_id=10000 and i.accts_pay_code_combination_id=8271514) matching_header,
  (select count(*) from apps.ap_invoice_lines_interface l
    where l.invoice_id=:interface_inv and l.invoice_line_id=:interface_line and l.line_number=1
      and l.org_id=105 and l.line_type_lookup_code='ITEM' and l.amount=100
      and l.accounting_date=date '2026-08-20' and l.dist_code_combination_id=8253705) matching_line,
  (select count(*) from apps.ap_invoices_interface where source='WEB_INVOICE_PORTAL'
    and group_id=to_char(:group_id)) group_size,
  (select count(*) from apps.ap_invoice_lines_interface where invoice_id=:interface_inv) line_count,
  (select count(*) from apps.ap_invoices_all
    where org_id = :org_id and source = 'WEB_INVOICE_PORTAL' and reference_key5 = :web_ref) ap_ref_count,
  (select count(*) from apps.ap_invoices_interface
    where org_id = :org_id and source = 'WEB_INVOICE_PORTAL' and reference_key5 = :web_ref) intf_ref_count,
  (select count(*) from apps.ap_invoices_all
    where org_id = :org_id and vendor_id = 5872354 and invoice_num = :invoice_num) ap_inv_num_count,
  (select count(*) from apps.ap_invoices_interface
    where org_id = :org_id and vendor_id = 5872354 and invoice_num = :invoice_num) intf_inv_num_count
from dual
where sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
  and sys_context('USERENV','CON_NAME')='DEV'
  and sys_context('USERENV','SERVICE_NAME')='dev';
