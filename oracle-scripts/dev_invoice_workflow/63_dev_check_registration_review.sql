-- APPS@DEV, TOAD F9. Read only. Run before granting any request group access.
with exe as (
 select application_id, executable_id, execution_file_name, execution_method_code
 from apps.fnd_executables where executable_name='XXBNR_DEV_AP_CHECK'
), prog as (
 select application_id, concurrent_program_id, executable_application_id,
        executable_id, enabled_flag, srs_flag
 from apps.fnd_concurrent_programs where concurrent_program_name='XXBNR_DEV_AP_CHECK'
), facts as (
 select (select count(*) from exe) exe_rows,
        (select count(*) from prog) program_rows,
        (select count(*) from prog p join exe e on e.application_id=p.executable_application_id
          and e.executable_id=p.executable_id
          where p.application_id=20003 and e.application_id=20003
            and upper(e.execution_file_name)='XXBNR_DEV_AP_CHECK'
            and e.execution_method_code='I') linked_plsql,
        (select max(enabled_flag) from prog) enabled_flag,
        (select max(srs_flag) from prog) srs_flag,
        (select count(*) from apps.fnd_request_group_units u
          where u.unit_application_id=20003 and (u.request_unit_type='A'
            or (u.request_unit_type='P' and u.request_unit_id in
              (select concurrent_program_id from prog where application_id=20003)))) group_entries
 from dual
 where sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV'
 and sys_context('USERENV','SERVICE_NAME')='dev'
 and sys_context('USERENV','SESSION_USER')='APPS'
 and sys_context('USERENV','CURRENT_SCHEMA')='APPS'
 and sys_context('USERENV','CURRENT_EDITION_NAME')='V_20261229_1141'
)
select case when exe_rows=1 and program_rows=1 and linked_plsql=1
            and enabled_flag='N' and srs_flag='Y' and group_entries=0
       then 'REGISTERED DISABLED' else 'REVIEW SETTINGS' end result, f.*
from facts f;
