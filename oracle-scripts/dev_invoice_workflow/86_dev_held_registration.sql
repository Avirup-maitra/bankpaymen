-- APPS@DEV F9. Read only. Checks standard group membership, not supplemental grants.
with program_info as (
 select p.concurrent_program_id,p.enabled_flag
 from apps.fnd_concurrent_programs p join apps.fnd_executables e
 on e.application_id=p.executable_application_id and e.executable_id=p.executable_id
 where p.application_id=20003 and e.application_id=20003
 and p.concurrent_program_name='XXBNR_DEV_AP_PROOF' and p.srs_flag='Y'
 and e.executable_name='XXBNR_DEV_AP_PROOF' and e.execution_method_code='I'
 and upper(e.execution_file_name)='XXBNR_DEV_AP_PROOF'
), links as (
 select g.application_id,g.request_group_id,g.request_group_name,u.request_unit_type
 from apps.fnd_request_groups g join apps.fnd_request_group_units u
 on u.application_id=g.application_id and u.request_group_id=g.request_group_id
 where u.unit_application_id=20003 and (u.request_unit_type='A' or
 (u.request_unit_type='P' and u.request_unit_id in (select concurrent_program_id from program_info)))
), active_resp as (
 select r.responsibility_id,r.application_id,r.group_application_id,r.request_group_id
 from apps.fnd_responsibility r where trunc(sysdate) between trunc(r.start_date)
 and nvl(trunc(r.end_date),date '4712-12-31')
), sites as (
 select r.responsibility_id,g.request_group_name,g.application_id,g.request_group_id
 from active_resp r join apps.fnd_request_groups g on g.application_id=r.group_application_id
 and g.request_group_id=r.request_group_id
 where r.application_id=200 and r.responsibility_id=50272
), facts as (
 select (select count(*) from program_info) program_count,
 (select max(enabled_flag) from program_info) enabled_flag,
 (select count(*) from user_objects where object_name='XXBNR_DEV_AP_PROOF'
 and object_type='PROCEDURE' and status='VALID' and edition_name='V_20261229_1141') valid_proc,
 (select count(*) from links where application_id=200 and request_group_name='All Reports'
 and request_unit_type='P') all_reports_links,
 (select count(*) from sites s join links l on l.application_id=s.application_id
 and l.request_group_id=s.request_group_id where s.application_id=200
 and s.request_group_name='REPORT USER6' and l.request_unit_type='P') user6_program_links,
 (select count(*) from links) total_links,
 (select count(*) from active_resp r join links l on l.application_id=r.group_application_id
 and l.request_group_id=r.request_group_id where l.application_id=200
 and l.request_group_name='All Reports' and l.request_unit_type='P') all_reports_resps,
 (select max(request_group_name) from sites) sites_group,
 (select count(*) from sites s join links l on l.application_id=s.application_id
 and l.request_group_id=s.request_group_id) sites_group_links,
 (select count(*) from apps.fnd_user u join apps.fnd_user_resp_groups_direct d on d.user_id=u.user_id
 join sites s on s.responsibility_id=d.responsibility_id
 where d.responsibility_application_id=200 and u.user_id=1361 and u.user_name='B'||chr(38)||'R-USER6A'
 and trunc(sysdate) between trunc(u.start_date) and nvl(trunc(u.end_date),date '4712-12-31')
 and trunc(sysdate) between trunc(d.start_date) and nvl(trunc(d.end_date),date '4712-12-31')) tester_links,
 (select count(*) from apps.fnd_concurrent_requests q
 join apps.fnd_concurrent_programs p on p.application_id=q.program_application_id
 and p.concurrent_program_id=q.concurrent_program_id
 where (p.application_id=20003 and p.concurrent_program_name='XXBNR_DEV_AP_PROOF'
 and q.requested_by=1361 and q.responsibility_id=50272)
 or (p.application_id=200 and p.concurrent_program_name='APXIIMPT'
 and upper(trim(q.argument2))='WEB_INVOICE_PORTAL'
 and (q.phase_code in ('P','R','I') or q.argument4='TEST-SAIL-28310104'))) conflicts,
 to_char(sysdate,'YYYY-MM-DD') db_day
 from dual where sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV' and sys_context('USERENV','SERVICE_NAME')='dev'
 and sys_context('USERENV','SESSION_USER')='APPS' and sys_context('USERENV','CURRENT_SCHEMA')='APPS'
 and sys_context('USERENV','CURRENT_EDITION_NAME')='V_20261229_1141'
)
select case when program_count<>1 or valid_proc<>1 then 'REVIEW PROGRAM'
 when all_reports_links<>0 or user6_program_links<>1 or total_links<>1 then 'REVIEW GROUP LINKS'
 when tester_links<>1 then 'REVIEW TESTER'
 when sites_group_links=0 then 'CHECK SITES GRANT'
 when enabled_flag='N' then 'GROUP LINKED - DISABLED'
 when conflicts<>0 then 'STOP - REVIEW REQUESTS'
 when db_day<>'2026-12-31' then 'STOP - EXPIRED'
 when enabled_flag='Y' then 'REGISTRATION OK'
 else 'REVIEW PROGRAM' end result,f.* from facts f;
