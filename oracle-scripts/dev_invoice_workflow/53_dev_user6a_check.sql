-- APPS on DEV. TOAD F9. Read-only, no binds. CHR(38) is the literal ampersand.
-- Registration checks for the selected tester and Sites responsibility only.
with target as (
 select sys_context('USERENV','CURRENT_EDITION_NAME') edition_name from dual
 where sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
   and sys_context('USERENV','CON_NAME')='DEV'
   and sys_context('USERENV','SERVICE_NAME')='dev'
   and sys_context('USERENV','SESSION_USER')='APPS'
   and sys_context('USERENV','CURRENT_SCHEMA')='APPS'
), tester as (
 select user_id,user_name,
   case when user_id>0 and trunc(sysdate) between trunc(start_date) and nvl(trunc(end_date),date '4712-12-31')
     then 'Y' else 'N' end active_dates
 from apps.fnd_user where user_name='B'||chr(38)||'R-USER6A'
), sites as (
 select r.application_id,r.responsibility_id,r.responsibility_name,r.request_group_id,
        r.group_application_id,g.request_group_name,a.application_name group_application
 from apps.fnd_responsibility_vl r
 left join apps.fnd_request_groups g on g.application_id=r.group_application_id
   and g.request_group_id=r.request_group_id
 left join apps.fnd_application_vl a on a.application_id=g.application_id
 where r.application_id=200 and r.responsibility_id=50272
 and trunc(sysdate) between trunc(r.start_date) and nvl(trunc(r.end_date),date '4712-12-31')
), facts as (
 select t.edition_name,u.user_name,u.user_id,u.active_dates,s.responsibility_id,s.responsibility_name,
        s.request_group_name,s.group_application,
        (select count(*) from apps.fnd_user_resp_groups_direct d
          where d.user_id=u.user_id and d.responsibility_application_id=s.application_id
          and d.responsibility_id=s.responsibility_id
          and trunc(sysdate) between trunc(d.start_date) and nvl(trunc(d.end_date),date '4712-12-31')) direct_assignments,
        (select count(*) from all_objects where object_name='XXBNR_DEV_AP_CHECK') visible_objects,
        (select count(*) from user_objects where object_name='XXBNR_DEV_AP_CHECK'
          and object_type='PROCEDURE' and status='VALID') valid_procedures,
        (select count(*) from apps.fnd_executables where executable_name='XXBNR_DEV_AP_CHECK') executable_rows,
        (select count(*) from apps.fnd_concurrent_programs where concurrent_program_name='XXBNR_DEV_AP_CHECK') program_rows,
        (select count(*) from apps.fnd_concurrent_programs p
          join apps.fnd_executables e on e.application_id=p.executable_application_id
            and e.executable_id=p.executable_id
          join apps.fnd_request_group_units rgu on rgu.unit_application_id=p.application_id
            and rgu.request_unit_id=p.concurrent_program_id and rgu.request_unit_type='P'
          where p.concurrent_program_name='XXBNR_DEV_AP_CHECK' and p.enabled_flag='Y'
            and e.executable_name='XXBNR_DEV_AP_CHECK' and upper(e.execution_file_name)='XXBNR_DEV_AP_CHECK'
            and rgu.application_id=s.group_application_id and rgu.request_group_id=s.request_group_id) direct_program_links
 from target t left join tester u on 1=1 left join sites s on 1=1
)
select case
 when user_id is null then 'Login missing in DEV'
 when active_dates<>'Y' then 'Check tester dates and user ID in SYSADMIN'
 when responsibility_id is null or request_group_name is null then 'Review Sites responsibility and request group'
 when direct_assignments<>1 then 'Review effective tester access in SYSADMIN'
 when visible_objects=0 and executable_rows=0 and program_rows=0 then 'Fresh CHECK candidate - DBA review 54'
 when valid_procedures<>1 or visible_objects<>1 then 'Inspect existing objects and 47 B'
 when executable_rows=0 and program_rows=0 then 'Register CHECK executable and program'
 when executable_rows=1 and program_rows=0 then 'Verify executable before defining program'
 when executable_rows<>1 or program_rows<>1 or direct_program_links<>1 then 'Review existing registration and request group'
 else 'Confirm CHECK in tester request list'
 end next_step,f.* from facts f;
