-- TOAD F9, APPS@DEV. One SELECT, no binds. No payment isolation or reservation is implied.
with pilot as (
 select 'WEB-DEV-SAIL-28310104' invoice_num,'TEST-SAIL-28310104' batch_name,
        'INVREQ-20261231-7D51A963CB028FE4' web_ref
 from dual
 where sys_context('USERENV','SESSION_USER')='APPS'
 and sys_context('USERENV','CURRENT_SCHEMA')='APPS'
 and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV'
 and sys_context('USERENV','SERVICE_NAME')='dev'
 and sys_context('USERENV','CURRENT_EDITION_NAME')='V_20261229_1141'
), facts as (
 select (select count(*) from apps.fnd_concurrent_requests r
 join apps.fnd_concurrent_programs p on p.application_id=r.program_application_id
 and p.concurrent_program_id=r.concurrent_program_id
 where r.request_id=28310104 and r.requested_by=1361 and r.responsibility_id=50272
 and r.responsibility_application_id=200 and p.application_id=20003
 and p.concurrent_program_name='XXBNR_DEV_AP_CHECK' and r.phase_code='C'
 and r.status_code='C' and r.actual_completion_date is not null) check_pass,
 (select count(*) from apps.ap_invoices_all i where
 (i.vendor_id=5872354 and i.invoice_num=t.invoice_num) or i.reference_key5=t.web_ref) ap_hits,
 (select count(*) from apps.ap_invoices_interface i where
 (i.vendor_id=5872354 and i.invoice_num=t.invoice_num) or i.reference_key5=t.web_ref) interface_hits,
 (select count(*) from apps.ap_batches_all b where b.batch_name=t.batch_name) batch_hits,
 (select count(*) from all_objects where object_name='XXBNR_DEV_AP_PROOF') proof_objects,
 (select count(*) from apps.fnd_executables where executable_name='XXBNR_DEV_AP_PROOF') proof_exes,
 (select count(*) from apps.fnd_concurrent_programs where concurrent_program_name='XXBNR_DEV_AP_PROOF') proof_programs,
 (select count(*) from all_tab_privs where table_schema='SYS' and table_name='DBMS_LOCK'
 and privilege='EXECUTE' and grantee in ('APPS','PUBLIC')) lock_grants,
 (select count(distinct table_name) from all_tab_columns where owner='AP'
 and table_name in ('AP_INVOICES_ALL','AP_INVOICES_INTERFACE')
 and column_name='REFERENCE_KEY5' and data_length>=32) ref_columns,
 to_char(sysdate,'YYYY-MM-DD') db_day, t.*
 from pilot t
)
select case when check_pass<>1 then 'REVIEW CHECK'
 when ap_hits+interface_hits+batch_hits>0 then 'STOP - DUPLICATE'
 when proof_objects+proof_exes+proof_programs>0 then 'REVIEW EXISTING PROOF'
 when lock_grants=0 or ref_columns<>2 then 'REVIEW PREREQUISITES'
 else 'READY FOR REVIEW' end result, f.* from facts f;
