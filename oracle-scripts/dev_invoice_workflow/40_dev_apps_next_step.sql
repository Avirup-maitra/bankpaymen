-- TOAD: DEV alias, APPS login. Select the entire statement and press F9 once.
-- Read-only. No binds, credentials, DDL, invoice creation or request submission.
-- A request-group match still needs a named tester's EBS check of source and OU.
with target as (
 select sys_context('USERENV','DB_UNIQUE_NAME') db_name,
        sys_context('USERENV','CON_NAME') container_name,
        sys_context('USERENV','SERVICE_NAME') service_name,
        sys_context('USERENV','CURRENT_EDITION_NAME') edition_name,
        sys_context('USERENV','SESSION_USER') session_user_name
 from dual
), src as (
 select count(*) source_rows,
        count(case when enabled_flag='Y'
         and (start_date_active is null or trunc(start_date_active)<=trunc(sysdate))
         and (inactive_date is null or inactive_date>trunc(sysdate)) then 1 end) active_source
 from apps.ap_lookup_codes where lookup_type='SOURCE' and lookup_code='WEB_INVOICE_PORTAL'
), prog as (
 select application_id, concurrent_program_id from apps.fnd_concurrent_programs
 where application_id=200 and concurrent_program_name='APXIIMPT' and enabled_flag='Y'
), resp as (
 select responsibility_id,group_application_id,request_group_id
 from apps.fnd_responsibility
 where application_id=200 and responsibility_id=50272
   and trunc(start_date)<=trunc(sysdate) and (end_date is null or trunc(end_date)>=trunc(sysdate))
), checks as (
 select t.*,s.source_rows,s.active_source,
   (select count(*) from prog) enabled_programs,
   (select count(*) from resp) active_resp_50272,
   (select count(*) from resp r join apps.fnd_request_group_units u
      on u.application_id=r.group_application_id and u.request_group_id=r.request_group_id
     join prog p on p.application_id=u.unit_application_id
     where u.request_unit_type='A' or
           (u.request_unit_type='P' and u.request_unit_id=p.concurrent_program_id)) group_matches,
   (select count(*) from apps.hr_operating_units
     where organization_id=105 and set_of_books_id=1001) sites_ledger,
   (select count(*) from all_objects where owner='XXBNR' and status='VALID'
     and ((object_type='SEQUENCE' and object_name in
           ('XXBNR_WEB_INV_BATCH_S','XXBNR_WEB_INV_HDR_S','XXBNR_WEB_INV_LINE_S'))
       or (object_type='TABLE' and object_name in
           ('XXBNR_WEB_INV_HDR_STG','XXBNR_WEB_INV_LINE_STG')))) visible_base,
   (select count(*) from all_synonyms where owner='APPS' and synonym_name in
     ('XXBNR_WEB_INV_BATCH_S','XXBNR_WEB_INV_HDR_S','XXBNR_WEB_INV_LINE_S',
      'XXBNR_WEB_INV_HDR_STG','XXBNR_WEB_INV_LINE_STG')) synonym_names,
   (select count(*) from all_objects where owner='APPS' and object_name='XXBNR_WEB_INV_IFACE_PKG'
      and object_type in ('PACKAGE','PACKAGE BODY') and status='VALID') valid_pkg_parts
 from target t cross join src s
 where t.db_name='CDBDEV' and t.container_name='DEV' and t.service_name='dev'
   and t.session_user_name='APPS'
)
select case
 when source_rows<>1 or active_source<>1 then 'Check Payables SOURCE in DEV'
 when enabled_programs<>1 then 'Check APXIIMPT program in SYSADMIN'
 when active_resp_50272<>1 then 'Verify Sites responsibility and dates'
 when group_matches=0 then 'Verify request group and effective access in EBS'
 when sites_ledger<>1 then 'Verify OU 105 and ledger 1001'
 when visible_base<>5 then 'DBA inventory 38 A before any DDL'
 when synonym_names<>5 then 'DBA review APPS synonyms and grants'
 when valid_pkg_parts<>2 then 'DBA inspect 27 and 37 before package deployment'
 else 'Verify 27, 37 and EBS request screen. No submission'
 end next_step,c.*
from checks c;
