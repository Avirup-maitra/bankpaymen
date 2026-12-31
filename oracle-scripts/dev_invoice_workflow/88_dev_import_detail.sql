-- APPS@DEV TOAD F9, read only. Run alongside 87. This never validates or accounts an invoice.
-- One expected row. Multiple rows require review. No full tax identifiers are returned.
with target as (
 select 'WEB-DEV-SAIL-28310104' num,'INVREQ-20261231-7D51A963CB028FE4' web_ref
 from dual where sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV' and sys_context('USERENV','SERVICE_NAME')='dev'
 and sys_context('USERENV','SESSION_USER')='APPS' and sys_context('USERENV','CURRENT_SCHEMA')='APPS'
), evidence as (
 select a.invoice_id, a.invoice_num, a.reference_key5, a.source, a.org_id,
 case when i.invoice_num=t.num and i.reference_key5=t.web_ref and i.source='WEB_INVOICE_PORTAL'
 and i.group_id='2707812' and i.org_id=105 and i.vendor_id=5872354 and i.vendor_site_id=352204
 and il.invoice_line_id=12931790 and il.dist_code_combination_id=8253705 and il.amount=100
 and q.request_id=28312666 and q.phase_code='C' and q.status_code='C'
 then 'MATCH' else 'REVIEW' end interface_trace,
 case when a.reference_key5=t.web_ref then 'MATCH' else 'MISSING OR DIFFERENT' end ref_check,
 b.batch_name, s.segment1 supplier_number, s.vendor_name, v.vendor_site_code,
 a.invoice_date,a.gl_date,a.invoice_currency_code,a.invoice_amount,a.terms_id,a.terms_date,
 a.payment_method_code,a.payment_status_flag,a.amount_paid,a.wfapproval_status,
 a.accts_pay_code_combination_id liability_ccid,
 g.segment1||'-'||g.segment2||'-'||g.segment3||'-'||g.segment4||'-'||g.segment5||'-'||g.segment6||'-'||g.segment7||'-'||g.segment8 liability_account,
 l.line_number,l.line_type_lookup_code,l.amount line_amount,l.accounting_date line_gl_date,
 d.invoice_distribution_id,d.amount dist_amount,d.dist_code_combination_id dist_ccid,
 k.segment1||'-'||k.segment2||'-'||k.segment3||'-'||k.segment4||'-'||k.segment5||'-'||k.segment6||'-'||k.segment7||'-'||k.segment8 dist_account,
 d.accounting_date dist_gl_date,d.period_name,d.match_status_flag,d.posted_flag,
 a.attribute_category header_context,
 case when a.attribute_category='India VAT' then
  case when trim(a.attribute10) is not null and trim(a.attribute11) is not null
       then 'BOTH PRESENT' else 'MISSING GSTIN' end else 'NO INDIA VAT CONTEXT' end vat_fields,
 d.attribute6 gst_rate_code,d.attribute7 hsn_code,d.attribute8 sac_code,
 case when a.invoice_id is null then 'NO AP HEADER'
 when d.invoice_distribution_id is null then 'NO STORED DISTRIBUTION'
 when trim(d.attribute6) is null or trim(d.attribute7) is null or trim(d.attribute8) is null
 then 'MISSING PORTAL FIELDS' else 'PRESENT' end dist_fields,
 (select count(*) from apps.ap_payment_schedules_all p where p.invoice_id=a.invoice_id) schedules,
 (select sum(p.gross_amount) from apps.ap_payment_schedules_all p where p.invoice_id=a.invoice_id) scheduled_total,
 (select sum(p.amount_remaining) from apps.ap_payment_schedules_all p where p.invoice_id=a.invoice_id) remaining,
 (select min(p.due_date) from apps.ap_payment_schedules_all p where p.invoice_id=a.invoice_id) first_due,
 (select count(*) from apps.ap_holds_all h where h.invoice_id=a.invoice_id
 and h.hold_lookup_code='BNR DEV NO PAY' and h.release_lookup_code is null) active_no_pay,
 (select count(*) from apps.ap_invoice_payments_all p where p.invoice_id=a.invoice_id) payments
 from target t
 left join apps.ap_invoices_interface i on i.invoice_id=3161576
 left join apps.ap_invoice_lines_interface il on il.invoice_id=i.invoice_id and il.invoice_line_id=12931790
 left join apps.fnd_concurrent_requests q on q.request_id=28312666 and q.argument3=i.group_id and q.argument2=i.source
 left join apps.ap_invoices_all a on a.org_id=105 and a.vendor_id=5872354 and a.invoice_num=t.num
 left join apps.ap_batches_all b on b.batch_id=a.batch_id
 left join apps.ap_suppliers s on s.vendor_id=a.vendor_id
 left join apps.ap_supplier_sites_all v on v.vendor_id=a.vendor_id and v.vendor_site_id=a.vendor_site_id and v.org_id=a.org_id
 left join apps.gl_code_combinations g on g.code_combination_id=a.accts_pay_code_combination_id
 left join apps.ap_invoice_lines_all l on l.invoice_id=a.invoice_id
 left join apps.ap_invoice_distributions_all d on d.invoice_id=l.invoice_id and d.invoice_line_number=l.line_number
 left join apps.gl_code_combinations k on k.code_combination_id=d.dist_code_combination_id
)
select case when invoice_id is null then 'NO AP HEADER'
 when active_no_pay<>1 or payments<>0 or nvl(amount_paid,0)<>0 or nvl(payment_status_flag,'?')<>'N'
 then 'STOP - CHECK PAYMENT OR HOLD'
 when interface_trace<>'MATCH' or ref_check<>'MATCH' then 'REVIEW TRACE'
 when dist_fields<>'PRESENT' then dist_fields
 when schedules<>1 or nvl(scheduled_total,0)<>100 or nvl(remaining,0)<>100 then 'REVIEW SCHEDULE'
 else 'COMPARE WITH 87' end detail_review,e.* from evidence e;
