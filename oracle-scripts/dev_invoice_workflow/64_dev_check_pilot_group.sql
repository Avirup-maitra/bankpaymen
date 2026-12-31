-- APPS@DEV F9. Read only. Checks group membership, not RBAC grants.
with pilot as (
 select application_id,request_group_id from apps.fnd_request_groups
 where application_id=20003 and request_group_name='BNR DEV AP CHECK ONLY'
), units as (
 select u.request_unit_type,u.unit_application_id,u.request_unit_id
 from apps.fnd_request_group_units u join pilot g on g.application_id=u.application_id
 and g.request_group_id=u.request_group_id
), facts as (
 select (select count(*) from pilot) pilot_groups,
 (select count(*) from units) group_items,
 (select count(*) from apps.fnd_responsibility r join pilot g
 on r.group_application_id=g.application_id and r.request_group_id=g.request_group_id) assigned_resps,
 (select count(*) from apps.fnd_request_group_units u
 where u.unit_application_id=20003 and (u.request_unit_type='A' or
 (u.request_unit_type='P' and u.request_unit_id=p.concurrent_program_id))) total_check_links,
 (select count(*) from units u where u.request_unit_type='P' and u.unit_application_id=20003
 and u.request_unit_id=p.concurrent_program_id) pilot_links,
 p.enabled_flag,p.srs_flag
 from apps.fnd_concurrent_programs p join apps.fnd_executables e
 on e.application_id=p.executable_application_id and e.executable_id=p.executable_id
 where p.application_id=20003 and e.application_id=20003
 and p.concurrent_program_name='XXBNR_DEV_AP_CHECK'
 and e.executable_name='XXBNR_DEV_AP_CHECK' and e.execution_method_code='I'
 and upper(e.execution_file_name)='XXBNR_DEV_AP_CHECK'
 and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV'
 and sys_context('USERENV','SERVICE_NAME')='dev'
 and sys_context('USERENV','SESSION_USER')='APPS'
 and sys_context('USERENV','CURRENT_SCHEMA')='APPS'
 and sys_context('USERENV','CURRENT_EDITION_NAME')='V_20261229_1141'
)
select case when pilot_groups=1 and group_items=1 and assigned_resps=0 and total_check_links=1
 and pilot_links=1 and srs_flag='Y' and enabled_flag='N' then 'GROUP ONLY - DISABLED'
 else 'REVIEW' end result,f.* from facts f;
