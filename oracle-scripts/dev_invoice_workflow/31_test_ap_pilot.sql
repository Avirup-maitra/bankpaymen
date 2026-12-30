-- One read-only TOAD statement for the SAIL pilot. DEV only.
-- Counts show visibility, not authorization or a successful import.
-- dataset pilot
select p.gl_day,
 (select count(*) from apps.ap_suppliers s join apps.ap_supplier_sites_all v on v.vendor_id=s.vendor_id
  where s.vendor_id=5872354 and s.segment1='87701' and v.vendor_site_id=352204
    and v.org_id=105 and v.vendor_site_code='51282' and v.pay_site_flag='Y'
    and s.enabled_flag='Y' and nvl(s.hold_all_payments_flag,'N')='N'
    and trunc(sysdate) between nvl(s.start_date_active,date '1900-01-01') and nvl(s.end_date_active,date '4712-12-31')
    and (v.inactive_date is null or v.inactive_date>trunc(sysdate))
    and v.accts_pay_code_combination_id=8271514 and nvl(v.terms_id,s.terms_id)=10000) matching_site,
 (select count(distinct application_id) from apps.gl_period_statuses
  where set_of_books_id=1001 and application_id in (101,200) and closing_status='O'
    and adjustment_period_flag='N' and p.gl_day between start_date and end_date) open_apps,
 (select count(*) from apps.gl_code_combinations
  where chart_of_accounts_id=101 and enabled_flag='Y' and summary_flag='N'
    and detail_posting_allowed_flag='Y'
    and p.gl_day between nvl(start_date_active,date '1900-01-01') and nvl(end_date_active,date '4712-12-31')
    and ((code_combination_id=8271514 and account_type='L')
      or (code_combination_id=8253705 and segment2='71160' and account_type='E'))) valid_accounts,
 (select count(*) from apps.ap_invoices_all where vendor_id=5872354 and org_id=105
    and invoice_num='WEB-DEV-PILOT-261230-01') ap_duplicates,
 (select count(*) from apps.ap_invoices_interface where vendor_id=5872354 and org_id=105
    and invoice_num='WEB-DEV-PILOT-261230-01') interface_duplicates,
 (select count(*) from apps.ap_lookup_codes where lookup_type='SOURCE'
    and lookup_code='WEB_INVOICE_PORTAL') source_rows,
 (select count(*) from all_objects where status='VALID' and object_type='PACKAGE BODY'
    and object_name='XXBNR_WEB_INV_IFACE_PKG') package_bodies,
 (select count(distinct object_name) from all_objects where status='VALID' and object_type='TABLE'
    and object_name in ('XXBNR_WEB_INV_HDR_STG','XXBNR_WEB_INV_LINE_STG')) staging_tables,
 (select count(*) from apps.ap_invoices_all
    where source='WEB_INVOICE_PORTAL' and reference_key5='INVREQ-20261230-727E60D070EA37DF') ap_ref_hits,
 (select count(*) from apps.ap_invoices_interface
    where source='WEB_INVOICE_PORTAL' and reference_key5='INVREQ-20261230-727E60D070EA37DF') interface_ref_hits
from (select date '2026-08-20' gl_day from dual) p
where sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV'
 and sys_context('USERENV','SERVICE_NAME')='dev';
