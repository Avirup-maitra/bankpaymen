-- APPS@DEV, TOAD F9. Read-only. TOAD identity is distinct from the request session.
select sys_context('USERENV','DB_UNIQUE_NAME') toad_db,
       sys_context('USERENV','CON_NAME') toad_pdb,
       sys_context('USERENV','SERVICE_NAME') toad_service,
       sys_context('USERENV','CURRENT_EDITION_NAME') toad_edition,
       r.request_id,r.phase_code,r.status_code,r.actual_start_date,
       r.requested_by,r.responsibility_id,r.responsibility_application_id,
       case when r.requested_by=1361 and r.responsibility_id=50272
         and r.responsibility_application_id=200 then 'YES' else 'NO' end tester_context,
       case when r.oracle_session_id is not null and r.oracle_process_id is not null
         then 'YES' else 'NO' end session_keys,
       case when instr(r.completion_text,'ORA-20001')>0 then 'YES' else 'NO' end target_error
from apps.fnd_concurrent_requests r
join apps.fnd_concurrent_programs p on p.application_id=r.program_application_id
 and p.concurrent_program_id=r.concurrent_program_id
where r.request_id=28309701 and p.application_id=20003
 and p.concurrent_program_name='XXBNR_DEV_AP_CHECK'
 and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV'
 and sys_context('USERENV','SESSION_USER')='APPS';
