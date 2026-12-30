-- Read-only. Run A and B separately in APPS / DEV. Only CHECK is expected in phase one.
-- A. Missing rows = not installed. Invalid = inspect B before doing anything else.
select o.object_name,o.status,o.edition_name,p.concurrent_program_name,p.enabled_flag,
       e.executable_name,e.execution_file_name,
       case when upper(e.execution_file_name)=o.object_name then 'MATCH' else 'REVIEW' end executable_check
from user_objects o
left join apps.fnd_concurrent_programs p on p.concurrent_program_name=o.object_name
left join apps.fnd_executables e on e.application_id=p.executable_application_id and e.executable_id=p.executable_id
where o.object_type='PROCEDURE' and o.object_name in ('XXBNR_DEV_AP_CHECK','XXBNR_DEV_AP_PROOF')
 and sys_context('USERENV','SESSION_USER')='APPS' and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV' and sys_context('USERENV','SERVICE_NAME')='dev'
order by o.object_name;
-- B. Check compilation diagnostics.
select name,type,line,position,attribute,text from user_errors
where name in ('XXBNR_DEV_AP_CHECK','XXBNR_DEV_AP_PROOF','XXBNR_WEB_INV_IFACE_PKG')
 and sys_context('USERENV','SESSION_USER')='APPS' and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV' and sys_context('USERENV','SERVICE_NAME')='dev'
order by name,type,sequence;
-- C. Verify completed parent request. The parent is not the APXIIMPT request.
select r.request_id,p.concurrent_program_name,r.phase_code,r.status_code,
       r.actual_start_date,r.actual_completion_date
from apps.fnd_concurrent_requests r join apps.fnd_concurrent_programs p
 on p.application_id=r.program_application_id and p.concurrent_program_id=r.concurrent_program_id
where r.request_id=:parent_request_id and p.concurrent_program_name in ('XXBNR_DEV_AP_CHECK','XXBNR_DEV_AP_PROOF')
 and sys_context('USERENV','SESSION_USER')='APPS' and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV' and sys_context('USERENV','SERVICE_NAME')='dev';
