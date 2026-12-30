-- Run in TOAD on TEST. Run the read-only statements separately.
-- A. SOURCE_ROWS measures visibility only. Zero means no visible matching source.
-- If positive, inspect the available status and date fields with C.
with identity_check as (
 select sys_context('USERENV','DB_UNIQUE_NAME') db_name,
        sys_context('USERENV','CON_NAME') container_name,
        sys_context('USERENV','SERVICE_NAME') service_name from dual
)
select d.*,
 (select count(*) from apps.ap_lookup_codes
  where lookup_type='SOURCE' and lookup_code='WEB_INVOICE_PORTAL') source_rows,
 (select count(*) from all_objects where object_name='XXBNR_WEB_INV_IFACE_PKG'
  and object_type='PACKAGE BODY' and status='VALID') valid_package_bodies,
 (select count(*) from all_objects where object_name in ('XXBNR_WEB_INV_HDR_STG','XXBNR_WEB_INV_LINE_STG')
  and object_type='TABLE') staging_tables,
 (select max(data_length) from all_tab_columns where owner='AP' and table_name='AP_INVOICES_INTERFACE'
  and column_name='ATTRIBUTE15') interface_ref_bytes,
 (select max(data_length) from all_tab_columns where owner='AP' and table_name='AP_INVOICES_ALL'
  and column_name='ATTRIBUTE15') invoice_ref_bytes,
 (select max(data_length) from all_tab_columns where owner='AP' and table_name='AP_BATCHES_ALL'
  and column_name='BATCH_NAME') batch_name_bytes,
 (select count(*) from all_tab_columns where owner='AP' and table_name='AP_INVOICES_INTERFACE'
  and column_name='ACCTS_PAY_CODE_COMBINATION_ID') liability_column,
 (select count(*) from all_tab_columns where owner='AP' and table_name='AP_INVOICE_LINES_INTERFACE'
  and column_name='DIST_CODE_COMBINATION_ID') distribution_column
from identity_check d
where d.db_name='CDBDEV' and d.container_name='DEV' and d.service_name='dev';

-- B. Parameter evidence from recent successful requests. No literal batch names,
-- user IDs, login IDs, request IDs, source names or invoice details are returned.
with recent as (
 select r.argument1 a1,r.argument2 a2,r.argument3 a3,r.argument4 a4,
        r.argument8 a8,r.argument9 a9,r.argument10 a10,r.argument11 a11,
        r.argument12 a12,r.argument13 a13,r.argument14 a14,r.argument15 a15,
        r.requested_by
 from apps.fnd_concurrent_requests r
 join apps.fnd_concurrent_programs p on p.application_id=r.program_application_id
   and p.concurrent_program_id=r.concurrent_program_id
 where p.application_id=200 and p.concurrent_program_name='APXIIMPT'
   and r.phase_code='C' and r.status_code='C'
   and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
   and sys_context('USERENV','CON_NAME')='DEV'
   and sys_context('USERENV','SERVICE_NAME')='dev'
 order by r.request_id desc fetch first 100 rows only
), shapes as (
 select
 case when a1 in ('103','104','105') then 'OU' when a1 is null then 'BLANK' else 'OTHER' end arg1,
 case when exists (select 1 from apps.ap_lookup_codes l where l.lookup_type='SOURCE'
                    and l.lookup_code=a2) then 'SOURCE' else 'CHECK' end arg2,
 case when a3 is null then 'BLANK' else 'SET' end arg3,
 case when a4 is null then 'BLANK' when exists (select 1 from apps.ap_lookup_codes l
      where l.lookup_type='NLS REPORT PARAMETER' and l.lookup_code='NA' and l.displayed_field=a4)
      then 'NA' else 'SET' end arg4,
 case when a8 in ('Y','N','Yes','No') then a8 else 'CHECK' end purge_arg8,
 case when a9 in ('Y','N','Yes','No') then a9 else 'CHECK' end trace_arg9,
 case when a10 in ('Y','N','Yes','No') then a10 else 'CHECK' end debug_arg10,
 case when a11 in ('Y','N','Yes','No') then a11 else 'CHECK' end summary_arg11,
 case when a12='1000' then '1000' else 'CHECK' end arg12,
 case when a13=to_char(requested_by) then 'REQUESTOR' else 'CHECK' end arg13,
 case when a14 is null then 'BLANK' when a14='-1' then 'NEGATIVE'
      when regexp_like(a14,'^[0-9]+$') then 'NUMERIC' else 'CHECK' end arg14,
 case when a15 in ('Y','N','Yes','No') then a15 else 'CHECK' end skip_arg15
 from recent
)
select s.*,count(*) requests from shapes s
group by arg1,arg2,arg3,arg4,purge_arg8,trace_arg9,debug_arg10,
         summary_arg11,arg12,arg13,arg14,skip_arg15
order by requests desc;


-- C. Optional when SOURCE_ROWS is positive. Inspect column headings locally.
-- Report only enabled status and effective dates if available. Omit WHO fields.
select l.*
from apps.ap_lookup_codes l
where l.lookup_type='SOURCE' and l.lookup_code='WEB_INVOICE_PORTAL'
  and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
  and sys_context('USERENV','CON_NAME')='DEV'
  and sys_context('USERENV','SERVICE_NAME')='dev';
